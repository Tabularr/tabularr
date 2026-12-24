<?php

declare(strict_types=1);

namespace App\Config\Cli;

use App\Config\CliOptions;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;

/**
 * The per-run master options, and the single owner of every value that belongs to one run
 * rather than to the installation.
 *
 * Hanging these knobs off {@see \App\Config\Config} makes one object serve two
 * incompatible lifetimes. The deployment configuration is process-scoped and effectively
 * immutable, while a flag such as `dry_run` changes with every job a task-worker drains.
 * `Config` is the deployment config plus the app-settings seam, and everything per-run
 * lives here.
 *
 * This class owns the whole precedence chain, which docs/TASK_ENGINE.md documents
 * end-to-end and {@see \Tests\Unit\Config\TaskOptionPrecedenceTest} pins.
 *
 * Tier 1 is the engine baseline, which is {@see CliOptions}' own property initializers.
 * Tier 2 is the `app_settings` master defaults, the `tasks.default_*` keys, applied through
 * {@see applyMasterDefaults()}. Tier 3 is the task's `#[Task(defaults: …)]`, applied
 * through {@see setScriptDefaults()}. Tier 4 is the preset and tier 5 is the per-run value
 * from the Run Task panel, the API, a webhook or a CLI `--option`. Both also go through
 * {@see setScriptDefaults()} and win by arriving last.
 *
 * An explicit command-line flag outranks all five, for the run the command line started and for
 * no other. {@see applyCliOverrides()} records each parsed flag in `$cliOverrides`, and
 * {@see setScriptDefaults()} then refuses to write that key. A process goes on to take other runs
 * from the queue, and those keep only the options that describe the process, such as what its
 * console shows, see {@see OptionSpec::$ofProcess}.
 *
 * Read it live and never latch it. This object is a container singleton and
 * {@see beginRun()} rebuilds its state at every run boundary. Holding the instance is
 * correct and expected, and copying a value out of it into a constructor-assigned property
 * is not. `ContainerTaskInstantiator` memoizes a task and one worker drains many jobs, so a
 * constructor read latches the first job's flags for the life of the process.
 * `SplitMultiEpisodeFile` and `FixSubtitleFiles` both carried that defect. Read the getter at
 * use time.
 *
 * It is deliberately not `final`, because a unit test mocks it, the same reason
 * {@see \App\Config\Config} is not final either.
 */
class RunOptions
{
    /**
     * The mutable per-run state. {@see beginRun()} replaces it wholesale rather than
     * accumulating it, so one job cannot inherit the previous job's flags.
     */
    private CliOptions $cliOptions;

    /**
     * The keys the command line or the program itself decides for the current run, as a set. An
     * entry here makes {@see setScriptDefaults()} skip the key. {@see beginRun()} builds it anew.
     *
     * @var array<string, true>
     */
    private array $cliOverrides = [];

    /**
     * The override keys {@see setScriptDefaults()} has applied for the current run, as a
     * set. It is cleared at each run boundary.
     *
     * @var array<string, true>
     */
    private array $scriptDefaultKeys = [];

    /**
     * The `app_settings` map last handed to {@see applyMasterDefaults()}, kept so
     * {@see beginRun()} can re-apply tier 2 over the freshly rebuilt {@see CliOptions}. It
     * is process-scoped, like the overlay it comes from.
     *
     * @var array<string, mixed>
     */
    private array $masterDefaultSettings = [];

    /** `global_config.skip_hidden` when set, and null when absent. See {@see isSkipHidden()}. */
    private ?bool $skipHiddenFromConfig = null;

    /**
     * Whether the run whose log scope is open writes log files, with the token that ends the
     * choice, or null between runs. See {@see decideRunLogFile()}.
     *
     * @var array{token: object, writes: bool}|null
     */
    private ?array $runLogFile = null;

