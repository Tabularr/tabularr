<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\WritePolicy;
use App\Core\Logging\Logger;
use App\Core\Logging\TaskLogCapture;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\TrashedWithMoves;
use App\Library\FileUse\FileUseInspector;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmDiscTrees;
use App\Library\Services\LiveFileRegistrar;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Progress\DeferredResolutionBuffer;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Batch\Progress\TaskFileChangeNotifier;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\Support\StaleTargetResolver;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\SubtitleChecks\TaskSubtitleCheckFollower;
use App\Tasks\SubtitleChecks\TaskTrackCheckFollower;

/**
 * Stateless factory for {@see BatchItemProcessor}.
 *
 * The item processor holds per-run and per-batch state, the run-history id map and the
 * current batch context, so a fresh instance is built for every run with the run's
 * ProcessorInterface, GroupCompletionTracker, progress listener and task job id.
 */
class BatchItemProcessorFactory
{
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly RunOptions           $runOptions,
        private readonly Logger               $logger,
        private readonly TaskRunFileFactory     $taskRunFileFactory,
        private readonly TaskRunHistory       $taskRunHistory,
        private readonly TitlePathResolver    $titlePathResolver,
        private readonly FilterEvaluator      $filterEvaluator,
        private readonly FileUseInspector     $fileUseInspector,
        private readonly LiveFileRegistrar    $liveFileRegistrar,
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly TaskLogRepository          $taskLogRepository,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly TaskQueueRepository        $taskQueueRepository,
        private readonly ProcessState         $processState,
        private readonly OutputFileReconciler $outputFileReconciler,
        private readonly TaskRowMutationDispatcher $rowMutationDispatcher,
        private readonly TaskFileChangeNotifier $fileChangeNotifier,
        private readonly ResultHandler        $resultHandler,
        private readonly TaskResultRepository $taskResultRepository,
        private readonly BatchLogPresenter    $presenter,
        private readonly TaskLogCapture       $taskLogCapture,
        private readonly WritePolicy          $writePolicy,
        private readonly StagedOutputHolder     $stagedOutputHolder,
        private readonly StagingSkips           $stagingSkips,
        private readonly FilmDiscTrees          $filmDiscTrees,
        private readonly TitleTagPolicyService  $titleTagPolicies,
        private readonly \App\Tasks\Execution\TaskDeadline $deadline,
        private readonly \App\Tasks\Execution\TaskPacing $pacing,
        private readonly TaskSubtitleCheckFollower $subtitleCheckFollower,
        private readonly TaskTrackCheckFollower $subtitleTrackFollower,
        private readonly \App\Tasks\Batch\DetailedMediaInfoCheck $detailedMediaInfoCheck,
        private readonly StaleTargetResolver      $staleTargetResolver,
        private readonly LibraryRegistry          $libraryRegistry,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
        private readonly TaskPlanRegistry         $taskPlanRegistry,
        private readonly TrashedWithMoves         $trashedWithMoves,
        private readonly RunStopWrites            $runStopWrites,
        private readonly LostDolbyVisionRecords   $lostDolbyVisionRecords,
    ) {}

    /**
     * The per-file exclusivity guard for file-mutating work, bound to the run's job, or null
     * with no job. It is meaningful only with a real job id, which brings the job_files rows
     * to claim.
     */
    public function fileMutationClaim(int $jobId): ?FileMutationClaim
    {
        return $jobId > 0
            ? new FileMutationClaim($this->taskQueueRepository, $this->logger, $jobId, $this->deadline)
            : null;
    }

    public function create(
        ProcessorInterface     $processorInterface,
        GroupCompletionTracker $groupTracker,
        BatchProgressListener  $progressListener,
        int                    $jobId,
        ?ReportUnitTracker     $unitTracker = null,
    ): BatchItemProcessor {
        // Whether the claim is used is decided per task in AbstractBatchProcessor.
        $fileMutationClaim = $this->fileMutationClaim($jobId);

        // Per-run result sink, bound to this run's job. Null without a real job id, and
        // recording is then a no-op. Built here like the file-mutation claim and carried on
        // the BatchContext.
        $resultRecorder = $jobId > 0
            ? new TaskResultRecorder($this->taskResultRepository, $this->taskJobLifecycleRepository, $this->logger, $jobId)
            : null;

        // Per-run buffer that batches inconsequential resolutions, skips and evaluated
        // no-ops, into one transaction per flush. It is built unconditionally, because even
        // a job-less CLI run persists task_processed_files and job_files rows through it.
        // The thresholds are developer-curated registry constants, and the clock is
        // injected as MonotonicClock::now(...) so the age trigger stays unit-testable.
        $deferredResolutionBuffer = new DeferredResolutionBuffer(
            $this->taskRunHistory,
            $this->taskLogRepository,
            $this->taskLogCapture,
            $progressListener,
            $this->resultHandler,
            $this->logger,
            SettingsRegistry::TASK_DEFERRED_FLUSH_MAX_ITEMS,
            SettingsRegistry::TASK_DEFERRED_FLUSH_MAX_AGE_SECONDS,
            $this->monotonicClock->now(...),
            $this->runStopWrites,
        );

        $attributes = (new \ReflectionClass($processorInterface))->getAttributes(Task::class);

        return new BatchItemProcessor(
            $this->runOptions,
            $this->logger,
            $this->taskRunFileFactory,
            $this->taskRunHistory,
            $this->titlePathResolver,
            $this->filterEvaluator,
            $this->fileUseInspector,
            $this->liveFileRegistrar,
            $this->mediaFileScopeRepository,
            $this->taskLogRepository,
            $this->taskJobLifecycleRepository,
            $this->processState,
            $this->outputFileReconciler,
            $this->rowMutationDispatcher,
            $this->fileChangeNotifier,
            $this->resultHandler,
            $this->presenter,
            $this->taskLogCapture,
            $this->writePolicy,
            $this->stagedOutputHolder,
            $this->stagingSkips,
            $this->filmDiscTrees,
            $this->titleTagPolicies,
            $processorInterface,
            $groupTracker,
            $progressListener,
            $deferredResolutionBuffer,
            $this->deadline,
            $this->pacing,
            $jobId,
            $fileMutationClaim,
            $resultRecorder,
            $this->subtitleCheckFollower,
            $this->subtitleTrackFollower,
            detailedMediaInfoCheck: $this->detailedMediaInfoCheck,
            unitTracker: $unitTracker ?? ReportUnitTracker::none(),
            movedFileFollower: new MovedFileFollower(
                $this->staleTargetResolver,
                $this->runOptions,
                $this->titlePathResolver,
                $this->libraryRegistry,
                $this->exclusionPolicyFactory,
                $this->writePolicy,
                $this->taskRunHistory,
                $this->taskJobLifecycleRepository,
                $this->taskPlanRegistry,
                $this->resultHandler,
                $processorInterface,
                $attributes === [] ? null : $attributes[0]->newInstance(),
                $jobId,
            ),
            trashedWithMoves: $this->trashedWithMoves,
            lostDolbyVisionRecords: $this->lostDolbyVisionRecords,
        );
    }
}
