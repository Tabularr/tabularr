<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\NamedFilePages;
use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\WriterHandoverRegistry;
use App\Library\TitleTags\TitleTagTaskScope;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\ComparesPlannedFilesInterface;
use App\Tasks\Batch\Contracts\PlansAtRunStartInterface;
use App\Tasks\Batch\Contracts\ReadsItsPlanAtRunStartInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\StaleTargetResolver;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\TaskTargetExpander;
use App\Tasks\Execution\Support\WorkerBatchProgressListenerFactory;
use App\Tasks\Jobs\PlanEntriesInRows;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\PlanInterface;
use App\Tasks\Plans\PlanReadInPagesInterface;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Scripts\ScriptTaskLoader;

/**
 * Runs a user or batch task in-process under TaskWorkerService.
 *
 * It calls BatchProcessorFactory::create() directly. Live batch signals, covering
 * discovery, per-file progress and per-row status, are delivered through an explicit
 * WorkerBatchProgressListener built per run.
 *
 * Post-task finalization, covering the mediainfo populate, the Servarr sync and the row
 * events, is delegated to BatchTaskFinalizer.
 */
final class BatchTaskAdapter implements ExecutableTask
{
    public function __construct(
        private readonly CliTaskCatalog                     $cliTaskCatalog,
        private readonly ScriptTaskLoader                   $scriptTaskLoader,
        private readonly BatchProcessorFactory              $batchProcessorFactory,
        private readonly RunOptions                         $runOptions,
        private readonly BatchTaskFinalizer                 $batchTaskFinalizer,
        private readonly WorkerBatchProgressListenerFactory $workerProgressListenerFactory,
        private readonly TaskTargetExpander                 $targetPathResolver,
        private readonly StaleTargetResolver                $staleTargetResolver,
        private readonly TaskPlanRegistry                   $taskPlanRegistry,
        private readonly WriterHandoverRegistry             $writerHandoverRegistry,
        private readonly TaskOptionApplier                  $taskOptionApplier,
        private readonly JobSettingsRepository              $jobSettingsRepository,
        private readonly LoggerInterface                    $logger,
        private readonly ResultHandler                      $resultHandler,
        private readonly ?TitleTagTaskScope                 $titleTagTaskScope = null,
        private readonly ?LibraryChangeBroadcaster          $libraryChangeBroadcaster = null,
        private readonly ?TaskNeeds                         $taskNeeds = null,
        private readonly ?TaskFileHistoryRepository         $taskFileHistory = null,
        /** Where a run whose plan is read in pages reads its entries. Optional for the tests that build the adapter without it, and the container names it. */
        private readonly ?TaskJobRepository                 $jobs = null,
        /** Says whether the run read a Stop, so a stopped run leaves Process files unended. Optional for the tests that build the adapter without it. */
        private readonly ?TaskDeadline                      $deadline = null,
    ) {}

