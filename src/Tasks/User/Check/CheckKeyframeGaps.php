<?php

declare(strict_types=1);

namespace App\Tasks\User\Check;

use App\Config\Config;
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

/**
 * Lists Matroska files whose video keyframes sit further apart than a limit.
 *
 * A keyframe is a video block whose keyframe flag is set, whatever the Cues index says.
 * The walk reads every block header and steps over the frame data, so the video is never
 * decoded.
 */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Long gap', 'not_match' => 'Within limit', 'none' => 'No long gaps', 'noun' => 'long gap', 'nouns' => 'long gaps'],
    key          : 'f85b4440',
    label        : 'Check Keyframe Gaps',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists MKV files whose keyframes sit further apart than the Keyframe Gap Limit.',
    icon         : 'fa-key',
    category     : 'check',
    defaults     : [
        'include_extensions'    => ['mkv'],
        'check_file_use'  => false,
        'skip_processed'  => false,
        'write_log_file'         => false,
        'max_gap_seconds' => self::DEFAULT_MAX_GAP_SECONDS,
    ],
    optionsSchema: [
        [
            'key'         => 'max_gap_seconds',
            'type'        => 'number',
            'label'       => 'Keyframe Gap Limit',
            'description' => 'A file is flagged when two keyframes sit further apart than this. Longer gaps between keyframes make playback start late and make seeking and scrubbing slow, because a player can only start at a keyframe. x264 and x265 allow about 10 seconds by default.',
            'min'         => 0.5,
            'step'        => 0.5,
            'unit'        => 'seconds',
        ],
    ],
    resultLayout: [
        ['column' => 'video.format'],
        ['column' => 'video.frame_rate'],
        ['column' => 'video.encoded_library_name'],
    ],
    mutatesFiles : false,
)]
class CheckKeyframeGaps extends AbstractBatchProcessor
{
    public const float DEFAULT_MAX_GAP_SECONDS = 15.0;

    #[SkipReason(when: 'The file is not Matroska, or it holds no video track.')]
    private const string NO_VIDEO_TRACK = 'The file has no Matroska video track';

    #[SkipReason(when: 'A video block is laced, or a cluster does not state its size, so the frames cannot be told apart.', blocked: true)]
    private const string UNREADABLE = 'A video frame could not be read';

    #[SkipReason(when: 'The video has one keyframe or none, so there is no gap to measure.')]
    private const string TOO_FEW = 'The video has fewer than 2 keyframes';

    #[SkipReason(when: 'No two keyframes sit further apart than *Keyframe Gap Limit*. The longest gap follows the result.')]
    private const string WITHIN = 'No keyframe gap over {limit}';

    public function __construct(
        Config          $config,
        LoggerInterface $logger,
        ResultHandler   $resultHandler,
        private readonly MatroskaKeyframeIndex $keyframeIndex,
        private readonly MatroskaKeyframeFrames $keyframeFrames,
        private readonly TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $limit = max(0.5, Cast::toFloat(
            $this->taskRunOptions->get('max_gap_seconds', self::DEFAULT_MAX_GAP_SECONDS),
            self::DEFAULT_MAX_GAP_SECONDS,
        ));

        $path = $taskRunFile->getRealPath();
        $track = $this->keyframeIndex->videoTrack($path);
        if ($track->isFailure()) {
            return self::unreadableVideo($track);
        }
        $index = $track->getValue();
        if ($index === null) {
            return self::skipped(TaskSkip::of(self::NO_VIDEO_TRACK), 'no Matroska video track');
        }
        $walk = $this->keyframeFrames->read($path, $index);
        if ($walk->isFailure()) {
            return self::unreadableVideo($walk);
        }
        $keyframes = $walk->getValue();
        if ($keyframes === null) {
            return self::skipped(TaskSkip::of(self::UNREADABLE), 'a video block is laced or a cluster has no size');
        }
        if (count($keyframes) < 2) {
            return self::skipped(TaskSkip::of(self::TOO_FEW), 'too few keyframes to measure a gap');
        }
        $times = [];
        for ($i = 0, $count = count($keyframes); $i < $count; $i++) {
            $times[] = $index->seconds($keyframes->ticks($i));
        }

        $longest = 0.0;
        $longestStart = 0.0;
        $overLimit = 0;
        for ($i = 1, $count = count($times); $i < $count; $i++) {
            $gap = $times[$i] - $times[$i - 1];
            if ($gap > $limit) {
                $overLimit++;
            }
            if ($gap > $longest) {
                $longest = $gap;
                $longestStart = $times[$i - 1];
            }
        }

        $details = [
            FileReportDetail::text('Longest gap starts at ' . self::position($longestStart)),
            FileReportDetail::text('Keyframes: ' . CountFormatter::format(count($times))),
            FileReportDetail::text('Keyframe gap limit: ' . self::seconds($limit)),
        ];
        if ($overLimit === 0) {
            // The answer leads, and the longest gap that gave it follows as its detail.
            $within = TaskSkip::of(self::WITHIN, limit: self::seconds($limit))
                ->withDetail(FileReportDetail::text('Longest keyframe gap: ' . self::seconds($longest)));
            foreach ($details as $detail) {
                $within = $within->withDetail($detail);
            }

            return ItemResult::unchanged($within);
        }

        $report = FileReport::summary('Longest keyframe gap ' . self::seconds($longest) . ', over ' . self::seconds($limit));
        foreach ($details as $detail) {
            $report = $report->withDetail($detail);
        }
        $report = $report->withDetail(FileReportDetail::tags(
            'Long gaps',
            [['text' => CountFormatter::withNoun($overLimit, 'gap', 'gaps') . ' over ' . self::seconds($limit)]],
            FileReportTagTone::Found,
        ));
        $this->logger->info(sprintf(
            'Found %d keyframe gaps over %s; the longest is %s at %s.',
            $overLimit,
            self::seconds($limit),
            self::seconds($longest),
            self::position($longestStart),
        ));

        return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'Keyframe gaps over the limit.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<ProcessOutcome> */
    private static function skipped(TaskSkip $skip, string $reason): Result
    {
        return ItemResult::skipped($skip, 'Keyframe gap check skipped: ' . $reason . '.', LogLevel::Verbose);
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

    /** Seconds to one decimal place with the unit, such as "10.4 s". */
    private static function seconds(float $seconds): string
    {
        return number_format($seconds, 1, '.', ',') . ' s';
    }

    /** A playback position as h:mm:ss, such as "0:00:12". */
    private static function position(float $seconds): string
    {
        $whole = (int) floor($seconds);

        return sprintf('%d:%02d:%02d', intdiv($whole, 3600), intdiv($whole % 3600, 60), $whole % 60);
    }
}
