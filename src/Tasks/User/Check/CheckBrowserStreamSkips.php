<?php

declare(strict_types=1);

namespace App\Tasks\User\Check;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Streaming\MatroskaKeyframeFrames;
use App\Streaming\MatroskaKeyframeIndex;
use App\Streaming\PlexWebSegmentDrops;
use App\Streaming\PlexWebSkip;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;

/**
 * Lists HEVC Matroska files whose Plex Web stream a Chromium browser skips parts of.
 *
 * The prediction finds every keyframe by the flags of the video blocks, whatever the Cues
 * index says, reads the frames around it, then applies the segment layout and parse rule
 * {@see PlexWebSegmentDrops} states.
 *
 * The run finds its files with a query for an HEVC video track in the stored MediaInfo, so
 * only those videos are opened. The header read in processItem() stays the authority.
 */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Skips', 'not_match' => 'Within limit', 'none' => 'No skips', 'noun' => 'skip', 'nouns' => 'skips'],
    key          : 'f87fd7d4',
    label        : 'Check Browser Stream Skips',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists HEVC MKV files whose stream in Plex Web skips parts of the video in Chrome, Edge, and Brave more times than the Stream Skip Limit allows.',
    icon         : 'fa-forward',
    category     : 'check',
    defaults     : [
        'include_extensions'   => ['mkv'],
        'check_file_use' => false,
        'skip_processed' => false,
        'write_log_file'        => false,
        'max_skips'      => self::DEFAULT_MAX_SKIPS,
    ],
    optionsSchema: [
        [
            'key'         => 'max_skips',
            'type'        => 'number',
            'label'       => 'Stream Skip Limit',
            'description' => 'A file is listed when it has more skips than this. 0 lists every file with a skip.',
            'min'         => 0,
            'step'        => 1,
            'unit'        => 'skips',
        ],
    ],
    resultLayout: [
        ['column' => 'video.format'],
        ['column' => 'video.encoded_library_name'],
    ],
    mutatesFiles : false,
)]
class CheckBrowserStreamSkips extends AbstractBatchProcessor
{
    public const int DEFAULT_MAX_SKIPS = 0;

    private const string HEVC_CODEC_ID = 'V_MPEGH/ISO/HEVC';

    /** The most skip positions a report lists by name. */
    private const int LISTED_SKIPS = 20;

    #[SkipReason(when: 'The file is not Matroska, or it holds no video track.')]
    private const string NO_VIDEO_TRACK = 'The file has no Matroska video track';

    #[SkipReason(when: 'The video track uses another codec than HEVC, which the predicted skips do not affect.')]
    private const string NOT_HEVC = 'The video is not HEVC';

    #[SkipReason(when: 'The video track carries content encodings, such as header removal, so its frames cannot be read as stored.', blocked: true)]
    private const string ENCODED = 'The video track is compressed inside the file';

    #[SkipReason(when: 'The video track records no frame duration, which the prediction needs.', blocked: true)]
    private const string NO_FRAME_RATE = 'The file does not state a frame rate';

    #[SkipReason(when: 'A video block is laced, or a cluster does not state its size, so the frames cannot be told apart.', blocked: true)]
    private const string UNREADABLE = 'A video frame could not be read';

    #[SkipReason(when: 'No keyframe of the video would make Plex Web skip.')]
    private const string NO_SKIPS = 'No stream skips found across {keyframes}';

    #[SkipReason(when: 'The video has skips, and no more than *Stream Skip Limit*. The details list them as for a match.')]
    private const string WITHIN_LIMIT = '{skips} found, {seconds} in all, within the limit of {limit}';

    public function __construct(
        Config          $config,
        LoggerInterface $logger,
        ResultHandler   $resultHandler,
        private readonly MatroskaKeyframeIndex $keyframeIndex,
        private readonly MatroskaKeyframeFrames $keyframeFrames,
        private readonly PlexWebSegmentDrops $segmentDrops,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly LiveFileQuery $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The live files with a video track MediaInfo names by the Matroska HEVC codec id.
     *
     * The header read checks the first video track alone, so a file this keeps can still be
     * skipped, and a file it leaves out has no HEVC video for the check to find.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $hevc = SqlFragment::merge(
            '',
            SqlFragment::raw('EXISTS (SELECT 1 FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id AND '),
            SqlFragment::inList('mv.codec_id', [self::HEVC_CODEC_ID], $allocator),
            SqlFragment::raw(')'),
        );

        return $this->liveFileQuery->select($hevc, $allocator);
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($path), LogCategory::forClass(self::class));

