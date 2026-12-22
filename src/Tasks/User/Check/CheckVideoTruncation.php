<?php

declare(strict_types=1);

namespace App\Tasks\User\Check;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;

/** @return Result<ProcessOutcome> */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Truncated', 'not_match' => 'Complete'],
    key          : '0efa4f47',
    label        : 'Check Video Truncation',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists video files that cannot be decoded near their stated end.',
    icon         : 'fa-stethoscope',
    category     : 'check',
    defaults     : [
        'include_extensions'   => ['@video'],
        'check_file_use'         => false,
        'skip_processed'         => false,
        'write_log_file'                => true,
        'probe_seconds_from_end' => self::DEFAULT_PROBE_SECONDS_FROM_END,
    ],
    optionsSchema: [
        [
            'key'         => 'probe_seconds_from_end',
            'type'        => 'number',
            'label'       => 'Probe Distance from End',
            'description' => 'One frame is decoded this far before the end that the file states. A file with no frame there is flagged, so the check catches a file that is missing more than this much of its end.',
            'min'         => 0.1,
            'step'        => 0.1,
            'unit'        => 'seconds',
        ],
    ],
    resultLayout: [
        ['column' => 'general.duration'],
        ['column' => 'general.file_size'],
        ['column' => 'general.format'],
    ],
    mutatesFiles : false,
    requiredTools: [\App\Core\Process\ExternalTool::Ffmpeg],
    toolsFor: [
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    searchTerms: ['incomplete', 'cut off', 'corrupt'],
)]
class CheckVideoTruncation extends AbstractBatchProcessor
{
    public const float DEFAULT_PROBE_SECONDS_FROM_END = 5.0;

    #[SkipReason(when: 'The media information lists no video track, so there is no picture to decode.')]
    private const string NO_VIDEO = 'The file has no video track';

    #[SkipReason(when: 'A frame decodes at *Probe Distance from End* before the end the file states, which the line below the result says.')]
    private const string COMPLETE = 'No truncation found';

    public function __construct(
        Config          $config,
        LoggerInterface $logger,
        ResultHandler   $resultHandler,
        private readonly FfmpegProcessor $ffmpegProcessor,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly MediaInfoService $mediaInfoService,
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
        $secondsFromEnd = max(0.1, Cast::toFloat(
            $this->taskRunOptions->get('probe_seconds_from_end', self::DEFAULT_PROBE_SECONDS_FROM_END),
            self::DEFAULT_PROBE_SECONDS_FROM_END,
        ));
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()
                    ->report(FileReport::summary('Would check the last ' . $secondsFromEnd . ' s for truncation'))->build(),
            );
        }

        $mediaInfoResult = $this->mediaInfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediaInfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediaInfoResult);
        }
        if ($mediaInfoResult->getValue()->videoTracks === []) {
            return ItemResult::skipped(
                TaskSkip::of(self::NO_VIDEO),
                'Truncation check skipped: file has no video stream.',
                LogLevel::Verbose,
            );
        }

        $this->ffmpegProcessor->setIsDryRun($this->runOptions->isDryRun());
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());

        $checkResult = $this->ffmpegProcessor->isTruncated($taskRunFile, $secondsFromEnd)->log($this->resultHandler, __METHOD__);
        if ($checkResult->isFailure()) {
            return Result::runtimeFailure('Could not check video truncation')->withCause($checkResult);
        }
        $isTruncated = $checkResult->getValue();

        if ($isTruncated) {
            return Result::successWithObject(
                ProcessOutcome::matched()->withReport(FileReport::summary('The video is truncated, because no frame decodes ' . $secondsFromEnd . ' s before the end the file states')),
                'File appears to be truncated (cannot decode near claimed end).',
                LogLevel::Warning,
            );
        }

        // The answer leads, and the measurement that gave it follows as its detail.
        return ItemResult::unchanged(TaskSkip::of(self::COMPLETE)->withDetail(
            FileReportDetail::text('A frame decodes ' . $secondsFromEnd . ' s before the end the file states'),
        ));
    }
}
