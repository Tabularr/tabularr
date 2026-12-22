<?php

declare(strict_types=1);

namespace App\Tasks\User\Check;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\HardwareDecoding;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckOptions;
use App\MediaProcessing\Pipeline\Models\IntegrityTrackScope;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\VideoIntegrityChecker;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipsAudioFfmpegCannotDecode;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;

/** @return Result<ProcessOutcome> */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Corrupt', 'not_match' => 'Clean'],
    key          : '0c099b81',
    label        : 'Check Video Integrity',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists video files with decoding, duration, or timestamp errors.',
    icon         : 'fa-shield-halved',
    category     : 'check',
    defaults     : [
        'skip_processed'             => true,
        'include_extensions'               => ['@video'],
        'ignored_error_patterns'     => self::DEFAULT_IGNORED_ERROR_PATTERNS,
        'file_time_limit_seconds'    => self::DEFAULT_FILE_TIME_LIMIT_SECONDS,
        'hardware_decoding'          => self::DEFAULT_HARDWARE_DECODING,
        'decoded_tracks'             => self::DEFAULT_DECODED_TRACKS,
        'check_audio_checksums'     => self::DEFAULT_CHECK_AUDIO_CHECKSUMS,
        'duration_tolerance_seconds' => self::DEFAULT_DURATION_TOLERANCE_SECONDS,
        'timestamp_gap_seconds'      => self::DEFAULT_TIMESTAMP_GAP_SECONDS,
    ],
    optionsSchema: [
        [
            'key'         => 'ignored_error_patterns',
            'type'        => 'tag-input',
            'label'       => 'Ignored FFmpeg Errors',
            'description' => 'An FFmpeg error counts as harmless when it contains any of these, case-insensitive; anything else lists the file as Corrupt and stops the check. Clearing this makes every reported error count.',
        ],
        [
            'key'         => 'hardware_decoding',
            'type'        => 'select',
            'label'       => 'Video Decoder',
            'description' => 'Software decoding is slower and finds the most damage, and a GPU decoder is faster but misses errors inside the picture. Automatic uses a working GPU decoder, and a named one fails every file on a machine without it.',
            'options'     => [
                ['value' => 'none', 'label' => 'Software'],
                ['value' => 'auto', 'label' => 'Automatic'],
                ['value' => 'cuda', 'label' => 'NVIDIA CUDA'],
                ['value' => 'qsv', 'label' => 'Intel Quick Sync'],
                ['value' => 'vaapi', 'label' => 'VAAPI'],
                ['value' => 'd3d11va', 'label' => 'Direct3D 11'],
                ['value' => 'videotoolbox', 'label' => 'VideoToolbox'],
            ],
        ],
        [
            'key'         => 'decoded_tracks',
            'type'        => 'select',
            'label'       => 'Tracks to Decode',
            'description' => 'The check decodes these tracks and leaves subtitles out. Fewer tracks are only slightly faster, because decoding the video takes most of the time.',
            'options'     => [
                ['value' => 'all', 'label' => 'All Video and Audio'],
                ['value' => 'first', 'label' => 'First Video and Audio'],
                ['value' => 'video', 'label' => 'Video Only'],
            ],
        ],
        [
            'key'         => 'check_audio_checksums',
            'type'        => 'checkbox',
            'label'       => 'Check Audio Checksums',
            'description' => 'An audio frame whose checksum fails counts as an error. It adds no measurable time.',
        ],
        [
            'key'         => 'duration_tolerance_seconds',
            'type'        => 'number',
            'label'       => 'Early Track End Limit',
            'description' => 'A video or audio track that ends more than this before the stated duration fails the check, and the error names the track. 0 turns this check off. It shares one timestamp scan with Timestamp Gap Limit, and that scan adds about 1 second to an episode and up to 1 minute to a movie with lossless audio.',
            'min'         => 0,
            'step'        => 0.1,
            'unit'        => 'seconds',
            'folded'      => true,
        ],
        [
            'key'         => 'timestamp_gap_seconds',
            'type'        => 'number',
            'label'       => 'Timestamp Gap Limit',
            'description' => 'A video or audio track whose timestamps skip ahead or jump back by more than this fails the check. 0 turns this check off. It shares one timestamp scan with Early Track End Limit, and that scan adds about 1 second to an episode and up to 1 minute to a movie with lossless audio.',
            'min'         => 0,
            'step'        => 0.1,
            'unit'        => 'seconds',
            'folded'      => true,
        ],
    ],
    mutatesFiles : false,
    // FFmpeg decodes the file and FFprobe reads its timestamps. Without either the check would
    // pass damage it did not look for.
    requiredTools: [ExternalTool::Ffmpeg, ExternalTool::Ffprobe],
    notice: [
        'message' => 'The check decodes each file in full and can take a long time across a large library.',
        'type' => 'info',
    ],
    searchTerms: ['corrupt', 'broken', 'damaged'],
)]
class CheckVideoIntegrity extends AbstractBatchProcessor
{
    use SkipsAudioFfmpegCannotDecode;

    /**
     * ffmpeg noise that says nothing about the file being broken.
     *
     * It is a task option, so a run adds to it without an edit to this file.
     *
     * @var list<string>
     */
    public const array DEFAULT_IGNORED_ERROR_PATTERNS = [
        'non monotonically increasing dts',
        'quant_step_size larger than huff_lsbs',
    ];

    /** A full decode pass gets two hours per file. */
    public const int DEFAULT_FILE_TIME_LIMIT_SECONDS = 7200;

    /** Software decoding reports damage inside the picture that a GPU decoder conceals. */
    public const string DEFAULT_HARDWARE_DECODING = 'none';

