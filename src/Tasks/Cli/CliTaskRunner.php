<?php

declare(strict_types=1);

namespace App\Tasks\Cli;

use App\Config\Cli\ArgvTokenizer;
use App\Config\Cli\RunEnvironment;
use App\Config\Cli\RunOptions;
use App\Config\Cli\ScriptCommand;
use App\Config\Cli\TaskOptionArgParser;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Database\Changes\SharedCountRefresher;
use App\Core\Files\WritePolicy;
use App\Core\Logging\BootError;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\WorkFolderService;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Support\RunLogFile;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskFirstScanGate;
use App\Tasks\Execution\TaskNfoPreflight;
use App\Tasks\Execution\TaskOptionRequirements;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\WorkerMemoryLimit;

/**
 * Top-level orchestrator for bin/run.php CLI task execution.
 *
 * It parses the arguments, handles --help and --list, resolves task names with
 * suggestions, hydrates the database settings into Config, routes to the system or batch
 * executor, and returns an exit code.
 *
 * The entry script stays thin and every decision lives here, where a test can drive it.
 */
final class CliTaskRunner
{
    /** The flag that lets one run reach a folder outside every library. */
    public const string OUTSIDE_LIBRARY_FLAG = '--outside-library';

    /** The option `--dry-run` sets, which `--option` may not set. */
    private const string DRY_RUN = 'dry_run';

    public function __construct(
        private readonly CliTaskCatalog                        $cliTaskCatalog,
        private readonly SystemTaskCliExecutor                 $systemTaskCliExecutor,
        private readonly BatchTaskCliExecutor                  $batchTaskCliExecutor,
        private readonly Config                                $config,
        private readonly RunOptions                            $runOptions,
        private readonly ConfigSettingsHydrator                $configSettingsHydrator,
        private readonly LoggerInterface                       $logger,
        private readonly ResultHandler                         $resultHandler,
        private readonly \App\Realtime\Mercure\MercureSettings $mercureSettings,
        private readonly TaskOptionArgParser                   $taskOptionArgParser,
        private readonly TaskRegistry                          $taskRegistry,
        private readonly WritePolicy                           $writePolicy,
        private readonly LaunchOptionSanitizer                 $launchOptionSanitizer,
        private readonly LibraryPathGuard                      $libraryPathGuard,
        private readonly WorkFolderService                     $workFolderService,
        private readonly LibraryConfigSyncService              $libraryConfigSyncService,
        private readonly LoggerFactory                         $loggerFactory,
        private readonly TaskToolPreflight                     $toolPreflight,
        private readonly TaskConnectionPreflight               $connectionPreflight,
        private readonly TaskFirstScanGate                     $firstScanGate,
        private readonly TitleTagPolicyService                 $titleTagPolicyService,
        private readonly WorkerMemoryLimit                     $workerMemoryLimit,
        private readonly SharedCountRefresher                  $sharedCounts,
    ) {}

