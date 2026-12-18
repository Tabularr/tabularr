<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PerfTrace;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\LeadsWithConnectionsNotReadInterface;
use App\Tasks\Batch\Contracts\LeavesScopeUncheckedInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\ReportUnitGroup;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Contracts\Task;
use App\Tasks\Logging\BatchLogPresenter;

/**
 * Orchestrates a batch run: resolve the file list and batches (BatchFileDiscoverer),
 * build the group-completion index (GroupCompletionTracker), process every batch
 * through the per-item lifecycle (BatchItemProcessor), run an optional processor
 * completion hook, flush deferred group completions, invalidate the folder-count
 * cache, and report (BatchRunReporter).
 *
 * Construction only wires dependencies; {@see run()} is the single entry point
 * that does work. The factory builds a fresh instance per run.
 */
class BatchProcessor
{
    /**
     * @param RunOptions $runOptions
     * @param ProcessorInterface $processorInterface
     * @param LoggerInterface $logger
     * @param BatchFileDiscoverer $fileDiscoverer
     * @param ProcessState $processState
     * @param BatchRunReporter $reporter
     * @param GroupCompletionTrackerFactory $groupCompletionTrackerFactory
     * @param BatchItemProcessorFactory $itemProcessorFactory
     * @param BatchProgressListener $progressListener
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly RunOptions                    $runOptions,
        private readonly ProcessorInterface            $processorInterface,
        private readonly LoggerInterface               $logger,
        private readonly BatchFileDiscoverer           $fileDiscoverer,
        private readonly ProcessState                  $processState,
        private readonly BatchRunReporter              $reporter,
        private readonly GroupCompletionTrackerFactory $groupCompletionTrackerFactory,
        private readonly BatchItemProcessorFactory     $itemProcessorFactory,
        /**
         * Live-update sink. The CLI path injects a BatchProgressBridge, the worker path a
         * WorkerBatchProgressListener, and everything else a no-op. Never null, because the
         * factory always supplies one, so the processor passes it to the item processor
         * unconditionally.
         */
        private readonly BatchProgressListener         $progressListener,
        private readonly RuntimeProcessContext         $runtimeProcessContext,
        private readonly BatchLogPresenter             $presenter,
        private readonly \App\Tasks\Execution\TaskDeadline $deadline,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly StoppedSidecarMoves $stoppedSidecarMoves,
        /** The report units of a run, or null for a processor built without them, whose rows stand for files. */
        private readonly ?ReportUnits $reportUnits = null,
        /** Whether a named file that is gone is a row of the run, as a run the worker starts lists it. See {@see BatchFileDiscoverer::discover()}. */
        private readonly bool $listsGoneFiles = false,
    ) {}

    /**
     * Direct children of the batch_loop segment, used for its unaccounted line in the perf
     * report. Nested cross-cutting segments (db_*, mercure_*, log_file_write, flush_*,
     * identity_prefetch) overlap these and are left out. See {@see PerfTrace}.
     */
    private const array BATCH_LOOP_CHILD_SEGMENTS = [
        'progress_listener',
        'console_counter',
        'skip_map_load',
        'fast_skip',
        'item_create',
        'check_item',
        'skip_persist',
        'task_process',
        'reconcile',
        'persist_outcomes',
        'row_mutations',
        'group_done',
        'gc',
    ];

    /**
     * Execute the batch job: search for files, build the group-completion index, process
     * every batch, flush deferred group completions, invalidate the folder-count cache, and
     * report.
     *
     * Construction only wires dependencies, so this is the single entry point that does
     * work. Call it exactly once per BatchProcessor instance; the factory builds a fresh
     * instance per run.
     *
     * @param int $jobId The task job id this run reports against; 0 when there
     *                   is no job. Passed in rather than read from the environment.
     */
    public function run(int $jobId = 0): void
    {
        $codeStart = $this->monotonicClock->now();
        // Off by default: without --perf-trace no window opens, so every probe across the
        // codebase stays a two-instruction no-op and nothing is printed.
        if ($this->runOptions->isPerfTrace()) {
            PerfTrace::begin();
        }

        // Zero the shared run tally before anything increments it. A worker process drains
        // multiple queued jobs sequentially and ProcessState is a process-lifetime
        // singleton, so without this reset the previous job's counts leak into this run.
        // run() is the single per-run entry point, so this is the boundary.
        $this->processState->reset();

        // Banner visibility and the section flags are per-run state too, and the presenter
        // is a process-lifetime singleton for the same reason ProcessState is. A task that
        // turns the per-file banner off in beforeBatch() would otherwise leave every later
        // run on this process nameless.
        $this->presenter->beginRun();
        $this->deadline->beginBatchRun($this->runOptions->getRunTimeLimitSeconds(), $this->runOptions->getFileTimeLimitSeconds());
        $this->libraryChangeBroadcaster->beginRun();
        try {

            // Keep the current main processor class name available to TrashPathProvider, which
            // names the trash subfolder from it.
            $this->runtimeProcessContext->setMainProcessName((new \ReflectionClass($this->processorInterface))->getShortName());

            // Resolve the effective search mode once, for both the start banner and the search
            // dispatch below.
            $effectiveSearchMode = SearchMode::resolve($this->runOptions, $this->processorInterface->getDefaultSearchMode());

            $this->reporter->displayScriptStart($this->fileDiscoverer->source($this->processorInterface, $effectiveSearchMode));

            // Marker that the breakdown was requested. A --perf-trace run whose output lacks this
            // line is executing code that predates the instrumentation.
            if ($this->runOptions->isPerfTrace()) {
                $this->logger->debug('Instrumentation is active. The per-segment breakdown prints at run end.', LogChannel::PERFORMANCE);
            }

            // A run that was stopped between a video and its sidecars left the sidecars at the
            // video's old name, and they follow it before this run decides which files are
            // sidecars. A dry run names the moves the real run would make first and moves nothing,
            // and a task that writes no files leaves them for a later run. Either way the sidecars
            // another run moves now, and those that still wait, are no files of this run.
            $leftOut = [];
            if ($this->writesFiles()) {
                if ($this->runOptions->isDryRun()) {
                    $this->stoppedSidecarMoves->wouldFinish();
                } else {
                    $this->stoppedSidecarMoves->finish($this->runOptions->isAskConnectionsToRescan(), $jobId);
                }
                $leftOut = $this->stoppedSidecarMoves->leftOut();
            }

            $perfMark = PerfTrace::mark();
            $files = $this->fileDiscoverer->discover(
                $this->processorInterface,
                $effectiveSearchMode,
                $this->progressListener,
                $this->itemProcessorFactory->fileMutationClaim($jobId),
                $leftOut,
                $this->listsGoneFiles,
            );
            PerfTrace::add('discover', $perfMark);

            // A task that reports by season or title gets one row for each unit, written before
            // the files are listed, so the list can name each file's unit.
            $unit = ReportUnits::of($this->processorInterface);
            $unitGroups = $this->reportUnits?->group(array_values(array_map(strval(...), $files)), $unit) ?? [];
            $unitIds = $this->reportUnits?->seed($jobId, $unit, $unitGroups) ?? [];

            // Announce the full file list once, before any batch runs, so the listener can
            // resolve media_file_ids and seed runtime.job_files up front. A listener that throws
            // never interrupts the run, but a list it could not write stops it below.
            $perfMark = PerfTrace::mark();
            try {
                $this->progressListener->onFilesDiscovered(
                    $files,
                    $this->processState->getTotalItems(),
                    $this->processState->getScopeFileCount(),
                );
            } catch (\Throwable $e) {
                $this->logger->warning('Discovery listener failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
            PerfTrace::add('seed_job_files', $perfMark);
            // A run whose list could not be written stops here, before its first file, because it
            // would change files with no record of what it changed.
            $notListed = $this->progressListener->listNotWritten();
            if ($notListed !== '') {
                $this->processState->markListNotWritten($notListed);
                $this->logger->error('The list of the run\'s files could not be saved, so no file is worked on. ' . $notListed, LogCategory::forClass(self::class));
                return;
            }
            $unitTracker = $this->reportUnits?->track($jobId, $unitGroups, $unitIds) ?? ReportUnitTracker::none();

            // Build the group-completion index before any batches run. A fresh tracker is
            // created per run, because it holds per-run mutable accounting state.
            $groupTracker = $this->groupCompletionTrackerFactory->create();
            if ($this->processorInterface instanceof RelocatesSourcesInterface) {
                $groupTracker->followMovedFolders($this->processorInterface->relocatedSource(...));
            }
            $perfMark = PerfTrace::mark();
            $groupTracker->buildGroupIndex($files);
            PerfTrace::add('group_index', $perfMark);

            $effectiveMode = BatchMode::normalize($this->runOptions->getBatchMode())
                ?? BatchMode::normalize($this->processorInterface->getDefaultBatchMode())
                ?? BatchMode::SINGLE;
            // A unit's work and its row need all of the unit's files in one batch, so a smaller
            // mode is raised to the unit, and a stop between batches leaves whole units done or
            // not reached.
            $unitMode = $unit->batchMode();
            $unitBatches = $unitGroups !== [] && $unitMode !== null && (!$unit->keptWholeBy($effectiveMode) || $effectiveMode === $unitMode);
            if ($unitMode !== null && !$unit->keptWholeBy($effectiveMode)) {
                $this->logger->info(sprintf(
                    'This task reports by %s, so its batches hold whole %s rather than the "%s" batches asked for.',
                    $unit->noun(),
                    $unit->nouns(),
                    $effectiveMode,
                ), LogCategory::forClass(self::class));
                $effectiveMode = $unitMode;
            }

            if ($effectiveMode === BatchMode::DIRECTORY && $this->runOptions->getDirectories() === []) {
                $this->logger->error('Batch mode "directory" requires at least one --dir value.', LogCategory::forClass(self::class));
                return;
            }

            // Build the per-run item processor with this run's live-update sink, group tracker,
            // processor and task job id.
            $itemProcessor = $this->itemProcessorFactory->create(
                $this->processorInterface,
                $groupTracker,
                $this->progressListener,
                $jobId,
                $unitTracker,
            );

            // Drop any results a prior run of this job recorded, so a re-run replaces stale
            // result rows rather than layering onto them. A no-op on a first run and on a
            // job-less CLI run.
            $itemProcessor->clearPriorResults();
            // Skip Processed reads the processed memory of a chunk of these files at a time, in
            // this order. A list holds no copy here, because array_values() of a list is the list.
            $itemProcessor->followRunOrder(array_values($files));

            if ($this->processorInterface instanceof RunStartProcessorInterface) {
                $this->processorInterface->beforeRun(array_values(array_map(strval(...), $files)), $this->progressListener->onRunPreparing(...));
            }

            // The run-end flush of deferred resolutions lands in the `finally` so it runs on
            // every exit path, before flushLibraryGroupCompletions(), the reporter footer and,
            // on the CLI path, the progress bridge teardown that follows run(). It is the
            // single run-end flush point for CLI, task-worker and web-triggered runs, which all
            // drive BatchProcessor::run(). It is not flushed per batch, because SINGLE mode's
            // batches of one would recreate the per-file writes the buffer removes.
            $perfMark = PerfTrace::mark();
            try {
                $batches = $unitBatches
                    ? array_map(static fn(ReportUnitGroup $group): array => $group->batch($unit), $unitGroups)
                    : $this->fileDiscoverer->buildBatches($files, $effectiveMode);
                foreach ($batches as $batch) {
                    // Stop is asked between batches, because the signal that ends the worker can
                    // come late or never. The files not reached keep no outcome, and the worker
                    // records them as not reached before the run was canceled.
                    if ($this->deadline->stopAsked()) {
                        $this->logger->info('Stop was asked, so the files that are left are not started.', LogCategory::forClass(self::class));
                        break;
                    }
                    $itemProcessor->processBatchPaths($batch['paths'], $batch['mode'], $batch['label'], $batch['meta']);
                }
            } finally {
                PerfTrace::add('batch_loop', $perfMark);
                $perfMark = PerfTrace::mark();
                $itemProcessor->flushDeferredResolutions();
                $unitTracker->finish();
                if ($unitTracker->tracksUnits()) {
                    $this->processState->setUnits($unit, $unitTracker->tally());
                }
                PerfTrace::add('final_flush', $perfMark);
            }

            // Flush library-level group completions. They are database-derived, so they cannot
            // be completed inline: they accumulate during processing and fire here.
            if ($this->processorInterface instanceof RunCompletionProcessorInterface) {
                $this->processorInterface->afterRun();
            }
            if ($this->processorInterface instanceof ClosingNoteInterface) {
                $this->processState->setClosingNote($this->processorInterface->closingNote());
            }
            // Asked after the note, which works out what the run left unchecked.
            if ($this->processorInterface instanceof LeavesScopeUncheckedInterface) {
                $this->processState->setScopeIncomplete($this->processorInterface->leftScopeUnchecked());
            }

            $perfMark = PerfTrace::mark();
            $groupTracker->flushLibraryGroupCompletions();
            PerfTrace::add('run_teardown', $perfMark);

            // The lead is read after the group completions, which tell the media managers about
            // the titles the run finished, so a manager that did not answer them is named too.
            $lead = $this->processorInterface instanceof LeadsWithConnectionsNotReadInterface
                ? $this->processorInterface->connectionsNotReadLead()
                : '';
            $marks = (new \ReflectionClass($this->processorInterface))->getAttributes(\App\Tasks\Contracts\ReadsConnections::class);
            $consequence = $marks === [] ? null : $marks[0]->newInstance();
            $this->processState->setClosingLead(trim($lead . ' ' . $this->libraryChangeBroadcaster->connectionsNotTold($consequence->one ?? '', $consequence->many ?? '')));

            $this->reporter->displayScriptEnd($codeStart);

            // Print the per-segment breakdown last, so it is one block to copy out of a console
            // or task log when diagnosing a slow run.
            foreach (PerfTrace::reportLines($this->monotonicClock->now() - $codeStart, 'batch_loop', self::BATCH_LOOP_CHILD_SEGMENTS) as $line) {
                $this->logger->debug($line);
            }
            PerfTrace::end();
        } finally {
            // Only a run whose limit stopped or skipped a file failed. A clock that passed
            // during the last file's install or the teardown stopped nothing.
            if ($this->deadline->runLimitApplied()) {
                $this->processState->markRunTimeLimitReached($this->deadline->runLimitSeconds());
            }
            $this->deadline->endRun();
            // A batch that throws leaves what the run removed before it and in it. A canceled
            // worker is ended with its process, and the background runner sends what it owed.
            $this->libraryChangeBroadcaster->endRun();
        }
    }

    /** Whether the processor's task declares that it writes files, as `Library Access: Read Only` reads it. */
    private function writesFiles(): bool
    {
        $attributes = (new \ReflectionClass($this->processorInterface))->getAttributes(Task::class);
        $task = $attributes === [] ? null : $attributes[0]->newInstance();

        return $task instanceof Task && $task->writesFiles;
    }
}
