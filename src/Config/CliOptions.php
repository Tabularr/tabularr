<?php

declare(strict_types=1);

namespace App\Config;

use App\Config\Cli\NamedFilePages;

/**
 * The engine baseline for every master run option, which is tier 1 of the precedence chain
 * documented in {@see \App\Config\Cli\RunOptions::applyMasterDefaults()}.
 *
 * These property initializers are the defaults. Seeding them from a `defaults` section in
 * config.json makes the same knob settable from two stores, config.json and `app_settings`,
 * and leaves a fresh install and a live deployment disagreeing about what the default is. A
 * user-tunable master default therefore has one home, the `app_settings` `tasks.default_*`
 * keys, applied over these by {@see \App\Config\Cli\RunOptions::applyMasterDefaults()}. See
 * docs/TASK_ENGINE.md "Task options".
 *
 * A baseline is deliberately neutral rather than a policy. The filter lists start empty so
 * the engine selects everything, and each task narrows the set through its own
 * `#[Task(defaults: ['include_extensions' => …])]`. A baseline of `include_extensions: "mkv"` is what
 * forced LibraryScanSystemTask and LibraryScanCliRunner to override it back to `[]`.
 */
class CliOptions
{
    /** @var string[] */
    private array $directories = [];
    /** @var string[] */
    private array $files = [];

    /** @var string[] */
    private array $includePaths = [];
    /** @var string[] */
    private array $excludePaths = [];

    /** @var string[] */
    private array $includeFilenames = [];
    /** @var string[] */
    private array $excludeFilenames = [];

    /** @var string[] */
    private array $includeExtensions = [];
    /** @var string[] */
    private array $excludeExtensions = [];
    /** @var string[] */
    private array $requiredTitleTags = [];
    /** @var string[] */
    private array $excludedTitleTags = [];
    private string $requiredTitleTagMode = 'any';

    private bool $logReasoning = false;
    private bool $dryRun = false;
    private bool $ignoreErrors = false;
    private bool $silent = false;
    private bool $debug = false;
    private bool $errorsOnly = false;
    private bool $skipHidden = true;
    private bool $skipProcessed = true;
    private bool $removeTempTracks = true;
    /** Where a run finds the files in its folders, one of `FileSource`'s values. */
    private string $fileSource = 'automatic';
    /**
     * Whether a person, a schedule or the CLI started the run. A worker run sets it from the
     * job's trigger source, and a CLI run keeps the baseline.
     */
    private bool $startedByPersonOrSchedule = true;
    /** Whether a schedule started the run, at its time, as a catch-up, or from Run Now. A CLI run keeps false. */
    private bool $startedBySchedule = false;
    /** The trigger source of the job a worker run carries out, such as `bazarr`, or `manual` for a CLI run. */
    private string $triggerSource = 'manual';
    /** The run a worker run retries, which it keeps its File List Source from, or null. */
    private ?int $retriedJobId = null;
    /**
     * The staged outputs this run replaces, which StagedRerun names. See TaskJob::REPLACES_STAGED_OPTION.
     *
     * @var list<int>
     */
    private array $replacedStagedIds = [];
    /** Whether the run reads the Detailed MediaInfo of a file that waits for it, which Read Detailed MediaInfo and Run Again asks for. A CLI run keeps false. */
    private bool $readsDetailedMediaInfoFirst = false;
    /** Whether the run walks its folders although its File List Source left the choice to the task, because the library database does not hold their files yet. */
    private bool $walksWhereTheLibraryLacksFiles = false;
    /** The dry run a worker run carries out for real, which it keeps its File List Source from, or null. */
    private ?int $realRunOfJobId = null;