    /**
     * Parse CLI arguments, route to executor, return exit code.
     *
     * @param string[] $argv Raw $GLOBALS['argv']
     * @return int Exit code (0 success, 1 failure)
     */
    public function run(array $argv): int
    {
        try {
            // Read the command line with the grammar the bootstrap's CliArgsParser already
            // accepted it under. A getopt-style parse stopped at the path after `--file`,
            // so every `--option` behind it vanished and a requested preview ran for real.
            $arguments = self::parseArguments($argv);

            if ($arguments['version']) {
                // The commit rides along because this is the command somebody runs on a
                // machine that is behaving oddly, and the release number alone cannot tell
                // two builds of it apart. `dev` means a source tree.
                $this->logger->echo([sprintf(
                    '%s (commit: %s)',
                    \App\Core\AppVersion::display(),
                    \App\Core\AppVersion::commit(),
                )]);
                return 0;
            }

            $showHelp = $arguments['help'];
            $showList = $arguments['list'];
            $taskName = $arguments['run'];

            $rawOptions = $arguments['options'];
            foreach ($this->taskOptionArgParser->malformed($rawOptions) as $bad) {
                $this->logger->warning('Ignoring malformed --option (expected key=value): ' . $bad, LogCategory::forClass(self::class));
            }
            foreach ($this->taskOptionArgParser->nulByteRefusals($rawOptions) as $refusal) {
                $refusal->log($this->resultHandler, __METHOD__);
            }

            $this->logger->debug('run: task=' . (LogText::name($taskName ?? 'null')) . ' help=' . ($showHelp ? '1' : '0') . ' list=' . ($showList ? '1' : '0')
                . ' options=' . implode(',', array_keys($this->taskOptionArgParser->parse($rawOptions))), LogCategory::forClass(self::class));

            // `--run` with nothing after it. A value-taking option with no value parses away
            // to nothing, which would otherwise fall through to the help branch and exit 0,
            // so a scheduler unit or cron line whose `--run` lost its argument would report
            // success having run no task. Asking to run something without saying what is an
            // error rather than a help request.
            if ($taskName === null && !$showHelp && !$showList && $arguments['runGiven']) {
                $this->logger->echo([
                    'Missing task name: --run needs a task handle or key, e.g. --run find-tracks-longer-than-video.',
                    'Run --list to see every available task.',
                ]);
                return 1;
            }

            // Help.
            if ($showHelp || ($taskName === null && !$showList)) {
                $this->printHelp();
                return 0;
            }

            // List.
            if ($showList) {
                $this->printTaskList();
                return 0;
            }

            // A task is named by its handle, as a person types it, or by its key, as a script
            // stores it.
            $definition = $taskName === null
                ? null
                : ($this->taskRegistry->get($taskName) ?? $this->taskRegistry->forHandle($taskName));
            $taskKey = $definition?->getKey() ?? '';
            if ($definition === null
                || (!$this->cliTaskCatalog->isUser($taskKey) && !$this->cliTaskCatalog->isSystem($taskKey))
            ) {
                return $this->handleUnknownTask($taskName);
            }

            // Each value is read by the type the task declares for its key, so JSON inside a
            // text option stays text and only a list option takes a list.
            $taskOptions = $this->taskOptionArgParser->parse($rawOptions, LaunchOptionSanitizer::valueShapes($definition));

            // A data root the web never booted holds no library rows, and every check below and
            // the task itself read them. The command line syncs config.json as the web boot does.
            $this->libraryConfigSyncService->syncFromConfigIfNeeded()->log($this->resultHandler, __METHOD__);

            // Missing external tools and connections, library access and library containment, the refusals
            // TaskHandler makes at the web door. This is the one door with no launch behind it: `bin/run.php --run`
            // reaches an executor directly, so a cron line would otherwise run a writing task
            // that skipped every file it found, or register files outside every library.
            //
            // They run before the hydrate below, which cannot change their answers, so a
            // refused run claims no task, creates no job and touches no environment on its
            // way out. The tool and connection checks are the ones TaskHandler asks.
            $refusal = $this->toolPreflight->refusal($definition)
                ?? $this->connectionPreflight->refusal($definition)
                ?? TaskNfoPreflight::refusal($definition, $this->config)
                ?? $this->readOnlyRefusal($taskKey)
                ?? ($definition->refusesWholeLibraries() && $this->runOptions->isRunAll() ? LibraryPathGuard::everyLibraryRefusal($definition->getLabel()) : null);
            if ($refusal !== null) {
                $this->logger->echo([$refusal]);
                $this->logger->warning($refusal, LogCategory::forClass(self::class));
                return 1;
            }

            $workFoldersResult = $this->workFoldersToCreate($taskKey, $arguments['outsideLibrary'])
                ->log($this->resultHandler, __METHOD__);
            if ($workFoldersResult->isFailure()) {
                $this->logger->echo([$workFoldersResult->getMessage()]);
                return 1;
            }

            // An option the task does not declare is refused rather than dropped. The web
            // door drops such a key with a warning, because a form posts every field. Here
            // somebody typed it, and `--option dry-run=true` dropped would run for real.
            $unknownOption = $this->undeclaredOptionRefusal($taskKey, $taskOptions);
            if ($unknownOption !== null) {
                $this->logger->echo([$unknownOption]);
                $this->logger->warning($unknownOption, LogCategory::forClass(self::class));
                return 1;
            }

            $dryRunRefusal = $this->dryRunRefusal($definition, $taskOptions);
            if ($dryRunRefusal !== null) {
                $this->logger->echo([$dryRunRefusal]);
                $this->logger->warning($dryRunRefusal, LogCategory::forClass(self::class));
                return 1;
            }
            $taskOptions = $this->withDryRunFlag($definition, $taskOptions);

            // A task that changes nothing on its defaults, or an option combination it cannot
            // run, is refused here as TaskHandler refuses it at the web door.
            $optionRefusal = TaskOptionRequirements::refusal($definition, $this->launchOptionSanitizer->sanitize($taskOptions, $definition));
            if ($optionRefusal !== null) {
                $this->logger->echo([$optionRefusal]);
                $this->logger->warning($optionRefusal, LogCategory::forClass(self::class));
                return 1;
            }

            $protectedResult = $this->protectedTargetRefusal($definition, $taskOptions)
                ->log($this->resultHandler, __METHOD__);
            if ($protectedResult->isFailure()) {
                $this->logger->echo([$protectedResult->getMessage()]);
                return 1;
            }

            // Every refusal has passed, so a work folder created here always gets its run.
            $createdResult = $this->workFolderService->create($workFoldersResult->getValue())
                ->log($this->resultHandler, __METHOD__);
            if ($createdResult->isFailure()) {
                $this->logger->echo([$createdResult->getMessage()]);
                return 1;
            }

            // A library whose first scan has not finished gets the warning the browser's notice
            // shows, and the run goes ahead as Run Anyway does there.
            $firstScanPending = $this->firstScanGate->pendingLibraries($definition, CliTargetPathResolver::fromRunOptions($this->runOptions));
            if ($firstScanPending !== []) {
                $warning = TaskFirstScanGate::noticeMessage($firstScanPending);
                $this->logger->echo([$warning]);
                $this->logger->notice($warning, LogCategory::forClass(self::class));
            }

            // TASK_ID carries the key and TASK_HANDLE the log name, for this process's run
            // history and for the subprocesses it spawns. Its own lines go to <handle>.log.
            putenv('TASK_ID=' . $taskKey);
            putenv('TASK_HANDLE=' . $definition->handle());
            $writesLogFile = RunLogFile::isWritten($definition, $taskOptions, $this->runOptions);
            putenv(RunEnvironment::WRITES_LOG_FILE . '=' . ($writesLogFile ? '1' : '0'));
            $taskLogScope = $this->loggerFactory->beginTaskLogScope($definition->handle(), $writesLogFile);
            try {
                // Hydrate config from the database settings.
                $hydrateResult = $this->configSettingsHydrator->hydrate($this->config);
                $this->resultHandler->log($hydrateResult, __METHOD__);
                $this->mercureSettings->propagateToEnvironment();

                // Route to the executor.
                if ($this->cliTaskCatalog->isSystem($taskKey)) {
                    return $this->runSystemTask($definition, $taskOptions);
                }

                return $this->runBatchTask($taskKey, $taskOptions);
            } finally {
                $taskLogScope->close();
            }

        } catch (\Throwable $e) {
            // A real fallback: BootError is the dependency-free floor of the logging stack
            // and runs only when the Logger itself could not record the failure. An
            // unconditional second write would duplicate the line to a stream nobody reads,
            // and under systemd with StandardError=null to nothing at all.
            try {
                $this->logger->error('Unhandled exception: ' . $e->getMessage()
                    . ' in ' . LogText::path($e->getFile()) . ':' . $e->getLine(), LogCategory::forClass(self::class));
            } catch (\Throwable) {
                BootError::capture($e, 'run');
            }

            return 1;
        }
    }