    /**
     * @param array<string, mixed> $cliArguments this process's own command-line arguments,
     *        keyed by option cliKey, as parsed by {@see CliArgsParser}. They are retained
     *        rather than merely applied, because the run boundary of the run they started
     *        establishes them again. The parameter is required rather than defaulted, because
     *        PHP-DI never injects an optional constructor parameter and a default here would
     *        build the all-defaults instance in the container without anyone noticing.
     * @param array<string, mixed> $programArguments the options a program in bin/ gives its own
     *        start, keyed by cliKey, such as the plain console of the task worker. They outrank the
     *        command line and hold for every run of the process.
     * @param bool $startedByRunWithoutLogFile whether a run whose Write to Log File option is off
     *        started this process, which then writes no log file either.
     */
    public function __construct(
        private readonly array $cliArguments,
        private readonly array $programArguments = [],
        private readonly bool $startedByRunWithoutLogFile = false,
    ) {
        $this->cliOptions = new CliOptions();
        $this->applyCliOverrides(true);
    }

    /**
     * Start a new run, rebuilding the per-run flag state from scratch.
     *
     * The per-run state is derived rather than accumulated. This discards the previous
     * run's flags and target paths, then rebuilds from the process-scoped inputs in
     * precedence order: the engine baseline, the `app_settings` master defaults, this run's
     * own overrides, and last the explicit CLI flags, which outrank all of them.
     *
     * The command line belongs to the run it started. A process that was started with
     * `--dir A` goes on to take queued runs, and a run of one file that also got folder A
     * would change or delete files nobody asked it to touch, so such a run gets only the
     * options that describe the process.
     *
     * Re-applying the master defaults here is what makes tier 2 survive.
     * {@see applyMasterDefaults()} pushes `tasks.default_*` into CliOptions once at
     * hydration, and this method throws that CliOptions away. Without the re-apply the
     * first job honors the Settings, Tasks defaults and every job after it falls back to
     * the bare baseline without saying so.
     *
     * Task-specific options are not this class's to reset. They live in
     * {@see \App\Tasks\Execution\TaskRunOptions}, whose
     * {@see \App\Tasks\Execution\TaskRunOptions::initialize()} replaces them for each job, so
     * they cannot outlive a job in the first place.
     *
     * It exists because a task-worker process chains many jobs, with
     * {@see \App\Tasks\Execution\TaskWorkerService::runJob()} looping on claimNextEligible,
     * and this object is a container singleton. Without a run boundary each job starts from
     * the previous job's leftovers. {@see setScriptDefaults()} writes only the keys it is
     * handed, so a flag the next job says nothing about keeps the last job's value.
     *
     * @param array<string, mixed> $overrides this run's options, keyed by overrideKey
     * @param bool $ofCommandLine whether this is the run the process was started for, rather
     *        than one it took from the queue afterwards
     */
    public function beginRun(array $overrides = [], bool $ofCommandLine = false): void
    {
        // Tier 1 is the engine baseline, which is CliOptions' own property initializers.
        $this->cliOptions = new CliOptions();

        // These are discarded with the CliOptions they described. A per-run value belongs
        // to the run that supplied it, and a stale entry here would keep the previous job's
        // option outranking an automatic setting for every job after it.
        $this->scriptDefaultKeys = [];
        $this->cliOverrides = [];

        // Tier 2 is the Settings, Tasks master defaults, which the discarded CliOptions was
        // carrying.
        $this->applyMasterDefaults($this->masterDefaultSettings);

        // The CLI flags come before the run's own options. applyCliOverrides() records each one
        // in $cliOverrides, which is what makes setScriptDefaults() skip it below.
        $this->applyCliOverrides($ofCommandLine);
        $this->setScriptDefaults($overrides);
    }

    /**
     * Apply the parsed command line, and over it what the program set itself, to
     * {@see CliOptions} and record which keys they claimed.
     *
     * It reads each parsed value by its option cliKey, such as 'dry-run', and records the
     * corresponding overrideKey so {@see setScriptDefaults()} leaves it alone.
     *
     * @param bool $ofCommandLine whether the run is the one the command line started. Any other
     *        run takes from the command line only the options that describe the process.
     */
    private function applyCliOverrides(bool $ofCommandLine): void
    {
        foreach ((new OptionSpecRegistry())->all() as $spec) {
            if ($spec->apply === null || $spec->overrideKey === null) {
                continue;
            }
            $value = $this->programArguments[$spec->cliKey]
                ?? ($ofCommandLine || $spec->ofProcess ? $this->cliArguments[$spec->cliKey] ?? null : null);
            if ($value === null) {
                continue;
            }
            ($spec->apply)($this->cliOptions, $value);
            $this->cliOverrides[$spec->overrideKey] = true;
        }
    }