        $track = $this->keyframeIndex->videoTrack($path);
        if ($track->isFailure()) {
            return self::unreadableVideo($track);
        }
        $index = $track->getValue();
        if ($index === null) {
            return self::skipped(TaskSkip::of(self::NO_VIDEO_TRACK), 'no Matroska video track');
        }
        if ($index->codecId !== self::HEVC_CODEC_ID) {
            return self::skipped(TaskSkip::of(self::NOT_HEVC), 'the video codec is ' . $index->codecId);
        }
        if ($index->contentEncoded) {
            return self::skipped(TaskSkip::of(self::ENCODED), 'the video track has content encodings');
        }
        if ($index->defaultDurationNs === null) {
            return self::skipped(TaskSkip::of(self::NO_FRAME_RATE), 'the video track has no default duration');
        }
        $walk = $this->keyframeFrames->read($path, $index);
        if ($walk->isFailure()) {
            return self::unreadableVideo($walk);
        }
        $frames = $walk->getValue();
        if ($frames === null) {
            return self::skipped(TaskSkip::of(self::UNREADABLE), 'a video block is laced or a cluster has no size');
        }

        $skips = $this->segmentDrops->skips($index, $frames);
        $keyframes = 'Keyframes: ' . CountFormatter::format(count($frames));
        if ($skips === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_SKIPS, keyframes: CountFormatter::withNoun(count($frames), 'keyframe', 'keyframes')));
        }

        $limit = max(0, Cast::toInt($this->taskRunOptions->get('max_skips', self::DEFAULT_MAX_SKIPS), self::DEFAULT_MAX_SKIPS));
        $matched = count($skips) > $limit;
        $total = array_sum(array_map(static fn(PlexWebSkip $skip): float => $skip->seconds(), $skips));
        $listed = array_map(
            static fn(PlexWebSkip $skip): array => ['text' => self::position($skip->startSeconds) . ' for ' . self::seconds($skip->seconds())],
            array_slice($skips, 0, self::LISTED_SKIPS),
        );
        $details = [
            FileReportDetail::text('First skip at ' . self::position($skips[0]->startSeconds)),
            FileReportDetail::text($keyframes),
            FileReportDetail::text('Stream skip limit: ' . CountFormatter::format($limit)),
            FileReportDetail::tags('Skips', $listed, $matched ? FileReportTagTone::Found : FileReportTagTone::Fact),
        ];
        if (count($skips) > self::LISTED_SKIPS) {
            $details[] = FileReportDetail::text(CountFormatter::withNoun(count($skips) - self::LISTED_SKIPS, 'more skip', 'more skips') . ' not listed');
        }
        if (!$matched) {
            $within = TaskSkip::of(
                self::WITHIN_LIMIT,
                skips: CountFormatter::withNoun(count($skips), 'stream skip', 'stream skips'),
                seconds: self::seconds($total),
                limit: CountFormatter::format($limit),
            );
            foreach ($details as $detail) {
                $within = $within->withDetail($detail);
            }

            return ItemResult::unchanged($within);
        }
        $report = FileReport::summary(CountFormatter::withNoun(count($skips), 'stream skip', 'stream skips') . ' found, ' . self::seconds($total) . ' in all, over the limit of ' . CountFormatter::format($limit));
        foreach ($details as $detail) {
            $report = $report->withDetail($detail);
        }
        $this->logger->info(sprintf('Found %d Plex Web skips, %s in all; the first is at %s.', count($skips), self::seconds($total), self::position($skips[0]->startSeconds)));

        return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'Plex Web skips predicted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<ProcessOutcome> */
    private static function skipped(TaskSkip $skip, string $reason): Result
    {
        return ItemResult::skipped($skip, 'Plex Web skip check skipped: ' . $reason . '.', LogLevel::Verbose);
    }

    /**
     * A failure to read the video, worded by this task with the reader's reason as its cause.
     *
     * @param Result<mixed> $cause
     * @return Result<ProcessOutcome>
     */
    private static function unreadableVideo(Result $cause): Result
    {
        return $cause->isFileSystemFailure()
            ? Result::fileSystemFailure('Could not read the video')->withCause($cause)
            : Result::parsingFailure('Could not read the video', LogLevel::Warning)->withCause($cause);
    }

    /** Seconds to one decimal place with the unit, such as "10.0 s". */
    private static function seconds(float $seconds): string
    {
        return number_format($seconds, 1, '.', ',') . ' s';
    }

    /** A playback position as h:mm:ss, such as "0:00:21". */
    private static function position(float $seconds): string
    {
        $whole = (int) floor($seconds);

        return sprintf('%d:%02d:%02d', intdiv($whole, 3600), intdiv($whole % 3600, 60), $whole % 60);
    }
}
