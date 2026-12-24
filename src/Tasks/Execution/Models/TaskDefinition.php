<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Config\Cli\FinishedOutput;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRole;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Library\TitleTags\TitleTagRunEffect;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Contracts\TrackReplacement;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\TaskCategories;
use App\Tasks\Execution\TaskOptionHistory;

class TaskDefinition
{
    public const string SCOPE_USER = 'user';
    public const string SCOPE_SYSTEM = 'system';

    /**
     * A task key is eight lowercase hexadecimal characters with at least one letter. The
     * letter stops `json_decode()` and PHP array keys from turning a key into an integer.
     */
    public const string KEY_PATTERN = '/^(?=[0-9]*[a-f])[0-9a-f]{8}$/';

    private readonly int $parallelLimit;
    private readonly string $scope;
    private readonly TaskResultWording $resultWording;
    /** @var list<ExternalTool> */
    private readonly array $requiredTools;
    /** @var array<string, list<ExternalTool>> */
    private readonly array $toolsFor;

    /**
     * @param string $key The task's permanent identity, matching {@see self::KEY_PATTERN}.
     * @param string $className
     * @param string $label
     * @param string $description
     * @param bool $canRunParallel
     * @param bool $allowDuplicateWhileRunning
     * @param int $parallelLimit
     * @param string $scope
     * @param list<string> $conflictsWith
     * @param array<int|string, mixed> $optionsSchema
     * @param array<int|string, mixed> $defaultOptions
     * @param string $icon
     * @param string $category
     * @param bool $supportsMultiSelect
     * @param bool $offersUndo
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $resultColumns
     * @param bool $mutatesFiles
     * @param bool $writesFiles Whether the task can write a file outside every app directory.
     * @param bool $requiresPlan Cannot launch without a plan; hidden from the Task Picker.
     * @param class-string|null $planClass FQCN of the plan DTO, or null when the task takes no plan.
     * @param TaskResultProfile $resultProfile Declared result-wording profile (system scope forces System).
     * @param string $changeVerb Optional past participle for an accomplished change ("copied"); empty uses the profile default.
     * @param string $processedVerb Optional past participle for examined-but-not-accomplished ("processed"); empty uses the profile default.
     * @param bool $sharedOptions Whether the shared master-options section applies to this task.
     * @param list<string> $hiddenSharedOptions Master keys to omit for this task.
     * @param list<string> $acceptedSharedOptions Master keys honored even with the master section off.
     * @param bool $showInTaskPicker Whether the Run Task modal can fully author this launch.
     * @param list<ExternalTool> $requiredTools External binaries the task cannot run without.
     * @param bool $acceptsOutsideLibraryPaths Whether a target outside every library root is allowed.
     * @param list<array{column?: string, result?: string, sort?: 'asc'|'desc'}> $resultLayout
     * @param bool $stagesOutput Whether the task can hold its output in Staged Files.
     * @param array{message: string, type: 'info'|'warning'|'danger'}|null $notice
     * @param bool $readsTrash Whether the task walks the trash with no target naming it.
     * @param string|null $scanPreset The `ScanGates` preset a scan-family task runs, null for any other task.
     * @param string|null $mediaServerType The media server type a per-server task serves, null for any other task.
     * @param ConnectionChange|null $mediaServerChange The change in media servers a built-in task exists to make, from
     *        its `#[ChangesMediaServer]`, null for a task that makes none.
     * @param string|null $providerType The metadata provider type a per-provider task serves, null for any other task.
     * @param TaskEffect|null $systemEffect What a system task does, as its label in Run Task names it, which
     *        a system task declares because its declarations do not say it. Null for a user task and for a
     *        system task that Run Task does not offer.
     * @param list<string> $requiresOneOf Option keys of which at least one must be set before a launch.
     * @param array<string, string> $resultWords A Finder's names for its rows, keyed by the TaskResultWording::WORD_* constants.
     * @param list<array{key: string, name: string, description: string, options: array<string, mixed>, replaces?: list<string>}> $builtInPresets The presets the task ships.
     * @param bool $resolvesSidecars Whether a file target the task's extensions reject expands into its sidecar files.
     * @param bool $resolvesStaleTargets Whether a missing file target is re-resolved to the live file of the same identity.
     * @param TaskOrigin $origin Whether the program ships the task or a script file declares it.
     * @param string|null $scriptFile The script's file name in `tasks/`, null for a built-in task.
     * @param bool $lossy Whether the task re-encodes audio or video.
     * @param bool $keepsNoCopy Whether the task can change an original without trashing a copy.
     * @param bool $fileHistoryRestores Whether Restore in File History writes the task's in-place edits back.
     * @param bool $renamesOnly Whether the task changes names and never contents.
     * @param bool $changesConnectedApps Whether a task that writes no file changes a connected app.
     * @param bool $deletesWrittenFiles Whether the task deletes files Tabularr wrote and leaves the videos as they are.
     * @param string $experimental Why the task is experimental, empty when it is not.
     * @param string $deprecated Why the task is deprecated, empty when it is not.
     * @param list<class-string> $resultTasks The classes of the tasks the results view offers for picked rows.
     * @param list<ConnectionRole> $requiredConnections The connection roles the task cannot run without.
     * @param list<MediaKind> $connectionKinds The media kinds whose media managers serve the task, empty for any.
     * @param bool $anyRequiredConnection Whether one connection of any required role is enough.
     * @param array<string, string> $sharedOptionDescriptions What a master option does in this task, by key.
     * @param bool $resultListsRemovedFiles Whether the results view lists every file the run settled, removed ones included.
     * @param bool $removesFiles Whether the task takes its files out of the library and puts nothing made from them in their place.
     * @param bool $removesOnlyWhatItFinds Whether such a task takes out only the files it finds to be of its kind among those it is given.
     * @param bool $movesFiles Whether the task declares that it renames, moves, or deletes the files it is given.
     * @param bool $neverGoesAhead Whether a run of the task never starts ahead of an earlier run that waits on the same files.
     * @param bool $targetNotices Whether the Run Task panel asks what to say of the chosen files above the options.
     * @param string $fixedTarget What a task that ignores files and folders covers, as Run Task names it, or empty.
     * @param array<string, list<ExternalTool>> $toolsFor The tools the task runs for some files only, keyed by those files.
     * @param list<TaskModel> $models The models the task reads with, which a person installs on Settings → Media Tools.
     * @param Schedulable|null $schedulable Whether a person's own schedule may run the task, or null when the definition gives no answer.
     * @param Triggerable|null $triggerable Whether a trigger may start the task, or null when the definition gives no answer.
     * @param StagedAdjustment|list<StagedAdjustment>|null $stagedAdjustment The adjustments a staged output offers, one button each.
     * @param array<string, list<array{version: int, value: mixed, saved: string}>> $sharedOptionEarlierDefaults Each default the task had for a master option, by key.
     * @param bool $removesTracks Whether a run can leave a video without some of the tracks it had.
     * @param bool $takesFilesOut Whether a run can take files or folders out of the library beyond what removesFiles says and put nothing in their place under their names.
     * @param list<string> $searchTerms The words a person may search for the task by that its name and description do not hold.
     * @param bool $reviewReasonForEveryFile Whether the reason a run gives for holding a file for a look is the same for every file.
     * @param TrackReplacement|null $replacesTracksWith What the task puts in the place of the tracks it removes, or null for nothing.
     * @param string $removesFilesTitle What a run takes out of the library, what takes its place, and where the original goes, or an empty string for the general sentence.
     */
    public function __construct(
        private readonly string $key,
        private readonly string $className,
        private readonly string $label,
        private readonly string $description,
        private readonly bool   $canRunParallel,
        private readonly bool   $allowDuplicateWhileRunning,
        int    $parallelLimit,
        string $scope,
        /** @var array<int|string, mixed> */
        private readonly array  $optionsSchema,
        /** @var array<int|string, mixed> */
        private readonly array  $defaultOptions,
        private readonly string $icon = 'fa-bolt',
        private readonly string $category = 'general',
        private readonly bool   $supportsMultiSelect = true,
        private readonly bool   $offersUndo = false,
        /** @var array<int, array{key:string,label:string,type:string,scope:string}> */
        private readonly array  $resultColumns = [],
        private readonly bool   $mutatesFiles = true,
        private readonly bool   $requiresPlan = false,
        /** @var class-string|null */
        private readonly ?string $planClass = null,
        private readonly TaskResultProfile $resultProfile = TaskResultProfile::Mutation,
        private readonly bool   $sharedOptions = true,
        /** @var list<string> */
        private readonly array  $hiddenSharedOptions = [],
        /** @var list<string> */
        private readonly array  $acceptedSharedOptions = [],
        private readonly bool   $showInTaskPicker = true,
        array  $requiredTools = [],
        string $changeVerb = '',
        string $processedVerb = '',
        private readonly bool   $acceptsOutsideLibraryPaths = false,
        private readonly bool   $writesFiles = true,
        /** @var list<array{column?: string, result?: string, sort?: 'asc'|'desc'}> */
        private readonly array  $resultLayout = [],
        private readonly bool   $stagesOutput = false,
        /** @var list<string> */
        private readonly array  $conflictsWith = [],
        /** @var array{message: string, type: 'info'|'warning'|'danger'}|null */
        private readonly ?array $notice = null,
        private readonly bool   $readsTrash = false,
        private readonly ?string $scanPreset = null,
        private readonly ?string $mediaServerType = null,
        private readonly array $requiresOneOf = [],
        array $resultWords = [],
        private readonly array $builtInPresets = [],
        private readonly bool $resolvesSidecars = false,
        private readonly bool $resolvesStaleTargets = true,
        private readonly TaskOrigin $origin = TaskOrigin::BuiltIn,
        private readonly ?string $scriptFile = null,
        private readonly bool $lossy = false,
        private readonly bool $keepsNoCopy = false,
        private readonly bool $fileHistoryRestores = false,
        private readonly bool $renamesOnly = false,
        private readonly bool $changesConnectedApps = false,
        private readonly bool $deletesWrittenFiles = false,
        private readonly string $experimental = '',
        private readonly string $deprecated = '',
        private readonly array $resultTasks = [],
        private readonly array $requiredConnections = [],
        private readonly array $connectionKinds = [],
        private readonly bool $anyRequiredConnection = false,
        private readonly array $sharedOptionDescriptions = [],
        private readonly bool $resultListsRemovedFiles = false,
        private readonly bool $targetsTableView = false,
        private readonly bool $removesFiles = false,
        private readonly bool $movesFiles = false,
        private readonly bool $removesOnlyWhatItFinds = false,
        private readonly bool $neverGoesAhead = false,
        private readonly bool $targetNotices = false,
        private readonly string $fixedTarget = '',
        array $toolsFor = [],
        private readonly ?Schedulable $schedulable = null,
        private readonly ?Triggerable $triggerable = null,
        private readonly ?string $providerType = null,
        private readonly ?TaskEffect $systemEffect = null,
        private readonly ?ConnectionChange $mediaServerChange = null,
        private readonly StagedAdjustment|array|null $stagedAdjustment = null,
        /** @var list<TaskModel> */
        private readonly array $models = [],
        private readonly array $sharedOptionEarlierDefaults = [],
        private readonly bool $removesTracks = false,
        private readonly bool $takesFilesOut = false,
        /** @var list<string> */
        private readonly array $searchTerms = [],
        private readonly bool $reviewReasonForEveryFile = false,
        private readonly ?TrackReplacement $replacesTracksWith = null,
        private readonly string $removesFilesTitle = '',
    ) {
        $this->requiredTools = array_values(array_filter(
            $requiredTools,
            static fn(mixed $tool): bool => $tool instanceof ExternalTool,
        ));
        $this->toolsFor = self::toolsByFiles($toolsFor, $this->requiredTools);
        $this->parallelLimit = max(1, $parallelLimit);
        $normalizedScope = strtolower(trim($scope));
        $this->scope = in_array($normalizedScope, [self::SCOPE_USER, self::SCOPE_SYSTEM], true)
            ? $normalizedScope
            : self::SCOPE_USER;
        $this->resultWording = TaskResultWording::forProfile($this->getResultProfile(), $changeVerb, $processedVerb, $resultWords);
    }

