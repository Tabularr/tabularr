<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\RuntimeProcessContext;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Logging\BatchLogPresenter;

/**
 * Stateless factory for BatchProcessor.
 *
 * Injects the orchestrator's collaborators; only the runtime ProcessorInterface
 * and the per-run BatchProgressListener vary per call.
 */
class BatchProcessorFactory
{
    public function __construct(
        private readonly \App\Core\Utils\MonotonicClock $monotonicClock,
        private readonly RunOptions                    $runOptions,
        private readonly LoggerInterface               $logger,
        private readonly BatchFileDiscoverer           $fileDiscoverer,
        private readonly ProcessState                  $processState,
        private readonly BatchRunReporter              $reporter,
        private readonly GroupCompletionTrackerFactory $groupCompletionTrackerFactory,
        private readonly BatchItemProcessorFactory     $itemProcessorFactory,
        private readonly RuntimeProcessContext         $runtimeProcessContext,
        private readonly BatchLogPresenter             $presenter,
        private readonly \App\Tasks\Execution\TaskDeadline $deadline,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly StoppedSidecarMoves $stoppedSidecarMoves,
        private readonly ?ReportUnits $reportUnits = null,
        /** The working table of a run that works a page of titles at a time, or null for a factory whose runs hold their whole list. */
        private readonly ?RunList $runList = null,
        private readonly ?TitlePathResolver $titlePathResolver = null,
    ) {}

    /**
     * Create a BatchProcessor wired with the given runtime processor and live-update
     * listener. Construction only wires dependencies, so the caller invokes
     * {@see BatchProcessor::run()} to execute the job, passing the task job id, or 0 when
     * there is no job.
     *
     * The listener is the per-run collaborator: a BatchProgressBridge on the CLI path, a
     * WorkerBatchProgressListener on the worker path. It defaults to a no-op so a processor
     * can run inert, as an interactive CLI run with no task job does.
     *
     * `$listsGoneFiles` is the worker path's: a named file that is gone is then a row of the run,
     * "File not found", skipped, while the command line names it and counts it as failed.
     */
    public function create(
        ProcessorInterface     $processorInterface,
        ?BatchProgressListener $progressListener = null,
        bool                   $listsGoneFiles = false,
        ?RunStartNeeds         $startNeeds = null,
        ?bool                  $asksConnections = null,
    ): BatchProcessor {
        $this->logger->debug('create: instantiating BatchProcessor for ' . get_class($processorInterface), LogCategory::forClass(self::class));
        return new BatchProcessor(
            $this->monotonicClock,
            $this->runOptions,
            $processorInterface,
            $this->logger,
            $this->fileDiscoverer,
            $this->processState,
            $this->reporter,
            $this->groupCompletionTrackerFactory,
            $this->itemProcessorFactory,
            $progressListener ?? new NullBatchProgressListener(),
            $this->runtimeProcessContext,
            $this->presenter,
            $this->deadline,
            $this->libraryChangeBroadcaster,
            $this->stoppedSidecarMoves,
            $this->reportUnits,
            $listsGoneFiles,
            $this->runList,
            $this->titlePathResolver,
            $startNeeds ?? RunStartNeeds::none(),
            $asksConnections,
        );
    }
}
