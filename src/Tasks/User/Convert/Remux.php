<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Config;
use App\Core\Files\FileRead;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\ExternalTool;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use DI\DependencyException;
use DI\NotFoundException;

#[Task(
    key          : '48523bc2',
    label        : 'Remux',
    writesFiles  : true,
    schedulable  : Schedulable::RepeatsEveryRun,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It copies every track into the same container as it is, so the output holds no choice a person could correct.',
    ]),
    description  : 'Video files are remuxed without re-encoding. Each file keeps its container, so an MP4 stays an MP4.',
    changeVerb   : 'remuxed',
    icon         : 'fa-shuffle',
    category     : 'convert',
    defaults     : [
        // A run on a folder never hands it the music beside the videos.
        'include_extensions' => ['@video'],
        'size_tolerance_ratio'       => self::DEFAULT_SIZE_TOLERANCE_RATIO,
        'duration_tolerance_seconds' => self::DEFAULT_DURATION_TOLERANCE_SECONDS,
    ],
    optionsSchema: [
        [
            'key'         => 'size_tolerance_ratio',
            'type'        => 'number',
            'label'       => 'Output Size Tolerance',
            'description' => 'The remuxed file is rejected when its size differs from the original by more than this fraction of the larger of the two, where 0.1 is 10%. A remux copies streams, so a big swing means something was dropped.',
            'min'         => 0,
            'max'         => 1,
            'step'        => 0.01,
            'unit'        => 'of the file size',
        ],
        [
            'key'         => 'duration_tolerance_seconds',
            'type'        => 'number',
            'label'       => 'Output Duration Tolerance',
            'description' => 'The remuxed file is rejected when its duration drifts from the original by more than this. Rounding and container overhead account for a little; anything more means lost content.',
            'min'         => 0,
            'step'        => 0.1,
            'unit'        => 'seconds',
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    outputIsProcessed: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffmpeg, ExternalTool::MkvMerge],
        'A file mkvmerge gives no duration for' => [ExternalTool::MediaInfo],
    ],
)]
class Remux extends AbstractBatchProcessor
{
    /** Ten percent of the larger of the two files. */
    public const float DEFAULT_SIZE_TOLERANCE_RATIO = 0.1;