    // Help and list.

    private function printHelp(): void
    {
        $this->logger->echo([
            'Usage:',
            '  run.php --run <handle-or-key>            Run a task, named by its handle or its key',
            '  run.php --list                           List all available tasks',
            '  run.php --help                           Show this help',
            '  run.php --version                        Show the Tabularr version',
            '',
            'To start run.php on this copy of Tabularr:',
            ...array_map(static fn(string $line): string => '  ' . $line, ScriptCommand::current('run')),
            '',
            'Task options:',
            '  --option <key=value>                     Set a task option (repeatable).',
            '                                           A list option takes a JSON list or a comma-separated',
            '                                           value, a text option the value as written, and the',
            '                                           rest true, false, or a number.',
            '  --dry-run                                Show what would change and change nothing.',
            '  --dir <path>, --file <path>              Run on this folder or file (repeatable).',
            '  --outside-library                        Allow a --dir or --file outside every library.',
            '                                           The folder becomes a work folder, tracked until removed.',
            '',
            'Examples:',
            '  run.php --run find-tracks-longer-than-video --option tolerance_seconds=2',
            '  run.php --run extract-subtitles --option languages=en,eng --option subtitle_formats=srt',
            '  run.php --run extract-audio --option languages=en --option audio_codecs=aac',
            '  run.php --run repair-duration-mismatch --option auto_trim_seconds=30 --dry-run',
            '  run.php --run clean-subtitle-files --dir /downloads/complete --outside-library --dry-run',
            '',
            'A flag is its option key with dashes, so --delay-seconds sets delay_seconds.',
        ]);
    }