    /** The files the run names a page at a time in place of its list of files, or null. */
    private ?NamedFilePages $namedFilePages = null;
    private bool $showProgress = true;
    /** Collect and print the PerfTrace per-segment breakdown at the end of a run, under `--perf-trace`. */
    private bool $perfTrace = false;
    private bool $checkFileUse = true;
    private bool $updateVersionTag = false;
    /**
     * Push the changed paths to Sonarr, Radarr and Lidarr once a title group finishes.
     *
     * Both push baselines are `true`, and the connection is the consent. Each media manager
     * and media server connection's Scan Requests choice decides whether it hears about this
     * app's changes, so a scheduled, preset, webhook or CLI run, which never shows the Run
     * Task panel, still reaches exactly the connections that asked. A `false` here left
     * Sonarr and Radarr unaware of every file a webhook run renamed. A dialog uncheck or an
     * explicit run value still turns one run's requests off. See docs/CONNECTIONS.md "Scan
     * requests".
     */
    private bool $askConnectionsToRescan = true;
    private bool $renameInMediaManager = false;
    /**
     * What a task that can stage does with a verified output, one of FinishedOutput's values:
     * install it at once, hold it in Staged Files for Accept or Reject, or hold it only when the
     * task is unsure of it. See docs/TASK_ENGINE.md "Staged output".
     */
    private string $finishedOutput = 'install';
    private bool $writeLogFile = true;
    private bool $formatting = true;
    private bool $runAll = false;
    private int $delaySeconds = 0;
    /** Per-file elapsed time limit, before settings and task defaults apply. Zero means unlimited. */
    private int $fileTimeLimitSeconds = SettingsRegistry::TASK_FILE_TIME_LIMIT_SECONDS;
    /** Per-run elapsed time limit, before higher option tiers apply. Zero means unlimited. */
    private int $runTimeLimitSeconds = SettingsRegistry::TASK_RUN_TIME_LIMIT_SECONDS;
    private int $mediainfoWorkers = 4;
    /** @var string[] */
    private array $defines = [];
    /** @var string[] */
    private array $filters = [];
    private ?string $batchMode = null;


    /** @return string[] */
    public function getDirectories(): array
    {
        return $this->directories;
    }

    /** @return string[] */
    public function getFiles(): array
    {
        return $this->files;
    }

    /** @return string[] */
    public function getIncludePaths(): array
    {
        return $this->includePaths;
    }

    /** @return string[] */
    public function getExcludePaths(): array
    {
        return $this->excludePaths;
    }

    /** @return string[] */
    public function getIncludeFilenames(): array
    {
        return $this->includeFilenames;
    }

    /** @return string[] */
    public function getExcludeFilenames(): array
    {
        return $this->excludeFilenames;
    }

    /** @return string[] */
    public function getIncludeExtensions(): array
    {
        return $this->includeExtensions;
    }

    /** @return string[] */
    public function getExcludeExtensions(): array
    {
        return $this->excludeExtensions;
    }

    /** @return string[] */
    public function getRequiredTitleTags(): array
    {
        return $this->requiredTitleTags;
    }

    /** @return string[] */
    public function getExcludedTitleTags(): array
    {
        return $this->excludedTitleTags;
    }

    public function getRequiredTitleTagMode(): string
    {
        return $this->requiredTitleTagMode;
    }