    public const float DEFAULT_DURATION_TOLERANCE_SECONDS = 0.5;

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly RemuxProcessorResolver $remuxProcessorResolver,
        private readonly MkvMergeProvider  $mkvMergeProvider,
        private readonly TaskRunFileFactory  $taskRunFileFactory,
        private readonly TaskRunOptions    $taskRunOptions,
        private readonly MediaInfoService $mediainfoService,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()
                    ->report(ConversionReport::wouldConvert($taskRunFile->getRealPath(), $taskRunFile->getExtension()))
                    ->build(),
            );
        }

        // The file is about to be remuxed, so it is claimed for the whole remux and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // mkvmerge remuxes an MKV and FFmpeg remuxes every other format into its own
        // container, so this task never converts a file.
        $processor = $this->remuxProcessorResolver->resolvePrimaryProcessor($taskRunFile);
        $processor->setIsDryRun($this->runOptions->isDryRun());
        $processor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $processor->setFinalize(false);

        $remuxResult = $processor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($remuxResult->isFailure()) {
            return Result::commandFailure('Could not remux the file')->withCause($remuxResult);
        }

        $tempFile = $this->remuxProcessorResolver->resolveTempFile($processor);
        try {
            $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempFile);
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure("Could not read the output file\n" . $e->getMessage());
        }

        $originalDuration = $this->durationOf($taskRunFile);
        if ($originalDuration instanceof Result) {
            return Result::invalidMetadataFailure('Could not read the original duration')->withCause($originalDuration);
        }
        if ($originalDuration === null) {
            return Result::invalidMetadataFailure('Could not read the original duration');
        }

        $this->logger->verbose("Original duration: {$originalDuration} seconds");

        $newSizeResult = FileRead::size($tempTaskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($newSizeResult->isFailure()) {
            return Result::fileSystemFailure('Could not check the size of the remuxed file')->withCause($newSizeResult);
        }
        $oldSizeResult = FileRead::size($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($oldSizeResult->isFailure()) {
            return Result::fileSystemFailure('Could not check the size of the original file')->withCause($oldSizeResult);
        }
        $newSize = $newSizeResult->getValue();
        $oldSize = $oldSizeResult->getValue();

        // Calculate the allowed swing as a fraction of the larger file size.
        $sizeToleranceRatio = Cast::toFloat(
            $this->taskRunOptions->get('size_tolerance_ratio', self::DEFAULT_SIZE_TOLERANCE_RATIO),
            self::DEFAULT_SIZE_TOLERANCE_RATIO,
        );
        $maxSize = max($newSize, $oldSize);
        $threshold = $maxSize * $sizeToleranceRatio;

        // Check whether the absolute difference is within the threshold.
        $difference = abs($newSize - $oldSize);

        if ($difference > $threshold) {
            return Result::unexpectedValueFailure(
                "The remuxed file's size differs by more than the limit\n"
                . 'Original: ' . (new ByteFormatter())->format($oldSize)
                . ', output: ' . (new ByteFormatter())->format($newSize)
                . ', limit: ' . round($sizeToleranceRatio * 100, 2) . '%',
            );
        }

        // Verify that the output duration matches the original.
        $outputDuration = $this->durationOf($tempTaskRunFile);
        if ($outputDuration instanceof Result) {
            return Result::invalidMetadataFailure('Could not read the output duration')->withCause($outputDuration);
        }
        if ($outputDuration === null) {
            return Result::invalidMetadataFailure('Could not read the output duration');
        }

        $this->logger->verbose("Output duration: {$outputDuration} seconds (Diff: " . abs($originalDuration - $outputDuration) . "s)");

        // Allow a small tolerance for rounding and minor stream adjustments.
        $durationTolerance = Cast::toFloat(
            $this->taskRunOptions->get('duration_tolerance_seconds', self::DEFAULT_DURATION_TOLERANCE_SECONDS),
            self::DEFAULT_DURATION_TOLERANCE_SECONDS,
        );
        if (abs($originalDuration - $outputDuration) > $durationTolerance) {
            return Result::unexpectedValueFailure(
                "The remuxed file's duration differs from the original\n"
                . "Original: {$originalDuration} s, output: {$outputDuration} s, tolerance: {$durationTolerance} s",
            );
        }

        $report = ConversionReport::of(
            $taskRunFile->getRealPath(),
            $tempTaskRunFile->getRealPath(),
            $oldSize,
            $newSize,
        );

        $finalizeResult = $processor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::fileSystemFailure('Could not install the remuxed file')->withCause($finalizeResult);
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report($report)
                ->build(),
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->remuxProcessorResolver->cleanupAll();
    }

    /**
     * The file's duration in seconds, from mkvmerge or else from MediaInfo. mkvmerge reports
     * no duration for an MP4, so an MP4 remux is measured by MediaInfo. A read a time limit ended
     * says nothing of the file, so its failure is the answer.
     *
     * @return float|Result<never>|null
     */
    private function durationOf(TaskRunFile $item): float|Result|null
    {
        $metadata = $this->mkvMergeProvider->getMetadataResult($item)->log($this->resultHandler, __METHOD__);
        /** @var array<string, mixed> $data */
        $data = $metadata->isSuccess() ? $metadata->getValue() : [];
        $duration = $this->getDurationFromMetadata($data);
        if ($duration !== null) {
            return $duration;
        }

        $mediainfoResult = $this->mediainfoService->getMediaInfoForPathInMemory($item->getRealPath())
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return WorkStops::in($mediainfoResult) === null ? null : $mediainfoResult;
        }
        $duration = $mediainfoResult->getValue()->general?->duration;

        return $duration !== null && $duration > 0 ? $duration : null;
    }

    /**
     * Extract the duration from the mkvmerge metadata.
     *
     * @param array<string, mixed> $data
     * @return float|null the duration in seconds
     */
    private function getDurationFromMetadata(array $data): ?float
    {
        $container = is_array($data['container'] ?? null) ? $data['container'] : [];
        $props = is_array($container['properties'] ?? null) ? $container['properties'] : [];
        if (isset($props['duration'])) {
            return Cast::toFloat($props['duration']) / 1_000_000_000; // Convert nanoseconds to seconds
        }
        return null;
    }
}
