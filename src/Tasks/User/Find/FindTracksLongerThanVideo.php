<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;

/** @return Result<null> */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Long track', 'not_match' => 'Within video', 'none' => 'No long tracks', 'noun' => 'long track', 'nouns' => 'long tracks'],
    key          : 'ced1521b',
    label        : 'Find Tracks Longer Than Video',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists files with an audio or subtitle track that runs past the video by more than the tolerance.',
    icon         : 'fa-hourglass-end',
    category     : 'find',
    defaults     : [
        'check_file_use'    => false,
        'skip_processed'    => false,
        'include_extensions'      => ['@video'],
        'write_log_file'           => false,
        'exclude_paths'     => SpecialsPathFilter::EXCLUDE_PATHS,
        'tolerance_seconds' => self::DEFAULT_TOLERANCE_SECONDS,
    ],
    optionsSchema: [
        [
            'key'         => 'tolerance_seconds',
            'type'        => 'number',
            'label'       => 'Track Overrun Tolerance',
            'description' => 'A track is flagged when it ends more than this many seconds after the longest video track.',
            'min'         => 0,
            'step'        => 0.1,
            'unit'        => 'seconds',
        ],
    ],
    resultColumns: [
        ['key' => self::RESULT_OVERRUN, 'label' => 'Longest Overrun', 'type' => 'seconds', 'scope' => 'file'],
        ['key' => self::RESULT_TRACKS, 'label' => 'Long Tracks', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout: [
        ['result' => self::RESULT_OVERRUN, 'sort' => 'desc'],
        ['result' => self::RESULT_TRACKS],
        ['column' => 'general.duration'],
    ],
    mutatesFiles : false,
    // A string, because a file in this folder names only the public set of script tasks.
    resultTasks  : ['App\\Tasks\\User\\Fix\\RepairDurationMismatch'],
    toolsFor: [
        'A file with no stored media information, or one changed since it was read' => [ExternalTool::MediaInfo],
        'A file MediaInfo reads no tracks from' => [ExternalTool::Ffprobe],
    ],
)]
class FindTracksLongerThanVideo extends AbstractBatchProcessor
{
    /** The same allowance Repair Duration Mismatch gives a container or track before it acts. */
    public const float DEFAULT_TOLERANCE_SECONDS = 10.0;

    public const string RESULT_OVERRUN = 'longest_overrun';

    public const string RESULT_TRACKS = 'long_tracks';

    #[SkipReason(when: 'No video track of the file carries a duration, so there is nothing to compare.', blocked: true)]
    private const string NO_VIDEO_DURATION = 'The file has no video duration';

    #[SkipReason(when: 'Every audio and subtitle track that carries a duration ends within *Track Overrun Tolerance* of the longest video track.')]
    private const string WITHIN = 'Every track ends within {tolerance} of the video';

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly MediaInfoService $mediainfoService,
        private readonly TrackLabels      $trackLabels,
        private readonly TaskRunOptions   $taskRunOptions,
        private readonly LiveFileQuery    $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /** The files with an audio or subtitle track that ends past the longest video track by more than the tolerance. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $video = '(SELECT MAX(mv.duration) FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id AND mv.duration > 0)';
        $parts = [];
        foreach (['mediainfo_audio_tracks', 'mediainfo_text_tracks'] as $table) {
            $tolerance = SqlFragment::placeholders([$this->tolerance()], $allocator);
            $parts[] = new SqlFragment(
                "EXISTS (SELECT 1 FROM {$table} track WHERE track.media_file_id = mf.id AND track.duration > 0 AND track.duration - {$video} > {$tolerance->sql})",
                $tolerance->bindings,
            );
        }

        return $this->liveFileQuery->select(SqlFragment::merge(' OR ', ...$parts), $allocator);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }
        $record = $mediainfoResult->getValue();

        $video = self::videoDuration($record);
        if ($video === null) {
            return ItemResult::skipped(TaskSkip::of(self::NO_VIDEO_DURATION));
        }

        $tolerance = $this->tolerance();
        $overruns = [];
        $undated = [];
        foreach ($this->trackLabels->withDurations($record) as [$name, $duration]) {
            if ($duration === null || $duration <= 0.0) {
                $undated[] = $name;
            } elseif ($duration - $video > $tolerance) {
                $overruns[] = [$name, $duration - $video];
            }
        }

        if ($overruns === []) {
            $skip = TaskSkip::of(self::WITHIN, tolerance: self::seconds($tolerance));

            return ItemResult::unchanged($undated === [] ? $skip : $skip->withDetail(self::undatedTags($undated)));
        }

        usort($overruns, static fn(array $a, array $b): int => $b[1] <=> $a[1]);
        $longest = $overruns[0][1];
        $labels = array_map(static fn(array $overrun): string => $overrun[0] . ' +' . self::seconds($overrun[1]), $overruns);

        $this->recordFileResult($taskRunFile, null, [
            self::RESULT_OVERRUN => round($longest, 3),
            self::RESULT_TRACKS  => implode(', ', $labels),
        ]);
        $report = FileReport::summary(
            CountFormatter::withNoun(count($overruns), 'track runs', 'tracks run')
            . ' past the video, the longest by ' . self::seconds($longest),
        )->withDetail(FileReportDetail::tags('Past the video', TitleComparisonReport::tags($labels), FileReportTagTone::Found));
        if ($undated !== []) {
            $report = $report->withDetail(self::undatedTags($undated));
        }

        return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'A track runs past the video.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The longest video track's duration in seconds, or null when no video track carries one. */
    private static function videoDuration(MediaInfoRecord $record): ?float
    {
        $longest = null;
        foreach ($record->videoTracks as $track) {
            if ($track->duration !== null && $track->duration > 0.0) {
                $longest = max($longest ?? 0.0, $track->duration);
            }
        }

        return $longest;
    }

    private function tolerance(): float
    {
        return max(0.0, Cast::toFloat(
            $this->taskRunOptions->get('tolerance_seconds', self::DEFAULT_TOLERANCE_SECONDS),
            self::DEFAULT_TOLERANCE_SECONDS,
        ));
    }

    /** @param list<string> $names */
    private static function undatedTags(array $names): FileReportDetail
    {
        return FileReportDetail::tags('No duration to check', TitleComparisonReport::tags($names), FileReportTagTone::Fact);
    }

    private static function seconds(float $seconds): string
    {
        return number_format($seconds, 1, '.', '') . ' s';
    }
}