    public function isLogReasoning(): bool
    {
        return $this->logReasoning;
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    public function isIgnoreErrors(): bool
    {
        return $this->ignoreErrors;
    }

    public function isSilent(): bool
    {
        return $this->silent;
    }

    public function isDebug(): bool
    {
        return $this->debug;
    }

    public function isErrorsOnly(): bool
    {
        return $this->errorsOnly;
    }

    public function isSkipHidden(): bool
    {
        return $this->skipHidden;
    }

    public function isSkipProcessed(): bool
    {
        return $this->skipProcessed;
    }

    public function isRemoveTempTracks(): bool
    {
        return $this->removeTempTracks;
    }

    public function getFileSource(): string
    {
        return $this->fileSource;
    }

    public function isStartedByPersonOrSchedule(): bool
    {
        return $this->startedByPersonOrSchedule;
    }

    public function isStartedBySchedule(): bool
    {
        return $this->startedBySchedule;
    }

    public function getTriggerSource(): string
    {
        return $this->triggerSource;
    }

    public function getRetriedJobId(): ?int
    {
        return $this->retriedJobId;
    }

    /** @return list<int> */
    public function getReplacedStagedIds(): array
    {
        return $this->replacedStagedIds;
    }

    /** @param list<int> $replacedStagedIds */
    public function setReplacedStagedIds(array $replacedStagedIds): void
    {
        $this->replacedStagedIds = $replacedStagedIds;
    }

    public function readsDetailedMediaInfoFirst(): bool
    {
        return $this->readsDetailedMediaInfoFirst;
    }

    public function walksWhereTheLibraryLacksFiles(): bool
    {
        return $this->walksWhereTheLibraryLacksFiles;
    }

    public function getRealRunOfJobId(): ?int
    {
        return $this->realRunOfJobId;
    }

    public function isShowProgress(): bool
    {
        return $this->showProgress;
    }

    public function isPerfTrace(): bool
    {
        return $this->perfTrace;
    }

    public function isCheckFileUse(): bool
    {
        return $this->checkFileUse;
    }

    public function isUpdateVersionTag(): bool
    {
        return $this->updateVersionTag;
    }

    public function isAskConnectionsToRescan(): bool
    {
        return $this->askConnectionsToRescan;
    }

    public function isRenameInMediaManager(): bool
    {
        return $this->renameInMediaManager;
    }

    public function getFinishedOutput(): string
    {
        return $this->finishedOutput;
    }

    public function isWriteLogFile(): bool
    {
        return $this->writeLogFile;
    }

    public function isFormatting(): bool
    {
        return $this->formatting;
    }

    public function isRunAll(): bool
    {
        return $this->runAll;
    }

    public function getDelaySeconds(): int
    {
        return $this->delaySeconds;
    }

    public function getFileTimeLimitSeconds(): int
    {
        return $this->fileTimeLimitSeconds;
    }

    public function getRunTimeLimitSeconds(): int
    {
        return $this->runTimeLimitSeconds;
    }

    public function getMediaInfoWorkers(): int
    {
        return $this->mediainfoWorkers;
    }

    /** @return string[] */
    public function getDefines(): array
    {
        return $this->defines;
    }

    /** @return string[] */
    public function getFilters(): array
    {
        return $this->filters;
    }

    public function getBatchMode(): ?string
    {
        return $this->batchMode;
    }


    /** @param string[] $directories */
    public function setDirectories(array $directories): void
    {
        $this->directories = $directories;
    }

    /** @param string[] $files */
    public function setFiles(array $files): void
    {
        $this->files = $files;
    }

    /** @param string[] $includePaths */
    public function setIncludePaths(array $includePaths): void
    {
        $this->includePaths = $includePaths;
    }

    /** @param string[] $excludePaths */
    public function setExcludePaths(array $excludePaths): void
    {
        $this->excludePaths = $excludePaths;
    }

    /** @param string[] $includeFilenames */
    public function setIncludeFilenames(array $includeFilenames): void
    {
        $this->includeFilenames = $includeFilenames;
    }

    /** @param string[] $excludeFilenames */
    public function setExcludeFilenames(array $excludeFilenames): void
    {
        $this->excludeFilenames = $excludeFilenames;
    }

    /** @param string[] $includeExtensions */
    public function setIncludeExtensions(array $includeExtensions): void
    {
        $this->includeExtensions = $includeExtensions;
    }

    /** @param string[] $excludeExtensions */
    public function setExcludeExtensions(array $excludeExtensions): void
    {
        $this->excludeExtensions = $excludeExtensions;
    }

    /** @param string[] $tagKeys */
    public function setRequiredTitleTags(array $tagKeys): void
    {
        $this->requiredTitleTags = $tagKeys;
    }

    /** @param string[] $tagKeys */
    public function setExcludedTitleTags(array $tagKeys): void
    {
        $this->excludedTitleTags = $tagKeys;
    }

    public function setRequiredTitleTagMode(string $mode): void
    {
        $this->requiredTitleTagMode = $mode === 'all' ? 'all' : 'any';
    }

    /** @param string[] $defines */
    public function setDefines(array $defines): void
    {
        $this->defines = $defines;
    }

    /** @param string[] $filters */
    public function setFilters(array $filters): void
    {
        $this->filters = $filters;
    }

    public function setBatchMode(?string $batchMode): void
    {
        $this->batchMode = $batchMode;
    }

    public function setLogReasoning(bool $logReasoning): void
    {
        $this->logReasoning = $logReasoning;
    }

    public function setDryRun(bool $dryRun): void
    {
        $this->dryRun = $dryRun;
    }

    public function setIgnoreErrors(bool $ignoreErrors): void
    {
        $this->ignoreErrors = $ignoreErrors;
    }

    public function setSilent(bool $silent): void
    {
        $this->silent = $silent;
    }

    public function setDebug(bool $debug): void
    {
        $this->debug = $debug;
    }

    public function setErrorsOnly(bool $errorsOnly): void
    {
        $this->errorsOnly = $errorsOnly;
    }

    public function setSkipHidden(bool $skipHidden): void
    {
        $this->skipHidden = $skipHidden;
    }

    public function setSkipProcessed(bool $skipProcessed): void
    {
        $this->skipProcessed = $skipProcessed;
    }

    public function setRemoveTempTracks(bool $removeTempTracks): void
    {
        $this->removeTempTracks = $removeTempTracks;
    }

    public function setFileSource(string $fileSource): void
    {
        $this->fileSource = $fileSource;
    }

    public function setStartedByPersonOrSchedule(bool $startedByPersonOrSchedule): void
    {
        $this->startedByPersonOrSchedule = $startedByPersonOrSchedule;
    }

    public function setStartedBySchedule(bool $startedBySchedule): void
    {
        $this->startedBySchedule = $startedBySchedule;
    }

    public function setTriggerSource(string $triggerSource): void
    {
        $this->triggerSource = $triggerSource;
    }

    public function setRetriedJobId(?int $retriedJobId): void
    {
        $this->retriedJobId = $retriedJobId;
    }

    public function setReadsDetailedMediaInfoFirst(bool $readsDetailedMediaInfoFirst): void
    {
        $this->readsDetailedMediaInfoFirst = $readsDetailedMediaInfoFirst;
    }

    public function setWalksWhereTheLibraryLacksFiles(bool $walksWhereTheLibraryLacksFiles): void
    {
        $this->walksWhereTheLibraryLacksFiles = $walksWhereTheLibraryLacksFiles;
    }

    public function setRealRunOfJobId(?int $realRunOfJobId): void
    {
        $this->realRunOfJobId = $realRunOfJobId;
    }

    public function getNamedFilePages(): ?NamedFilePages
    {
        return $this->namedFilePages;
    }

    public function setNamedFilePages(?NamedFilePages $namedFilePages): void
    {
        $this->namedFilePages = $namedFilePages;
    }

    public function setShowProgress(bool $showProgress): void
    {
        $this->showProgress = $showProgress;
    }

    public function setPerfTrace(bool $perfTrace): void
    {
        $this->perfTrace = $perfTrace;
    }

    public function setCheckFileUse(bool $checkFileUse): void
    {
        $this->checkFileUse = $checkFileUse;
    }

    public function setUpdateVersionTag(bool $updateVersionTag): void
    {
        $this->updateVersionTag = $updateVersionTag;
    }

    public function setAskConnectionsToRescan(bool $askConnectionsToRescan): void
    {
        $this->askConnectionsToRescan = $askConnectionsToRescan;
    }

    public function setRenameInMediaManager(bool $renameInMediaManager): void
    {
        $this->renameInMediaManager = $renameInMediaManager;
    }

    public function setFinishedOutput(string $finishedOutput): void
    {
        $this->finishedOutput = $finishedOutput;
    }

    public function setWriteLogFile(bool $writeLogFile): void
    {
        $this->writeLogFile = $writeLogFile;
    }

    public function setFormatting(bool $formatting): void
    {
        $this->formatting = $formatting;
    }

    public function setRunAll(bool $runAll): void
    {
        $this->runAll = $runAll;
    }

    public function setDelaySeconds(int $delaySeconds): void
    {
        $this->delaySeconds = $delaySeconds;
    }

    public function setFileTimeLimitSeconds(int $fileTimeLimitSeconds): void
    {
        $this->fileTimeLimitSeconds = max(0, $fileTimeLimitSeconds);
    }

    public function setRunTimeLimitSeconds(int $runTimeLimitSeconds): void
    {
        $this->runTimeLimitSeconds = max(0, $runTimeLimitSeconds);
    }

    public function setMediaInfoWorkers(int $mediainfoWorkers): void
    {
        $this->mediainfoWorkers = max(1, $mediainfoWorkers);
    }


}