    /**
     * The run's named files read a page at a time through `$readPage`, which answers the page after
     * a cursor with its paths and the cursor of the next page, or null after the last. Each page is
     * taken through the steps a run of named paths takes over its list: a file that moved since is
     * named at its place now, its sidecars join it, and the run's title tags, when `$tags` names
     * them, keep the files of the titles they pick.
     *
     * @param \Closure(mixed): Result<mixed> $readPage
     * @param array{0: array<int|string, mixed>, 1: array<int|string, mixed>, 2: string}|null $tags
     */
    private function namedFilePages(\Closure $readPage, \App\Tasks\Execution\Models\TaskDefinition $definition, string $taskKey, ?array $tags, bool $resolves = true): NamedFilePages
    {
        $staleJobId = (int) trim((string) getenv('TASK_JOB_ID'));

        return new NamedFilePages(function (NamedFilePages $pages) use ($readPage, $definition, $taskKey, $tags, $resolves, $staleJobId): \Generator {
            $cursor = null;
            while (true) {
                $read = $readPage($cursor)->log($this->resultHandler, __METHOD__);
                if ($read->isFailure()) {
                    $pages->fail($read);

                    return;
                }
                $page = $read->getValue();
                $paths = is_array($page) ? Cast::toStringList($page['paths'] ?? []) : [];
                $next = is_array($page) ? ($page['next'] ?? null) : null;
                if ($resolves && $paths !== []) {
                    if ($definition->resolvesStaleTargets()) {
                        $paths = $this->staleTargetResolver->resolve($paths, $taskKey, $staleJobId, $definition->removesFiles());
                    }
                    $paths = $this->targetPathResolver->resolve($paths, $definition->resolvesSidecars(), $this->runOptions->getIncludeExtensions());
                }
                if ($tags !== null && $paths !== [] && $this->titleTagTaskScope !== null) {
                    $tagged = $this->titleTagTaskScope->resolve(array_values($paths), $tags[0], $tags[1], $tags[2])->log($this->resultHandler, __METHOD__);
                    if ($tagged->isFailure()) {
                        $pages->fail($tagged);

                        return;
                    }
                    $paths = $tagged->getValue()['paths'];
                }
                if ($paths !== []) {
                    yield array_values($paths);
                }
                if ($next === null) {
                    return;
                }
                $cursor = $next;
            }
        });
    }

    /**
     * The paths of a plan read in pages, as the run's named files, a page of entries at a time in the
     * order of their path. Each page takes the steps a whole plan's paths take: a file no longer at its
     * path is traded for the live file of the same identity, which the registry then finds the entry of,
     * the run's extensions and sidecars apply, and the run's title tags, when `$tags` names them, keep
     * the files of the titles they pick. A page the database does not give stops the run with the reason.
     *
     * @param array{0: array<int|string, mixed>, 1: array<int|string, mixed>, 2: string}|null $tags
     */
    private function planPages(\App\Tasks\Plans\PlanEntryIndex $index, object $processor, \App\Tasks\Execution\Models\TaskDefinition $definition, string $taskKey, int $jobId, ?array $tags = null): NamedFilePages
    {
        return new NamedFilePages(function (NamedFilePages $pages) use ($index, $processor, $definition, $taskKey, $jobId, $tags): \Generator {
            foreach ($index->pages() as $entries) {
                $paths = [];
                foreach ($entries as $entry) {
                    $path = $entry->targetPath();
                    $resolved = $definition->resolvesStaleTargets() && !($processor instanceof RelocatesSourcesInterface && $processor->relocatedSource($path) !== null)
                        ? ($this->staleTargetResolver->resolve([$path], $taskKey, $jobId, $definition->removesFiles())[0] ?? $path)
                        : $path;
                    if ($resolved !== $path) {
                        $this->taskPlanRegistry->alias($resolved, $entry);
                    }
                    $paths[] = $resolved;
                }
                if ($processor instanceof ComparesPlannedFilesInterface) {
                    $this->writerHandoverRegistry->admitPlannedFiles($paths);
                }
                $paths = $this->targetPathResolver->resolve($paths, $definition->resolvesSidecars(), $this->runOptions->getIncludeExtensions());
                if ($tags !== null && $paths !== [] && $this->titleTagTaskScope !== null) {
                    $tagged = $this->titleTagTaskScope->resolve(array_values($paths), $tags[0], $tags[1], $tags[2])->log($this->resultHandler, __METHOD__);
                    if ($tagged->isFailure()) {
                        $pages->fail($tagged);

                        return;
                    }
                    $paths = $tagged->getValue()['paths'];
                }
                if ($paths !== []) {
                    yield array_values($paths);
                }
            }
            if ($index->failed()) {
                $pages->fail(Result::databaseFailure('The plan of task #' . $jobId . ' could not be read, so the run stopped.')->withCategory(LogCategory::forClass(self::class)));
            }
        });
    }