    /**
     * Override run options programmatically, respecting CLI precedence.
     *
     * It is keyed by overrideKey, such as 'dry_run', and each value is applied only when
     * the same option was not already set explicitly on the command line. A key no
     * {@see OptionSpecRegistry} spec knows is ignored, because a task-specific option
     * travels on {@see \App\Tasks\Execution\TaskRunOptions} instead.
     *
     * @param array<string, mixed> $overrides the options to override, keyed by overrideKey
     */
    public function setScriptDefaults(array $overrides): void
    {
        foreach ((new OptionSpecRegistry())->all() as $spec) {
            if ($spec->apply === null || $spec->overrideKey === null) {
                continue;
            }
            if (!isset($overrides[$spec->overrideKey]) || isset($this->cliOverrides[$spec->overrideKey])) {
                continue;
            }
            ($spec->apply)($this->cliOptions, $overrides[$spec->overrideKey]);
            $this->scriptDefaultKeys[$spec->overrideKey] = true;
        }
    }

    /**
     * Whether the command line, or the program itself, decides this key for the current run.
     *
     * It is public because {@see \App\Config\Config::getMediaInfoWorkers()} resolves across
     * both stores, the run tiers here and `global_config.mediainfo_workers`, and has to
     * know which side is speaking.
     */
    public function hasCliOverride(string $overrideKey): bool
    {
        return isset($this->cliOverrides[$overrideKey]);
    }

    /**
     * Whether {@see setScriptDefaults()} gave this key a per-run value.
     *
     * It is needed because a per-run value is indistinguishable from the engine baseline
     * once applied, since both are CliOptions state, and the two sit at opposite ends of
     * the precedence chain. Only an automatic setting has to care. It must yield to a
     * per-run option, which is the webhook and batch-context path, while still outranking
     * the bare baseline.
     */
    public function hasScriptDefault(string $overrideKey): bool
    {
        return isset($this->scriptDefaultKeys[$overrideKey]);
    }

    /**
     * The user-tunable master run-option defaults, mapping an `app_settings` key onto the
     * {@see OptionSpecRegistry} overrideKey it seeds. They are edited on Settings, Tasks.
     *
     * This map is the whole list. A master option earns an entry here only when it deserves
     * a user-tunable default, and everything else keeps its engine baseline.
     */
    public const array MASTER_DEFAULT_SETTINGS = [
        'tasks.default_skip_processed' => 'skip_processed',
        'tasks.default_check_file_use' => 'check_file_use',
        'tasks.default_delay_seconds' => 'delay_seconds',
        'tasks.default_file_time_limit_seconds' => 'file_time_limit_seconds',
        'tasks.default_run_time_limit_seconds' => 'run_time_limit_seconds',
        'tasks.version_tag.enabled' => 'update_version_tag',
        // Rename defaults apply before task, preset and run choices.
        'tasks.default_rename_in_media_manager' => 'rename_in_media_manager',
        FinishedOutput::SETTING => FinishedOutput::OPTION,
    ];

