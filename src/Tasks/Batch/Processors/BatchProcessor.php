<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PerfTrace;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\ComparesSeasonFilesInterface;
use App\Tasks\Batch\Contracts\KeepsFilesTogetherInterface;
use App\Tasks\Batch\Contracts\LeadsWithConnectionsNotReadInterface;
use App\Tasks\Batch\Contracts\LeavesScopeUncheckedInterface;
use App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface;
use App\Tasks\Batch\Contracts\OrdersFoundFilesInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\ReportUnit;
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
    /** Whether this run's log already says a task that compares seasons works in season batches. */
    private bool $seasonBatchesSaid = false;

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
        /** The working table a run that works a page of titles at a time lists its files in, or null for a processor that holds its whole list. See {@see runsByPage()}. */
        private readonly ?RunList $runList = null,
        private readonly ?TitlePathResolver $titlePathResolver = null,
        /** What the run checks before its first file, of the tools and models its files need. See {@see stopsForMissingNeeds()}. */
        private readonly RunStartNeeds $startNeeds = new RunStartNeeds(),
        /**
         * Whether the run asks connections to rescan, as its option or its plan says, or null to read
         * the option alone. The broadcaster writes down the moves of a run that asks, see
         * {@see LibraryChangeBroadcaster::runAsksConnections()}.
         */
        private readonly ?bool $asksConnections = null,
    ) {}

    /**
     * Direct children of the batch_loop segment, used for its unaccounted line in the perf
     * report. Nested cross-cutting segments (db_*, mercure_*, log_file_write, flush_*,
     * identity_prefetch) overlap these and are left out. See {@see PerfTrace}.
     */
    /** How many files the check of the tools and models a run needs asks at once. */
    private const int NEEDS_PAGE_ROWS = 500;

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
        $this->seasonBatchesSaid = false;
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
        $asksConnections = $this->asksConnections ?? $this->runOptions->isAskConnectionsToRescan();
        $this->libraryChangeBroadcaster->runAsksConnections($asksConnections);
        $this->runtimeProcessContext->beginRun($jobId, $asksConnections);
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
                    $this->stoppedSidecarMoves->finish($jobId);
                    // Before its first file, so a stop of this run leaves the record that the library
                    // may still list some of its renamed files by their old names.
                    $this->stoppedSidecarMoves->beginRun($jobId, $this->processorInterface::class);
                }
                $leftOut = $this->stoppedSidecarMoves->leftOut();
            }

            if ($this->runsByPage()) {
                $this->runByPage($jobId, $effectiveSearchMode, $codeStart, $leftOut);

                return;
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
            $pagesFailure = $this->runOptions->getNamedFilePages()?->failure();
            if ($pagesFailure !== null) {
                $this->listNotWritten(ReaderMessage::of($pagesFailure));

                return;
            }
            if ($this->stopsForMissingNeeds(array_chunk(array_values(array_map(strval(...), $files)), self::NEEDS_PAGE_ROWS))) {
                return;
            }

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
                $this->listNotWritten($notListed);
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

            $effectiveMode = $this->askedBatchMode();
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
                    : $this->keptTogether()->merged($this->fileDiscoverer->buildBatches($files, $effectiveMode));
                foreach ($this->withMovesWrittenAhead($batches, $itemProcessor) as $batch) {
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
                $itemProcessor->settleMovesAhead();
                $itemProcessor->flushDeferredResolutions();
                $unitTracker->finish();
                if ($unitTracker->tracksUnits()) {
                    $this->processState->setUnits($unit, $unitTracker->tally());
                }
                PerfTrace::add('final_flush', $perfMark);
            }

            $this->finishRun($groupTracker, $codeStart);
        } catch (\Throwable $thrown) {
            // A run that threw may have renamed a file whose library row did not follow it, and its
            // worker may go on to other runs, so its record goes to Finish Stopped Renames now.
            $this->stoppedSidecarMoves->endRun(false);

            // @phpstan-ignore throw.outsideBootstrap (the run's own error goes on to the worker as it did before this catch)
            throw $thrown;
        } finally {
            // The library lists every file of a run that ended whole by the name the run gave it.
            $this->stoppedSidecarMoves->endRun(true);
            // Only a run whose limit stopped or skipped a file failed. A clock that passed
            // during the last file's install or the teardown stopped nothing.
            if ($this->deadline->runLimitApplied()) {
                $this->processState->markRunTimeLimitReached($this->deadline->runLimitSeconds(), $this->runOptions->isDryRun());
            }
            $this->deadline->endRun();
            $this->runtimeProcessContext->endRun();
            // A batch that throws leaves what the run removed before it and in it. A canceled
            // worker is ended with its process, and the background runner sends what it owed.
            $this->libraryChangeBroadcaster->endRun();
        }
    }

    /**
     * Whether this run lists its files in the working table and works a page of whole batches at a
     * time, so it holds no list of the whole run: every run but one whose batch is every file,
     * which asks for the whole list in one batch, and one of a task that relocates the files the
     * run names one by one, as Move Files does with its plan, which holds those files already. The
     * processor's steps over the found files, its
     * sidecars, its narrowing, and its order, are taken a buffer or a folder at a time, and one
     * that looks at the whole run before its first file reads the run's title folders one at a
     * time. A processor that provides its own files lists them in its own order, and a batch of a
     * named folder holds that folder's files, as a page does.
     */
    private function runsByPage(): bool
    {
        if ($this->runList === null || $this->titlePathResolver === null) {
            return false;
        }
        // A task that relocates the files a run names one by one, as Move Files and Accept Staged
        // Output do with the files their plan names, keeps its whole list, because the run holds
        // the named files already, so a working table saves it no memory, and a real move of
        // many files took 3 to 12% longer by pages. Files named by reference, as a Run for Real
        // on a dry run's found files names them, still go a page at a time.
        if ($this->processorInterface instanceof RelocatesSourcesInterface && $this->runOptions->getFiles() !== []) {
            return false;
        }

        return $this->effectiveMode(ReportUnits::of($this->processorInterface)) !== BatchMode::ALL;
    }

    /**
     * Lists `$paths` with each one's title folder, and with the folder whose batch it goes in when
     * the run is in batches of the named `$folders`, or gives the failure of the first that could
     * not be listed.
     *
     * @param list<string>|null $folders
     * @param list<string> $paths
     * @return Result<null>|null
     */
    private function addListed(RunList $list, TitlePathResolver $titles, ?array $folders, array $paths): ?Result
    {
        foreach ($paths as $path) {
            $kept = $list->add($path, $titles->getTitlePath($path), $folders === null ? '' : BatchFileDiscoverer::folderBatchOf($folders, $path));
            if ($kept->isFailure()) {
                return $kept;
            }
        }

        return null;
    }

    /**
     * The batch mode the run asks for, else the task's own, and a season for a task that compares
     * the files of each season, whatever the run asks for, which it says once in the run's log.
     */
    private function askedBatchMode(): string
    {
        $asked = BatchMode::normalize($this->runOptions->getBatchMode());
        if ($this->processorInterface instanceof ComparesSeasonFilesInterface) {
            if ($asked !== null && $asked !== BatchMode::SEASON && !$this->seasonBatchesSaid) {
                $this->seasonBatchesSaid = true;
                $this->logger->info(sprintf(
                    'This task compares the files of each season, so its batches hold one season rather than the "%s" batches asked for.',
                    $asked,
                ), LogCategory::forClass(self::class));
            }

            return BatchMode::SEASON;
        }

        return $asked ?? BatchMode::normalize($this->processorInterface->getDefaultBatchMode()) ?? BatchMode::SINGLE;
    }

    /** The run's batch mode, raised to the unit a task reports by when the mode asked for would split one. */
    private function effectiveMode(ReportUnit $unit): string
    {
        $mode = $this->askedBatchMode();
        $unitMode = $unit->batchMode();

        return $unitMode !== null && !$unit->keptWholeBy($mode) ? $unitMode : $mode;
    }

    /**
     * Runs the batch by pages, as {@see run()} runs it with the whole list in hand, with the same
     * files, order, batches, rows, counts, and requests to other apps.
     *
     * The search hands each file it accepts to the working table, which gives them back sorted
     * and each once. A listing pass then numbers them in that order, names the season or title
     * row of each, a page of whole titles at a time, and writes the run's list a few thousand
     * files at a time, while the run's row says it is still finding files, so neither a Task
     * Monitor nor a run that ends then shows any of it. The working pass then reads a page of
     * whole titles at a time, or a page of files for batches of one file, in the order the batches
     * of the whole list run in: by the place of each title's or each unit's first file. A title is
     * asked about once, when the last of its files the run listed anywhere is done.
     */
    /** @param list<string> $leftOut from {@see StoppedSidecarMoves::leftOut()} */
    private function runByPage(int $jobId, string $effectiveSearchMode, float $codeStart, array $leftOut): void
    {
        $list = $this->runList;
        $titles = $this->titlePathResolver;
        if ($list === null || $titles === null) {
            return;
        }
        $unit = ReportUnits::of($this->processorInterface);
        $asked = $this->askedBatchMode();
        $effectiveMode = $this->effectiveMode($unit);
        $unitMode = $unit->batchMode();
        if ($unitMode !== null && !$unit->keptWholeBy($asked)) {
            $this->logger->info(sprintf(
                'This task reports by %s, so its batches hold whole %s rather than the "%s" batches asked for.',
                $unit->noun(),
                $unit->nouns(),
                $asked,
            ), LogCategory::forClass(self::class));
        }
        $groupsUnits = $this->reportUnits !== null && $unit->groupsFiles();
        // A run in batches of a named folder names the folder each file's batch is, and one that
        // names no folder has no batch to make, which it says before it looks for a file.
        $folders = null;
        if ($effectiveMode === BatchMode::DIRECTORY) {
            if ($this->runOptions->getDirectories() === []) {
                $this->logger->error('Batch mode "directory" requires at least one --dir value.', LogCategory::forClass(self::class));

                return;
            }
            $folders = $this->fileDiscoverer->namedFolders();
        }

        $opened = $list->open();
        try {
            $perfMark = PerfTrace::mark();
            // A processor that provides its own files gives them in its own order, which the run
            // lists as given, as a run with the whole list keeps them.
            $provided = null;
            if ($this->processorInterface instanceof ProvidesOwnFilesInterface) {
                $found = $opened->isFailure() ? $opened : Result::successWithArray(['relocated' => [], 'missing' => []], 'Files provided.', LogLevel::Debug);
                $provided = $opened->isFailure() ? [] : array_values(array_map(strval(...), $this->fileDiscoverer->discover(
                    $this->processorInterface,
                    $effectiveSearchMode,
                    $this->progressListener,
                    $this->itemProcessorFactory->fileMutationClaim($jobId),
                )));
            } else {
                $found = $opened->isFailure() ? $opened : $this->fileDiscoverer->listInto($this->processorInterface, $effectiveSearchMode, $list, $this->listsGoneFiles);
            }
            PerfTrace::add('discover', $perfMark);
            if ($found->isFailure()) {
                $this->listNotWritten(ReaderMessage::of($found));

                return;
            }
            if ($this->deadline->stopAsked()) {
                $this->logger->info('Stop was asked while the run was finding its files, so it works on none of them.', LogCategory::forClass(self::class));

                return;
            }

            // The listing pass: the files in the order the run sorts them, a buffer at a time
            // through the processor's steps, then the files the processor takes after them, each
            // folder in the processor's order, and the gone files after.
            $perfMark = PerfTrace::mark();
            /** @var Result<null>|null $failure */
            $failure = null;
            $processor = $this->processorInterface;
            $steps = new FoundFileSteps($leftOut);
            // A processor's steps are over files the run found, so a processor that provides its
            // own takes none, as discover() hands them over before the steps.
            $stepped = FoundFileSteps::taken($processor) && !$processor instanceof ProvidesOwnFilesInterface;
            if ($stepped) {
                $steps->begin($processor);
            }
            $buffer = [];
            if ($provided !== null) {
                $failure = $this->addListed($list, $titles, $folders, $provided);
                $provided = null;
            }
            $added = $failure !== null || $this->processorInterface instanceof ProvidesOwnFilesInterface
                ? Result::successWithInt(0, 'No files were found.', LogLevel::Debug)
                : $list->eachFoundInOrder(function (string $path) use ($list, $titles, $folders, $steps, $stepped, $processor, &$buffer, &$failure): bool {
                    if (!$stepped) {
                        $failure = $this->addListed($list, $titles, $folders, [$path]);

                        return $failure === null;
                    }
                    $buffer[] = $path;
                    if (count($buffer) < $list->bufferRows()) {
                        return true;
                    }
                    $paths = $buffer;
                    $buffer = [];
                    $failure = $this->addListed($list, $titles, $folders, $steps->buffer($processor, $paths));

                    return $failure === null;
                });
            // The named files the processor says are elsewhere now come after the files the run
            // found and take the processor's steps with them, as discover() appends them.
            $relocated = $found->getValue()['relocated'];
            if ($failure === null && $added->isSuccess() && $stepped) {
                $failure = $this->addListed($list, $titles, $folders, [...$steps->buffer($processor, [...$buffer, ...$relocated]), ...$steps->end($processor)]);
                $buffer = [];
            } elseif ($failure === null && $added->isSuccess() && $relocated !== []) {
                $failure = $this->addListed($list, $titles, $folders, $relocated);
            }
            if ($failure === null && $added->isSuccess() && $processor instanceof OrdersFoundFilesInterface && !$processor instanceof ProvidesOwnFilesInterface) {
                $ordered = $list->reorder(static fn(array $paths): array => $processor->orderFoundFiles($paths));
                $failure = $ordered->isFailure() ? Result::databaseFailure($ordered->getMessage()) : null;
            }
            foreach ($found->getValue()['missing'] as $gone) {
                if ($failure === null) {
                    $kept = $list->add((string) $gone, $titles->getTitlePath((string) $gone), $folders === null ? '' : BatchFileDiscoverer::folderBatchOf($folders, (string) $gone));
                    $failure = $kept->isFailure() ? $kept : null;
                }
            }
            $sealed = $failure ?? ($added->isFailure() ? $added : $list->seal());
            if ($sealed->isFailure()) {
                $this->listNotWritten(ReaderMessage::of($sealed));

                return;
            }
            $total = $list->count();
            $this->processState->setTotalItems($total);
            if ($this->stopsForMissingNeeds(self::listedPages($list))) {
                return;
            }
            // A processor that narrows decides which files the run is over, as discover() counts it.
            if ($this->processorInterface instanceof NarrowsFoundFilesInterface) {
                $this->processState->setScopeFileCount($total);
            }
            $this->progressListener->onListingStarted();

            $unitCount = $groupsUnits ? $this->listUnits($jobId, $unit, $list) : 0;
            if ($unitCount === null) {
                return;
            }
            if (!$this->listFiles($list)) {
                return;
            }
            $this->progressListener->onListComplete($total, $this->processState->getScopeFileCount(), $total);
            PerfTrace::add('seed_job_files', $perfMark);
            $notListed = $this->progressListener->listNotWritten();
            if ($notListed !== '') {
                $this->listNotWritten($notListed);

                return;
            }

            $unitBatches = $unitCount > 0 && $unitMode !== null && (!$unit->keptWholeBy($asked) || $asked === $unitMode);
            $grouped = $effectiveMode !== BatchMode::SINGLE;
            if ($grouped) {
                $ordered = $list->orderBy($unitBatches, $effectiveMode === BatchMode::DIRECTORY);
                if ($ordered->isFailure()) {
                    $this->listNotWritten(ReaderMessage::of($ordered));

                    return;
                }
            }

            $groupTracker = $this->groupCompletionTrackerFactory->create();
            if ($this->processorInterface instanceof RelocatesSourcesInterface) {
                $groupTracker->followMovedFolders($this->processorInterface->relocatedSource(...));
            }
            $unitTracker = $unitCount > 0 && $this->reportUnits !== null ? $this->reportUnits->trackerForPages($jobId, $unitCount) : ReportUnitTracker::none();
            $itemProcessor = $this->itemProcessorFactory->create(
                $this->processorInterface,
                $groupTracker,
                $this->progressListener,
                $jobId,
                $unitTracker,
            );
            $itemProcessor->clearPriorResults();

            // A task that looks at the whole run before its first file reads the run's title
            // folders from the working table, one at a time.
            if ($this->processorInterface instanceof RunStartProcessorInterface) {
                $this->processorInterface->beforeRunOfTitles($list, $this->progressListener->onRunPreparing(...));
                $unread = $list->titlesFailure();
                if ($unread !== null) {
                    $this->listNotWritten(ReaderMessage::of($unread));

                    return;
                }
            }

            $together = $this->keptTogether();
            $perfMark = PerfTrace::mark();
            try {
                $after = 0;
                while (true) {
                    if ($grouped) {
                        $page = $list->pageInOrder($after);
                        $rows = $page->isSuccess() ? $page->getValue()['rows'] : [];
                        $after = $page->isSuccess() ? $page->getValue()['last'] : $after;
                    } else {
                        $page = $list->rowsAfter($after);
                        $rows = $page->isSuccess() ? $page->getValue() : [];
                        $after = $rows === [] ? $after : $rows[count($rows) - 1]['seq'];
                    }
                    if ($page->isFailure()) {
                        $this->logger->error('The run stopped before its next files, because their list could not be read: ' . $page->getMessage(), LogCategory::forClass(self::class));
                        break;
                    }
                    // Stop is asked only before a page the run would work, so a Stop that comes after
                    // the run's last file is no stop of the run, which reached every file.
                    if ($rows === [] || $this->deadline->stopAsked()) {
                        break;
                    }
                    $rows = array_values(array_filter($rows, static fn(array $row): bool => $together->isLeft($row['path'])));
                    $ahead = $together->takeAhead(array_map(static fn(array $row): string => $row['path'], $rows));
                    $others = $ahead === [] ? null : $list->rowsOf($ahead);
                    if ($others?->isFailure() === true) {
                        $this->logger->error('The run stopped before its next files, because their list could not be read: ' . $others->getMessage(), LogCategory::forClass(self::class));
                        break;
                    }
                    $rows = [...$rows, ...$others?->getValue() ?? []];
                    if ($rows !== [] && !$this->workPage($rows, $list, $total, $groupTracker, $unitTracker, $itemProcessor, $unit, $unitBatches, $effectiveMode, $together)) {
                        break;
                    }
                }
                if ($this->deadline->stopWasRead()) {
                    $this->logger->info('Stop was asked, so the files that are left are not started.', LogCategory::forClass(self::class));
                }
            } finally {
                PerfTrace::add('batch_loop', $perfMark);
                $perfMark = PerfTrace::mark();
                $itemProcessor->settleMovesAhead();
                $itemProcessor->flushDeferredResolutions();
                $unitTracker->finish();
                if ($unitTracker->tracksUnits()) {
                    $this->processState->setUnits($unit, $unitTracker->tally());
                }
                PerfTrace::add('final_flush', $perfMark);
            }

            $this->finishRun($groupTracker, $codeStart);
        } finally {
            $closed = $list->close();
            if ($closed->isFailure()) {
                $this->logger->warning('The run\'s temporary list of files could not be removed, so it is removed when the worker ends: ' . $closed->getMessage(), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Works one page of the run: hands its files' title counts, library IDs, and season or title
     * rows to the trackers, and runs its batches, as the whole list's batches would run them.
     * Answers false when Stop was asked between two batches.
     *
     * @param list<array{seq: int, path: string, title: string, media_file_id: int, unit_id: int}> $rows
     */
    private function workPage(
        array $rows,
        RunList $list,
        int $total,
        GroupCompletionTracker $groupTracker,
        ReportUnitTracker $unitTracker,
        BatchItemProcessor $itemProcessor,
        ReportUnit $unit,
        bool $unitBatches,
        string $effectiveMode,
        FilesKeptTogether $together,
    ): bool {
        $paths = array_map(static fn(array $row): string => $row['path'], $rows);
        $totals = $list->titleTotals(array_map(static fn(array $row): string => $row['title'], $rows));
        $groupTracker->addPage($paths, $totals->isSuccess() ? $totals->getValue() : [], $total);
        $ids = [];
        $unitOf = [];
        foreach ($rows as $row) {
            $ids[$row['path']] = $row['media_file_id'];
            if ($row['unit_id'] > 0) {
                $unitOf[$row['path']] = $row['unit_id'];
            }
        }
        $this->progressListener->useListedIds($ids);
        $itemProcessor->followPage($paths, $ids);

        $units = [];
        if ($unitOf !== []) {
            $read = $list->units(array_values($unitOf));
            $units = $read->isSuccess() ? $read->getValue() : [];
            $unitTracker->addPage($unitOf, array_map(static fn(array $one): string => $one['key'], $units));
        }

        if ($unitBatches) {
            $byUnit = [];
            foreach ($rows as $row) {
                $byUnit[$row['unit_id']][] = $row['path'];
            }
            $batches = [];
            foreach ($byUnit as $unitId => $unitPaths) {
                $one = $units[$unitId] ?? ['key' => '', 'label' => '', 'titlePath' => '', 'seasonKey' => null];
                $batches[] = new ReportUnitGroup($one['key'], $one['label'], $one['titlePath'], $one['seasonKey'], $unitPaths)->batch($unit);
            }
        } else {
            $batches = $together->merged($this->fileDiscoverer->buildBatches($paths, $effectiveMode));
        }
        foreach ($this->withMovesWrittenAhead($batches, $itemProcessor) as $batch) {
            if ($this->deadline->stopAsked()) {
                return false;
            }
            $itemProcessor->processBatchPaths($batch['paths'], $batch['mode'], $batch['label'], $batch['meta']);
        }

        return true;
    }

    /**
     * The batches, which a task that knows where its files go has written down ahead, see {@see MovesAheadChunks}.
     *
     * @template TBatch of array{paths: array<int, string>, mode: string, label: string, meta: array<string, string|null>}
     * @param iterable<int, TBatch> $batches
     * @return iterable<int, TBatch>
     */
    private function withMovesWrittenAhead(iterable $batches, BatchItemProcessor $itemProcessor): iterable
    {
        return $this->processorInterface instanceof WritesMovesAheadInterface
            ? MovesAheadChunks::of($batches, SettingsRegistry::MOVES_WRITTEN_AHEAD_PER_SYNC, $itemProcessor->writeMovesAhead(...))
            : $batches;
    }

    /**
     * Names the season or title row of each listed file, a page of whole titles at a time, writes
     * the rows, and names again the rows that share a name, as a run that groups all its files at
     * once names them. Answers how many rows it wrote, 0 when it could not write them and the run
     * goes on reporting by file as a run whose rows could not be written does, or null when the run
     * ends here, because it could not keep what it learned or Stop was asked.
     */
    private function listUnits(int $jobId, ReportUnit $unit, RunList $list): ?int
    {
        $units = $this->reportUnits;
        if ($units === null || $list->orderBy(false)->isFailure()) {
            return 0;
        }
        $count = 0;
        $after = 0;
        while (true) {
            if ($this->stoppedWhileListing()) {
                return null;
            }
            $read = $list->pageInOrder($after);
            if ($read->isFailure()) {
                $this->listNotWritten(ReaderMessage::of($read));

                return null;
            }
            $rows = $read->getValue()['rows'];
            if ($rows === []) {
                break;
            }
            $after = $read->getValue()['last'];
            $seqOf = [];
            foreach ($rows as $row) {
                $seqOf[$row['path']] = $row['seq'];
            }
            $groups = $units->groupPage(array_keys($seqOf), $unit);
            $seeded = $units->seedPage($jobId, $unit, $groups, $count + 1);
            if ($seeded->isFailure()) {
                $this->logger->warning('The run lists its files without their ' . $unit->nouns() . ', because the rows could not be written.', LogCategory::forClass(self::class));
                $units->drop($jobId);

                return 0;
            }
            $ids = $seeded->getValue();
            $unitOf = [];
            $kept = [];
            foreach ($groups as $index => $group) {
                $unitId = $ids[$group->key] ?? 0;
                if ($unitId < 1) {
                    continue;
                }
                $kept[] = [$unitId, $group->key, $group->label, $group->titlePath, $group->seasonKey, $group->seasonKey === null ? $group->key : $group->titlePath, $count + $index + 1];
                foreach ($group->paths as $path) {
                    $unitOf[$seqOf[$path]] = $unitId;
                }
            }
            $count += count($groups);
            $written = $list->setUnits($unitOf);
            $written = $written->isFailure() ? $written : $list->addUnits($kept);
            if ($written->isFailure()) {
                $this->listNotWritten(ReaderMessage::of($written));

                return null;
            }
        }
        // A unit's place is that of its first file, as a run that groups all its files at once
        // places it, which the pages of whole titles give for every unit but those of a title
        // folder whose files come apart in the run's order.
        $ordered = $list->orderBy(true);
        $misplaced = $ordered->isFailure() ? $ordered : $list->misplacedUnits();
        if ($misplaced->isFailure()) {
            $this->listNotWritten(ReaderMessage::of($misplaced));

            return null;
        }
        $units->place($jobId, $misplaced->getValue());
        // The rows that share a name are named apart a page of names at a time, and the new names
        // are kept aside until the last page, so a new name never meets a page still to be read.
        $after = null;
        do {
            $shared = $list->sharedUnits($after);
            $named = $shared->isFailure() ? $shared : $list->relabel($units->nameApart($jobId, $count, $shared->getValue()['units']));
            if ($named->isFailure()) {
                $this->listNotWritten(ReaderMessage::of($named));

                return null;
            }
            $after = $shared->getValue()['last'];
        } while ($after !== null);
        $applied = $list->applyLabels();
        if ($applied->isFailure()) {
            $this->listNotWritten(ReaderMessage::of($applied));

            return null;
        }
        if ($jobId > 0 && $count > 0) {
            $units->stamp($jobId, $unit, $count);
        }

        return $count;
    }

    /**
     * Writes the run's list of files in the order the run sorts them, each with its season or
     * title row, a few thousand at a time, and keeps each file's library ID in the working table.
     * The list is written in SQL from the working table, whose places run from 1 to the count of
     * listed files, so no file passes through PHP. Answers false when the run ends here, because
     * the list could not be written or Stop was asked.
     */
    private function listFiles(RunList $list): bool
    {
        $total = $list->count();
        for ($after = 0; $after < $total; $after += SettingsRegistry::TASK_DISCOVERY_SEED_CHUNK_PATHS) {
            if ($this->stoppedWhileListing()) {
                return false;
            }
            $this->progressListener->onFilesListedInTable($list, $after, min($total, $after + SettingsRegistry::TASK_DISCOVERY_SEED_CHUNK_PATHS));
            if ($this->progressListener->listNotWritten() !== '') {
                $this->listNotWritten($this->progressListener->listNotWritten());

                return false;
            }
        }

        return true;
    }

    /**
     * Whether Stop was asked while the run lists its files. The run then ends before its list is
     * whole, so its row still says it is finding files, and the end of the run keeps none of the
     * rows it wrote.
     */
    private function stoppedWhileListing(): bool
    {
        if (!$this->deadline->stopAsked()) {
            return false;
        }
        $this->logger->info('Stop was asked while the run was finding its files, so it works on none of them.', LogCategory::forClass(self::class));

        return true;
    }

    /** The files the processor keeps in one batch, once it has its files in order. */
    private function keptTogether(): FilesKeptTogether
    {
        return new FilesKeptTogether($this->processorInterface instanceof KeepsFilesTogetherInterface ? $this->processorInterface->filesKeptTogether() : []);
    }

    /**
     * Stops the run before its first file when every file needs a tool or a model that cannot run
     * here, with the sentence that names it and where to install it, so the run opens no file to
     * skip it. A run where one file can be worked on goes on, and that file is found on the first
     * page in most runs.
     *
     * @param iterable<list<string>> $pages
     */
    private function stopsForMissingNeeds(iterable $pages): bool
    {
        if (!$this->startNeeds->checksFiles()) {
            return false;
        }
        $perfMark = PerfTrace::mark();
        $sentence = $this->startNeeds->stopSentence($pages);
        PerfTrace::add('start_needs', $perfMark);
        if ($sentence === null) {
            return false;
        }
        $this->processState->markStoppedAtStart($sentence);
        // The run's failed event carries the sentence to the Events page with the run beside it,
        // so this line goes to the log alone and makes no second row.
        $this->logger->info($sentence, LogCategory::forClass(self::class));

        return true;
    }

    /**
     * The paths of the run's working table, a page at a time in its order.
     *
     * @return \Generator<int, list<string>>
     */
    private static function listedPages(RunList $list): \Generator
    {
        $after = 0;
        while (true) {
            $page = $list->rowsAfter($after, self::NEEDS_PAGE_ROWS);
            $rows = $page->isSuccess() ? $page->getValue() : [];
            if ($rows === []) {
                return;
            }
            yield array_values(array_map(static fn(array $row): string => $row['path'], $rows));
            $after = $rows[\count($rows) - 1]['seq'];
        }
    }

    /** Stops the run before its first file, because its list of files could not be saved. */
    private function listNotWritten(string $why): void
    {
        $this->processState->markListNotWritten($why);
        $this->logger->error('The list of the run\'s files could not be saved, so no file is worked on. ' . $why, LogCategory::forClass(self::class));
    }

    /**
     * Ends a run that worked its batches: the processor's own end, its closing note and lead, the
     * library group completions, and the report.
     */
    private function finishRun(GroupCompletionTracker $groupTracker, float $codeStart): void
    {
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
        // A run stopped between two seasons of a series asks about what it changed of the title all the same.
        $groupTracker->askAboutUnfinishedTitles();
        $groupTracker->flushLibraryGroupCompletions();
        PerfTrace::add('run_teardown', $perfMark);

        // The lead is read after the group completions, which tell the media managers about
        // the titles the run finished, so a manager that did not answer them is named too.
        $lead = $this->processorInterface instanceof LeadsWithConnectionsNotReadInterface
            ? $this->processorInterface->connectionsNotReadLead()
            : '';
        $marks = (new \ReflectionClass($this->processorInterface))->getAttributes(\App\Tasks\Contracts\ReadsConnections::class);
        $consequence = $marks === [] ? null : $marks[0]->newInstance();
        $notTold = $this->libraryChangeBroadcaster->connectionsNotTold(
            $consequence->one ?? '',
            $consequence->many ?? '',
            $this->processorInterface instanceof LeadsWithConnectionsNotReadInterface ? $this->processorInterface->connectionsNotReadKeys() : [],
        );
        $nothing = new OnlyConnectionOutages();
        $this->processState->setClosingLead(trim($lead . ' ' . $notTold), OnlyConnectionOutages::both(
            $lead !== '' && $this->processorInterface instanceof LeadsWithConnectionsNotReadInterface ? $this->processorInterface->leadOnlyOutages() : $nothing,
            $notTold !== '' ? $this->libraryChangeBroadcaster->onlyOutages() : $nothing,
        ));

        $this->reporter->displayScriptEnd($codeStart);

        // Print the per-segment breakdown last, so it is one block to copy out of a console
        // or task log when diagnosing a slow run.
        foreach (PerfTrace::reportLines($this->monotonicClock->now() - $codeStart, 'batch_loop', self::BATCH_LOOP_CHILD_SEGMENTS) as $line) {
            $this->logger->debug($line);
        }
        PerfTrace::end();
    }

    /** Whether the processor's task declares that it writes files, as `Library Access: Read Only` reads it. */
    private function writesFiles(): bool
    {
        $attributes = (new \ReflectionClass($this->processorInterface))->getAttributes(Task::class);
        $task = $attributes === [] ? null : $attributes[0]->newInstance();

        return $task instanceof Task && $task->writesFiles;
    }
}