    /** @return Result<null> */
    public function validate(TaskExecutionContext $context): Result
    {
        $runOptions = $context->getConfig();
        $hasTargetPaths = isset($runOptions['target_paths'])
            && is_array($runOptions['target_paths'])
            && array_values(array_filter(
                array_map(static fn(mixed $p): string => \App\Core\Utils\Cast::toString($p), $runOptions['target_paths']),
                static fn(string $p): bool => $p !== '',
            )) !== [];
        $runAll = (bool) ($runOptions['run_all'] ?? false);

        if (!$hasTargetPaths && !$runAll) {
            return Result::invalidArgumentFailure(
                NameMark::fromStars('This task needs a path. Add one under *Target Paths*.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<\App\Tasks\Execution\Models\TaskRunSummary|null> */
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $taskKey = $context->getTaskKey();
        $this->logger->debug('execute: task=' . $taskKey . ' jobId=' . $context->getJobId(), LogCategory::forClass(self::class));
        $runOptions = $context->getConfig();
        /** @var string[] $targetPaths */
        $targetPaths = isset($runOptions['target_paths']) && is_array($runOptions['target_paths'])
            ? array_map(static fn(mixed $p): string => \App\Core\Utils\Cast::toString($p), $runOptions['target_paths'])
            : [];

        $definition = $this->cliTaskCatalog->userTask($taskKey);
        if ($definition === null) {
            return Result::invalidArgumentFailure(
                'Task not found in user tasks: ' . $taskKey,
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, mixed> $defaults */
        $defaults = $definition->getDefaultOptions();

        // Apply the task's attribute defaults, then the merged per-run options, which are
        // the preset plus per-job overrides such as the Run Task panel's fields or an API
        // call's options. It goes through the same applier the CLI uses, because the
        // two front doors had already drifted once. Passing the full context config is safe
        // by construction: setScriptDefaults() ignores keys it does not know, such as
        // target_paths, sets run_all on the run, and TaskRunOptions is how a task-specific key like
        // embed-subtitles' subtitle_extensions reaches the task. The options are seeded there rather
        // than on Config deliberately, because that singleton outlives the job and these
        // options do not.
        // The task monitor compares each value the run used with the default it would have
        // had, which can change after the run, so the defaults are read before the run's own
        // options land and recorded once they are known to apply. A failed write costs the
        // monitor its sources and not the run.
        $defaultsInEffect = $this->taskOptionApplier->defaultsInEffect($defaults);

        $applied = $this->taskOptionApplier->apply($defaults, $runOptions);
        $this->resultHandler->log($applied, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        // File List Source's Automatic reads who started the run, which the job records, and the
        // banner says a retry or a real run kept the File List Source of the run it repeats. The
        // trigger source tells the subtitle file a Bazarr run registers as Bazarr's download.
        $this->runOptions->setStartedByPersonOrSchedule($context->startedByPersonOrSchedule());
        $this->runOptions->setStartedBySchedule($context->belongsToASchedule());
        $this->runOptions->setTriggerSource($context->getTriggerSource());
        $this->runOptions->setRetriedJobId($context->getRetryOfJobId());
        $this->runOptions->setReplacedStagedIds(TaskJob::replacedStagedIdsOf($context->getConfig()));
        $this->runOptions->setReadsDetailedMediaInfoFirst($context->readsDetailedMediaInfoFirst());
        $this->runOptions->setRealRunOfJobId($context->getRealRunOfJobId());

        if ($context->getJobId() > 0) {
            $this->jobSettingsRepository->record($context->getJobId(), $defaultsInEffect)
                ->log($this->resultHandler, __METHOD__);
        }

        $built = $this->scriptTaskLoader->instantiate($definition)->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            return $built;
        }
        $processorInterface = $built->getValue();
        if (!($processorInterface instanceof \App\Tasks\Batch\Contracts\ProcessorInterface)) {
            return Result::logicFailure(
                'Task class does not implement ProcessorInterface: ' . LogText::name($definition->getClassName()),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($processorInterface instanceof \App\Tasks\Batch\Processors\AbstractBatchProcessor) {
            $prepared = $processorInterface->prepareDiscovery();
            $this->resultHandler->log($prepared, __METHOD__);
            if ($prepared->isFailure()) {
                return $prepared;
            }
        }

        $reporter->emit('running', 5, 'Starting batch task: ' . LogText::name($definition->getLabel()), null, 'info');

        // A plan-driven job carries a validated plan envelope. Hydrate it into the task's
        // DTO, re-resolve each entry's launch-time path to its current live file with the
        // same stale-target logic as below, seed the per-worker registry so processItem()
        // can look its entry up by resolved path, and drive discovery from the plan's
        // resolved paths. The plan is the discovery here.
        $rawPlan = $context->getPlan();
        // A launch that left its plan to the start of the run, as a delayed Edit Tracks trigger
        // does, plans now, and a refusal only the plan finds stops the run with its reason.
        if ($rawPlan === [] && $processorInterface instanceof PlansAtRunStartInterface) {
            $planned = $processorInterface->planAtRunStart($runOptions, array_values($targetPaths), $context->runsAgainOverTheSameFilesNow())->log($this->resultHandler, __METHOD__);
            if ($planned->isFailure()) {
                $reporter->emit('failed', 0, $planned->getMessage(), null, 'error');
                return $planned;
            }
            $plan = $planned->getValue();
            if (is_array($plan)) {
                $rawPlan = $plan;
            }
        }
        // A launch that left the entries of its plan to the start of the run, as the Undo of Move
        // Files does, has them read now, and a refusal only they find stops the run with its reason.
        if ($rawPlan !== [] && $processorInterface instanceof ReadsItsPlanAtRunStartInterface && $processorInterface->readsPlanAtRunStart($rawPlan)) {
            $read = $processorInterface->readPlanAtRunStart($rawPlan, (int) trim((string) getenv('TASK_JOB_ID')))->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                $reporter->emit('failed', 0, $read->getMessage(), null, 'error');
                return $read;
            }
            $rawPlan = Cast::toStringKeyedArray($read->getValue());
        }
        $planClass = $definition->getPlanClass();
        $planSeeded = false;
        $pages = null;
        // A plan whose entries are rows is read a page at a time, so the run holds a page of a move of
        // 200,000 files. The plan's paths are the run's named files, each page traded for the live files
        // as a whole plan's paths are below, and the registry looks each entry up in the rows.
        $planJobId = (int) trim((string) getenv('TASK_JOB_ID'));
        $planRows = $rawPlan !== [] && !array_key_exists('entries', $rawPlan) && $planJobId > 0 && $this->jobs !== null
            && $planClass !== null && is_a($planClass, PlanReadInPagesInterface::class, true)
            ? $this->jobs->planEntries()->count($planJobId)->log($this->resultHandler, __METHOD__)
            : null;
        if ($planRows?->isFailure() === true) {
            return $planRows;
        }
        if ($planRows !== null && $planRows->getValue() > 0 && $planClass !== null && is_a($planClass, PlanReadInPagesInterface::class, true) && $this->jobs !== null) {
            $planResult = $planClass::withoutEntriesFromArray($rawPlan)->log($this->resultHandler, __METHOD__);
            if ($planResult->isFailure()) {
                return $planResult;
            }
            $planDto = $planResult->getValue();
            $index = PlanEntriesInRows::of($this->jobs->planEntries(), $planJobId, $planClass, $this->resultHandler);
            $this->taskPlanRegistry->initializeInPages($planDto, $index);
            if ($processorInterface instanceof \App\Tasks\Batch\Contracts\RestoresPlannedSourcesInterface) {
                $processorInterface->restorePlannedSources($planDto);
            }
            $pages = $this->planPages($index, $processorInterface, $definition, $taskKey, $planJobId);
            $planSeeded = true;
            $targetPaths = [];
        } elseif ($rawPlan !== [] && $planClass !== null) {
            if (!is_a($planClass, PlanInterface::class, true)) {
                return Result::logicFailure(
                    'planClass ' . $planClass . ' for task ' . $taskKey . ' does not implement PlanInterface.',
                )->withCategory(LogCategory::forClass(self::class));
            }
            $planResult = $planClass::fromArray($rawPlan)->log($this->resultHandler, __METHOD__);
            if ($planResult->isFailure()) {
                return $planResult;
            }
            $planDto = $planResult->getValue();

            // Before any path of the plan is asked on disk, because a file that is not at its
            // path is dropped from the run, and this is where a task puts one back.
            if ($processorInterface instanceof \App\Tasks\Batch\Contracts\RestoresPlannedSourcesInterface) {
                $processorInterface->restorePlannedSources($planDto);
            }

            $staleJobId = (int) trim((string) getenv('TASK_JOB_ID'));
            $launchPaths = $planDto->targetPaths();
            $resolvedPaths = $launchPaths;
            if ($definition->resolvesStaleTargets()) {
                $resolvedPaths = $this->resolveStalePlanPaths($planDto, $processorInterface, $taskKey, $staleJobId, $definition->removesFiles());
            }

            $entriesByResolvedPath = [];
            foreach ($planDto->entries() as $i => $planEntry) {
                $resolvedPath = $resolvedPaths[$i] ?? $planEntry->targetPath();
                $entriesByResolvedPath[$resolvedPath] = $planEntry;
            }
            $this->taskPlanRegistry->initialize($planDto, $entriesByResolvedPath);
            $targetPaths = array_values($resolvedPaths);
            $planSeeded = true;
            if ($processorInterface instanceof ComparesPlannedFilesInterface) {
                $this->writerHandoverRegistry->admitPlannedFiles($targetPaths);
            }
        }

        $requiredTitleTags = is_array($runOptions['required_title_tags'] ?? null)
            ? $runOptions['required_title_tags']
            : [];
        $excludedTitleTags = is_array($runOptions['excluded_title_tags'] ?? null)
            ? $runOptions['excluded_title_tags']
            : [];
        $tags = ($requiredTitleTags !== [] || $excludedTitleTags !== []) && $this->titleTagTaskScope !== null
            ? [$requiredTitleTags, $excludedTitleTags, Cast::toString($runOptions['required_title_tag_mode'] ?? 'any')]
            : null;

        // The title tags of a plan read in pages keep the files of each page whose titles they pick.
        if ($pages !== null && $tags !== null) {
            $pages = $this->planPages($this->taskPlanRegistry->index(), $processorInterface, $definition, $taskKey, $planJobId, $tags);
            $tags = null;
        }

        // A real run on the files a dry run found reads them from the dry run's rows a page at a
        // time, and takes each page through the steps a run of named paths takes over its list
        // below. Its targets are the dry run's scope, which only its path locks read.
        $foundByDryRun = $planSeeded ? 0 : TaskJob::foundByDryRunOf($runOptions);
        if ($foundByDryRun > 0) {
            // Its targets name the dry run's whole scope, so a run that cannot read the found files
            // fails here rather than walk that scope.
            if ($this->taskFileHistory === null) {
                return Result::dependencyFailure('The run cannot read the files dry run #' . $foundByDryRun . ' found, so it takes none.', LogLevel::Error)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $history = $this->taskFileHistory;
            $readPage = static function (mixed $after) use ($history, $foundByDryRun): Result {
                $read = $history->foundFilePageOfDryRun($foundByDryRun, Cast::toInt($after), SettingsRegistry::TASK_NAMED_FILE_PAGE_PATHS);
                if ($read->isFailure()) {
                    return $read;
                }
                $rows = $read->getValue();
                $last = $rows === [] ? null : $rows[count($rows) - 1]['seq'];

                return Result::successWithArray([
                    'rows' => count($rows),
                    'paths' => array_values(array_filter(array_column($rows, 'path'), static fn(string $path): bool => $path !== '')),
                    'next' => count($rows) < SettingsRegistry::TASK_NAMED_FILE_PAGE_PATHS ? null : $last,
                ]);
            };
            // The launch refuses a dry run that found no file, so a list with no row is one the task
            // history cleared while the run waited.
            $first = $readPage(0)->log($this->resultHandler, __METHOD__);
            if ($first->isFailure()) {
                return $first;
            }
            $firstPage = $first->getValue();
            if (!is_array($firstPage) || ($firstPage['rows'] ?? 0) === 0) {
                return Result::invalidArgumentFailure('The task history no longer keeps the files dry run #' . $foundByDryRun . ' found, so this run has none to take.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $pages = $this->namedFilePages($readPage, $definition, $taskKey, $tags);
            $targetPaths = [];
            $tags = null;
        }

        // Re-resolve any missing file target to its current live file for the same durable
        // identity, before sidecar and target resolution, so a webhook-chain task whose
        // file an earlier task already renamed processes the renamed file instead of dying
        // on "file not found". An existing file or directory is never re-resolved. A task
        // opts out with #[Task] resolvesStaleTargets=false. A plan-driven job already
        // re-resolved its entry paths above.
        if (!$planSeeded && $definition->resolvesStaleTargets()) {
            $staleJobId = (int) trim((string) getenv('TASK_JOB_ID'));
            $targetPaths = $this->staleTargetResolver->resolve($targetPaths, $taskKey, $staleJobId, $definition->removesFiles());
        }

        // Expand raw targets into the concrete files this task runs on, with opt-in sidecar
        // resolution. It reads include_extensions from Config, the same list FileFilter applies
        // downstream, so the acceptance decision here can never disagree with the actual
        // filter. The task defaults are already on Config by this point, put there by the
        // setScriptDefaults call above.
        $targetPaths = $this->targetPathResolver->resolve(
            $targetPaths,
            $definition->resolvesSidecars(),
            $this->runOptions->getIncludeExtensions(),
        );

        if ($tags !== null && $this->titleTagTaskScope !== null) {
            // A whole-scope run asks the tags across every library, and the tagged files then
            // are the run's whole scope. Its run_all is cleared. The files are read a page at a
            // time, and a run whose tags match nothing fails with the error below.
            $wholeLibrary = $targetPaths === [] && $this->runOptions->isRunAll();
            $tagScope = $this->titleTagTaskScope;
            $targets = array_values($targetPaths);
            $readPage = static function (mixed $after) use ($tagScope, $targets, $tags, $wholeLibrary): Result {
                $read = $tagScope->resolve($targets, $tags[0], $tags[1], $tags[2], $wholeLibrary, [Cast::toString($after), SettingsRegistry::TASK_NAMED_FILE_PAGE_PATHS]);
                if ($read->isFailure()) {
                    return $read;
                }
                $paths = $read->getValue()['paths'];

                return Result::successWithArray([
                    'paths' => $paths,
                    'next' => count($paths) < SettingsRegistry::TASK_NAMED_FILE_PAGE_PATHS ? null : $paths[count($paths) - 1],
                ]);
            };
            $first = $readPage('')->log($this->resultHandler, __METHOD__);
            if ($first->isFailure()) {
                return $first;
            }
            $firstPage = $first->getValue();
            $pages = is_array($firstPage) && ($firstPage['paths'] ?? []) !== [] ? $this->namedFilePages($readPage, $definition, $taskKey, null, false) : null;
            $targetPaths = [];
            if ($wholeLibrary) {
                $this->runOptions->setScriptDefaults(['run_all' => false]);
            }
            $reporter->emit('running', 4, 'The run takes the files whose titles match its title tags.', null, 'info');
        }

        if ($pages !== null) {
            $this->runOptions->setScriptDefaults(['files' => [], 'directories' => [], 'run_all' => false]);
            $this->runOptions->setNamedFilePages($pages);
        }

        // Set the target paths on Config so the batch processor processes only the scoped
        // directories and files rather than every configured library path. They are split
        // into files and directories so an individual file path is not treated as a
        // directory, which makes FileSearch skip it as an invalid directory.
        if ($targetPaths !== []) {
            $files = [];
            $dirs = [];
            foreach ($targetPaths as $p) {
                if (is_dir(WindowsLongPath::forPhp($p))) {
                    $dirs[] = $p;
                } else {
                    $files[] = $p;
                }
            }
            $this->runOptions->setScriptDefaults([
                'files' => $files,
                'directories' => $dirs,
            ]);
        }

        // A processor that answers for whole folders does so before discovery, and a run with
        // nothing left ends here rather than walking every file of a library.
        $settles = $processorInterface instanceof \App\Tasks\Batch\Contracts\SettlesFoldersInterface ? $processorInterface : null;
        if ($settles !== null) {
            $scope = $this->runOptions->getDirectories();
            $left = $settles->settleFolders(array_values($scope));
            $sentence = $settles->closingSentence();
            if ($left === [] && !$this->runOptions->namesFiles() && $sentence !== null) {
                $this->logger->info($sentence, LogCategory::forClass(self::class));
                return Result::successWithObject(new TaskRunSummary(
                    total          : 0,
                    evaluated      : 0,
                    failed         : 0,
                    skipped        : 0,
                    changed        : 0,
                    closingSentence: $sentence,
                    scopeIncomplete: $settles->leftFoldersUnsettled(),
                ), $sentence, LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
            }
            if ($scope !== []) {
                $this->runOptions->setScriptDefaults(['directories' => $left]);
            }
        }

        // A safety guard. With both the directories and the files empty, the batch processor
        // would run against every configured library path, so this aborts unless the run
        // asked for that with run_all.
        $dirs = $this->runOptions->getDirectories();
        if ($dirs === [] && !$this->runOptions->namesFiles() && !$this->runOptions->isRunAll()) {
            return Result::invalidArgumentFailure(
                'The paths of this run name no folder and no file, so nothing is worked on.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        try {
            // Bridge live batch signals, covering per-file progress, per-row status and
            // discovery, to Mercure and the task reporter through an explicit listener.
            // Nothing survives past this run.
            $taskJobId = (int) trim((string) getenv('TASK_JOB_ID'));
            $primaryPath = $targetPaths[0] ?? $context->getPrimaryPath();

            // Every batch run reports the engine's stage checklist, which the task monitor
            // shows beside the files. Each progress write carries its snapshot. A task that
            // changes no file asks no connection afterwards, so it has no row for it.
            $stages = new BatchRunStages($definition->mutatesFiles()
                && ($this->runOptions->isAskConnectionsToRescan() || Cast::toBool($rawPlan['ask_connections_to_rescan'] ?? false)));
            // A plan that says whether its run asks connections is what the task follows, so it is
            // what the moves the run writes down for a stop follow too.
            $asksConnections = $definition->mutatesFiles() && (array_key_exists('ask_connections_to_rescan', $rawPlan)
                ? Cast::toBool($rawPlan['ask_connections_to_rescan'])
                : $this->runOptions->isAskConnectionsToRescan());
            $reporter->setStageSnapshotProvider(static fn() => $stages->snapshot());

            $progressListener = $this->workerProgressListenerFactory->create(
                $reporter,
                $taskJobId,
                $taskKey,
                $primaryPath,
                $stages,
            );

            $this->libraryChangeBroadcaster?->setUpdateObserver(
                function (bool $starting, string $path) use ($progressListener): void {
                    try {
                        if ($starting) {
                            $progressListener->onUpdateStarted($path);
                        } else {
                            $progressListener->onUpdateFinished();
                        }
                    } catch (\Throwable $e) {
                        $this->logger->warning('Update progress failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
                    }
                },
                function (int $titles, string $app) use ($progressListener): void {
                    try {
                        $progressListener->onUpdateWaits($titles, $app);
                    } catch (\Throwable $e) {
                        $this->logger->warning('Update progress failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
                    }
                },
            );
            try {
                // A named file that is gone is a row of the run, "File not found", because a run
                // on named files the monitor starts, such as Retry Failed, says nothing else of it.
                // A run whose every file needs a tool or a model that cannot run here stops before
                // its first file, with the sentence that names it.
                $this->batchProcessorFactory
                    ->create($processorInterface, $progressListener, listsGoneFiles: true, startNeeds: $this->taskNeeds?->forRun($definition, $processorInterface), asksConnections: $asksConnections)
                    ->run($taskJobId);
            } finally {
                $this->libraryChangeBroadcaster?->setUpdateObserver(null);
            }

            // A run that read a Stop between two groups, or that its time limit stopped, did not
            // reach every file, so Process files stays unended, which the Task Monitor shows as
            // stopped, as a canceled console run leaves it. Its results are still written below.
            $stopped = $this->deadline?->stopWasRead() === true || $this->batchTaskFinalizer->stoppedAtTheRunTimeLimit();
            if (!$stopped) {
                $stages->processed($this->batchTaskFinalizer->failedCount());
                // The results of a large run take a while to write, and nothing reports meanwhile.
                $reporter->writeNextLine();
                $reporter->emit('running', 95, BatchRunStages::FINALIZING_LINE, null, 'info');
            }

            // The finalizer persists the result counts and the row events and returns the
            // typed run summary. TaskWorkerService, the single lifecycle authority, marks
            // terminal status and emits the one terminal progress event from this payload.
            // This adapter never emits 'completed' itself.
            if ($taskJobId <= 0) {
                return Result::success('Task is complete. There is no task ID, so there is nothing to finalize.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }

            $finalizeResult = $this->batchTaskFinalizer->finalize($taskJobId, $taskKey, $context->belongsToASchedule())
                ->log($this->resultHandler, __METHOD__);
            // The worker's terminal write reads the snapshot once more, so the finished
            // checklist is what the monitor shows afterwards.
            if (!$stopped) {
                $stages->finished();
            }
            if ($finalizeResult->isFailure()) {
                // Counts and row events failing to persist is a real failure rather than
                // best-effort side work, so it propagates.
                return $finalizeResult;
            }

            // The closing line counts the rows and names the blocked ones in the task's own words.
            $summary = $finalizeResult->getValue()->inWords($definition->getResultWording());
            $sentence = $settles?->closingSentence();
            if ($sentence !== null && $summary->failed === 0 && $summary->deferred === 0 && $summary->runTimeLimitReachedSeconds === 0 && $summary->listNotWritten === '' && $summary->stoppedAtStart === '') {
                $summary = $summary->withClosingSentence($sentence);
            }

            return Result::successWithObject($summary, 'Task completed.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));

        } catch (\Throwable $e) {
            $reporter->emit('failed', 0, 'Task failed: ' . $e->getMessage(), null, 'error');
            return Result::runtimeFailure('Task failed: ' . $e->getMessage())
                ->withCategory(LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The plan's paths with each file that is no longer at its path traded for the live file of the
     * same identity, as {@see StaleTargetResolver} finds it, except a file the task says it knows
     * the place of. A split whose stopped install sent the original to the trash leaves the
     * original's row at a path that holds nothing, and trading that path for another live file of
     * the same item, such as the original's NFO file, would make Accept finish the split on the
     * NFO file's row. The registry is seeded with the plan's own paths first, because the task
     * finds a file's place through its plan entry.
     *
     * @return list<string>
     */
    private function resolveStalePlanPaths(PlanInterface $plan, object $processor, string $taskKey, int $jobId, bool $removesFiles): array
    {
        $launchPaths = array_values($plan->targetPaths());
        $entries = [];
        foreach ($plan->entries() as $i => $entry) {
            $entries[$launchPaths[$i] ?? $entry->targetPath()] = $entry;
        }
        $this->taskPlanRegistry->initialize($plan, $entries);

        $resolved = [];
        foreach ($launchPaths as $path) {
            $resolved[] = $processor instanceof RelocatesSourcesInterface && $processor->relocatedSource($path) !== null
                ? $path
                : ($this->staleTargetResolver->resolve([$path], $taskKey, $jobId, $removesFiles)[0] ?? $path);
        }

        return $resolved;
    }
}