    /**
     * Apply the `app_settings` master defaults, tier 2, over the engine baseline, tier 1,
     * once per run and before any task-level option is applied.
     *
     * It is not done in the getters. A getter such as `isSkipProcessed()` consulting
     * `tasks.default_*` on every read yields only to an explicit CLI flag, and a
     * web-launched job never sets `cliOverrides`, so the Settings, Tasks value beats the
     * option the user just chose in the Run Task panel without saying so. That is a lower
     * tier overriding a higher one. Applying the overlay here, at hydration, gives the
     * intended order: the baseline, then these settings, then the `#[Task]` defaults, then
     * the preset, then the per-run options.
     *
     * Each later tier calls {@see setScriptDefaults()} and wins by arriving last, while an
     * explicit CLI flag beats everything through `cliOverrides`.
     * {@see \Tests\Unit\Config\TaskOptionPrecedenceTest} pins the whole chain.
     *
     * {@see \App\Config\Loading\ConfigSettingsHydrator::hydrate()} calls it, as the one place
     * that owns both overlays. It is safe to call repeatedly, which the CLI path does by
     * hydrating twice, because it is a pure function of the settings map.
     *
     * The map itself is retained so {@see beginRun()} can re-apply it after rebuilding
     * {@see CliOptions}. It is the settings overlay, which is process-scoped, so a run
     * boundary must not drop it.
     *
     * @param array<string, mixed> $settings the `app_settings` rows, as the hydrator loaded
     *        them
     */
    public function applyMasterDefaults(array $settings): void
    {
        $this->masterDefaultSettings = $settings;

        $overrides = [];
        foreach (self::MASTER_DEFAULT_SETTINGS as $settingKey => $overrideKey) {
            $overrides[$overrideKey] = array_key_exists($settingKey, $settings)
                ? $settings[$settingKey]
                : SettingsRegistry::defaultFor($settingKey);
        }

        // Routed through setScriptDefaults() so the settings overlay uses the same
        // respect-cliOverrides + Cast-per-spec path as every other tier. app_settings
        // stores '1'/'0' strings; each OptionSpec's apply closure coerces them.
        $this->setScriptDefaults($overrides);
    }

    /**
     * Push `global_config.skip_hidden` in from the config.json document.
     *
     * {@see \App\Config\Config} calls it at boot and again on every
     * `refreshFromDocument()`, so a config.json write by the app reaches a long-lived worker
     * without a restart. Null means the key is absent from the document, which is not the same as
     * `false`. See {@see isSkipHidden()}.
     */
    public function applyConfigDocumentValues(?bool $skipHidden): void
    {
        $this->skipHiddenFromConfig = $skipHidden;
    }

    /** @return string[] */
    public function getDirectories(): array
    {
        return $this->cliOptions->getDirectories();
    }

    /** @return string[] */
    public function getFiles(): array
    {
        return $this->cliOptions->getFiles();
    }

    /**
     * The files the run names a page at a time, in place of {@see getFiles()}, or null. A run that
     * names its files by pages names no other file or folder.
     */
    public function getNamedFilePages(): ?NamedFilePages
    {
        return $this->cliOptions->getNamedFilePages();
    }

    /** Names the run's files by pages, until the next run begins. */
    public function setNamedFilePages(?NamedFilePages $pages): void
    {
        $this->cliOptions->setNamedFilePages($pages);
    }

    /** Whether the run names files, in a list or by pages. It is final, so a double of the run's options answers it from the files it is given. */
    final public function namesFiles(): bool
    {
        return $this->getFiles() !== [] || $this->getNamedFilePages() !== null;
    }

    /** @return string[] */
    public function getIncludePaths(): array
    {
        return $this->cliOptions->getIncludePaths();
    }

    /** @return string[] */
    public function getExcludePaths(): array
    {
        return $this->cliOptions->getExcludePaths();
    }

    /** @return string[] */
    public function getIncludeFilenames(): array
    {
        return $this->cliOptions->getIncludeFilenames();
    }

    /** @return string[] */
    public function getExcludeFilenames(): array
    {
        return $this->cliOptions->getExcludeFilenames();
    }

    /** @return string[] */
    public function getIncludeExtensions(): array
    {
        return $this->cliOptions->getIncludeExtensions();
    }

    /**
     * Replace include_extensions after {@see \App\Library\Exclusions\ExtensionListParser}
     * expansion. Bypasses {@see setScriptDefaults()} CLI-override protection: this is
     * the same option rewritten, not a competing tier.
     *
     * @param string[] $includeExtensions
     */
    public function replaceIncludeExtensions(array $includeExtensions): void
    {
        $this->cliOptions->setIncludeExtensions($includeExtensions);
    }

    /**
     * Replace the run's folders with the same folders in the spelling the library stores.
     * See {@see replaceIncludeExtensions()}.
     *
     * @param string[] $directories
     */
    public function replaceDirectories(array $directories): void
    {
        $this->cliOptions->setDirectories($directories);
    }

