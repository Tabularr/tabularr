<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Exceptions\AbstractException;
use App\Core\Files\HoldingShare;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferFailure;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\Logger;
use App\Core\Logging\LogText;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PerfTrace;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\TrashedWithMoves;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmDiscTrees;
use App\Library\Services\LiveFileRegistrar;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagProtectedFiles;
use App\Library\TitleTags\TitleTagRunEffect;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\HasReportMode;
use App\Tasks\Batch\Contracts\NamesRowSubjectInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Contracts\SettlesFoundPathsInterface;
use App\Tasks\Batch\Contracts\SettlesLibraryFilesInterface;
use App\Tasks\Batch\Contracts\TakesFilesBackInterface;
use App\Tasks\Batch\Contracts\TakesFilesOutsideLibrariesInterface;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
use App\Tasks\Batch\DetailedMediaInfoCheck;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\FollowedFile;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Progress\DeferredResolution;
use App\Tasks\Batch\Progress\DeferredResolutionBuffer;
use App\Tasks\Batch\Progress\TaskFileChangeNotifier;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\DeferredOutcomeClassifier;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\LostDolbyVisionReport;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SettledFile;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Logging\FileLogMarker;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\Staging\StagingSkipSet;
use App\Tasks\SubtitleChecks\TaskSubtitleCheckFollower;
use App\Tasks\SubtitleChecks\TaskTrackCheckFollower;
use App\Tasks\User\Manage\AcceptStagedOutput;
use DI\DependencyException;
use DI\NotFoundException;

/**
 * Processes one batch of files through the task's per-item lifecycle: the pre-checks, the
 * processor's processBatch(), the post-batch output and lineage reconciliation, the
 * run-history and job-file status persistence, the live-update emission, and the group
 * completion accounting.
 *
 * It holds per-run and per-batch state, the run-history id map and the current batch
 * context, so a fresh instance is built per run through {@see BatchItemProcessorFactory}
 * with the run's ProcessorInterface, GroupCompletionTracker, progress listener and task job
 * id.
 */
class BatchItemProcessor
{
    /**
     * The input and output media_file_id of each file of the batch being worked, by its object ID,
     * which holds only while the batch holds its files.
     *
     * @var array<int, array{inputId: int|null, outputId: int|null}>
     */
    private array $runHistoryIds = [];

    /**
     * Set at the top of processBatchPaths() before processBatch() and cleared after the
     * post-batch sync. Null outside a running batch.
     */
    private ?BatchContext $currentBatchContext = null;

    /**
     * The run's Skip Processed answers, read for a chunk of the run's own listed files at a
     * time, made when the first file asks. Null until then. This object is built per run, so
     * nothing of it reaches another run.
     */
    private ?ProcessedFilesWindow $processedFiles = null;

    /**
     * The run's listed files in the order it works them, which {@see BatchProcessor} gives
     * before the first batch, so Skip Processed reads its chunks in that order.
     *
     * @var list<string>
     */
    private array $runOrder = [];

    /**
     * Per-run snapshot of the files this task skips because of staging, loaded lazily on the
     * first file: those whose output waits in Staged Files, so two outputs never pile up for
     * one file, and those the user rejected. Either skip holds whatever Skip Processed Files
     * says. Null means not yet loaded.
     */
    private ?StagingSkipSet $stagingSkipSet = null;

    /**
     * Asks whether the share that holds a file the run does not find still answers. It is made
     * when first asked, unless the constructor was given one.
     */
    private ?HoldingShare $holdingShare = null;

    /** @var array<string, true> The shares found silent in this run, by the name {@see HoldingShare} gives. */
    private array $silentShares = [];

    /**
     * Per-run identity map for the run's target directories
     * ({@see MediaFileScopeRepository::findLiveFilesByPathPrefix()}), keyed by file_path. One
     * range scan replaces the per-file identity SELECT for every already-tracked file. A run
     * that works a page of titles at a time holds the rows of its page's files instead
     * ({@see followPage()}). Null when the task writes no files, or, in a run that holds its
     * whole list, when the run has no directory scope or the scope exceeds
     * {@see SettingsRegistry::TASK_IDENTITY_PREFETCH_MAX_ROWS}, and the per-file {@see LiveFileRegistrar::register()} lookup then carries the run. That lookup is also
     * the fallback for a path missing from the map, such as a file created after the
     * snapshot or a row the identity JOINs exclude.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $scopeIdentityMap = null;
    private bool $scopeIdentityMapLoaded = false;

    /**
     * The listed file IDs of the page a run that works a page of titles at a time is on, keyed by
     * path, or null in a run that holds its whole list. When set, the identity map holds the rows
     * of these files alone, read when the page's first file asks, so the map is as large as a
     * page however large the run's scope.
     *
     * @var array<string, int>|null
     */
    private ?array $pageIds = null;

    /**
     * How many times a run follows one file, so a file that something renames again and again is
     * left as gone rather than followed for ever.
     */
    private const int MOST_MOVES = 5;

    /** @var array<string, array{int, int}> Each moved file the run follows, by its new path, with its library ID and how many times it moved. */
    private array $followed = [];

    /** Batches processed since the last gated gc_collect_cycles() pass. */
    private int $batchesSinceGc = 0;

    /** @var array<int, true> The items of the batch in work that it handed to the run already, by object ID. */
    private array $handedOff = [];

    /**
     * Whether this run has already reported that the file-in-use check could not fully
     * answer, for instance because Tdarr is unreachable. It is per-run state, and this
     * object is built per run by {@see BatchItemProcessorFactory}, while the inspector and
     * its probes are long-lived singletons under worker mode that must not accumulate
     * run-scoped flags.
     */
    private bool $fileUseUnknownReported = false;

    /**
     * The files the title tag safety policies protect from this run, read before its first file.
     *
     * @var Result<TitleTagProtectedFiles>|null
     */
    private ?Result $protectedFiles = null;

    private readonly ?Task $task;

    /** The seasons or titles of a run that reports by one, which each file's end is counted toward. */
    private ?ReportUnitTracker $unitTracker = null;

    /** Whether the run's task declares {@see Task::$leavesDiscTreesWhole}, false without the attribute. */
    private readonly bool $leavesDiscTreesWhole;

    /** Whether the run's task declares {@see Task::$outputIsProcessed}, false without the attribute. */
    private readonly bool $outputIsProcessed;

    /** Whether the run's task declares {@see Task::$acceptsOutsideLibraryPaths}, false without the attribute. */
    private readonly bool $acceptsOutsideLibraryPaths;

    /** Whether the run's task declares {@see Task::$evaluatesFilters}, false without the attribute. */
    private readonly bool $taskEvaluatesFilters;

    public function __construct(
        private readonly RunOptions             $runOptions,
        private readonly Logger                 $logger,
        private readonly TaskRunFileFactory       $taskRunFileFactory,
        private readonly TaskRunHistory         $taskRunHistory,
        private readonly TitlePathResolver      $titlePathResolver,
        private readonly FilterEvaluator        $filterEvaluator,
        private readonly FileUseInspector       $fileUseInspector,
        private readonly LiveFileRegistrar      $liveFileRegistrar,
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly TaskLogRepository         $taskLogRepository,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly ProcessState              $processState,
        private readonly OutputFileReconciler   $outputFileReconciler,
        private readonly TaskRowMutationDispatcher $rowMutationDispatcher,
        private readonly TaskFileChangeNotifier $fileChangeNotifier,
        private readonly ResultHandler          $resultHandler,
        private readonly BatchLogPresenter      $presenter,
        private readonly TaskLogCapture         $taskLogCapture,
        private readonly WritePolicy            $writePolicy,
        private readonly StagedOutputHolder     $stagedOutputHolder,
        private readonly StagingSkips           $stagingSkips,
        private readonly FilmDiscTrees          $filmDiscTrees,
        private readonly TitleTagPolicyService  $titleTagPolicies,
        private readonly ProcessorInterface     $processorInterface,
        private readonly GroupCompletionTracker $groupTracker,
        private readonly BatchProgressListener  $progressListener,
        private readonly DeferredResolutionBuffer $deferredResolutionBuffer,
        private readonly \App\Tasks\Execution\TaskDeadline $deadline,
        private readonly \App\Tasks\Execution\TaskPacing $pacing,
        private readonly int                    $jobId,
        private readonly ?FileMutationClaim     $fileMutationClaim = null,
        private readonly ?TaskResultRecorder    $resultRecorder = null,
        private readonly ?TaskSubtitleCheckFollower $subtitleCheckFollower = null,
        private readonly ?TaskTrackCheckFollower $subtitleTrackFollower = null,
        ?HoldingShare $holdingShare = null,
        /** The check of a file's Detailed MediaInfo before a task acts on it, or null for a processor built without one. */
        private readonly ?DetailedMediaInfoCheck $detailedMediaInfoCheck = null,
        ?ReportUnitTracker $unitTracker = null,
        /** Finds a file of the run that moved, or null for a processor built without one. */
        private readonly ?MovedFileFollower $movedFileFollower = null,
        /** Records the files the batch moved to the trash with another file, or null for a processor built without it. */
        private readonly ?TrashedWithMoves $trashedWithMoves = null,
        /** Names the files whose copy into a MOV lost its Dolby Vision record, or null for a processor built without it. */
        private readonly ?LostDolbyVisionRecords $lostDolbyVisionRecords = null,
    ) {
        $this->holdingShare = $holdingShare;
        $this->unitTracker = $unitTracker;
        $attributes = (new \ReflectionClass($processorInterface))->getAttributes(Task::class);
        $task = $attributes !== [] ? $attributes[0]->newInstance() : null;
        $this->task = $task;
        $this->leavesDiscTreesWhole = $task->leavesDiscTreesWhole ?? false;
        $this->outputIsProcessed = $task->outputIsProcessed ?? false;
        $this->acceptsOutsideLibraryPaths = $task->acceptsOutsideLibraryPaths ?? false;
        $this->taskEvaluatesFilters = $task->evaluatesFilters ?? false;
    }

    /**
     * Has a task that knows where its files go write the moves of these files down together before the
     * first of them moves, with the run's results, which {@see MovesAheadChunks} asks for a batch at a time.
     *
     * @param list<string> $paths
     */
    public function writeMovesAhead(array $paths): void
    {
        if ($this->processorInterface instanceof WritesMovesAheadInterface) {
            $perfMark = PerfTrace::mark();
            $this->processorInterface->writeMovesAhead($paths, $this->resultRecorder)->log($this->resultHandler, __METHOD__);
            PerfTrace::add('moves_written_ahead', $perfMark);
        }
    }

    /** Takes the moves written down ahead that their files did not make out of the Undo list again, at the end of a run. */
    public function settleMovesAhead(): void
    {
        if ($this->processorInterface instanceof WritesMovesAheadInterface) {
            $this->processorInterface->settleMovesAhead();
        }
    }