    /** @return list<string> Tasks that wait while this task starts or runs. */
    public function getConflictsWith(): array
    {
        return $this->conflictsWith;
    }

    /** The task's permanent identity, which no rename changes. */
    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * The label in kebab case, as in `check-video-integrity`. A person types it on the
     * command line and reads it in a log file name. Nothing stores it, because a rename
     * changes it.
     */
    public function handle(): string
    {
        return self::handleOf($this->label);
    }

    /** A name in kebab case, as a handle or a webhook URL's name segment spells it. */
    public static function handleOf(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }

    /**
     * The `ScanGates` preset this task runs, or null when it is not a scan-family task. The
     * scan family shares `LibraryScanSystemTask`, so code names one of them by its preset.
     */
    public function getScanPreset(): ?string
    {
        return $this->scanPreset;
    }

    /**
     * The metadata provider type this task serves, such as `themoviedb`, or null when it serves
     * none. Get Latest is built once per provider type, so Run Task names its one provider.
     */
    public function getProviderType(): ?string
    {
        return $this->providerType;
    }

    /**
     * The media server type this task serves, or null when it serves none. The Get Latest
     * and Sync tasks are built once per media server type, so code names one by its type.
     */
    public function getMediaServerType(): ?string
    {
        return $this->mediaServerType;
    }