    /**
     * Replace exclude_extensions after group expansion. See {@see replaceIncludeExtensions()}.
     *
     * @param string[] $excludeExtensions
     */
    public function replaceExcludeExtensions(array $excludeExtensions): void
    {
        $this->cliOptions->setExcludeExtensions($excludeExtensions);
    }

    /** @return string[] */
    public function getRequiredTitleTags(): array
    {
        return $this->cliOptions->getRequiredTitleTags();
    }

    /** @return string[] */
    public function getExcludedTitleTags(): array
    {
        return $this->cliOptions->getExcludedTitleTags();
    }

    public function getRequiredTitleTagMode(): string
    {
        return $this->cliOptions->getRequiredTitleTagMode();
    }

    /** @return string[] */
    public function getExcludeExtensions(): array
    {
        return $this->cliOptions->getExcludeExtensions();
    }

    public function isLogReasoning(): bool
    {
        return $this->cliOptions->isLogReasoning();
    }

    public function isDryRun(): bool
    {
        return $this->cliOptions->isDryRun();
    }

    public function isIgnoreErrors(): bool
    {
        return $this->cliOptions->isIgnoreErrors();
    }

    public function isSilent(): bool
    {
        return $this->cliOptions->isSilent();
    }

    public function isDebug(): bool
    {
        return $this->cliOptions->isDebug();
    }

    public function isErrorsOnly(): bool
    {
        return $this->cliOptions->isErrorsOnly();
    }

    /**
     * The precedence mirrors {@see \App\Config\Config::getMediaInfoWorkers()}. An explicit
     * CLI flag wins, then `global_config.skip_hidden` when it is set, and otherwise the
     * engine baseline. config.json is the only stored owner, and there is deliberately no
     * `app_settings` overlay here. See CODING_STANDARDS "Settings storage — one owner per
     * key".
     */
    public function isSkipHidden(): bool
    {
        if (isset($this->cliOverrides['skip_hidden'])) {
            return $this->cliOptions->isSkipHidden();
        }
        if ($this->skipHiddenFromConfig !== null) {
            return $this->skipHiddenFromConfig;
        }
        return $this->cliOptions->isSkipHidden();
    }

    public function isSkipProcessed(): bool
    {
        return $this->cliOptions->isSkipProcessed();
    }

    public function isRemoveTempTracks(): bool
    {
        return $this->cliOptions->isRemoveTempTracks();
    }

    /** The run's File List Source as set, before `FileSource::effective()` reads the launch. */
    public function getFileSource(): string
    {
        return $this->cliOptions->getFileSource();
    }

    /** Whether a person, a schedule or the CLI started the run, which File List Source's Automatic reads. */
    public function isStartedByPersonOrSchedule(): bool
    {
        return $this->cliOptions->isStartedByPersonOrSchedule();
    }

    /**
     * Record who started the run. A worker calls it once the run's options are applied, and
     * {@see beginRun()} resets it to the CLI baseline for the next run.
     */
    public function setStartedByPersonOrSchedule(bool $startedByPersonOrSchedule): void
    {
        $this->cliOptions->setStartedByPersonOrSchedule($startedByPersonOrSchedule);
    }

    /** Whether a schedule started the run, which runs again over the same files and so takes later what this run leaves out. */
    public function isStartedBySchedule(): bool
    {
        return $this->cliOptions->isStartedBySchedule();
    }

    /** Record whether a schedule started the run, as {@see setStartedByPersonOrSchedule()} records who did. */
    public function setStartedBySchedule(bool $startedBySchedule): void
    {
        $this->cliOptions->setStartedBySchedule($startedBySchedule);
    }

    /** The trigger source of the job this run carries out, such as `bazarr`, or `manual` for a CLI run. */
    public function getTriggerSource(): string
    {
        return $this->cliOptions->getTriggerSource();
    }

    /**
     * Record the trigger source of the job this run carries out. A worker calls it once the
     * run's options are applied, and {@see beginRun()} resets it to `manual` for the next run.
     */
    public function setTriggerSource(string $triggerSource): void
    {
        $this->cliOptions->setTriggerSource($triggerSource);
    }

    /** The run this run retries, whose File List Source a retry keeps, or null for a run that is not a retry. */
    public function getRetriedJobId(): ?int
    {
        return $this->cliOptions->getRetriedJobId();
    }