    /**
     * Prints each task's label, handle and key. A person types the handle, and a script
     * stores the key, which no rename changes.
     */
    private function printTaskList(): void
    {
        $lines = ['Available tasks:'];
        foreach ($this->cliTaskCatalog->listUserKeys() as $key) {
            $lines[] = $this->taskListLine($key);
        }
        $lines[] = '';
        $lines[] = 'System tasks:';
        foreach ($this->cliTaskCatalog->listSystemKeys() as $key) {
            $lines[] = $this->taskListLine($key);
        }
        $this->logger->echo($lines);
    }

    /** One `--list` line: the label, the handle and the key, in columns. */
    private function taskListLine(string $key): string
    {
        $definition = $this->taskRegistry->get($key);

        return sprintf('  %-44s %-44s %s', $definition?->getLabel() ?? '', $definition?->handle() ?? '', $key);
    }

    // Unknown task handling.

    private function handleUnknownTask(?string $taskName): int
    {
        $refusal = $taskName !== null ? $this->taskRegistry->retiredRefusal($taskName) ?? $this->taskRegistry->scriptLaunchRefusal($taskName) : null;
        if ($refusal !== null) {
            $this->logger->echo([$refusal]);
            return 1;
        }

        $lines = [];
        if ($taskName !== null) {
            $lines[] = "Unknown task: $taskName";
        }

        $prefix = $taskName !== null ? strtok($taskName, '-') : false;
        $closest = $prefix !== false
            ? $this->cliTaskCatalog->suggest($prefix)
            : [];

        if ($closest !== []) {
            $lines[] = 'Did you mean one of:';
            foreach ($closest as $suggestion) {
                $lines[] = "  $suggestion";
            }
        } else {
            $lines[] = 'Run --list to see all available tasks (user and system).';
        }

        $this->logger->echo($lines);

        return 1;
    }

    // Task routing.

    /**
     * @param array<string, mixed> $taskOptions Parsed `--option key=value` overrides
     *        at tier 5, which is per-run, so they outrank the task's declared defaults.
     *
     * They ride the job's `options_json`, the channel a UI-triggered run uses, so the worker
     * resolves them through the one precedence chain rather than a second CLI-only path.
     */
    private function runSystemTask(TaskDefinition $definition, array $taskOptions = []): int
    {
        $taskKey = $definition->getKey();
        $defaults = $this->cliTaskCatalog->getDefaults($taskKey);
        if (!empty($defaults)) {
            /** @var array<string, mixed> $defaults */
            $this->runOptions->setScriptDefaults((array) $defaults);
        }

        $targetPaths = CliTargetPathResolver::fromRunOptions($this->runOptions);

        // A command the task refuses is a usage error. It is answered with the usage text
        // before a job exists, so it records no failed task and adds nothing to Status.
        $runAll = $this->runOptions->isRunAll();
        $usageError = $this->systemTaskCliExecutor->usageError($taskKey, $targetPaths, $taskOptions, $runAll);
        if ($usageError !== null) {
            $this->logger->notice(LogText::name($definition->getLabel()) . ' did not start, because its arguments were refused: ' . $usageError, LogCategory::forClass(self::class));
            $this->logger->echo([$definition->getLabel() . ' cannot run as given: ' . $usageError, 'Nothing ran.', '']);
            $this->printHelp();

            return 1;
        }

        $this->applyMemoryLimit($taskKey, $taskOptions);
        $result = $this->systemTaskCliExecutor->execute($taskKey, $targetPaths, $taskOptions, $runAll);
        $this->resultHandler->log($result, __METHOD__);

        return $result->isFailure() ? 1 : 0;
    }