    /**
     * Writes the group of inconsequential resolutions that waits to their final job_files
     * status. It is called from {@see BatchProcessor::run()} in a `finally` around the batch
     * loop, never per batch, because SINGLE mode's batches of one would recreate the per-file
     * writes.
     */
    public function flushDeferredResolutions(): void
    {
        $this->deferredResolutionBuffer->flush();
    }

    /**
     * Clear any results recorded for this job by a prior run, so a re-run replaces stale
     * results rather than layering onto them. Called once at run start, before any batch. A
     * no-op when there is no result recorder.
     */
    public function clearPriorResults(): void
    {
        $this->resultRecorder?->clear();
    }

    /**
     * @param string[] $paths
     * @param string $mode
     * @param string $label
     * @param array<string, string|null> $meta
     */
    public function processBatchPaths(array $paths, string $mode, string $label, array $meta = []): void
    {
        $this->logger->verbose('Processing batch: ' . LogText::name($label));
        $moved = $this->processOneBatch($paths, $mode, $label, $meta);
        // A file that moved since the run listed it is worked on at its new place in a batch of its
        // own, with the files that moved to the same title or season, so a task that plans its
        // whole batch plans it from where the files are.
        while ($moved !== []) {
            $groups = [];
            foreach ($moved as $path) {
                $there = $this->batchMetaAt($path, $mode, $meta);
                $groups[implode("\0", array_map(strval(...), $there))][] = $path;
            }
            $moved = [];
            foreach ($groups as $group) {
                $there = $this->batchMetaAt($group[0], $mode, $meta);
                $moved = [...$moved, ...$this->processOneBatch($group, $mode, $there['titlePath'] ?? $label, $there, true)];
            }
        }
    }

    /**
     * What a batch of files at `$path` is about: the title folder and the season they are in there.
     *
     * @param array<string, string|null> $meta What the batch that listed them was about.
     * @return array<string, string|null>
     */
    private function batchMetaAt(string $path, string $mode, array $meta): array
    {
        if (!in_array($mode, [BatchMode::TITLE, BatchMode::SEASON], true)) {
            return $meta;
        }
        $there = ['titlePath' => $this->titlePathResolver->getTitlePath($path)] + $meta;
        if (($meta['seasonKey'] ?? null) !== null) {
            $there['seasonKey'] = $this->titlePathResolver->extractSeasonFolder($path) ?: 'Unknown Season';
        }

        return $there;
    }