    /**
     * The staged outputs this run replaces, as Run Again with Other Options and Adjust Cuts name
     * them, or none. The staging skip lets their files through, and each is rejected once the run's
     * new output for its file exists.
     *
     * @return list<int>
     */
    public function getReplacedStagedIds(): array
    {
        return $this->cliOptions->getReplacedStagedIds();
    }

    /** @param list<int> $replacedStagedIds */
    public function setReplacedStagedIds(array $replacedStagedIds): void
    {
        $this->cliOptions->setReplacedStagedIds($replacedStagedIds);
    }

    /**
     * Record the run this run retries. A worker calls it with the job's own record, and
     * {@see beginRun()} clears it for the next run.
     */
    public function setRetriedJobId(?int $retriedJobId): void
    {
        $this->cliOptions->setRetriedJobId($retriedJobId);
    }

    /**
     * Whether the run reads the Detailed MediaInfo of each file that waits for it before it acts
     * on the file, as a run a trigger starts does, although a person started it. Read Detailed
     * MediaInfo and Run Again starts such a run.
     */
    public function readsDetailedMediaInfoFirst(): bool
    {
        return $this->cliOptions->readsDetailedMediaInfoFirst();
    }

    /**
     * Record whether the run reads the Detailed MediaInfo of a file that waits for it. A worker
     * calls it with the job's origin, and {@see beginRun()} resets it to false for the next run.
     */
    public function setReadsDetailedMediaInfoFirst(bool $readsDetailedMediaInfoFirst): void
    {
        $this->cliOptions->setReadsDetailedMediaInfoFirst($readsDetailedMediaInfoFirst);
    }

    /**
     * Whether the run walks its folders although its File List Source left the choice to a task
     * that reads the library, because a folder of the run is outside every library or a library
     * it reaches has not finished its first scan. The task then checks each file itself, because
     * its query did not choose them. {@see beginRun()} resets it for the next run.
     */
    public function walksWhereTheLibraryLacksFiles(): bool
    {
        return $this->cliOptions->walksWhereTheLibraryLacksFiles();
    }

    /** Record that the run walks where the library lacks its files, which {@see BatchFileDiscoverer::source()} decides. */
    public function setWalksWhereTheLibraryLacksFiles(bool $walks): void
    {
        $this->cliOptions->setWalksWhereTheLibraryLacksFiles($walks);
    }

    /** The dry run this run carries out for real, whose File List Source it keeps, or null. */
    public function getRealRunOfJobId(): ?int
    {
        return $this->cliOptions->getRealRunOfJobId();
    }

    /**
     * Record the dry run this run carries out for real. A worker calls it with the job's own
     * record, and {@see beginRun()} clears it for the next run.
     */
    public function setRealRunOfJobId(?int $realRunOfJobId): void
    {
        $this->cliOptions->setRealRunOfJobId($realRunOfJobId);
    }

    public function isShowProgress(): bool
    {
        return $this->cliOptions->isShowProgress();
    }

    public function isPerfTrace(): bool
    {
        return $this->cliOptions->isPerfTrace();
    }

    public function isCheckFileUse(): bool
    {
        return $this->cliOptions->isCheckFileUse();
    }

    public function isUpdateVersionTag(): bool
    {
        return $this->cliOptions->isUpdateVersionTag();
    }

    /**
     * Should this run ask the connections that cover what it changed to rescan it?
     *
     * Read live at the moment of the broadcast, never latched: this object is a container
     * singleton and one worker drains many jobs, so a constructor read would freeze the
     * first job's answer for every job after it.
     */
    public function isAskConnectionsToRescan(): bool
    {
        return $this->cliOptions->isAskConnectionsToRescan();
    }

    /**
     * Should a title this run changed be renamed to the names Sonarr or Radarr suggests? It
     * takes effect only beside {@see isAskConnectionsToRescan()}, because the names come from
     * the rescan.
     */
    public function isRenameInMediaManager(): bool
    {
        return $this->cliOptions->isRenameInMediaManager();
    }