    /** Every track, because audio adds little to a decode the video dominates. */
    public const string DEFAULT_DECODED_TRACKS = 'all';

    /** Checksums cost nothing measurable and catch audio frames that decode as noise. */
    public const bool DEFAULT_CHECK_AUDIO_CHECKSUMS = true;

    /** A video or audio track that ends this many seconds before the stated duration fails the file. */
    public const float DEFAULT_DURATION_TOLERANCE_SECONDS = 5.0;

    /**
     * A timestamp break larger than this many seconds fails the file. Reordered frames move
     * timestamps by up to 0.54 s across 13 library files of different formats, 2026-10-19.
     */
    public const float DEFAULT_TIMESTAMP_GAP_SECONDS = 2.0;

    public function __construct(
        Config          $config,
        LoggerInterface $logger,
        ResultHandler   $resultHandler,
        private readonly VideoIntegrityChecker $integrityChecker,
        private readonly TaskRunOptions  $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Read live at every use site and never latched, because this object is a DI singleton
     * and one worker drains many jobs.
     *
     * It deliberately uses {@see TaskRunOptions::get()} rather than getStringList(), which
     * treats an empty list as an accidentally cleared box and hands back the default. Here
     * an empty list is a real answer, meaning ignore nothing and count every error, and it
     * is a safe one: this task only reads files, so the worst an empty list does is report
     * more of them as suspect. Matching uses `stripos`, so the lowercasing costs nothing.
     *
     * @return list<string>
     */
    private function ignoredErrorPatterns(): array
    {
        $raw = $this->taskRunOptions->get('ignored_error_patterns', self::DEFAULT_IGNORED_ERROR_PATTERNS);
        if (!is_array($raw)) {
            return self::DEFAULT_IGNORED_ERROR_PATTERNS;
        }

        $patterns = [];
        foreach ($raw as $pattern) {
            if (!is_scalar($pattern)) {
                continue;
            }
            $value = strtolower(trim((string) $pattern));
            if ($value !== '') {
                $patterns[] = $value;
            }
        }

        return $patterns;
    }

    /** The run's options as the plain value the checker takes. */
    private function integrityCheckOptions(): IntegrityCheckOptions
    {
        return new IntegrityCheckOptions(
            ignoredErrorPatterns: $this->ignoredErrorPatterns(),
            hardwareDecoding: HardwareDecoding::tryFrom(Cast::toString(
                $this->taskRunOptions->get('hardware_decoding', self::DEFAULT_HARDWARE_DECODING),
                self::DEFAULT_HARDWARE_DECODING,
            )) ?? HardwareDecoding::Software,
            trackScope: IntegrityTrackScope::tryFrom(Cast::toString(
                $this->taskRunOptions->get('decoded_tracks', self::DEFAULT_DECODED_TRACKS),
                self::DEFAULT_DECODED_TRACKS,
            )) ?? IntegrityTrackScope::All,
            checkAudioChecksums: Cast::toBool(
                $this->taskRunOptions->get('check_audio_checksums', self::DEFAULT_CHECK_AUDIO_CHECKSUMS),
                self::DEFAULT_CHECK_AUDIO_CHECKSUMS,
            ),
            durationToleranceSeconds: max(0.0, Cast::toFloat(
                $this->taskRunOptions->get('duration_tolerance_seconds', self::DEFAULT_DURATION_TOLERANCE_SECONDS),
                self::DEFAULT_DURATION_TOLERANCE_SECONDS,
            )),
            timestampGapSeconds: max(0.0, Cast::toFloat(
                $this->taskRunOptions->get('timestamp_gap_seconds', self::DEFAULT_TIMESTAMP_GAP_SECONDS),
                self::DEFAULT_TIMESTAMP_GAP_SECONDS,
            )),
        );
    }

    /**
     * A damaged file is matched, which the run counts as flagged, and a clean file is
     * evaluated. A check that could not finish, such as a timeout or a decoder that would
     * not start, fails the file.
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $undecodable = self::undecodableAudioSkip($taskRunFile);
        if ($undecodable !== null) {
            return $undecodable;
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report(FileReport::summary('Would check video integrity'))->build(),
            );
        }

        $integrityResult = $this->integrityChecker->check($taskRunFile, $this->integrityCheckOptions());
        if ($integrityResult->isRuntimeFailure()) {
            return Result::runtimeFailure('Could not check video integrity')->withCause($integrityResult);
        }
        if ($integrityResult->isFailure()) {
            return Result::commandFailure('Could not check video integrity')->withCause($integrityResult);
        }
        $integrityResult->log($this->resultHandler, __METHOD__);

        $report = $integrityResult->getValue();
        $fileReport = $report->isDamaged()
            ? FileReport::summary('Found an integrity error')->withDetail(FileReportDetail::output($report->firstError() ?? ''))
            : FileReport::summary('No integrity errors found');
        if ($report->ignoredCount > 0) {
            $fileReport = $fileReport->withDetail(FileReportDetail::text(
                CountFormatter::withNoun($report->ignoredCount, 'line', 'lines') . NameMark::fromStars(' matched *Ignored FFmpeg Errors*.'),
            ));
        }

        if ($report->isDamaged()) {
            $this->logger->error('File has integrity issues: ' . $report->firstError());
            return Result::successWithObject(ProcessOutcome::matched()->withReport($fileReport), 'Video integrity check found an error.', LogLevel::Warning);
        }

        $this->logger->verbose('File has no integrity issues.');
        return Result::successWithObject(ProcessOutcome::evaluated()->withReport($fileReport), 'Video integrity check found no errors.');
    }
}