    /**
     * Processes one batch, and answers the files of it that moved since the run listed them, at
     * their new places, which the batch did nothing with.
     *
     * @param string[] $paths
     * @param array<string, string|null> $meta
     * @param bool $again Whether the run counted these files in an earlier batch.
     * @return list<string>
     */
    private function processOneBatch(array $paths, string $mode, string $label, array $meta, bool $again = false): array
    {
        // A unit's row reads in flight from the start of the batch that holds it.
        $this->unitTracker()->start(array_values(array_map(strval(...), $paths)));
        // The map names the files of one batch by their object IDs, which PHP gives to new
        // objects once the files are freed, so a file this batch settles before it builds the
        // map would otherwise take the IDs of a file of the batch before and write its result
        // on that file's row.
        $this->runHistoryIds = [];
        $this->lostDolbyVisionRecords?->forgetAll();

        $taskRunFiles = [];
        $skippedItems = [];
        /** @var array<int, ProcessOutcome> $skipOutcomes keyed by spl_object_id */
        $skipOutcomes = [];
        /** @var array<int, SettledFile> $settledFiles keyed by spl_object_id */
        $settledFiles = [];
        /** @var array<string, string> $leftOut Why a file of the batch is left out, for a task whose files need each other. */
        $leftOut = [];
        /** @var list<string> $moved */
        $moved = [];

        foreach ($paths as $file) {
            // A group of quick files' results that has waited its time is written before another
            // file starts, so it is not held through a file that takes long.
            $this->deferredResolutionBuffer->flushIfDue();
            // A Stop leaves this path and those after it without a row, which the worker
            // records as not reached before the run was canceled.
            if ($this->deadline->stopAsked()) {
                break;
            }
            if (!$again) {
                $this->processState->incrementCurrentFileNumber();
            }
            if ($this->deadline->runLimitReached()) {
                $this->skipNotReached((string) $file);
                continue;
            }

            // Mirror file-by-file progress into the `jobs` table and Mercure through the listener.
            // It reports the file after the settled ones, and the post-item tick reports the
            // settled count. The loop position runs a batch ahead of the work, so reporting
            // it beside the settled count makes the count jump back and forth.
            $perfMark = PerfTrace::mark();
            try {
                $this->progressListener->onFileProgress(
                    (string) $file,
                    min($this->processState->getSettledItems() + 1, $this->processState->getTotalItems()),
                    $this->processState->getTotalItems(),
                );
            } catch (\Throwable $e) {
                $this->logger->warning('Progress listener failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
            PerfTrace::add('progress_listener', $perfMark);

            if ($this->runOptions->isShowProgress()) {
                $perfMark = PerfTrace::mark();
                $this->logger->writeProgressCounter(sprintf(
                    'File: %d/%s',
                    $this->processState->getCurrentItemNumber(),
                    CountFormatter::format($this->processState->getTotalItems()),
                ));
                PerfTrace::add('console_counter', $perfMark);
            }

            // A path its processor settled while providing it is recorded as it settled, before
            // any check that would read the disk or register the path.
            $settled = $this->processorInterface instanceof ProvidesOwnFilesInterface
                ? $this->processorInterface->settledOutcome((string) $file)
                : null;
            if ($settled !== null) {
                $settledFile = $this->taskRunFileFactory->createTaskRunFile($file);
                $this->groupTracker->stampGroupIds($settledFile, $file);
                // A library file the processor names keeps its identity, so its row is recorded
                // against that file even when the file has left the disk.
                $known = $this->processorInterface instanceof SettlesLibraryFilesInterface
                    ? $this->processorInterface->settledFile((string) $file)
                    : null;
                $identity = $known !== null && $known->mediaFileId > 0
                    ? ['media_file_id' => $known->mediaFileId, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]
                    : null;
                $settledFile->setDbIdentityResolver(static fn(): ?array => $identity);
                if ($identity !== null && $known->values !== []) {
                    $settledFiles[spl_object_id($settledFile)] = $known;
                }
                $skipOutcomes[spl_object_id($settledFile)] = $settled;
                $skippedItems[] = $settledFile;
                continue;
            }

            // A file outside every library has no identity to record the run against, so it is
            // skipped before a TaskRunFile exists and counted for the run's closing sentence.
            // A task that accepts outside paths takes it as an item with no identity, because
            // bringing such a file in is what Import Files is for, and so does a task that takes
            // this one file there, as Edit Subtitle Files takes an SRT file waiting in a Custom Folder.
            $titlePath = $this->titlePathResolver->getTitlePath((string) $file);
            if ($titlePath === '' && !$this->acceptsOutsideLibraryPaths
                && !($this->processorInterface instanceof TakesFilesOutsideLibrariesInterface && $this->processorInterface->takesFileOutsideLibraries((string) $file))) {
                $this->skipOutsideLibrary((string) $file);
                continue;
            }

            // A file a title tag safety policy protects is skipped before anything reads it, so
            // no hook of the task sees it. A run whose policies cannot be read changes nothing.
            $protectedFiles = $this->protectedFiles();
            if ($protectedFiles->isFailure()) {
                $this->failUnprotectable((string) $file, $protectedFiles);
                continue;
            }
            $protection = $protectedFiles->getValue()->protectionOf((string) $file, $titlePath);
            if ($protection !== null) {
                $leftOut[(string) $file] = FileReport::protectedBy($protection->policyName)->summary;
                $this->skipProtected((string) $file, $protection->policyName, $protectedFiles->getValue()->mediaFileIdOf((string) $file), isset($this->followed[(string) $file]));
                continue;
            }

            $settled = $this->processorInterface instanceof SettlesFoundPathsInterface
                ? $this->processorInterface->settlePath((string) $file)
                : null;
            if ($settled !== null) {
                $settledFile = $this->taskRunFileFactory->createTaskRunFile($file);
                $this->groupTracker->stampGroupIds($settledFile, $file);
                $settledFile->setDbIdentityResolver(static fn(): ?array => null);
                $this->logSettled((string) $file, $settled);
                $skipOutcomes[spl_object_id($settledFile)] = $settled;
                $skippedItems[] = $settledFile;
                continue;
            }

            // Fast --skip-processed path. A file whose current path is in this task's
            // processed memory needs no TaskRunFile, no identity SELECT and no in-use probes:
            // the processed memory of a chunk of the run's own files is read at a time, and the
            // skip decision is a lookup in it. A file renamed since it was processed misses it
            // and falls through to the id-keyed backstop in checkItem().
            if ($this->runOptions->isSkipProcessed()) {
                $processedFileId = $this->processedFiles()->processedIdAt((string) $file);
                if ($processedFileId !== null) {
                    $perfMark = PerfTrace::mark();
                    $this->fastSkipProcessed((string) $file, $processedFileId);
                    PerfTrace::add('fast_skip', $perfMark);
                    continue;
                }
            }

            $followed = $this->followIfMoved((string) $file, 0);
            if ($followed !== null) {
                if ($followed->leftOut !== null) {
                    $this->skipLeftOut((string) $file, $followed->leftOut);
                } else {
                    $moved[] = $followed->path;
                }
                continue;
            }

            try {
                $perfMark = PerfTrace::mark();
                $taskRunFile = $this->taskRunFileFactory->createTaskRunFile($file);

                // Stamp the group ids immediately so the item is tracked even when it is
                // later skipped.
                $this->groupTracker->stampGroupIds($taskRunFile, $file);

                // Attach a lazy database identity resolver. On first access it resolves
                // every identity id, from the per-run scope map when that was prefetched and
                // otherwise in one query, registering the file in media_files and
                // media_items when it is untracked.
                $taskRunFile->setDbIdentityResolver(
                    function () use ($file, $titlePath): ?array {
                        // An accepted outside file is never registered, so it has no identity, and
                        // neither is a file that goes back to the place its own record names.
                        if ($titlePath === '' || ($this->processorInterface instanceof TakesFilesBackInterface && $this->processorInterface->takesFileOutsideLibraries((string) $file))) {
                            return null;
                        }
                        $row = $this->identityRowOf((string) $file, $titlePath);
                        if ($row === null) {
                            return null;
                        }
                        $decoded = TaskRunFile::identityFromRow($row)->log($this->resultHandler, __METHOD__);
                        return $decoded->isSuccess() ? $decoded->getValue() : null;
                    },
                );

                // Remember the original path so a path change after processing is visible.
                $taskRunFile->setItemDataValue('__originalPath', $file);
                PerfTrace::add('item_create', $perfMark);

                $perfMark = PerfTrace::mark();
                $skipOutcome = $this->checkItem($taskRunFile);
                PerfTrace::add('check_item', $perfMark);

                if ($skipOutcome !== null) {
                    // Pre-check skip: resolved as Skipped and counted in the skip loop
                    // below.
                    $skipOutcomes[spl_object_id($taskRunFile)] = $skipOutcome;
                    $skippedItems[] = $taskRunFile;
                    $leftOut[(string) $file] = $skipOutcome->report->summary ?? '';
                    continue;
                }

                // The item passed its checks, so it joins the processing list. Its
                // authoritative outcome is set by processBatch() and counted post-batch.
                $this->logger->verbose(['Processing...']);

                // The per-file banner is driven per item from AbstractBatchProcessor,
                // through the presenter on the BatchContext, so it names the file being
                // processed.
                $taskRunFiles[] = $taskRunFile;
            } catch (AbstractException|DependencyException|NotFoundException $e) {
                $this->logger->logThrowable($e);
                // Count this file toward the group totals even though no TaskRunFile was
                // produced for it, as happens when the file vanishes at creation.
                $this->groupTracker->markGroupFileDoneByPath($file);
            }
        }

        // Mark skipped items done in their groups immediately. They never reach
        // applyDeferredStateUpdates and still count toward each group's total. A skipped
        // item never asks for a rescan, because it carries no needsUpdate effect.
        $perfMark = PerfTrace::mark();
        foreach ($skippedItems as $skipped) {
            $this->groupTracker->markGroupFileDone($skipped, false, []);
        }
        foreach ($skippedItems as $skipped) {
            try {
                $this->countAndPersistOutcome(
                    $skipped,
                    $skipOutcomes[spl_object_id($skipped)] ?? ProcessOutcome::skipped(),
                );
                // A settled file's values land on the row its outcome just wrote.
                $known = $settledFiles[spl_object_id($skipped)] ?? null;
                if ($known !== null) {
                    $this->resultRecorder?->recordFile($known->mediaFileId, null, $known->values);
                }
            } catch (AbstractException $e) {
                $this->logger->logThrowable($e);
            }
        }
        unset($skippedItems);
        PerfTrace::add('skip_persist', $perfMark);

        if ($taskRunFiles === []) {
            return $moved;
        }

        if ($mode === BatchMode::SEASON) {
            $titleName = basename($meta['titlePath'] ?? dirname($taskRunFiles[0]->getRealPath()));
            $this->presenter->beginSeasonSection($titleName, $meta['seasonKey'] ?? null);
        } elseif (in_array($mode, [BatchMode::TITLE, BatchMode::DIRECTORY, BatchMode::ALL], true)) {
            $contextTitle = $meta['titlePath'] ?? $meta['directoryPath'] ?? $label;
            $this->presenter->beginTitleSection(basename($contextTitle));
        }

        // Freeze each item's original media_file_id so it can be passed explicitly to
        // TaskRunHistory and emitFileUpdated.
        foreach ($taskRunFiles as $taskRunFile) {
            $this->runHistoryIds[spl_object_id($taskRunFile)] = [
                'inputId'  => $taskRunFile->getMediaFileId(),
                'outputId' => null,
            ];
        }

        $batchContext = new BatchContext($taskRunFiles, $meta);
        $batchContext->setLeftOut(array_filter($leftOut, static fn(string $why): bool => $why !== ''));
        $batchContext->setDeadline($this->deadline);
        $batchContext->setPacing($this->pacing);
        // Hand the run's live-update sink to the context so AbstractBatchProcessor emits
        // per-item status through the same listener the processor holds.
        $batchContext->setProgressListener($this->progressListener);
        // Hand over the per-file mutation claim so the inner per-item loop can serialize a
        // mutating task on the exact file. AbstractBatchProcessor decides whether to use it
        // from the task's mutatesFiles flag.
        $batchContext->setFileMutationClaim($this->fileMutationClaim);
        // Hand over the writer-detection inspector so a mutating task can re-ask whether
        // something is writing the file at claim time. checkItem() answered that when the
        // batch was admitted, which in a season-sized batch can be minutes before the file
        // is touched.
        $batchContext->setFileUseInspector($this->fileUseInspector);
        // Hand over the write policy so the per-item loop can refuse a writing task on a
        // file the user has put out of reach. The launch already refused what it could see,
        // and this catches the run whose targets were discovered afterwards and the run
        // that started from the CLI, where there is no launch to refuse at.
        $batchContext->setWritePolicy($this->writePolicy);
        // Hand over the safety policies so a claim can ask again at the moment of the change.
        $batchContext->setTitleTagPolicies($this->titleTagPolicies);
        // Hand over the run's result sink so AbstractBatchProcessor's recordGroupResult()
        // and recordFileResult() reach the repository. It is null on a job-less run, and
        // recording is then a no-op.
        $batchContext->setResultRecorder($this->resultRecorder);
        // Hand over the run's units so a task can give a season or title its report and values.
        $batchContext->setUnitTracker($this->unitTracker());
        // Hand over the run's task-log presenter so the per-item loop can announce each
        // file with the File(n/m) banner.
        $batchContext->setPresenter($this->presenter);
        // Hand over the shared task-log capture so the per-item loop opens and closes each
        // file's capture scope through it.
        $batchContext->setTaskLogCapture($this->taskLogCapture);
        $this->currentBatchContext = $batchContext;

        /** @var MediaMutationFact[] $mutationFacts */
        $mutationFacts = [];
        /** @var int[] $mediaFileIdsToRepopulate */
        $mediaFileIdsToRepopulate = [];
        /** @var array<int, true> $reconciled */
        $reconciled = [];
        // A file that moved after it joined the batch leaves it, and an item the run leaves out
        // there keeps its place in the batch with the reason as its outcome.
        /** @var array<int, true> $takenAway */
        $takenAway = [];
        $batchContext->setMovedItemTaker(function (TaskRunFile $taskRunFile) use ($batchContext, &$moved, &$takenAway): bool {
            $followed = $this->followIfMoved($taskRunFile->getRealPath(), $taskRunFile->getMediaFileId() ?? 0);
            if ($followed === null) {
                return false;
            }
            if ($followed->leftOut !== null) {
                $batchContext->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport($followed->leftOut));
            } else {
                $takenAway[spl_object_id($taskRunFile)] = true;
                $moved[] = $followed->path;
            }

            return true;
        });
        // A task that cannot wait for the end of its batch has the outputs of some items written at once.
        $batchContext->setItemReconciler(function (array $items) use ($batchContext, &$mutationFacts, &$mediaFileIdsToRepopulate, &$reconciled): void {
            $items = array_values(array_filter($items, static fn(TaskRunFile $item): bool => !isset($reconciled[spl_object_id($item)])));
            if ($items !== []) {
                $reconciled += array_fill_keys(array_map(spl_object_id(...), $items), true);
                $ids = $this->outputFileReconciler->reconcile($items, $batchContext, $this->runHistoryIds, $mutationFacts);
                $mediaFileIdsToRepopulate = [...$mediaFileIdsToRepopulate, ...$ids];
            }
        });

        // A batch hands each file it finished to the run at once, so the file's row is written as
        // it ends, a run that is stopped keeps the result of every file it finished, and the batch
        // holds no report of a file it is done with. A task whose afterBatch() works on the
        // batch's files keeps them all to the end.
        if ($this->processorHasNoAfterBatch()) {
            $batchContext->setHandOff(function (array $finished) use ($batchContext, &$takenAway, &$reconciled, &$mutationFacts, &$mediaFileIdsToRepopulate): void {
                $this->settleItems($finished, $batchContext, $takenAway, $reconciled, $mutationFacts, $mediaFileIdsToRepopulate);
                foreach ($finished as $taskRunFile) {
                    $this->handedOff[spl_object_id($taskRunFile)] = true;
                }
                // The next file of the batch starts now, so a group that has waited its time is
                // written first.
                $this->deferredResolutionBuffer->flushIfDue();
            });
        }

        $perfMark = PerfTrace::mark();
        $this->processorInterface->processBatch($batchContext);
        $this->deadline->endBatch(count($taskRunFiles));
        PerfTrace::add('task_process', $perfMark);

        $this->presenter->clearSectionContext();
        $this->settleItems(
            array_values(array_filter($taskRunFiles, fn(TaskRunFile $taskRunFile): bool => !isset($this->handedOff[spl_object_id($taskRunFile)]))),
            $batchContext,
            $takenAway,
            $reconciled,
            $mutationFacts,
            $mediaFileIdsToRepopulate,
        );
        $this->handedOff = [];

        // Worker-mode memory hygiene: release every per-batch object so it can be collected
        // before the next batch is processed. In FrankenPHP worker mode the process stays
        // alive indefinitely, so without this the TaskRunFile array and its captured closures
        // would wait for the next GC cycle. The cycle collection is counter-gated, because a
        // full pass walks the whole heap and per-batch collection in SINGLE mode dominated
        // large runs once the scope identity map was resident. Reference counting frees the
        // items immediately either way, and only cycles wait for the gated pass.
        $this->currentBatchContext = null;
        $this->runHistoryIds = [];
        unset($taskRunFiles, $mediaFileIdsToRepopulate);
        if (++$this->batchesSinceGc >= SettingsRegistry::TASK_GC_EVERY_N_BATCHES) {
            $this->batchesSinceGc = 0;
            $perfMark = PerfTrace::mark();
            gc_collect_cycles();
            PerfTrace::add('gc', $perfMark);
        }

        return $moved;
    }

    /** Whether nothing is at the path, or where an earlier item of the run moved the file from it. */
    private function isGone(string $path): bool
    {
        $current = WindowsLongPath::forPhp($this->currentPathOf($path));

        return $path !== '' && !file_exists($current) && !is_link($current);
    }

    /**
     * Where the file is now that the run knows by `$path`, when it is gone from there, or null when
     * it is there or the library does not know where it went. A file on a share that does not
     * answer is not known to be gone.
     *
     * @param int $mediaFileId The file's library ID when the caller has read it, or 0.
     */
    private function followIfMoved(string $path, int $mediaFileId): ?FollowedFile
    {
        if ($this->movedFileFollower === null || !$this->isGone($path) || $this->silentShareOf($path) !== '') {
            return null;
        }
        [$knownId, $moves] = $this->followed[$path] ?? [$this->progressListener->listedFileId($path), 0];
        if ($moves >= self::MOST_MOVES) {
            return null;
        }
        $followed = $this->movedFileFollower->follow($path, $mediaFileId > 0 ? $mediaFileId : $knownId);
        if ($followed === null) {
            return null;
        }
        if ($followed->leftOut !== null) {
            $this->logger->verbose('Left out: ' . LogText::path($path) . '. ' . $followed->leftOut->toLogLine(), LogCategory::forClass(self::class));

            return $followed;
        }
        $this->logger->info('The file moved since the run listed it, so the run works on it at its new place: ' . LogText::path($followed->path), LogCategory::forClass(self::class));
        $this->followed[$followed->path] = [$followed->mediaFileId, $moves + 1];
        $this->groupTracker->follow($path, $followed->path);
        $this->unitTracker()->follow($path, $followed->path);

        return $followed;
    }

    /** Resolves a file that moved to a place this run leaves alone, without constructing its TaskRunFile. */
    private function skipLeftOut(string $file, FileReport $why): void
    {
        $this->groupTracker->markGroupFileDoneByPath($file);
        $this->processState->incrementTotalSkipped();
        $this->persistUnbuilt($file, ItemResolution::Skipped, $why, $this->idOfListed($file));
    }

    /** The library ID the run lists the file at `$path` by, whether it moved there or was listed there, or 0. */
    private function idOfListed(string $path): int
    {
        return $this->followed[$path][0] ?? $this->progressListener->listedFileId($path);
    }

    /**
     * The share that holds `$path` when it does not answer now, or '' when the path is on no
     * share or its share answers.
     *
     * A file that is not found on a share that does not answer is not known to be gone, so the
     * run fails it rather than skipping it as gone. A share found silent stays silent for the
     * rest of the run, because asking it again for each of its files would hold the run for the
     * share's patience on every one of them, and the person runs the task again once the share
     * is back.
     */
    private function silentShareOf(string $path): string
    {
        $this->holdingShare ??= new HoldingShare();
        $share = $this->holdingShare->nameOf($path);
        if ($share === '') {
            return '';
        }
        if (isset($this->silentShares[$share])) {
            return $share;
        }
        $silent = $this->holdingShare->notAnswering($path);
        if ($silent !== '') {
            $this->silentShares[$silent] = true;
        }

        return $silent;
    }

    /** The failure of a file the run could not reach because its share stopped answering. */
    private function failOnSilentShare(string $path, string $share): ProcessOutcome
    {
        $sentence = sprintf(
            'The share %s stopped answering, so Tabularr could not reach %s and left it as it is. '
            . 'Check that the server of the share is on and that the computer Tabularr runs on can reach it, then run the task again.',
            $share,
            $path,
        );
        $this->logger->warning($sentence, LogCategory::forClass(self::class));

        return ProcessOutcome::failed()->withReport(
            FileReport::summary(TransferFailure::ShareStoppedAnswering->summary())->withDetail(FileReportDetail::text($sentence)),
        );
    }

    /** Hands the run's tally so far to the listener, which writes it with its next flush or at a stop. */
    private function handTally(): void
    {
        try {
            $this->progressListener->onResultCounts(TaskRunSummary::fromProcessState($this->processState));
        } catch (\Throwable $e) {
            $this->logger->warning('File progress listener failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    private function emitFileProgress(): void
    {
        $this->handTally();
        try {
            $this->progressListener->onFileProgress(
                '',
                $this->processState->getSettledItems(),
                $this->processState->getTotalItems(),
            );
        } catch (\Throwable $e) {
            $this->logger->warning('File progress listener failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Check whether an item should be skipped before processing. Returns the skip outcome
     * for an item that fails a check, or null when the item passes every check.
     */
    private function checkItem(TaskRunFile $taskRunFile): ?ProcessOutcome
    {
        // A link whose target an earlier item of this run moved is still on disk, so it is an item.
        // A file whose folder an earlier item moved is checked where it is now.
        $currentPath = $this->currentPathOf($taskRunFile->getRealPath());
        $phpPath = WindowsLongPath::forPhp($currentPath);
        if (empty($taskRunFile->getRealPath()) || (!file_exists($phpPath) && !is_link($phpPath))) {
            $silentShare = $this->silentShareOf($currentPath);
            if ($silentShare !== '') {
                return $this->failOnSilentShare($taskRunFile->getRealPath(), $silentShare);
            }
            $this->logger->warning('File not found: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
            return ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_NOT_FOUND));
        }

        // A film's disc plays only as a whole tree, so a task that rewrites or renames in
        // place passes over its clips and navigation files.
        $path = $taskRunFile->getRealPath();
        if ($this->leavesDiscTreesWhole && $this->filmDiscTrees->holds($path, $this->titlePathResolver->getTitlePath($path))) {
            $this->logger->verbose(['Skipped, inside a disc folder: ' . $path]);
            return ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_DISC_TREE));
        }

        // Hidden-file skipping is its own concern, separate from the in-use check, so
        // turning off "check file in use" leaves --skip-hidden working. A file in an output temp
        // directory is one the run's plan names, such as a copy that waits in Staged Files, and its
        // name starts with a dot only to keep media servers from listing it.
        if ($this->runOptions->isSkipHidden() && str_starts_with(basename($path), '.') && !TempDirectoryNames::isOutputTempDirectory(dirname($path))) {
            $this->logger->closeProgress();
            $this->logger->info('The hidden file is skipped.', LogCategory::forClass(self::class));
            return ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_HIDDEN));
        }

        // The set is read first and is empty on almost every run, so the identity lookup
        // behind getMediaFileId() is paid here only when this task has something staged or
        // rejected.
        $stagingSkips = $this->stagingSkipSet();
        if (!$stagingSkips->isEmpty()) {
            $mediaFileId = $taskRunFile->getMediaFileId();
            $report = $mediaFileId !== null ? $stagingSkips->reportFor($mediaFileId) : null;
            if ($report !== null) {
                $this->logger->verbose([$report->summary]);
                return ProcessOutcome::skipped()->withReport($report);
            }
        }

        // A file an earlier item moved with its folder has moved already, so its use decides
        // nothing, and deferring it would leave its row at the old path.
        if ($this->runOptions->isCheckFileUse() && $currentPath === $taskRunFile->getRealPath()) {
            $perfMark = PerfTrace::mark();
            $inUse = $this->isFileBeingUsed($currentPath);
            PerfTrace::add('check_inuse', $perfMark);
            if ($inUse !== null) {
                // Deferred rather than skipped: the run wanted this file and could not have
                // it, so it reaches the summary as unfinished work.
                return ProcessOutcome::deferredFor($inUse);
            }
        }

        if ($this->runOptions->isSkipProcessed()) {
            $mediaFileId = $taskRunFile->getMediaFileId();
            if ($mediaFileId !== null && $this->processedFiles()->isProcessed($mediaFileId)) {
                $this->logger->verbose(['Skipping processed file.']);
                return ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_PROCESSED));
            }
        }

        if (!$this->taskEvaluatesFilters) {
            // A filter on a field a fast read can get wrong decides nothing about a fast-read file,
            // whether it would leave the file out or let it in: the file waits for its Detailed
            // MediaInfo, which the run names, or is read in detail here by a run nobody watches,
            // and then the filters judge the detailed row.
            $passes = $this->filterEvaluator->passesFilters($taskRunFile);
            $need = $this->detailedMediaInfoCheck === null ? null : $this->filterEvaluator->detailedMediaInfoNeed();
            if ($need !== null && !$need->isEmpty() && $this->detailedMediaInfoCheck !== null) {
                $waits = $this->detailedMediaInfoCheck->outcomeForNeed($need, $taskRunFile);
                if ($waits !== null) {
                    return $waits;
                }
                $passes = $this->filterEvaluator->passesFilters($taskRunFile);
            }
            if (!$passes) {
                $this->logger->verbose('Skipped by --filters condition');
                return ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_FILTERED));
            }
        }

        // Last, so a file the run leaves out for another reason never waits for, or pays for, a
        // detailed read. A file that waits is settled here, before it joins a batch.
        return $this->detailedMediaInfoCheck?->outcomeFor($this->processorInterface, $taskRunFile);
    }

    /**
     * Gives the run's listed files in the order the run works them, before its first batch.
     *
     * @param list<string> $files
     */
    public function followRunOrder(array $files): void
    {
        $this->runOrder = $files;
        $this->processedFiles?->follow($files);
    }

    /**
     * Starts a page of a run that works a page of titles at a time: the page's files in the order
     * the run works them, and the listed file ID of each, which the identity map of the page is
     * read by.
     *
     * @param list<string> $files
     * @param array<string, int> $ids listed media file ID by path
     */
    public function followPage(array $files, array $ids): void
    {
        $this->followRunOrder($files);
        $this->pageIds = $ids;
        $this->scopeIdentityMap = null;
        $this->scopeIdentityMapLoaded = false;
    }

    /** The run's Skip Processed answers, made when the first file asks. */
    private function processedFiles(): ProcessedFilesWindow
    {
        if ($this->processedFiles === null) {
            $taskKey = $this->taskRunHistory->currentTaskKey();
            $this->processedFiles = new ProcessedFilesWindow(
                function (array $paths) use ($taskKey): array {
                    $read = $this->taskRunHistory->fetchProcessedAmong($taskKey, $paths)->log($this->resultHandler, __METHOD__);

                    return $read->isSuccess() ? $read->getValue() : [];
                },
                function (int $mediaFileId) use ($taskKey): bool {
                    $asked = $this->taskRunHistory->wasProcessedBefore($mediaFileId, $taskKey)->log($this->resultHandler, __METHOD__);

                    return $asked->isSuccess() && $asked->getValue();
                },
            );
            $this->processedFiles->follow($this->runOrder);
        }

        return $this->processedFiles;
    }

    /**
     * The run's staging skips, loaded once. A run that replaces staged outputs reads them for each
     * file instead, because it lets the files of those rows through and processes only those few
     * files, and a set built from its options must not outlive it.
     */
    private function stagingSkipSet(): StagingSkipSet
    {
        $replaced = $this->runOptions->getReplacedStagedIds();
        if ($replaced !== []) {
            return $this->stagingSkips->forTask($this->taskRunHistory->currentTaskKey(), $replaced);
        }

        return $this->stagingSkipSet ??= $this->stagingSkips->forTask($this->taskRunHistory->currentTaskKey());
    }

    /**
     * Resolve one already-processed file without constructing its TaskRunFile. It counts the
     * skip, keeps the group totals accurate through the path-derived variant, and converges
     * the file's job_files.status through the batched buffer like any checked skip, as a
     * status-only entry, because a skip never writes run history.
     *
     * No single group was allocated for the file and it has no database identity, so the
     * library group stays untouched. Both are correct for a skip, which never fires a
     * rescan.
     */
    private function fastSkipProcessed(string $file, int $mediaFileId): void
    {
        $this->logger->verbose(['Skipping processed file.']);
        $this->groupTracker->markGroupFileDoneByPath($file);
        $this->processState->incrementTotalSkipped();
        $this->unitTracker()->settle($file, TaskMonitorTab::Skipped);
        $this->deferredResolutionBuffer->add(new DeferredResolution(
            $mediaFileId,
            ItemResolution::Skipped->value,
            false,
            '',
            null,
            FileReport::summary(FileReport::REASON_PROCESSED)->toJson(),
            reason: FileReport::REASON_PROCESSED,
        ));
    }

    /** Names a settled path in the run's log with what became of it, unless it was right already. */
    private function logSettled(string $path, ProcessOutcome $outcome): void
    {
        $line = $outcome->report?->toLogLine() ?? '';
        if ($line === '' || ($outcome->resolution === ItemResolution::Evaluated && !$outcome->changed && !$outcome->wouldChange)) {
            return;
        }
        $this->presenter->infoFilePath($path);
        $this->logger->info(match ($outcome->resolution) {
            ItemResolution::Evaluated => $line,
            ItemResolution::Skipped   => 'Skipped: ' . rtrim($line, '.') . '.',
            ItemResolution::Failed    => 'Failed: ' . rtrim($line, '.') . '.',
        });
    }

    /**
     * Resolve one file outside every library without constructing its TaskRunFile. It counts
     * the skip in its named subset and converges the file's job_files row with the reason,
     * through the id-keyed buffer when the file is already tracked and by path otherwise.
     * The line is verbose because one refusal per file on the Events page would flood it.
     */
    private function skipOutsideLibrary(string $file): void
    {
        $this->logger->verbose(['Skipped, outside every library: ' . $file]);
        $this->groupTracker->markGroupFileDoneByPath($file);
        $this->processState->incrementTotalSkipped();
        $this->processState->incrementTotalSkippedOutsideLibrary();
        $this->persistUnbuilt($file, ItemResolution::Skipped, FileReport::summary(FileReport::REASON_OUTSIDE_LIBRARY));
    }

    /**
     * Resolve one file a title tag safety policy protects, without constructing its TaskRunFile
     * or registering a file no scan has read. The line is verbose for the reason
     * {@see skipOutsideLibrary()} gives.
     */
    private function skipProtected(string $file, string $policyName, int $mediaFileId, bool $movedThere = false): void
    {
        $report = FileReport::protectedBy($policyName);
        $this->logger->verbose(['Skipped, protected by the safety policy "' . $policyName . '": ' . $file]);
        $this->groupTracker->markGroupFileDoneByPath($file);
        $this->processState->incrementTotalSkipped();
        $this->processState->recordProtected($policyName);
        $this->persistUnbuilt($file, ItemResolution::Skipped, $movedThere ? $report->withDetail(MovedFileFollower::whereItIs($file)) : $report, $mediaFileId);
    }

    /**
     * Fail one file of a run whose safety policies could not be read, so nothing is changed
     * on the strength of an answer nobody has.
     *
     * @param Result<TitleTagProtectedFiles> $failure
     */
    private function failUnprotectable(string $file, Result $failure): void
    {
        $this->groupTracker->markGroupFileDoneByPath($file);
        $this->processState->incrementTotalFailed();
        $this->persistUnbuilt($file, ItemResolution::Failed, FileReport::failure(
            Result::databaseFailure('Could not read the safety policies')->withCause($failure),
        ));
    }

    /**
     * The files the safety policies protect from this run, read once. A processor without a
     * task attribute, which no registered task is, reads as one that changes its files.
     *
     * @return Result<TitleTagProtectedFiles>
     */
    private function protectedFiles(): Result
    {
        return $this->protectedFiles ??= $this->loadProtectedFiles()->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<TitleTagProtectedFiles> */
    private function loadProtectedFiles(): Result
    {
        return $this->titleTagPolicies->protectedFiles(new TitleTagRunEffect(
            changesFiles: $this->task === null || ($this->task->writesFiles && $this->task->mutatesFiles),
            removesFiles: $this->task->removesFiles ?? false,
            dryRun      : $this->runOptions->isDryRun(),
        ));
    }

    /**
     * The report with what the row stands for, when the processor names more than its file, such
     * as the series of a task that works on whole titles. A row with no report of its own gets one
     * that only names its subject.
     */
    private function withRowSubject(TaskRunFile $taskRunFile, ?FileReport $report): ?FileReport
    {
        if (!$this->processorInterface instanceof NamesRowSubjectInterface) {
            return $report;
        }
        $subject = $this->processorInterface->rowSubject($taskRunFile->getRealPath());

        return $subject === '' ? $report : ($report ?? new FileReport(''))->withSubject($subject);
    }

    /**
     * Converge the job_files row of a file resolved without a TaskRunFile, through the id-keyed
     * buffer when the file is already tracked and by path otherwise. A caller that knows the
     * file's row passes it.
     */
    private function persistUnbuilt(string $file, ItemResolution $resolution, FileReport $report, int $mediaFileId = 0): void
    {
        $reportJson = $report->toJson();
        $this->unitTracker()->settle($file, match (true) {
            $resolution === ItemResolution::Failed => TaskMonitorTab::Failed,
            $this->leftLane($report) === 'blocked' => TaskMonitorTab::Blocked,
            default                                => TaskMonitorTab::Skipped,
        });
        if ($resolution === ItemResolution::Skipped && $this->leftLane($report) === 'blocked') {
            $this->processState->recordBlocked(true);
        }
        if ($mediaFileId < 1) {
            $mediaFileId = RowCast::int($this->scopeIdentityMap()[$file]['media_file_id'] ?? null);
        }
        if ($mediaFileId > 0) {
            $this->deferredResolutionBuffer->add(new DeferredResolution(
                $mediaFileId,
                $resolution->value,
                false,
                '',
                null,
                $reportJson,
                lane: $this->leftLane($report),
                reason: $report->summary,
            ));
            return;
        }

        if ($this->jobId > 0) {
            $this->taskJobLifecycleRepository
                ->updateJobFileStatusByPath($this->jobId, $file, $resolution->value, $reportJson)
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /** Records an unreached file without constructing its processing model. */
    private function skipNotReached(string $file): void
    {
        $this->logger->verbose(['Skipped, run time limit: ' . $file]);
        $this->deadline->markRunLimitApplied();
        $this->groupTracker->markGroupFileDoneByPath($file);
        $this->processState->incrementTotalSkipped();
        $this->processState->incrementTotalSkippedRunTimeLimit();
        $this->persistUnbuilt($file, ItemResolution::Skipped, FileReport::summary(FileReport::REASON_RUN_TIME_LIMIT));
    }

    /**
     * The identity row of one of the run's files. A file an earlier item of the run consumed is
     * gone from disk, and it keeps the row it had rather than being registered again. A file whose
     * folder an earlier item moved keeps its row too, which the move took to the new folder or,
     * when the library already held a title there, left at the old one, so its result is written
     * on the row the run listed.
     *
     * @return array<string, mixed>|null
     */
    private function identityRowOf(string $file, string $titlePath): ?array
    {
        $current = $this->currentPathOf($file);
        if ($current !== $file) {
            return $this->liveFileRegistrar->lastKnown($current) ?? $this->liveFileRegistrar->lastKnown($file);
        }

        $phpPath = WindowsLongPath::forPhp($file);
        if (file_exists($phpPath) || is_link($phpPath)) {
            return $this->resolveIdentityRow($file, $titlePath);
        }

        return $this->liveFileRegistrar->lastKnown($file);
    }

    /**
     * Per-file identity resolution behind the lazy resolver closure: served from the
     * prefetched scope map when that covers the path, and from the per-file lookup and
     * registration otherwise.
     *
     * A file registered here was untracked when discovery seeded runtime.job_files, so its
     * row carries media_file_id 0 until it is rebound. Every status write keys on the id.
     *
     * @return array<string, mixed>|null
     */
    private function resolveIdentityRow(string $file, string $titlePath): ?array
    {
        $map = $this->scopeIdentityMap();
        if ($map !== null && isset($map[$file])) {
            return $map[$file];
        }

        return $this->liveFileRegistrar->register(
            $file,
            $titlePath,
            function (int $mediaFileId) use ($file): void {
                if ($this->jobId > 0) {
                    $this->taskJobLifecycleRepository
                        ->rebindJobFileByPath($this->jobId, $file, $mediaFileId)
                        ->log($this->resultHandler, __METHOD__);
                }
                if (!$this->runOptions->isDryRun()) {
                    $this->subtitleCheckFollower?->inputRegistered($mediaFileId, $this->runOptions->getTriggerSource());
                }
            },
        );
    }

    /**
     * The run's lazily loaded scope identity map, or null when prefetching does not apply:
     * no directory scope, a scope too large, or a failed load. In each case the per-file
     * fallback carries the run.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function scopeIdentityMap(): ?array
    {
        if (!$this->scopeIdentityMapLoaded) {
            $this->scopeIdentityMapLoaded = true;
            $perfMark = PerfTrace::mark();
            $this->scopeIdentityMap = $this->loadScopeIdentityMap();
            PerfTrace::add('identity_prefetch', $perfMark);
        }

        return $this->scopeIdentityMap;
    }

    /** @return array<string, array<string, mixed>>|null */
    private function loadScopeIdentityMap(): ?array
    {
        // A task that writes no files, such as a Find task, looks each file up on its own. The
        // map cost it more than it saved: on a 95,244-file library Find Mixed Release Groups took
        // a 232.7 MB heap and 28.7 to 33.3 s with it, and 138.3 MB and 26.4 to 26.9 s without.
        if ($this->task !== null && !$this->task->writesFiles) {
            $this->logger->debug('Identity prefetch is skipped because the task writes no files.', LogCategory::forClass(self::class));

            return null;
        }

        // A run that works a page at a time reads the rows of the page's own listed files, so the
        // map needs no ceiling, and a file the run listed with no row is looked up on its own.
        if ($this->pageIds !== null) {
            $mapResult = $this->mediaFileScopeRepository
                ->findLiveFilesByIds(array_values($this->pageIds))
                ->log($this->resultHandler, __METHOD__);

            return $mapResult->isFailure() ? null : $mapResult->getValue();
        }

        $directories = $this->runOptions->getDirectories();
        if ($directories === []) {
            return null;
        }

        // Bound the memory cost before loading anything: an oversized scope, such as a
        // whole-library run, keeps the per-file lookup instead.
        $total = 0;
        foreach ($directories as $directory) {
            $countResult = $this->mediaFileScopeRepository
                ->countLiveFilesByPathPrefix((string) $directory)
                ->log($this->resultHandler, __METHOD__);
            if ($countResult->isFailure()) {
                return null;
            }
            $total += $countResult->getValue();
            if ($total > SettingsRegistry::TASK_IDENTITY_PREFETCH_MAX_ROWS) {
                $this->logger->debug(sprintf(
                    'Identity prefetch is skipped because the scope holds over %s rows.',
                    CountFormatter::format(SettingsRegistry::TASK_IDENTITY_PREFETCH_MAX_ROWS),
                ), LogCategory::forClass(self::class));
                return null;
            }
        }

        $map = [];
        foreach ($directories as $directory) {
            $mapResult = $this->mediaFileScopeRepository
                ->findLiveFilesByPathPrefix((string) $directory)
                ->log($this->resultHandler, __METHOD__);
            if ($mapResult->isFailure()) {
                return null;
            }
            $map += $mapResult->getValue();
        }

        return $map;
    }

    /**
     * Count one item's authoritative outcome exactly once and persist it: the execution
     * resolution of evaluated, skipped or failed, its orthogonal effect counters of changed,
     * matched and would_change, the per-file run-history row, the live job_files.status and
     * the Mercure emit.
     *
     * `job_files.status` carries the resolution value alone, and effects are counted
     * separately. A skip is never persisted to the durable task_processed_files memory,
     * because a skip is re-evaluated on the next run, so only an evaluated or failed
     * resolution writes run history.
     */
    private function countAndPersistOutcome(TaskRunFile $taskRunFile, ProcessOutcome $outcome): void
    {
        // Capture the original media_file_id before any mutation from processItem(), such as
        // convert-to-mp4 replacing the file, so the job_files seed row and the Mercure event
        // key on the input identity.
        $runHistoryEntry = $this->runHistoryIds[spl_object_id($taskRunFile)] ?? null;
        $originalMediaFileId = $runHistoryEntry['inputId'] ?? $taskRunFile->getMediaFileId();
        if ($originalMediaFileId !== null && $taskRunFile->getItemDataValue(OutputFileReconciler::TAKEN_BACK_ITEM) !== null) {
            // The run listed a file that came back by its path, because it had no record then.
            $this->taskJobLifecycleRepository
                ->rebindJobFileByPath($this->jobId, $this->originalPathOf($taskRunFile), $originalMediaFileId)
                ->log($this->resultHandler, __METHOD__);
        }
        if ($outcome->isStaged()) {
            $outcome = $this->stagedOutputHolder->hold(
                $outcome,
                $taskRunFile->getRealPath(),
                $originalMediaFileId,
                $this->jobId,
                $this->taskRunHistory->currentTaskKey(),
            );
        } elseif ($outcome->changed && $this->stagedOutputHolder->mayReplace($this->taskRunHistory->currentTaskKey())) {
            // A run replaces the task's waiting row at this file's path whose original another
            // program changed, as a rerun replaces the rows it names.
            $outcome = $this->stagedOutputHolder->replacedByInstall($outcome, $originalMediaFileId, $this->taskRunHistory->currentTaskKey(), $this->originalPathOf($taskRunFile));
        }
        $status = $outcome->resolution->value;
        $reportJson = $this->withRowSubject($taskRunFile, $outcome->report)?->toJson();
        $this->unitTracker()->settle($this->originalPathOf($taskRunFile), $this->tabOf($outcome), $outcome->report);

        // Count the resolution exactly once.
        match ($outcome->resolution) {
            ItemResolution::Evaluated => $this->processState->incrementTotalEvaluated(),
            ItemResolution::Skipped   => $this->processState->incrementTotalSkipped(),
            ItemResolution::Failed    => $this->processState->incrementTotalFailed($outcome->report instanceof FileReport && $outcome->report->forConnection),
        };

        // The rows the monitor lists under Blocked are counted apart, so the run's closing
        // sentence names the same numbers as the monitor's tabs.
        if ($this->laneOf($outcome) === 'blocked') {
            $this->processState->recordBlocked($outcome->isSkipped());
        }

        // A deferral is a skip the run was denied, so it is counted on top of the skip above
        // rather than instead of it, and the triple still sums to the total. Without this
        // subset, a run that got at nothing because every file was mid-write is
        // arithmetically identical to one whose filter matched nothing.
        if ($outcome->isDeferred()) {
            $this->processState->incrementTotalDeferred($outcome->deferredCause, $outcome->deferredConnectionType, $this->originalPathOf($taskRunFile));
        }

        // The other named skip subset, counted on top of the skip for the same reason. A
        // run that was allowed to write none of its files reads as a filter that matched
        // nothing without it.
        if ($outcome->isSkippedReadOnly()) {
            $this->processState->incrementTotalSkippedReadOnly($outcome->report->summary ?? '');
        }

        if ($outcome->isSkipped() && $outcome->protectedBy !== null) {
            $this->processState->recordProtected($outcome->protectedBy);
        }

        // The run's own line says whose output its files wait for, because a person who chose Always
        // Wait would otherwise read only that a later task skipped them.
        if ($outcome->isSkipped() && $originalMediaFileId !== null
            && ($outcome->report?->code === FileReport::CODE_STAGED_BY_OTHER_TASK || $outcome->report?->summary === FileReport::REASON_STAGED)) {
            $this->processState->recordWaitingInStagedFiles($this->stagingSkipSet()->waitingFor($originalMediaFileId) ?? '');
        }

        // A file the run limit stopped counts with the files it left unreached, because the run did
        // not go through it.
        if ($outcome->resolution === ItemResolution::Skipped
            && in_array($outcome->report?->summary, [FileReport::REASON_RUN_TIME_LIMIT, FileReport::REASON_RUN_TIME_LIMIT_STOPPED], true)) {
            $this->processState->incrementTotalSkippedRunTimeLimit();
        }

        // Count the orthogonal effects (subsets of evaluated).
        if ($outcome->changed) {
            $this->processState->incrementTotalChanged();
        }

        $brokenHardLinkBytes = $taskRunFile->getBrokenHardLinkBytes();
        if ($brokenHardLinkBytes !== null) {
            $this->processState->recordBrokenHardLink($brokenHardLinkBytes);
        }
        if ($outcome->matched) {
            $this->processState->incrementTotalMatched();
        }
        if ($outcome->wouldChange) {
            $this->processState->incrementTotalWouldChange();
        }
        if ($this->tabOf($outcome) === TaskMonitorTab::Staged) {
            $this->processState->incrementTotalStaged();
        }
        if ($outcome->needsUpdate) {
            $this->processState->setCurrentTitleNeedsUpdate(true);
        }

        // A processed file ticks progress. A skip settles in moments, and the next file's
        // tick reports it, but it still hands the tally on, because a stop that ends the worker
        // writes only the tally it was handed, and a run whose every file is skipped would
        // otherwise end canceled with no file counted.
        if (!$outcome->isSkipped()) {
            $this->emitFileProgress();
        } else {
            $this->handTally();
        }

        // Inconsequential outcomes go through the DeferredResolutionBuffer. A skip, or an
        // evaluated no-op with no trash, is written to its final job_files status as the file
        // ends, in a light write of its own, and its live status message is sent with those of
        // a hundred files or so rather than one by one. It requires a real media_file_id to
        // key the row on; without one there is nothing to persist or emit, so __file_log is
        // left for the inline fold.
        if ($this->isDeferrable($outcome, $taskRunFile)
            && $originalMediaFileId !== null && $originalMediaFileId >= 1) {
            $writeHistory = $outcome->isEvaluated() && $this->keepsRunHistory($outcome);
            $fileLog = '';
            if ($writeHistory) {
                // Move the per-file log text into the buffer entry and clear it off the
                // TaskRunFile, so foldUnpersistedFileLog() does not fold it twice and the item
                // stays collectable. A status-only entry leaves __file_log in place, so the
                // fold keeps dry-run and skip output visible in the stitched job log.
                /** @var string|null $rawLog */
                $rawLog = $taskRunFile->getItemDataValue('__file_log');
                $fileLog = $rawLog ?? '';
                $taskRunFile->setItemDataValue('__file_log', '');
            }
            $this->deferredResolutionBuffer->add(new DeferredResolution(
                $originalMediaFileId,
                $status,
                $writeHistory,
                $fileLog,
                $outcome->isEvaluated() ? $outcome->matched : null,
                $reportJson,
                lane: $this->laneOf($outcome),
                reason: self::laneReason($outcome),
                effect: JobFileEffect::fromOutcome($outcome)?->value,
            ));
            return;
        }

        // Consequential outcomes are written immediately. A skip is transient and is never
        // persisted to run history or task_processed_files. Neither is a staged output, whose
        // processed row Accept or Reject writes.
        $historyId = false;
        if (!$outcome->isSkipped() && !$outcome->isStaged() && $this->keepsRunHistory($outcome)) {
            $historyResult = $this->taskRunHistory->add(
                $taskRunFile,
                $status,
                $runHistoryEntry['outputId'] ?? null,
                $runHistoryEntry['inputId'] ?? null,
                $outcome->changed,
                $outcome->isEvaluated() ? $outcome->matched : null,
                $reportJson,
                $this->outputIsProcessed,
                // One durable media_file_events row per metadata fact, the non-file evidence for
                // accepted changes, including those before a failure. A fact is per change rather
                // than per file, so two tags on one title are two rows, and File History shows
                // both long after the job row is pruned.
                $outcome->metadataChanges,
            );
            if ($historyResult->isFailure()) {
                $this->logger->warning('Failed to persist run history: ' . $historyResult->getMessage(), LogCategory::forClass(self::class));
            }
            $historyId = $historyResult->isSuccess() ? $historyResult->getValue() : false;
            $this->persistFileLog($taskRunFile, $historyId);
        }

        // Keep the monitor's job_files.status current and emit the resolution, so an open
        // monitor converges even during a dry run. A successful history write above has
        // already set job_files.status to this value, so the explicit UPDATE would be a
        // redundant second write and is kept only as the backstop for the history-skipped
        // and history-failed paths.
        if ($historyId === false) {
            $this->updateStatusInJobFiles(
                $originalMediaFileId,
                $this->originalPathOf($taskRunFile),
                $status,
                $outcome->isEvaluated() ? $outcome->matched : null,
                JobFileEffect::fromOutcome($outcome),
                $reportJson,
            );
        }
        $this->emitFileUpdated($taskRunFile, $historyId, $status, $originalMediaFileId, $this->laneOf($outcome), self::laneReason($outcome));
    }

    /**
     * Whether a file's result goes to run history and the `task_processed_files` memory. A dry
     * run keeps none, and neither does a run that only reports, of a task that changes files on
     * other runs, so Skip Processed Files never hides a reported file from a run that changes it.
     */
    /**
     * Whether the task does nothing after its batch, so the batch can hand its finished files to
     * the run before it ends.
     */
    private function processorHasNoAfterBatch(): bool
    {
        if (!$this->processorInterface instanceof AbstractBatchProcessor) {
            return false;
        }

        return (new \ReflectionMethod($this->processorInterface, 'afterBatch'))->getDeclaringClass()->getName() === AbstractBatchProcessor::class;
    }

    /**
     * Writes what the batch's finished files came to: their outputs, their results and rows, their
     * placed files and followed checks, the table rows an open page patches, and their titles'
     * completion. A batch settles its files once it ends, and a batch of every file also settles
     * each few hundred it finished while it works.
     *
     * @param list<TaskRunFile> $taskRunFiles
     * @param array<int, true> $takenAway The items that moved away from the batch.
     * @param array<int, true> $reconciled The items whose outputs the item reconciler wrote.
     * @param MediaMutationFact[] $mutationFacts The facts the item reconciler gathered, which this empties.
     * @param int[] $mediaFileIdsToRepopulate The IDs the item reconciler gathered, which this empties.
     */
    private function settleItems(array $taskRunFiles, BatchContext $batchContext, array $takenAway, array $reconciled, array &$mutationFacts, array &$mediaFileIdsToRepopulate): void
    {
        // An item taken away is no item of this batch any more. The batch that works on the file at
        // its new place counts it and writes its result.
        foreach ($taskRunFiles as $key => $taskRunFile) {
            if (isset($takenAway[spl_object_id($taskRunFile)])) {
                $this->foldUnpersistedFileLog($taskRunFile);
                unset($taskRunFiles[$key]);
            }
        }
        // An item the run was stopped before it reached gets no result and no row, so the sweep at
        // the run's end records it as not reached before the run was canceled. It still counts as
        // done in its title and season, so a title the batch changed is told about as it would be
        // had the run reached the item and found nothing to do.
        $notReached = [];
        foreach ($taskRunFiles as $key => $taskRunFile) {
            if ($batchContext->isNotReached($taskRunFile)) {
                // A file a Stop ended while it was in work logged why.
                $this->foldUnpersistedFileLog($taskRunFile);
                $notReached[] = $taskRunFile;
                unset($taskRunFiles[$key]);
            }
        }

        // An output FileInstaller held for Staged Files becomes a staged outcome before the
        // reconciler reads it, so nothing treats a held output as installed.
        foreach ($taskRunFiles as $taskRunFile) {
            $settled = $this->stagedOutputHolder->settle($taskRunFile, $batchContext->getOutcome($taskRunFile));
            if ($settled !== null) {
                $batchContext->setOutcome($taskRunFile, $settled);
            }
            $outcome = $batchContext->getOutcome($taskRunFile);
            if ($this->lostDolbyVisionRecords?->take($taskRunFile->getRealPath()) === true && $outcome !== null) {
                $batchContext->setOutcome($taskRunFile, LostDolbyVisionReport::annotate($outcome));
            }
        }

        // Post-batch sync: apply each item's output-file fate and lineage, whether Replace,
        // Move, Trash or Add, update the run-history id map, then repopulate mediainfo. It
        // is owned by OutputFileReconciler so identity transitions stay consistent across
        // tasks, and it emits one typed mutation fact per durable change, which is the only
        // source of browser row mutations.
        $perfMark = PerfTrace::mark();
        $repopulate = [...$mediaFileIdsToRepopulate, ...$this->outputFileReconciler->reconcile(
            array_values(array_filter($taskRunFiles, static fn(TaskRunFile $taskRunFile): bool => !isset($reconciled[spl_object_id($taskRunFile)]))),
            $batchContext,
            $this->runHistoryIds,
            $mutationFacts,
        )];
        PerfTrace::add('reconcile', $perfMark);
        // The facts and IDs the item reconciler gathered belong to the files settled here, and
        // a later call gathers its own.
        $facts = $mutationFacts;
        $mutationFacts = [];
        $mediaFileIdsToRepopulate = [];
        $this->recordPlacedFiles($facts, $taskRunFiles, $batchContext);
        // A file the batch moved to the trash with another, such as a video's NFO file, has no
        // output of its own, so it is recorded now that the files it went with are, rather than
        // left for Record Trash Moves, which tells of a run that ended before it recorded it.
        $this->trashedWithMoves?->recordMovedHere();
        $this->followSubtitleChecks($facts, $taskRunFiles);

        if ($this->processorInterface instanceof AcceptStagedOutput) {
            foreach ($facts as $fact) {
                if ($fact->sourceMediaFileId !== null && $fact->newMediaFileIds !== []) {
                    $this->taskJobLifecycleRepository->updateJobFileOutputs(
                        $this->jobId,
                        $fact->sourceMediaFileId,
                        array_values($fact->newMediaFileIds),
                    )->log($this->resultHandler, __METHOD__);
                }
            }
        }

        $perfMark = PerfTrace::mark();
        $this->applyDeferredStateUpdates($taskRunFiles);
        PerfTrace::add('persist_outcomes', $perfMark);

        $perfMark = PerfTrace::mark();
        $this->outputFileReconciler->repopulateMediaInfo($repopulate);
        PerfTrace::add('reconcile', $perfMark);
        $this->followSubtitleTracks($facts, $taskRunFiles);

        // Publish browser row mutations for this batch's durable changes immediately, so an
        // open Media Table reflects each replace, rename, move, trash and split as it
        // happens rather than at the end of the run. Presence gating and add-remove-many
        // chunking live inside the dispatcher's publisher.
        $perfMark = PerfTrace::mark();
        $this->rowMutationDispatcher->dispatch($this->jobId, $facts);
        PerfTrace::add('row_mutations', $perfMark);

        // The same facts become this batch's `file.changed` notifications, written as
        // deliveries now so a long run's receivers hear of each file as the run goes.
        $this->fileChangeNotifier->notify($this->jobId, $facts);

        // Mark every processed item done in its groups now that its final state, needsUpdate
        // included, is established. Group-completion callbacks such as a Sonarr or Radarr
        // rescan fire inside markGroupFileDone as soon as a group's count is reached.
        $perfMark = PerfTrace::mark();
        foreach ($taskRunFiles as $taskRunFile) {
            $this->groupTracker->markGroupFileDone(
                $taskRunFile,
                $this->itemNeedsRescan($taskRunFile),
                array_values($this->currentBatchContext?->getOutcome($taskRunFile)->outputs ?? []),
            );
        }
        foreach ($notReached as $taskRunFile) {
            $this->groupTracker->markGroupFileDone($taskRunFile, false, []);
        }
        PerfTrace::add('group_done', $perfMark);
    }

    /**
     * Records each new file this batch placed as Tabularr's own write, and each split on its
     * original as the files it made.
     *
     * A file a task placed, such as an upload, a copy, or a part of a split, was written a moment
     * ago, so without the record a task that follows within the hot window reads it as possibly
     * still being written and skips it. A split keeps no run history of its own, because no one
     * file replaced its original, so its event is the only durable record of the parts, which a
     * Restore of the original finds. A dry run places nothing and so writes neither.
     *
     * @param MediaMutationFact[] $mutationFacts
     * @param TaskRunFile[] $taskRunFiles
     */
    private function recordPlacedFiles(array $mutationFacts, array $taskRunFiles, BatchContext $batchContext): void
    {
        if ($this->runOptions->isDryRun()) {
            return;
        }
        $summaries = [];
        foreach ($taskRunFiles as $taskRunFile) {
            $inputId = $this->runHistoryIds[spl_object_id($taskRunFile)]['inputId'] ?? null;
            if ($inputId !== null) {
                $summaries[$inputId] = $batchContext->getOutcome($taskRunFile)?->report->summary ?? '';
            }
        }
        foreach ($mutationFacts as $fact) {
            if (!in_array($fact->kind, [MediaMutationKind::SplitIntoIndependent, MediaMutationKind::IndependentAdded, MediaMutationKind::SidecarAdded], true)) {
                continue;
            }
            $madeFrom = $fact->kind === MediaMutationKind::SplitIntoIndependent ? $fact->sourceMediaFileId : $fact->madeFromMediaFileId;
            foreach ($fact->newMediaFileIds as $newId) {
                $this->taskRunHistory->recordPlaced($newId, $madeFrom);
            }
            if ($fact->kind === MediaMutationKind::SplitIntoIndependent && $fact->sourceMediaFileId !== null) {
                $this->taskRunHistory->recordSplit(
                    $fact->sourceMediaFileId,
                    array_values($fact->newMediaFileIds),
                    $summaries[$fact->sourceMediaFileId] ?? '',
                    $fact->subtitleIds,
                    $fact->subtitlePartIds,
                );
            }
        }
    }

    /**
     * Carries or drops the subtitle checks of the files this batch changed, where the task
     * wrote them, so a scan that finds the files later sees the checks already carried. A dry
     * run changes no file and so follows nothing.
     *
     * @param MediaMutationFact[] $mutationFacts
     * @param TaskRunFile[] $taskRunFiles
     */
    private function followSubtitleChecks(array $mutationFacts, array $taskRunFiles): void
    {
        if ($this->subtitleCheckFollower === null || $mutationFacts === [] || $this->runOptions->isDryRun()) {
            return;
        }
        $madeBy = [];
        foreach ($taskRunFiles as $taskRunFile) {
            $inputId = $this->runHistoryIds[spl_object_id($taskRunFile)]['inputId'] ?? null;
            $maker = $taskRunFile->getItemDataValue(TaskSubtitleCheckFollower::MADE_BY_ITEM_KEY);
            if ($inputId !== null && is_string($maker) && $maker !== '') {
                $madeBy[$inputId] = $maker;
            }
        }
        $this->subtitleCheckFollower->follow($this->processorInterface::class, array_values($mutationFacts), $madeBy);
    }

    /**
     * Carries the rows of the subtitle tracks inside the videos this batch replaced, now that
     * their new MediaInfo is read, with what each run recorded about its video's tracks. A dry
     * run changes no file and so follows nothing.
     *
     * @param MediaMutationFact[] $mutationFacts
     * @param TaskRunFile[] $taskRunFiles
     */
    private function followSubtitleTracks(array $mutationFacts, array $taskRunFiles): void
    {
        if ($this->subtitleTrackFollower === null || $mutationFacts === [] || $this->runOptions->isDryRun()) {
            return;
        }
        $trackFacts = [];
        $madeBy = [];
        foreach ($taskRunFiles as $taskRunFile) {
            $inputId = $this->runHistoryIds[spl_object_id($taskRunFile)]['inputId'] ?? null;
            if ($inputId === null) {
                continue;
            }
            $recorded = $taskRunFile->getItemDataValue(EmbeddedTrackFacts::ITEM_DATA_KEY);
            if ($recorded instanceof EmbeddedTrackFacts) {
                $trackFacts[$inputId] = $recorded;
            }
            $maker = $taskRunFile->getItemDataValue(TaskSubtitleCheckFollower::MADE_BY_ITEM_KEY);
            if (is_string($maker) && $maker !== '') {
                $madeBy[$inputId] = $maker;
            }
        }
        $this->subtitleTrackFollower->follow($this->processorInterface::class, array_values($mutationFacts), $trackFacts, $madeBy);
    }

    private function keepsRunHistory(ProcessOutcome $outcome): bool
    {
        return $outcome->writeRunHistory
            && !$this->runOptions->isDryRun()
            && !($this->processorInterface instanceof HasReportMode && $this->processorInterface->runOnlyReports());
    }

    /**
     * Whether an outcome is inconsequential and may be deferred to the batched buffer. The
     * classification rule lives in the pure {@see DeferredOutcomeClassifier}, and this only
     * supplies the item's trash-file state.
     */
    private function isDeferrable(ProcessOutcome $outcome, TaskRunFile $taskRunFile): bool
    {
        return DeferredOutcomeClassifier::isDeferrable($outcome, $this->hasTrashFiles($taskRunFile));
    }

    /** Whether the item recorded any trash files during processing, meaning work happened. */
    private function hasTrashFiles(TaskRunFile $taskRunFile): bool
    {
        $trash = $taskRunFile->getItemDataValue('__trash_files');

        return is_array($trash) && $trash !== [];
    }

    /**
     * Write the per-file log buffer, stored on the TaskRunFile by AbstractBatchProcessor, to
     * the task_logs database, linked to the just-inserted runtime.job_files row.
     *
     * On a successful write it drops a {@see FileLogMarker} into the job-level log at the
     * current position, which is chronologically correct because this runs during the
     * post-batch applyDeferredStateUpdates pass, before the run's footer. It then clears the
     * buffered per-file text off the TaskRunFile so the text is neither written twice nor
     * folded in again. When the write fails or no job_files row exists, the buffer is left
     * in place and {@see foldUnpersistedFileLog()} preserves it in the job log.
     */
    private function persistFileLog(TaskRunFile $taskRunFile, int|false $historyId): void
    {
        if ($historyId === false || $historyId < 1) {
            return;
        }

        /** @var string|null $rawLog */
        $rawLog = $taskRunFile->getItemDataValue('__file_log');
        $fileLog = $rawLog ?? '';
        if (trim($fileLog) === '') {
            return;
        }

        $writeResult = $this->taskLogRepository->writeFileLog(
            $historyId,
            $this->jobId > 0 ? $this->jobId : null,
            $taskRunFile->getMediaFileId(),
            $fileLog,
        )->log($this->resultHandler, __METHOD__);
        if ($writeResult->isFailure()) {
            return;
        }

        $this->taskLogCapture->appendJobLogLine(FileLogMarker::line($historyId));
        $taskRunFile->setItemDataValue('__file_log', '');
    }

    /** The run's units, or a tracker that does nothing for a run built without them. */
    private function unitTracker(): ReportUnitTracker
    {
        return $this->unitTracker ??= ReportUnitTracker::none();
    }

    /** What the row lane shows for an outcome, a file the task could not work on apart from one that needed nothing. */
    private function laneOf(ProcessOutcome $outcome): string
    {
        $lane = $outcome->lane();
        if ($lane !== 'unchanged') {
            return $lane;
        }

        return $outcome->isSkippedReadOnly() ? 'blocked' : $this->leftLane($outcome->report);
    }

    private function leftLane(?FileReport $report): string
    {
        return $report !== null && BlockedReasons::contain($this->processorInterface::class, $report->summary) ? 'blocked' : 'unchanged';
    }

    /**
     * The task monitor tab a file with this outcome lands in, as the run's file list reads its
     * state, its deferral and its reason, which its unit's row counts it under.
     */
    private function tabOf(ProcessOutcome $outcome): TaskMonitorTab
    {
        if ($outcome->isFailed()) {
            return TaskMonitorTab::Failed;
        }
        if ($outcome->isDeferred()) {
            return TaskMonitorTab::Deferred;
        }
        $blocked = $this->laneOf($outcome) === 'blocked';
        if ($outcome->isSkipped()) {
            return $blocked ? TaskMonitorTab::Blocked : TaskMonitorTab::Skipped;
        }

        return match (JobFileState::fromResult($outcome->resolution->value, JobFileEffect::fromOutcome($outcome), $outcome->matched)) {
            JobFileState::Staged  => TaskMonitorTab::Staged,
            JobFileState::Changed => TaskMonitorTab::Changed,
            default               => $blocked ? TaskMonitorTab::Blocked : TaskMonitorTab::Unchanged,
        };
    }

    /** What the row says the run did to the file: the reason of a deferral, else the report's own sentence. */
    private static function laneReason(ProcessOutcome $outcome): string
    {
        return $outcome->deferredReason !== '' ? $outcome->deferredReason : $outcome->report->summary ?? '';
    }

    /**
     * Fire the file-update emitter so the task monitor can swap a single row through Mercure
     * instead of redrawing the whole table.
     */
    private function emitFileUpdated(TaskRunFile $taskRunFile, int|false $historyId, string $status, ?int $originalMediaFileId = null, string $lane = 'unchanged', string $reason = ''): void
    {
        // Use the original media_file_id, captured before processItem mutated the TaskRunFile,
        // so the Mercure event's media_file_id matches the runtime.job_files seed row. The
        // emitter needs no historyId, so it fires whether or not a history row was written.
        $mediaFileId = $originalMediaFileId ?? $taskRunFile->getMediaFileId();
        if ($mediaFileId === null) {
            $this->logger->debug('Update is skipped because there is no mediaFileId.', LogCategory::forClass(self::class));
            return;
        }
        $this->logger->debug(sprintf('historyId=%s status=%s mediaFileId=%d', var_export($historyId, true), $status, $mediaFileId), LogCategory::forClass(self::class));
        try {
            $this->progressListener->onFileStatusChanged($status, $mediaFileId, $lane, $reason);
        } catch (\Throwable $e) {
            $this->logger->warning('exception: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Update the job_files.status row for the given task-run file, so the task monitor reads
     * authoritative state from one place. A file with no identity, such as an import's source
     * outside every library, was listed by its path, so its row is found by that path.
     */
    private function updateStatusInJobFiles(?int $mediaFileId, string $path, string $status, ?bool $matched = null, ?JobFileEffect $effect = null, ?string $reportJson = null): void
    {
        if ($this->jobId < 1) {
            return;
        }
        $result = $mediaFileId === null || $mediaFileId < 1
            ? $this->taskJobLifecycleRepository->updateJobFileStatusByPath($this->jobId, $path, $status, $reportJson, $matched, $effect)
            : $this->taskJobLifecycleRepository->updateJobFileStatus($this->jobId, $mediaFileId, $status, $matched, $effect, $reportJson);
        if ($result->isFailure()) {
            $this->logger->warning('Failed to update job_files status: ' . $result->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Count and persist each processed item's authoritative outcome exactly once, after
     * processBatch() has established it. An item that passed the pre-checks and was skipped
     * during processBatch, by shouldProcessItem returning false, carries a Skipped
     * resolution and is handled the same way. An item skipped by a pre-check never reaches
     * here, because the pre-batch skip loop counted it.
     *
     * @param TaskRunFile[] $taskRunFiles
     */
    private function applyDeferredStateUpdates(array $taskRunFiles): void
    {
        /** @var TaskRunFile $taskRunFile */
        foreach ($taskRunFiles as $taskRunFile) {
            $outcome = $this->currentBatchContext?->getOutcome($taskRunFile)
                ?? ProcessOutcome::evaluated();

            $this->countAndPersistOutcome($taskRunFile, $outcome);

            // Any per-file output persistFileLog did not store is folded into the job log
            // here so it is not lost. A dry run, a skip and a failed write all leave
            // __file_log in place.
            $this->foldUnpersistedFileLog($taskRunFile);
        }
    }

    /**
     * Append a TaskRunFile's still-buffered per-file log to the job-level log and clear it. It
     * fires only when persistFileLog() did not store, and so did not clear, the buffer, so
     * the text lands in the job log exactly once and dry-run and skipped-file output stay
     * visible in the stitched view. The lines already carry their level and timestamp
     * prefixes, so they are appended verbatim.
     */
    private function foldUnpersistedFileLog(TaskRunFile $taskRunFile): void
    {
        /** @var string|null $rawLog */
        $rawLog = $taskRunFile->getItemDataValue('__file_log');
        $fileLog = $rawLog ?? '';
        if (trim($fileLog) === '') {
            return;
        }

        $this->taskLogCapture->appendJobLogLine($fileLog);
        $taskRunFile->setItemDataValue('__file_log', '');
    }

    /**
     * Whether the item's final disposition asks for a Servarr rescan, read from the current
     * batch context's outcome. False when no outcome is recorded.
     */
    private function itemNeedsRescan(TaskRunFile $taskRunFile): bool
    {
        return $this->currentBatchContext?->getOutcome($taskRunFile)->needsUpdate ?? false;
    }

    /** The path the run listed the item under, before processItem() moved or replaced it. */
    private function originalPathOf(TaskRunFile $taskRunFile): string
    {
        $original = $taskRunFile->getItemDataValue('__originalPath');

        return is_string($original) && $original !== '' ? $original : $taskRunFile->getRealPath();
    }

    /** Where the file at `$path` is now, when an earlier item of this run moved it. */
    private function currentPathOf(string $path): string
    {
        if ($path === '' || !$this->processorInterface instanceof RelocatesSourcesInterface) {
            return $path;
        }

        return $this->processorInterface->relocatedSource($path) ?? $path;
    }

    /**
     * Whether another writer has, or is about to have, this file.
     *
     * It delegates to {@see FileUseInspector}, where the probe set and its cost order live,
     * so this method owns only the policy for the batch path.
     *
     * An `Unknown` verdict, from a probe whose source went dark such as an unreachable
     * Tdarr, does not skip the file. The local stat probes still answer for every file, so
     * withholding the whole library because one ancillary source is unreachable would trade
     * a small risk for a task that does nothing, and the write-time recheck in
     * {@see AbstractBatchProcessor::claimFileForMutation()} still guards the mutation. It is
     * reported once per run rather than once per file, so an outage is visible without
     * flooding the task log.
     *
     * @return FileUseVerdict|null The deciding check, or null when no check found a writer.
     */
    private function isFileBeingUsed(string $filePath): ?FileUseVerdict
    {
        $verdict = $this->fileUseInspector->inspect($filePath);

        if ($verdict->isInUse()) {
            $this->logger->closeProgress();
            // "Deferred" rather than "Skipping": a skip reads as a decision the task made
            // about a file it examined, when it never got to look and the file still needs
            // processing. The line also says the file will be retried.
            $this->logger->info(
                'Deferred: ' . $verdict->describe() . '.',
                LogCategory::forClass(self::class),
            );
            return $verdict;
        }

        if ($verdict->isUnknown() && !$this->fileUseUnknownReported) {
            $this->fileUseUnknownReported = true;
            $this->logger->warning(
                'File-in-use check is incomplete for this run: ' . $verdict->describe()
                . '. Processing continues on the remaining checks.',
                LogCategory::forClass(self::class),
            );
        }

        return null;
    }
}