    /**
     * What happens to a verified output: installed at once, held in Staged Files for Accept or
     * Reject, or held only when the task is unsure of it. Only a task that declares
     * `stagesOutput` reads it, and a value that names no choice reads as Install, the baseline.
     */
    public function getFinishedOutput(): FinishedOutput
    {
        return FinishedOutput::fromStored($this->cliOptions->getFinishedOutput()) ?? FinishedOutput::registered();
    }

    /** {@see getFinishedOutput()} as its stored value, which the option panel shows. */
    public function getFinishedOutputValue(): string
    {
        return $this->getFinishedOutput()->value;
    }

    /**
     * The stored value of the Finished Output setting, whatever this run's own value is, which a
     * task's declared value is compared with. See {@see FinishedOutput::underSetting()}.
     */
    public function getFinishedOutputSettingValue(): string
    {
        return (FinishedOutput::fromStored($this->masterDefaultSettings[FinishedOutput::SETTING] ?? null) ?? FinishedOutput::registered())->value;
    }

    /** The run's Write to Log File option. What a log file takes now is {@see logsToFile()}. */
    public function isWriteLogFile(): bool
    {
        return $this->cliOptions->isWriteLogFile();
    }

    /**
     * Says whether the run that starts now writes log files, until the returned function is called.
     *
     * The choice belongs to the run's log scope and not to its options, because the options are
     * applied after the scope opens and stay applied after it closes. A worker writes its own lines
     * before and after a run that writes none, and the next run in the process has its own choice.
     * A function whose run was replaced by a later one ends nothing.
     *
     * @return \Closure(): void
     */
    public function decideRunLogFile(bool $writes): \Closure
    {
        $token = new \stdClass();
        $this->runLogFile = ['token' => $token, 'writes' => $writes];

        return function () use ($token): void {
            if (($this->runLogFile['token'] ?? null) === $token) {
                $this->runLogFile = null;
            }
        };
    }

    /**
     * Ends the choice of a run that a fatal error stopped before its log scope could close, so the
     * log files take what this process still says.
     */
    public function endRunLogFile(): void
    {
        $this->runLogFile = null;
    }

    /**
     * Whether a log file takes this process's lines now: the choice of the run whose log scope is
     * open, and outside one what the program, its command line, or the run that started it says.
     */
    public function logsToFile(): bool
    {
        return $this->runLogFile['writes']
            ?? Cast::toBool($this->programArguments['write-log-file'] ?? $this->cliArguments['write-log-file'] ?? !$this->startedByRunWithoutLogFile, true);
    }

    public function isFormatting(): bool
    {
        return $this->cliOptions->isFormatting();
    }

    public function getDelaySeconds(): int
    {
        return $this->cliOptions->getDelaySeconds();
    }

    /**
     * The seconds before this run is abandoned, where 0 means unlimited. It resolves
     * through the normal chain: the baseline, the `tasks.default_file_time_limit_seconds` setting,
     * the task's `#[Task]` default, then the run's own `file_time_limit_seconds` option.
     */
    public function getFileTimeLimitSeconds(): int
    {
        return $this->cliOptions->getFileTimeLimitSeconds();
    }

    public function getRunTimeLimitSeconds(): int
    {
        return $this->cliOptions->getRunTimeLimitSeconds();
    }

    public function isRunAll(): bool
    {
        return $this->cliOptions->isRunAll();
    }

    /**
     * The run-tier `mediainfo_workers` value alone, meaning the engine baseline as amended
     * by the CLI flag and this run's options.
     *
     * It is not the effective worker count. `mediainfo_workers` is one of two options that
     * also has a config.json store and an Automatic mode, so the tiers below this one live
     * on {@see \App\Config\Config}. Every consumer reads
     * {@see \App\Config\Config::getMediaInfoWorkers()} instead.
     */
    public function getMediaInfoWorkers(): int
    {
        return $this->cliOptions->getMediaInfoWorkers();
    }

    /** @return string[] */
    public function getDefines(): array
    {
        return $this->cliOptions->getDefines();
    }

    /** @return string[] */
    public function getFilters(): array
    {
        return $this->cliOptions->getFilters();
    }

    public function getBatchMode(): ?string
    {
        return $this->cliOptions->getBatchMode();
    }
}