    /**
     * The sentence refusing this task because library access is read only, or null when it
     * may run.
     *
     * Only the general setting is asked here. A per-library refusal happens in the batch loop
     * as the items are discovered, because a run without `--dir` or `--file` finds its files
     * after it starts.
     */
    private function readOnlyRefusal(string $taskKey): ?string
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null || !$definition->writesFiles() || !$this->writePolicy->isReadOnly()) {
            return null;
        }

        return $definition->getLabel() . ' cannot run: ' . WritePolicy::GLOBAL_READ_ONLY_MESSAGE;
    }

    /**
     * The sentence refusing the `--option` keys this task does not declare, or null when
     * every key is declared.
     *
     * @param array<string, mixed> $taskOptions
     */
    private function undeclaredOptionRefusal(string $taskKey, array $taskOptions): ?string
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null || $taskOptions === []) {
            return null;
        }

        $undeclared = $this->launchOptionSanitizer->undeclared($taskOptions, $definition);
        if ($undeclared === []) {
            return null;
        }

        $declared = $this->launchOptionSanitizer->declaredKeys($definition);

        return sprintf(
            '%s does not take --option %s. Nothing ran. Options it takes: %s.',
            $definition->getLabel(),
            implode(', ', $undeclared),
            $declared === [] ? 'none' : implode(', ', $declared),
        );
    }

    /**
     * The sentence refusing a dry run asked for in a way the run would not follow, or null. The
     * flag is the one way to ask, and a system task has a dry run only when it declares one.
     *
     * @param array<string, mixed> $taskOptions
     */
    private function dryRunRefusal(TaskDefinition $definition, array $taskOptions): ?string
    {
        if (array_key_exists(self::DRY_RUN, $taskOptions)) {
            return 'A dry run is --dry-run, not --option dry_run. Nothing ran.';
        }
        $asked = $this->runOptions->hasCliOverride(self::DRY_RUN) && $this->runOptions->isDryRun();

        return $asked && $definition->isSystemTask() && !array_key_exists(self::DRY_RUN, LaunchOptionSanitizer::fieldsByKey($definition))
            ? $definition->getLabel() . ' has no dry run. Nothing ran.'
            : null;
    }

    /**
     * The options with the `--dry-run` flag among them where the task declares a dry run, because
     * a system task reads its options from the job rather than from the run's flags.
     *
     * @param array<string, mixed> $taskOptions
     * @return array<string, mixed>
     */
    private function withDryRunFlag(TaskDefinition $definition, array $taskOptions): array
    {
        if ($this->runOptions->hasCliOverride(self::DRY_RUN) && array_key_exists(self::DRY_RUN, LaunchOptionSanitizer::fieldsByKey($definition))) {
            $taskOptions[self::DRY_RUN] = $this->runOptions->isDryRun();
        }

        return $taskOptions;
    }

    /**
     * Refuses a run whose `--dir` or `--file` names a file a title tag safety policy protects,
     * as TaskHandler refuses a launch. A file the run finds later is skipped by the batch loop.
     *
     * @param array<string, mixed> $taskOptions
     * @return Result<null>
     */
    private function protectedTargetRefusal(TaskDefinition $definition, array $taskOptions): Result
    {
        // The command line beats every tier, so `--dry-run` decides whatever `--option` says.
        $dryRun = $this->runOptions->hasCliOverride('dry_run')
            ? $this->runOptions->isDryRun()
            : $definition->runsDry($this->launchOptionSanitizer->sanitize($taskOptions, $definition));
        $targets = array_map(Cast::toString(...), [...$this->runOptions->getDirectories(), ...$this->runOptions->getFiles()]);
        $guard = $this->titleTagPolicyService->guardLaunch($definition->runEffect($dryRun), array_values($targets));
        if ($guard->isFailure()) {
            return $guard;
        }
        $named = $guard->getValue();

        return $named === null
            ? Result::success('No safety policy protects a target.', LogLevel::Debug)
            : Result::invalidArgumentFailure($named->message($definition->getLabel()), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folders this run's `--dir` and `--file` targets turn into work folders, or the
     * refusal of a target outside every library. It is the check TaskHandler makes at
     * launch, made before a job exists, and a task declaring acceptsOutsideLibraryPaths
     * passes it.
     *
     * {@see OUTSIDE_LIBRARY_FLAG} stands in for the "Tasks Outside Libraries" setting, which
     * the CLI does not read. A shell user can do anything the process can, so the flag guards
     * against a mistyped path rather than an attacker.
     *
     * @return Result<list<string>>
     */
    private function workFoldersToCreate(string $taskKey, bool $outsideAllowed): Result
    {
        $targets = CliTargetPathResolver::fromRunOptions($this->runOptions);
        if ($targets === [] || $this->taskRegistry->get($taskKey)?->acceptsOutsideLibraryPaths() === true) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }

        // The check reads `library_paths`, which run() has synced from config.json.
        // A work folder counts as inside with or without the flag, which only allows
        // creating one, as the setting does for the browser.
        $outside = $this->libraryPathGuard->pathsOutsideLibrary($targets, includeWorkFolders: true);
        if ($outside === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }

        if (!$outsideAllowed) {
            return Result::invalidArgumentFailure(
                LibraryPathGuard::outsideLibraryRefusal($outside[0], self::OUTSIDE_LIBRARY_FLAG),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return $this->workFolderService->foldersToCreate($outside);
    }

    /**
     * A run from the command line takes the memory a worker would, from the same place, rather
     * than the CLI php.ini's limit, which a run over a large library outgrows.
     *
     * @param array<string, mixed> $taskOptions
     */
    private function applyMemoryLimit(string $taskKey, array $taskOptions): void
    {
        $this->workerMemoryLimit->apply(array_merge(Cast::toStringKeyedArray($this->taskRegistry->get($taskKey)?->getDefaultOptions() ?? []), $taskOptions));
    }

    /** @param array<string, mixed> $taskOptions Parsed `--option key=value` overrides. */
    private function runBatchTask(string $taskKey, array $taskOptions = []): int
    {
        $this->applyMemoryLimit($taskKey, $taskOptions);
        // Before the task's first write, as the task worker does, see KeptFolderViews::buildBeforeRun().
        $this->sharedCounts->prepareBeforeRun();
        $result = $this->batchTaskCliExecutor->execute($taskKey, $taskOptions);
        $this->resultHandler->log($result, __METHOD__);
        // A batch task run here runs outside the task worker, so it counts again what its writes
        // left stale before it exits, as the worker does when a run ends, and the first page after
        // it does not have to. A system task runs through the worker, which already does.
        $this->sharedCounts->refreshAfterRun();

        if ($result->isFailure()) {
            return 1;
        }

        return 0;
    }

    // Helpers.

    /**
     * The runner's own keys, read from the same tokens CliArgsParser validated at boot.
     *
     * `--run` with no usable value is reported as given but unnamed, so the caller can
     * refuse it rather than print help and exit 0.
     *
     * @param array<array-key, string> $argv
     * @return array{run: ?string, runGiven: bool, list: bool, help: bool, version: bool, outsideLibrary: bool, options: list<string>}
     */
    private static function parseArguments(array $argv): array
    {
        $arguments = ['run' => null, 'runGiven' => false, 'list' => false, 'help' => false, 'version' => false, 'outsideLibrary' => false, 'options' => []];

        foreach (ArgvTokenizer::tokenize($argv) as ['key' => $key, 'value' => $value]) {
            switch ($key) {
                case 'run':
                    $arguments['runGiven'] = true;
                    if ($arguments['run'] === null && is_string($value) && $value !== '') {
                        $arguments['run'] = $value;
                    }
                    break;
                case 'list':
                case 'help':
                case 'version':
                    $arguments[$key] = true;
                    break;
                case 'h':
                    $arguments['help'] = true;
                    break;
                case 'outside-library':
                    // CliArgsParser has already refused a value that is not a boolean.
                    $arguments['outsideLibrary'] = $value === true || Cast::toBool($value);
                    break;
                case 'option':
                    // A bare `--option` carries no key=value, so it reaches the malformed
                    // warning as an empty entry rather than vanishing.
                    $arguments['options'][] = is_string($value) ? $value : '';
                    break;
            }
        }

        return $arguments;
    }
}