    /**
     * The change in media servers the task exists to make, null for a task that makes none. Such a
     * task asks every server it changes, whether or not one type alone offers the change.
     */
    public function getMediaServerChange(): ?ConnectionChange
    {
        return $this->mediaServerChange;
    }

    /** Whether the program ships the task or a script file declares it. */
    public function getOrigin(): TaskOrigin
    {
        return $this->origin;
    }

    /** Whether a script file in `tasks/` declares the task. */
    public function isScript(): bool
    {
        return $this->origin === TaskOrigin::Script;
    }

    /** The script's file name in `tasks/`, or null for a built-in task. */
    public function getScriptFile(): ?string
    {
        return $this->scriptFile;
    }

    /**
     * Whether a file target the task's extensions reject, such as a video handed to a
     * subtitle task, expands into its sidecar files. See `TaskTargetExpander`.
     */
    public function resolvesSidecars(): bool
    {
        return $this->resolvesSidecars;
    }

    /**
     * Whether a missing file target is re-resolved to the live file of the same durable
     * identity before the run. See `StaleTargetResolver`.
     */
    public function resolvesStaleTargets(): bool
    {
        return $this->resolvesStaleTargets;
    }

    public function getClassName(): string
    {
        return $this->className;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    /** @return array{message: string, type: 'info'|'warning'|'danger'}|null */
    public function getNotice(): ?array
    {
        return $this->notice;
    }

    /** Whether the Run Task panel asks what to say of the chosen files above the options. */
    public function hasTargetNotices(): bool
    {
        return $this->targetNotices;
    }

    /** @return list<string> */
    public function getRequiresOneOf(): array
    {
        return $this->requiresOneOf;
    }

    public function getIcon(): string
    {
        return $this->icon;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function supportsMultiSelect(): bool
    {
        return $this->supportsMultiSelect;
    }

    public function canRunParallel(): bool
    {
        return $this->canRunParallel;
    }

    public function allowDuplicateWhileRunning(): bool
    {
        return $this->allowDuplicateWhileRunning;
    }

    public function getParallelLimit(): int
    {
        return $this->parallelLimit;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function isSystemTask(): bool
    {
        return $this->scope === self::SCOPE_SYSTEM;
    }

    /**
     * Whether this task edits or renames the original file in place, so it must never run
     * against the same file as another mutating task at the same time. A system task is
     * file read-only by nature, covering scan, mediainfo, stats and optimize, so it is
     * always file-safe regardless of the declared flag.
     *
     * This flag is the only gate on per-file serialization, and that is deliberate. A
     * file-safe task, for which this returns false, is expected to run concurrently,
     * including against the same file. A Sonarr import fires Add Release Group Tags, which is
     * read-only, and Convert VTT Subtitles to SRT Tracks, which mutates, for one episode. Those two are
     * meant to run at the same time, and only the mutating one waits for other mutating
     * jobs on that file or on a folder around it. Widening the lock to serialize every task throws away the intended
     * read-only parallelism and the throughput that comes with it. The correct scope is
     * mutating against mutating alone. TaskHandler::launch(), QueuedJobGate
     * and the job_path_locks claim all key exclusivity on this method returning true.
     */
    public function mutatesFiles(): bool
    {
        if ($this->isSystemTask()) {
            return false;
        }

        return $this->mutatesFiles;
    }

    /**
     * Whether this task can create, change, move or delete a file that is not inside an app
     * directory, which is what "Library Access: Read Only" refuses.
     *
     * Unlike {@see mutatesFiles()} there is no scope-authoritative override. A system task
     * answers what it declared, because the maintenance tasks do reach the user's files:
     * the trash sweeper deletes them on a retention timer.
     *
     * The attribute declares it with no default, so a user task cannot omit it. This
     * parameter defaults to true, the fail-closed direction, so a definition built by hand
     * that forgets it is refused under read only rather than waved through.
     */
    /** Whether the task takes its files out of the library and puts nothing made from them in their place. */
    public function removesFiles(): bool
    {
        return $this->removesFiles;
    }

    /**
     * Whether a run can take files or folders out of the library and put nothing in their place
     * under their names: the files it is given, when it declares removesFiles, or the files and
     * folders it declares through takesFilesOut. Run Task labels such a task Removes Files. A task
     * that declares deletesWrittenFiles takes out only files Tabularr wrote, which its effect names,
     * so what it declares through takesFilesOut does not count.
     */
    public function takesFilesOut(): bool
    {
        return $this->removesFiles || ($this->takesFilesOut && !$this->deletesWrittenFiles);
    }

    /** The tooltip the task declares for its Removes Files label, or an empty string when it declares none. */
    public function removesFilesTitle(): string
    {
        return $this->removesFilesTitle;
    }

    /**
     * Whether a run can leave a video without some of the tracks it had. Run Task labels such a task
     * Removes Tracks, or Replaces Tracks when it puts something in their place.
     */
    public function removesTracks(): bool
    {
        return $this->removesTracks;
    }

    /** What the task puts in the place of the tracks it removes, or null when nothing takes their place. */
    public function tracksReplacedWith(): ?TrackReplacement
    {
        return $this->removesTracks ? $this->replacesTracksWith : null;
    }

    /**
     * Whether the reason a run gives for holding a file for a look is the same for every file, so
     * Staged Files shows it as the tooltip of the Needs a look chip rather than under each row.
     */
    public function reviewReasonIsTheSameForEveryFile(): bool
    {
        return $this->reviewReasonForEveryFile;
    }

    /**
     * The words a person may search for the task by that its name and description do not hold,
     * which nobody sees.
     *
     * @return list<string>
     */
    public function searchTerms(): array
    {
        return $this->searchTerms;
    }

    /**
     * Whether a launch on a folder that holds a whole library, or on every library, is refused,
     * because the task takes out every file it is given, as Move to Trash does. A task that takes out
     * only the files it finds to be of its kind, as Remove Release Leftover Files does, is made for
     * such a run.
     */
    public function refusesWholeLibraries(): bool
    {
        return $this->removesFiles && !$this->removesOnlyWhatItFinds;
    }

    /**
     * Whether the task renames, moves, or deletes the files it is given. A run of such a task on a
     * whole library holds everything in it, as {@see \App\Tasks\Jobs\RunReach} says. A task that puts a new version of a
     * file in its place answers false.
     */
    public function movesFiles(): bool
    {
        return $this->movesFiles || $this->renamesOnly || $this->removesFiles;
    }

    /**
     * Whether the task moves or renames the files it is given, as against one that only removes
     * them, whose finished run asks connections about what it removed rather than about where files
     * went.
     */
    public function movesOrRenamesFiles(): bool
    {
        return $this->movesFiles || $this->renamesOnly;
    }

    /**
     * Whether a run of the task never starts ahead of an earlier run that waits on the same files,
     * also once that run gave up its turn, as {@see \App\Tasks\Execution\QueuedJobGate} says.
     */
    public function neverGoesAhead(): bool
    {
        return $this->neverGoesAhead;
    }

    public function writesFiles(): bool
    {
        return $this->writesFiles;
    }

    /**
     * Whether a person's own schedule may run this task, or null when the definition gives no
     * answer. TaskRegistry refuses to build a built-in task with none, so null reaches only a
     * definition a test builds by hand, and {@see scheduleRefusal()} treats it as a refusal.
     */
    public function schedulable(): ?Schedulable
    {
        return $this->schedulable;
    }

    /**
     * Why a person's own schedule cannot run this task, as a whole sentence that names it, or
     * null when it can. A definition with no answer is refused rather than offered, because
     * offering it would guess that a second run is safe.
     */
    public function scheduleRefusal(): ?string
    {
        if ($this->schedulable === null) {
            return $this->label . ' cannot run on a schedule, because it does not say whether running it again is safe.';
        }

        return $this->schedulable->allowsSchedule() ? null : $this->schedulable->refusal($this->label);
    }

    /**
     * Whether a trigger may start this task, or null when the definition gives no answer.
     * TaskRegistry refuses to build a built-in task another app may start with none, so null
     * reaches a task that never starts from another app and a definition a test builds by hand.
     */
    public function triggerable(): ?Triggerable
    {
        return $this->triggerable;
    }

    /**
     * Why a trigger cannot start this task, as a whole sentence that names it, or null when it
     * can. A task another app may never start is refused with that, and one with no answer is
     * refused rather than offered, because offering it would guess.
     */
    public function triggerRefusal(): ?string
    {
        if (!$this->startsFromAnotherApp()) {
            return 'A trigger cannot start ' . $this->label . ', because no other app may start it.';
        }
        if ($this->triggerable === null) {
            return 'A trigger cannot start ' . $this->label . ', because it does not say whether a trigger may start it.';
        }

        return $this->triggerable->allowsTrigger() ? null : $this->triggerable->refusal($this->label, $this->fixedTarget);
    }

    /**
     * Whether anything can start this task with a preset: Run Task, which also covers the
     * `/api/v1` jobs endpoints, a person's schedule, or a trigger. A preset of any other task,
     * such as Install Update or Empty Trash, which Tabularr or their own dialog starts with
     * options of their own, would never be used, so New Preset leaves such a task out.
     */
    public function takesPresets(): bool
    {
        return $this->isTaskPickerEligible() || $this->scheduleRefusal() === null || $this->triggerRefusal() === null;
    }

    /**
     * Whether this task can hold its output in Staged Files instead of installing it, which
     * is what the `finished_output` master option decides per run.
     */
    public function stagesOutput(): bool
    {
        return $this->stagesOutput;
    }

    /**
     * The adjustments this task's staged output offers, one button each in the order its #[Task]
     * attribute declares them, or none for a task that stages nothing. A task that stages output and
     * declares none offers None, which StagedAdjustmentDeclarationTest keeps from happening to a
     * built-in task.
     *
     * @return list<StagedAdjustment>
     */
    public function stagedAdjustments(): array
    {
        if (!$this->stagesOutput) {
            return [];
        }
        $declared = $this->stagedAdjustment ?? new StagedAdjustment(StagedAdjustmentKind::None);

        return $declared instanceof StagedAdjustment
            ? [$declared]
            : array_values(array_filter($declared, static fn(mixed $adjustment): bool => $adjustment instanceof StagedAdjustment));
    }

    /** The adjustment of kind `$kind` this task's staged output offers, or null when it offers none of that kind. */
    public function stagedAdjustmentOf(StagedAdjustmentKind $kind): ?StagedAdjustment
    {
        return array_find($this->stagedAdjustments(), static fn(StagedAdjustment $adjustment): bool => $adjustment->kind === $kind);
    }

    /** Whether this task's own #[Task] attribute names the adjustment its staged output offers. */
    public function declaresStagedAdjustment(): bool
    {
        return $this->stagedAdjustment !== null;
    }

    /**
     * Whether this task walks the trash folders while naming no target, so the background
     * runner asks those folders when its worker goes quiet.
     */
    public function readsTrash(): bool
    {
        return $this->readsTrash;
    }

    /**
     * Whether this task may be launched against a path outside every library root.
     *
     * Unlike {@see mutatesFiles()} this has no scope-authoritative override. A system task
     * is held to the same rule, because the maintenance tasks name library directories and
     * an unbounded one would be the widest opening of the lot: they run unattended, from a
     * schedule, with nobody reading the target.
     */
    public function acceptsOutsideLibraryPaths(): bool
    {
        return $this->acceptsOutsideLibraryPaths;
    }

    /**
     * Whether the shared master-options section, covering dry run, filters, delay and
     * timeout, applies to this task.
     *
     * A system task never has one, regardless of the declared flag. That is the same
     * scope-authoritative override as {@see mutatesFiles()} and
     * {@see getResultProfile()}. A system task is not a batch task: it does not run
     * through BatchTaskAdapter or FileFilter, so `include_extensions` and its siblings would be
     * inert controls that do nothing. Their real knobs stay in their own declared
     * schema.
     */
    public function hasMasterOptions(): bool
    {
        if ($this->isSystemTask()) {
            return false;
        }

        return $this->sharedOptions;
    }

    /**
     * Master keys this task omits from its panel: what it declared, plus the two outbound
     * push options for a task that cannot broadcast.
     *
     * The derived half lives here rather than in 28 attributes. `ask_connections_to_rescan`
     * and `rename_in_media_manager` only ever reach a connection through
     * {@see \App\Tasks\Batch\Processors\GroupCompletionTracker}, which fires on a title
     * group whose files were marked `needsUpdate`. A task that never mutates a file never
     * marks one, so both checkboxes are inert on every Find or report task. An inert checkbox
     * on a push option is worse than a merely useless one, because a user who checks it
     * reasonably believes they asked for something.
     *
     * `mutatesFiles` is a safe predicate here only because the master section is also on.
     * `CopyFiles` declares `mutatesFiles: false` and does broadcast, but it takes both
     * flags off its validated plan, the copy dialog's own checkboxes, and declares
     * `sharedOptions: false`, so this list never reaches it. It is the only non-mutating
     * task that touches the broadcaster; every other one has zero references. Verify that
     * still holds before widening this rule.
     *
     * `finished_output` is hidden from every task that does not declare `stagesOutput`, because
     * only such a task reads it. `update_version_tag` is hidden from a task that never
     * mutates a file, and `remove_temp_tracks` from every task outside
     * {@see MasterOptions::TEMP_TRACK_TASKS}, so the panel and the API list only what the
     * task reads. `MasterOptionsReadTest` holds both to the code each task reaches.
     *
     * @return list<string>
     */
    public function getHiddenMasterOptions(): array
    {
        if (!$this->hasMasterOptions()) {
            return $this->hiddenSharedOptions;
        }

        $derived = $this->mutatesFiles() ? [] : ['ask_connections_to_rescan', 'rename_in_media_manager', 'update_version_tag'];
        if (!$this->stagesOutput()) {
            $derived[] = FinishedOutput::OPTION;
        }
        if (!in_array($this->className, MasterOptions::TEMP_TRACK_TASKS, true)) {
            $derived[] = 'remove_temp_tracks';
        }
        if ($derived === []) {
            return $this->hiddenSharedOptions;
        }

        return array_values(array_unique(array_merge($this->hiddenSharedOptions, $derived)));
    }

    /**
     * Master keys this task honors even with the master section off. It is empty when the
     * section is on, since every master key is already accepted then.
     *
     * @return list<string>
     */
    public function getAcceptedMasterOptions(): array
    {
        return $this->hasMasterOptions() ? [] : $this->acceptedSharedOptions;
    }

    /**
     * The master fields this task accepts: every one it does not hide when the master
     * section is on, else only the ones it opted into.
     *
     * @return list<array<string, mixed>>
     */
    public function getMasterOptionsSchema(): array
    {
        if ($this->hasMasterOptions()) {
            return MasterOptions::schemaFor($this->getHiddenMasterOptions(), $this->sharedOptionDescriptions);
        }

        return $this->acceptedSharedOptions !== [] ? MasterOptions::schemaForOnly($this->acceptedSharedOptions) : [];
    }

    /** @return array<int|string, mixed> */
    public function getOptionsSchema(): array
    {
        return TaskOptionHistory::shown($this->optionsSchema);
    }

    /**
     * The task's fields as declared, with what each was stored as before, which only
     * {@see \App\Tasks\Execution\SavedTaskOptions} reads.
     *
     * @return array<int|string, mixed>
     */
    public function getDeclaredOptionsSchema(): array
    {
        return $this->optionsSchema;
    }

    /**
     * The presets this task ships, in declared order. See the `builtInPresets` note on
     * {@see \App\Tasks\Contracts\Task}.
     *
     * @return list<BuiltInTaskPreset>
     */
    public function getBuiltInPresets(): array
    {
        return array_map(fn(array $preset): BuiltInTaskPreset => new BuiltInTaskPreset(
            $this->key,
            $preset['key'],
            $preset['name'],
            $preset['description'],
            $preset['options'],
            $preset['replaces'] ?? [],
        ), $this->builtInPresets);
    }

    /** @return array<int|string, mixed> */
    public function getDefaultOptions(): array
    {
        return $this->defaultOptions;
    }

    public function offersUndo(): bool
    {
        return $this->offersUndo;
    }

    /** Whether Restore in File History writes the in-place edits of the task's runs back. */
    public function fileHistoryRestores(): bool
    {
        return $this->fileHistoryRestores;
    }

    /**
     * What the task does to the files and apps it is given, or null for a system task, which
     * the app starts itself. The checks run from what writes nothing to what loses data, and
     * each reads only declarations. See docs/TASK_ENGINE.md "Task labels".
     */
    public function effect(): ?TaskEffect
    {
        return match (true) {
            $this->isSystemTask()                        => $this->systemEffect,
            !$this->writesFiles                          => $this->changesConnectedApps ? TaskEffect::ConnectedApps : TaskEffect::ReportOnly,
            $this->deletesWrittenFiles                   => TaskEffect::RemovesFiles,
            !$this->mutatesFiles                         => TaskEffect::AddsFiles,
            $this->renamesOnly                           => TaskEffect::Renames,
            $this->keepsNoCopy && !$this->offersUndo && !$this->fileHistoryRestores => TaskEffect::Irreversible,
            default                                      => TaskEffect::Modifies,
        };
    }

    /** What a run of this task does to its files, as the title tag safety policies judge it. */
    public function runEffect(bool $dryRun): TitleTagRunEffect
    {
        return new TitleTagRunEffect(
            changesFiles: $this->writesFiles && $this->mutatesFiles(),
            removesFiles: $this->removesFiles,
            dryRun      : $dryRun,
        );
    }

    /**
     * Whether a launch with these options runs as a dry run: the launch's own value, or the
     * task's default where the launch names none.
     *
     * @param array<string, mixed> $options
     */
    public function runsDry(array $options): bool
    {
        return Cast::toBool($options['dry_run'] ?? $this->defaultOptions['dry_run'] ?? false);
    }

    /** Whether the task re-encodes audio or video, which can lower its quality. */
    public function isLossy(): bool
    {
        return $this->lossy;
    }

    /** Why the task is experimental, or an empty string when it is not. */
    public function experimentalReason(): string
    {
        return $this->experimental;
    }

    /** Why the task is deprecated, or an empty string when it is not. */
    public function deprecatedReason(): string
    {
        return $this->deprecated;
    }

    /** @return array<int, array{key:string,label:string,type:string,scope:string}> */
    public function getResultColumns(): array
    {
        return $this->resultColumns;
    }

    /**
     * The classes of the tasks the results view offers for the rows a user picks.
     *
     * @return list<class-string>
     */
    public function getResultTasks(): array
    {
        return $this->resultTasks;
    }

    /** @return list<array{column?: string, result?: string, sort?: 'asc'|'desc'}> */
    public function getResultLayout(): array
    {
        return $this->resultLayout;
    }

    /**
     * Whether this task cannot be launched without a structured plan and is therefore
     * hidden from the Task Picker, which cannot author a plan.
     */
    public function requiresPlan(): bool
    {
        return $this->requiresPlan;
    }

    /**
     * Whether a run needs named paths or `run_all` to know its files. A batch task does,
     * because `BatchTaskAdapter` refuses a run that names neither. A task whose class runs
     * itself, such as a report, a backup or the scan family, finds its own work.
     */
    public function needsTarget(): bool
    {
        return !is_a($this->className, ExecutableTask::class, true);
    }

    /**
     * Whether `run_all` runs this task over its whole scope: a batch task, or a task that
     * declares the option itself, as the scan family does. Such a run needs a scope, from
     * named paths, `run_all` or {@see optionsGiveScope()}.
     */
    public function takesRunAll(): bool
    {
        return $this->needsTarget() || array_key_exists('run_all', $this->defaultOptions);
    }

    /**
     * Whether these launch options give a run its scope without named paths, through a
     * `run_all` or `library_ids` the task declares, as the scan family does. A batch task
     * declares neither, so only named paths or the launch's own `run_all` scope it.
     *
     * @param array<string, mixed> $options the preset's options with the launch's own over them
     */
    public function optionsGiveScope(array $options): bool
    {
        if (array_key_exists('run_all', $this->defaultOptions) && Cast::toBool($options['run_all'] ?? false)) {
            return true;
        }

        return array_key_exists('library_ids', $this->defaultOptions) && self::libraryIds($options['library_ids'] ?? null) !== [];
    }

    /**
     * The positive library ids a `library_ids` option names, as a list, comma-separated text
     * or one id.
     *
     * @return list<int>
     */
    public static function libraryIds(mixed $raw): array
    {
        if (is_array($raw)) {
            $ids = $raw;
        } elseif (is_string($raw)) {
            $trimmed = trim($raw);
            $split = $trimmed === '' ? [] : preg_split('/\s*,\s*/', $trimmed);
            $ids = is_array($split) ? $split : [];
        } else {
            $ids = $raw === null ? [] : [$raw];
        }

        return Cast::toUniquePositiveIntList(array_map(static fn(mixed $id): int => Cast::toInt($id), $ids));
    }

    /**
     * The connection roles this task cannot do its job without. See the `requiredConnections`
     * note on {@see \App\Tasks\Contracts\Task}.
     *
     * @return list<ConnectionRole>
     */
    public function getRequiredConnections(): array
    {
        return $this->requiredConnections;
    }

    /** Whether one connection of any role in {@see getRequiredConnections()} is enough. */
    public function acceptsAnyRequiredConnection(): bool
    {
        return $this->anyRequiredConnection;
    }

    /**
     * Every master field as declared, with each default this task had for it added to what the
     * field declares it was before, which only {@see \App\Tasks\Execution\SavedTaskOptions}
     * reads.
     *
     * @return list<array<string, mixed>>
     */
    public function getDeclaredMasterOptionsSchema(): array
    {
        $fields = [];
        foreach (MasterOptions::SCHEMA as $schemaField) {
            $field = Cast::toStringKeyedArray($schemaField);
            // The option's own earlier default was never the default of a task that declares its own.
            if (array_key_exists($schemaField['key'], $this->defaultOptions)) {
                unset($field['earlier_defaults']);
            }
            $earlier = $this->sharedOptionEarlierDefaults[$schemaField['key']] ?? [];
            if ($earlier !== []) {
                $field['earlier_defaults'] = [...(is_array($field['earlier_defaults'] ?? null) ? $field['earlier_defaults'] : []), ...$earlier];
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /** @return array<string, string> What a master option does in this task, by key, where it differs. */
    public function getMasterOptionDescriptions(): array
    {
        return $this->sharedOptionDescriptions;
    }

    /**
     * The media kinds whose media managers serve this task, empty for any media manager.
     *
     * @return list<MediaKind>
     */
    public function getConnectionKinds(): array
    {
        return $this->connectionKinds;
    }

    /**
     * The external binaries this task cannot do its job without.
     *
     * Empty means the task declared none, not that it needs none. See the `requiredTools`
     * note on {@see \App\Tasks\Contracts\Task}. An undeclared task still fails clearly,
     * just per command rather than before the run.
     *
     * @return list<ExternalTool>
     */
    public function getRequiredTools(): array
    {
        return $this->requiredTools;
    }

    /**
     * The external binaries the task runs for some files only, keyed by the files that need
     * them, such as `An MKV`. A tool in {@see self::getRequiredTools()} is never listed here.
     *
     * @return array<string, list<ExternalTool>>
     */
    public function getToolsFor(): array
    {
        return $this->toolsFor;
    }

    /**
     * The models the task reads with, which a person installs on Settings → Media Tools.
     *
     * @return list<TaskModel>
     */
    public function getModels(): array
    {
        return array_values(array_filter($this->models, static fn(mixed $model): bool => $model instanceof TaskModel));
    }

    /**
     * The declared tools for some files, with a tool every file needs left out of each list and a
     * list left empty dropped.
     *
     * @param array<mixed> $toolsFor
     * @param list<ExternalTool> $required
     * @return array<string, list<ExternalTool>>
     */
    private static function toolsByFiles(array $toolsFor, array $required): array
    {
        $byFiles = [];
        foreach ($toolsFor as $files => $tools) {
            $kept = array_values(array_filter(
                is_array($tools) ? $tools : [],
                static fn(mixed $tool): bool => $tool instanceof ExternalTool && !in_array($tool, $required, true),
            ));
            if (is_string($files) && $files !== '' && $kept !== []) {
                $byFiles[$files] = $kept;
            }
        }

        return $byFiles;
    }

    /**
     * Whether the run's target is the media table's view, which the launch names in its
     * options, rather than files or folders. Run Task offers such a task on the Media page
     * alone and skips the folder step for it.
     */
    public function targetsTableView(): bool
    {
        return $this->targetsTableView;
    }

    /**
     * What the run covers when it reads no file or folder it is given, such as "every trash
     * folder", or empty for a task that runs on its targets. Run Task names it as the target,
     * asks for no folders, and sends none.
     */
    public function fixedTarget(): string
    {
        return $this->fixedTarget;
    }

    /**
     * A task fits the Run Task modal only when the modal can author its complete, safe
     * launch. Scope does not decide this: a selected manual system task belongs, while a
     * plan-driven file operation and unattended maintenance do not.
     */
    public function isTaskPickerEligible(): bool
    {
        return $this->showInTaskPicker && !$this->requiresPlan;
    }

    /**
     * Whether another app may start this task, through a trigger or the API: what Run Task
     * starts, and the scan tasks. Upkeep the app runs itself, and a file operation with an
     * endpoint or a plan of its own, never start this way. See docs/SECURITY.md.
     */
    public function startsFromAnotherApp(): bool
    {
        return $this->isTaskPickerEligible() || array_key_exists('run_all', $this->defaultOptions);
    }

    /**
     * FQCN of the plan DTO this task declares via `#[Task(planClass: …)]`, or null
     * when the task takes no plan.
     *
     * @return class-string|null
     */
    public function getPlanClass(): ?string
    {
        return $this->planClass;
    }

    /**
     * How this task's results are worded on the dashboard, the monitor and the history.
     *
     * A system-scoped task always reports the System profile, which gives lifecycle and
     * duration with no per-item accounting, regardless of the declared value. That is the
     * same scope-authoritative override as mutatesFiles(). For every other task the
     * profile is what `#[Task(resultProfile: …)]` declared, defaulting to Mutation.
     * It is never inferred from counters or from mutatesFiles.
     */
    public function getResultProfile(): TaskResultProfile
    {
        if ($this->isSystemTask()) {
            return TaskResultProfile::System;
        }

        return $this->resultProfile;
    }

    /**
     * The past participle wording an accomplished change for this task. "copied" gives
     * "3 files copied". An empty declaration has already resolved to the profile default:
     * Mutation `modified`, Metadata `updated`, and a Finder's match word in lowercase.
     */
    public function getChangeVerb(): string
    {
        return $this->resultWording->changed;
    }

    /**
     * The past participle wording "examined, not accomplished". "processed" gives
     * "10 files processed". An empty declaration resolves to
     * {@see TaskResultWording::DEFAULT_PROCESSED}.
     */
    public function getProcessedVerb(): string
    {
        return $this->resultWording->processed;
    }

    /**
     * Resolved display wording for this task: the verbs
     * {@see \App\Web\Presenters\TaskResultPresenter} builds the dashboard sentence from,
     * and a Finder's result words.
     */
    public function getResultWording(): TaskResultWording
    {
        return $this->resultWording;
    }

    /** The profile, words and layout a run of this task stores at launch. */
    public function getResultSnapshot(): TaskResultSnapshot
    {
        return new TaskResultSnapshot($this->getResultProfile(), $this->resultWording, $this->resultLayout, $this->resultListsRemovedFiles);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key'                           => $this->key,
            'handle'                        => $this->handle(),
            'class_name'                    => $this->className,
            'label'                         => $this->label,
            'description'                   => $this->description,
            'notice'                        => $this->notice,
            'target_notices'                => $this->targetNotices,
            'requires_one_of'               => $this->requiresOneOf,
            'icon'                          => $this->icon,
            'category'                      => $this->category,
            'category_rank'                 => TaskCategories::rank($this->category),
            'scan_preset'                   => $this->scanPreset,
            'media_server_type'             => $this->mediaServerType,
            'supports_multi_select'         => $this->supportsMultiSelect,
            'can_run_parallel'              => $this->canRunParallel,
            'allow_duplicate_while_running' => $this->allowDuplicateWhileRunning,
            'parallel_limit'                => $this->parallelLimit,
            'scope'                         => $this->scope,
            'origin'                        => $this->origin->value,
            'options_schema'                => TaskOptionHistory::shown($this->optionsSchema),
            'default_options'               => $this->defaultOptions,
            'offers_undo'                   => $this->offersUndo,
            'file_history_restores'         => $this->fileHistoryRestores,
            'effect'                        => $this->effect()?->value,
            'lossy'                         => $this->lossy,
            'experimental'                  => $this->experimental,
            'deprecated'                    => $this->deprecated,
            'result_columns'                => $this->resultColumns,
            'result_layout'                 => $this->resultLayout,
            'result_tasks'                  => $this->resultTasks,
            'required_connections'          => array_map(static fn(ConnectionRole $role): string => $role->name, $this->requiredConnections),
            'connection_kinds'              => array_map(static fn(MediaKind $kind): string => $kind->value, $this->connectionKinds),
            'requires_plan'                 => $this->requiresPlan,
            'writes_files'                  => $this->writesFiles,
            'stages_output'                 => $this->stagesOutput,
            'staged_adjustments'            => array_map(static fn(StagedAdjustment $adjustment): array => $adjustment->toArray(), $this->stagedAdjustments()),
            'task_picker_eligible'          => $this->isTaskPickerEligible(),
            'targets_table_view'            => $this->targetsTableView,
            'fixed_target'                  => $this->fixedTarget,
            'plan_class'                    => $this->planClass,
            'result_profile'                => $this->getResultProfile()->value,
            'change_verb'                   => $this->resultWording->changed,
            'processed_verb'                => $this->resultWording->processed,
            'result_words'                  => $this->resultWording->declaredWords(),
        ];
    }
}
