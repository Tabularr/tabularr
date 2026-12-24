<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\MediaServerSyncOption;
use App\Core\Process\ExternalTool;
use App\Core\RecordKind;
use App\Core\RowReference;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Core\ValueCatalog;
use App\Library\ValueObjects\ScanGates;
use App\Realtime\Mercure\TaskLabels;
use App\Tasks\Contracts\ChangesMediaServer;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionSchemaProvider;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEffect;
use App\Tasks\Execution\Models\TaskOrigin;
use App\Tasks\Scripts\ScriptTaskCatalog;
use App\Tasks\Scripts\ScriptTaskLoader;

/**
 * Every task, built in or declared by a script that is switched on, by key, class and handle.
 *
 * The built-in definitions derive from code and the connection type catalog alone, so one
 * build serves the life of the process. The script half comes from {@see ScriptTaskCatalog},
 * which reads it through `VersionedCache`, so a worker learns of a switch at its next request.
 * A script whose key or handle a built-in task holds is left out, and the built-in task runs.
 */
class TaskRegistry implements TaskLabels
{
    private const string USER_TASK_DIR = __DIR__ . '/../User';
    private const string USER_TASK_NAMESPACE = 'App\\Tasks\\User';

    /**
     * The keys of tasks the program no longer ships, each with the name the key was issued
     * to. `TaskKeysLockTest` holds it to the lock's `retired` list, so the probe can refuse a
     * retired key on an install that has no `tools/`.
     *
     * @var array<string, string>
     */
    public const array RETIRED_KEYS = [
        '3cde026f' => 'rescan-in-media-servers',
        'dc94e641' => 'Find',
        '59edbadc' => 'Find AAC SBR Audio',
        '77848a6f' => 'Find CABAC Video',
        'b0da4d1d' => 'Find High Bitrate',
        '07afb6bc' => 'Find High FPS',
        'e0f5e254' => 'Find Large Audio',
        'a1cde7de' => 'Find Low Video Bitrate',
        '4b2a5646' => 'Find Missing English Subtitles',
        '8b06341c' => 'Find Multiple Audio Tracks',
        '7c4ee5d0' => 'Keep as One Title',
    ];

    /**
     * The readable name of each retired task whose issued name in {@see RETIRED_KEYS} is a handle
     * rather than a name a person reads, keyed by that issued name, because its key was issued
     * to the task's handle. Ask Media Servers to Rescan is the task that asked the media servers
     * alone to rescan, which Ask Connections to Rescan does now.
     *
     * @var array<string, string>
     */
    private const array RETIRED_NAMES = [
        'rescan-in-media-servers' => 'Ask Media Servers to Rescan',
    ];

    /** What a retired task's name ends with on a page, so an old run says its task is gone. */
    private const string RETIRED_MARK = ' (Retired)';

    /** @var list<TaskDefinition>|null The built-in definitions, built on first use. */
    private ?array $builtInDefinitions = null;

    /** @var array<string, TaskDefinition>|null The built-in definitions by key, built on first use. */
    private ?array $builtInByKey = null;

    /** @var list<TaskDefinition>|null The user tasks' definitions, read on first use. */
    private ?array $userTaskDefinitions = null;

    private bool $readFromFile = false;

    /**
     * @param ScriptTaskCatalog|null $scriptTasks The script half, or null for the built-in
     *        tasks alone. The container binds it explicitly, because PHP-DI never autowires
     *        an optional parameter.
     * @param TaskDefinitionCache|null $definitionCache Where a task worker and the
     *        background runner read the user tasks' definitions without loading their classes, or null to read the classes always.
     */
    public function __construct(
        private readonly ?ScriptTaskCatalog $scriptTasks = null,
        private readonly ?TaskDefinitionCache $definitionCache = null,
    ) {}

    /** @return array<string, TaskDefinition> Every task, by key. */
    public function all(): array
    {
        $registry = [];
        foreach ($this->buildDefinitions() as $definition) {
            $registry[$definition->getKey()] = $definition;
        }
        return $registry;
    }

    /**
     * The task with this key, or null when no task has it. A built-in task is found in a map
     * built once, because a page asks for the task of each of its rows, and building the map of
     * every task for each ask cost 500 rows of Staged Files about a third of their presenter's
     * time. A script's key is never a built-in task's, so the script half is read only for a key
     * no built-in task holds.
     */
    public function get(string $key): ?TaskDefinition
    {
        $this->builtInByKey ??= array_column(array_map(static fn(TaskDefinition $definition): array => ['key' => $definition->getKey(), 'definition' => $definition], $this->builtInDefinitions()), 'definition', 'key');
        if (isset($this->builtInByKey[$key])) {
            return $this->builtInByKey[$key];
        }
        if ($this->scriptTasks === null) {
            return null;
        }
        foreach ($this->scriptTasks->switchedOn($this->builtInDefinitions()) as $definition) {
            if ($definition->getKey() === $key) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * The task's label, a retired task's name marked as retired, or an empty string for a key
     * no task ever had. A stored run, preset, or schedule of a retired task keeps its name.
     */
    #[\Override]
    public function labelFor(string $taskKey): string
    {
        return $this->knownName($taskKey);
    }

    /**
     * The name a page shows for a stored key: its label, a retired task's name marked as
     * retired, such as "Find Large Audio (Retired)", or the key itself. It is final and reads {@see get()} rather than {@see labelFor()}, so a test double
     * of the registry that answers get() names a key the way the registry does.
     */
    final public function nameOf(string $taskKey): string
    {
        $label = $this->knownName($taskKey);

        return $label !== '' ? $label : $taskKey;
    }

    /** The task's label or a retired task's marked name, or an empty string for a key no task had. */
    private function knownName(string $taskKey): string
    {
        $label = $this->get($taskKey)?->getLabel();
        if ($label !== null) {
            return $label;
        }
        $retired = $this->retiredName($taskKey);

        return $retired === '' ? '' : $retired . self::RETIRED_MARK;
    }

    /**
     * The readable name of a retired task without the mark, such as "Ask Media Servers to
     * Rescan", for a sentence that says the task is gone, or an empty string for a key that
     * was never retired.
     */
    final public function retiredName(string $taskKey): string
    {
        if (!isset(self::RETIRED_KEYS[$taskKey])) {
            return '';
        }

        $issued = self::RETIRED_KEYS[$taskKey];

        return self::RETIRED_NAMES[$issued] ?? $issued;
    }

    /** Whether the key belongs to a task this version no longer ships. */
    public function isRetired(string $taskKey): bool
    {
        return isset(self::RETIRED_KEYS[$taskKey]) && $this->get($taskKey) === null;
    }

    /**
     * Why a launch of a retired task's key or handle cannot run, or null for any other name.
     * No task this version ships answers to it, so the sentence names the task that did. The
     * handle may be the one its key was issued to or the one of its readable name.
     */
    public function retiredRefusal(string $keyOrHandle): ?string
    {
        if ($this->get($keyOrHandle) !== null || $this->forHandle($keyOrHandle) !== null) {
            return null;
        }
        foreach (self::RETIRED_KEYS as $key => $issued) {
            $name = $this->retiredName($key);
            if ($keyOrHandle === $key || $keyOrHandle === TaskDefinition::handleOf($issued) || $keyOrHandle === TaskDefinition::handleOf($name)) {
                return $name . ' is no longer a task.';
            }
        }

        return null;
    }

    #[\Override]
    public function iconFor(string $taskKey): string
    {
        return $this->get($taskKey)?->getIcon() ?? '';
    }

    /**
     * The one task a class runs, or null when no task or several tasks share the class.
     * LibraryScanSystemTask and MediaServerSyncSystemTask each run several tasks, and code
     * names those through {@see forScanPreset()} and {@see forMediaServerSync()}.
     */
    public function forClass(string $class): ?TaskDefinition
    {
        $found = array_values(array_filter(
            $this->buildDefinitions(),
            static fn(TaskDefinition $definition): bool => $definition->getClassName() === $class,
        ));
        return count($found) === 1 ? $found[0] : null;
    }

    /** The key of the one task a class runs, or an empty string when there is not exactly one. */
    public function keyFor(string $class): string
    {
        return $this->forClass($class)?->getKey() ?? '';
    }

    /** The task whose label kebabs to this handle, for the command line only. */
    public function forHandle(string $handle): ?TaskDefinition
    {
        foreach ($this->buildDefinitions() as $definition) {
            if ($definition->handle() === $handle) {
                return $definition;
            }
        }
        return null;
    }

    /** The scan-family task that runs this `ScanGates` preset, or null when none runs it. */
    public function forScanPreset(string $preset): ?TaskDefinition
    {
        foreach ($this->buildDefinitions() as $definition) {
            if ($definition->getScanPreset() === $preset) {
                return $definition;
            }
        }
        return null;
    }

    /**
     * The scan-family task a launch of this preset runs. A metadata provider's
     * `search-missing-*` and `fetch-owed-*` presets run under that provider's Get Latest task, and any other
     * preset no task declares, such as `force-populate-mediainfo`, runs under Library Scan.
     */
    public function scanTaskFor(string $preset): ?TaskDefinition
    {
        $provider = ScanGates::searchMissingProviderOf($preset) ?? ScanGates::fetchOwedProviderOf($preset);
        if ($provider !== null) {
            $preset = ScanGates::mediaServerPreset($provider);
        }

        return $this->forScanPreset($preset) ?? $this->forScanPreset('scan');
    }

    /** The key of the scan-family task a launch of this preset runs, as {@see scanTaskFor()}. */
    public function scanKeyFor(string $preset): string
    {
        return $this->scanTaskFor($preset)?->getKey() ?? '';
    }

    /** Whether the task with this key belongs to the scan family. */
    public function isScanFamily(string $key): bool
    {
        return $this->get($key)?->getScanPreset() !== null;
    }

    /**
     * The scan-family tasks in registration order: the fixed ones, then the Get Latest task
     * of each media server type in catalog order. They share LibraryScanSystemTask.
     *
     * @return list<TaskDefinition>
     */
    public function scanFamily(): array
    {
        return array_values(array_filter(
            $this->buildDefinitions(),
            static fn(TaskDefinition $definition): bool => $definition->getScanPreset() !== null,
        ));
    }

    /** The Sync task of one media server type, or null when the type has none. */
    public function forMediaServerSync(string $type): ?TaskDefinition
    {
        foreach ($this->buildDefinitions() as $definition) {
            if ($definition->getMediaServerType() === $type && $definition->getScanPreset() === null && $definition->getScope() === TaskDefinition::SCOPE_SYSTEM) {
                return $definition;
            }
        }
        return null;
    }

    /**
     * The keys of every system task. The task dashboard filters stored jobs by them.
     *
     * @return list<string>
     */
    public function systemKeys(): array
    {
        $keys = [];
        foreach ($this->buildDefinitions() as $definition) {
            if ($definition->isSystemTask()) {
                $keys[] = $definition->getKey();
            }
        }
        return $keys;
    }

    /**
     * Returns the keys of the conflicts declared on either task. A built-in task that
     * conflicts with every other built-in task, as Change Media Location does, conflicts with
     * every script task too, because a script cannot name it.
     *
     * @return list<string>
     */
    public function conflictingTaskKeys(TaskDefinition $task): array
    {
        $keys = $task->getConflictsWith();
        $all = $this->all();
        foreach ($all as $definition) {
            if (in_array($task->getKey(), $definition->getConflictsWith(), true)
                || ($task->isScript() && $this->conflictsWithEveryBuiltIn($definition))
                || (self::conflictsWithEveryTask($definition) && $definition->getKey() !== $task->getKey())
            ) {
                $keys[] = $definition->getKey();
            }
        }
        if ($this->conflictsWithEveryBuiltIn($task)) {
            foreach ($all as $definition) {
                if ($definition->isScript() || (self::conflictsWithEveryTask($task) && $definition->getKey() !== $task->getKey())) {
                    $keys[] = $definition->getKey();
                }
            }
        }
        return array_values(array_unique($keys));
    }

    /**
     * The keys of the tasks that run beside every other task, so they take no place under Max
     * Parallel Workers and never wait for one.
     *
     * Read Detailed MediaInfo reads files for as long as they wait, which can be hours or days
     * after a first scan, and a place it held would be one fewer for every task a person starts
     * in that time. Read New Subtitles reads the subtitles the New Subtitles page lists, a few
     * seconds after each arrives, and a run that waited behind a long task would leave the page
     * without its alerts for as long as that task runs. Read Audio for Subtitle Checks reads one
     * video at a time for a subtitle sync a person may be waiting on, and a run that waited behind a long
     * task would leave the sync waiting as long. Rebuild Episode Matches is work Tabularr starts by
     * itself after an update, and a place it held would make the first task a person starts after
     * the update wait for it. Save Posters starts by itself after a scan, fetches one poster at a
     * time, and can take hours after the first scan of a large library.
     *
     * On a server whose memory holds too few runs, they wait for the runs at work and end between
     * two files for one that starts, which {@see BackgroundTaskRoom} decides.
     *
     * @return list<string>
     */
    public function keysBesideEveryTask(): array
    {
        return [
            $this->keyFor(\App\Tasks\System\ReadDetailedMediaInfoSystemTask::class),
            $this->keyFor(\App\Tasks\System\ReadNewSubtitlesSystemTask::class),
            $this->keyFor(\App\Tasks\System\ReadSpeechProfilesSystemTask::class),
            $this->keyFor(\App\Tasks\System\RebuildEpisodeMatchesSystemTask::class),
            $this->keyFor(\App\Tasks\System\SavePostersSystemTask::class),
        ];
    }

    /**
     * The keys of the tasks that queue the files a run deferred again by themselves, so a
     * person never has to.
     *
     * Ask Connections to Rescan lets a title wait while a file of it is in use and asks about it
     * once the file settles, in the run that waits for it. A Retry Deferred Files button on its
     * row would only start another run that finds the same wait.
     *
     * @return list<string>
     */
    public function keysThatRetryDeferredFiles(): array
    {
        return [$this->keyFor(\App\Tasks\User\Manage\AskConnectionsToRescan::class)];
    }

    /**
     * Whether a task conflicts with every other task, whichever were registered after it.
     *
     * Optimize Databases vacuums every database, and no other process writes one while it does.
     * A task that started during a vacuum on 2026-11-27 never moved again, and the scans behind
     * it waited, so every other task waits while it runs and it waits for the tasks that run.
     */
    private static function conflictsWithEveryTask(TaskDefinition $task): bool
    {
        return !$task->isScript() && $task->getClassName() === \App\Tasks\System\DatabaseOptimizeSystemTask::class;
    }

    /** Whether a built-in task declares a conflict with every other built-in task. */
    private function conflictsWithEveryBuiltIn(TaskDefinition $task): bool
    {
        if (self::conflictsWithEveryTask($task)) {
            return true;
        }
        if ($task->isScript() || $task->getConflictsWith() === []) {
            return false;
        }
        $others = array_diff(array_keys($this->builtIn()), [$task->getKey()]);

        return array_diff($others, $task->getConflictsWith()) === [];
    }

    /**
     * The keys of every task that edits or renames files in place. That is the scope of
     * per-file exclusivity: a mutating task conflicts only with another mutating task on the
     * same file. A file-safe task is excluded, so it neither gates nor gets gated.
     *
     * @return string[]
     */
    public function mutatingTaskKeys(): array
    {
        $keys = [];
        foreach ($this->all() as $definition) {
            if ($definition->mutatesFiles()) {
                $keys[] = $definition->getKey();
            }
        }
        return $keys;
    }

    /**
     * The definition a user task's `#[Task]` attribute declares. A schema provider supplies
     * its own options schema. The class need not be loadable, as a script task's is not in a
     * process that never required it.
     *
     * @param string|null $scriptFile The script's file name when a script declares the task.
     */
    public static function fromAttribute(string $class, Task $attr, ?string $scriptFile = null): TaskDefinition
    {
        $change = self::connectionChangeOf($class);

        // Undeclared file and run limits fall through to the settings and engine baseline.
        // A registry fallback would create a task default that outranks those settings.
        return new TaskDefinition(
            $attr->key,
            $class,
            $attr->label,
            $attr->description,
            $attr->canRunParallel,
            $attr->allowDuplicateWhileRunning,
            $attr->parallelLimit,
            $attr->scope,
            is_subclass_of($class, TaskOptionSchemaProvider::class) ? $class::taskOptionsSchema() : $attr->optionsSchema,
            $attr->defaults,
            $attr->icon,
            $attr->category,
            $attr->supportsMultiSelect,
            $attr->offersUndo,
            $attr->resultColumns,
            $attr->mutatesFiles,
            $attr->requiresPlan,
            $attr->planClass,
            $attr->resultProfile,
            $attr->sharedOptions,
            $attr->hiddenSharedOptions,
            $attr->acceptedSharedOptions,
            $attr->showInTaskPicker,
            $attr->requiredTools,
            $attr->changeVerb,
            $attr->processedVerb,
            $attr->acceptsOutsideLibraryPaths,
            $attr->writesFiles,
            $attr->resultLayout,
            $attr->stagesOutput,
            notice: $attr->notice,
            requiresOneOf: $attr->requiresOneOf,
            resultWords: $attr->resultWords,
            builtInPresets: $attr->builtInPresets,
            resolvesSidecars: $attr->resolvesSidecars,
            resolvesStaleTargets: $attr->resolvesStaleTargets,
            origin: $scriptFile === null ? TaskOrigin::BuiltIn : TaskOrigin::Script,
            scriptFile: $scriptFile,
            lossy: $attr->lossy,
            keepsNoCopy: $attr->keepsNoCopy,
            fileHistoryRestores: $attr->fileHistoryRestores,
            renamesOnly: $attr->renamesOnly,
            changesConnectedApps: $attr->changesConnectedApps,
            deletesWrittenFiles: $attr->deletesWrittenFiles,
            experimental: $attr->experimental,
            deprecated: $attr->deprecated,
            resultTasks: $attr->resultTasks,
            requiredConnections: $attr->requiredConnections,
            connectionKinds: $attr->connectionKinds,
            anyRequiredConnection: $attr->anyRequiredConnection,
            sharedOptionDescriptions: $attr->sharedOptionDescriptions,
            resultListsRemovedFiles: $attr->resultListsRemovedFiles,
            removesFiles: $attr->removesFiles,
            movesFiles: $attr->movesFiles,
            removesOnlyWhatItFinds: $attr->removesOnlyWhatItFinds,
            neverGoesAhead: $attr->neverGoesAhead,
            targetNotices: $attr->targetNotices,
            toolsFor: $attr->toolsFor,
            models: $attr->models,
            sharedOptionEarlierDefaults: $attr->sharedOptionEarlierDefaults,
            mediaServerType: $change === null ? null : ConnectionTypeCatalog::onlyTypeOffering($change),
            mediaServerChange: $change,
            // A script that gives no answer runs on a schedule, because Tabularr cannot judge a
            // person's own script.
            schedulable: $attr->schedulable ?? ($scriptFile === null ? null : Schedulable::Yes),
            // A script that gives no answer may be started by a trigger, for the same reason.
            triggerable: $attr->triggerable ?? ($scriptFile === null ? null : Triggerable::Yes),
            stagedAdjustment: $attr->stagedAdjustment,
            removesTracks: $attr->removesTracks,
            takesFilesOut: $attr->takesFilesOut,
            searchTerms: $attr->searchTerms,
            reviewReasonForEveryFile: $attr->reviewReasonForEveryFile,
            replacesTracksWith: $attr->replacesTracksWith,
            removesFilesTitle: $attr->removesFilesTitle,
        );
    }

    /** The change in a media server a built-in task exists to make, from its #[ChangesMediaServer]. A script declares none. */
    private static function connectionChangeOf(string $class): ?\App\Connections\Registry\ConnectionChange
    {
        if (!class_exists($class)) {
            return null;
        }
        $attributes = (new \ReflectionClass($class))->getAttributes(ChangesMediaServer::class);

        return $attributes === [] ? null : $attributes[0]->newInstance()->change;
    }

    /**
     * The built-in tasks alone, by key. The probe refuses a script that declares one of
     * their keys or handles.
     *
     * @return array<string, TaskDefinition>
     */
    public function builtIn(): array
    {
        $registry = [];
        foreach ($this->builtInDefinitions() as $definition) {
            $registry[$definition->getKey()] = $definition;
        }
        return $registry;
    }

    /**
     * A definition for every script the tasks folder has held that declared a task, whatever
     * its state, so the task history can still name it.
     *
     * @return list<TaskDefinition>
     */
    public function declaredScripts(): array
    {
        return $this->scriptTasks?->declared() ?? [];
    }

    /** Whether a script file declares the task with this key, whatever state its row is in. */
    public function isScript(string $key): bool
    {
        return $this->get($key)?->isScript() ?? $this->scriptTasks?->holdsKey($key) ?? false;
    }

    /**
     * Why a launch of the task with this key is refused when a script declares it and does not
     * run, or null when the key names a task that runs or no script at all. Script tasks being
     * off comes first, then a script a built-in task's name keeps out, with that clash, and any
     * other with the switched-off sentence.
     */
    public function scriptLaunchRefusal(string $key): ?string
    {
        if ($this->get($key) !== null || $this->scriptTasks === null) {
            return null;
        }
        $off = $this->scriptTasks->masterSwitchRefusal($key);
        if ($off !== null) {
            return $off;
        }
        $clash = $this->scriptTasks->clashOf($key, $this->builtInDefinitions());
        if ($clash !== null) {
            return $clash;
        }
        $label = $this->scriptTasks->labelOf($key);

        return $label === null ? null : sprintf(ScriptTaskLoader::SWITCHED_OFF, $label);
    }

    /** @return list<TaskDefinition> */
    private function buildDefinitions(): array
    {
        $builtIn = $this->builtInDefinitions();
        if ($this->scriptTasks === null) {
            return $builtIn;
        }

        return [...$builtIn, ...$this->scriptTasks->switchedOn($builtIn)];
    }

    /** @return list<TaskDefinition> */
    private function builtInDefinitions(): array
    {
        return $this->builtInDefinitions ??= self::refuseUnansweredSchedules(self::refuseDuplicateKeys($this->build()));
    }

    /**
     * The definitions, unchanged, once each answers whether a person's own schedule may run it.
     * A built-in task with no answer would otherwise be refused on every schedule without its
     * author learning why, and TaskScheduleInventoryTest names the task first.
     *
     * @param list<TaskDefinition> $definitions
     * @return list<TaskDefinition>
     */
    private static function refuseUnansweredSchedules(array $definitions): array
    {
        foreach ($definitions as $definition) {
            if ($definition->schedulable() === null) {
                throw new \LogicException('The task ' . $definition->getLabel() . ' does not declare schedulable, which says whether a schedule may run it.');
            }
            if ($definition->startsFromAnotherApp() && $definition->triggerable() === null) {
                throw new \LogicException('The task ' . $definition->getLabel() . ' does not declare triggerable, which says whether a trigger may start it.');
            }
            if (!$definition->startsFromAnotherApp() && $definition->triggerable() !== null) {
                throw new \LogicException('The task ' . $definition->getLabel() . ' declares triggerable, but no other app may start it, so a trigger never asks.');
            }
        }

        return $definitions;
    }

    /**
     * The definitions, unchanged, once no two share a key. A second task with a key would
     * otherwise replace the first in {@see all()} without a word.
     *
     * @param list<TaskDefinition> $definitions
     * @return list<TaskDefinition>
     */
    private static function refuseDuplicateKeys(array $definitions): array
    {
        $owners = [];
        foreach ($definitions as $definition) {
            $owner = $owners[$definition->getKey()] ?? null;
            if ($owner !== null) {
                throw new \LogicException('The tasks ' . $owner . ' and ' . $definition->getLabel() . ' share the key ' . $definition->getKey() . '.');
            }
            $owners[$definition->getKey()] = $definition->getLabel();
        }

        return $definitions;
    }

    /**
     * The definitions of the user tasks under `src/Tasks/User`. A task worker and the background
     * runner read them from {@see TaskDefinitionCache} when it holds them for this code, and a
     * worker loads only the class of each run it runs. Every other process, or one of these
     * without them, reads every class's `#[Task]` attribute, which loads the class.
     *
     * @return list<TaskDefinition>
     */
    public function userTaskDefinitions(): array
    {
        if ($this->userTaskDefinitions !== null) {
            return $this->userTaskDefinitions;
        }
        if ($this->definitionCache?->readsHere() === true) {
            $cached = $this->definitionCache->read();
            if ($cached !== null) {
                $this->readFromFile = true;

                return $this->userTaskDefinitions = $cached;
            }
        }

        $definitions = [];
        $scanner = new TaskClassScanner();
        foreach ($scanner->scan(self::USER_TASK_DIR, self::USER_TASK_NAMESPACE) as $class) {
            $attr = $scanner->getAttribute($class);
            if ($attr === null) {
                continue;
            }

            $definitions[] = self::fromAttribute($class, $attr);
        }

        return $this->userTaskDefinitions = $definitions;
    }

    /** Whether {@see userTaskDefinitions()} took the definitions from the file rather than from the classes. */
    public function readUserTasksFromFile(): bool
    {
        return $this->readFromFile;
    }

    /** The folder of the user tasks, whose files {@see TaskDefinitionCache} hashes. */
    public static function userTaskDir(): string
    {
        return self::USER_TASK_DIR;
    }

    /** @return list<TaskDefinition> */
    private function build(): array
    {
        // Auto-discovered user tasks.
        $definitions = $this->userTaskDefinitions();

        // System tasks, declared here because each has its own execution logic.
        //
        // Every one of them declares `writesFiles: false`. A system task reads the user's
        // media and writes the database, the logs, a backup or a support export, all of
        // which are inside an app directory. Clean Up Tabularr Data is false for the same
        // reason and must keep running under read only, because most of what it removes is
        // the app's own; its trash and `.tmp/` steps ask WritePolicy themselves.
        $definitions[] = new TaskDefinition(
            'a3596770',
            \App\Tasks\System\MediaInfoSyncSystemTask::class,
            'Read Missing MediaInfo',
            'MediaInfo is read for live files that have none or changed since their last read. No file discovery runs.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_MEDIAINFO_SYNC_RUN_TIME_LIMIT_SECONDS],
            'fa-circle-info',
            'system',
            showInTaskPicker: false,
            requiredTools: [ExternalTool::MediaInfo],
            schedulable: Schedulable::Yes,
            writesFiles: false,
        );

        // Scan-family system tasks. They share one runner, LibraryScanSystemTask, and are
        // registered under distinct keys and labels so the task log says which kind of scan
        // ran. Each declares the ScanGates preset it runs, and the runner reads it when no
        // explicit scan_gates is passed. See LibraryScanSystemTask::resolveScanGates. The
        // `force-mediainfo` button uses a different runner, Re-read MediaInfo.
        // The scope fields stay out of the Run Task panel, whose folder step names the
        // folders, and folders win over both. The API, the CLI and a stored preset still set them.
        $scanSchema = [
            ['key' => 'run_all', 'type' => 'checkbox', 'label' => 'Include All Libraries', 'description' => 'The scan covers every library when the run names no folders.', 'showInTaskPicker' => false],
            ['key' => 'library_ids', 'type' => 'tag-input', RowReference::KEY => RowReference::Library, 'label' => 'Libraries to Cover', 'description' => NameMark::fromStars('The scan covers these libraries when the run names no folders. When this is empty and *Include All Libraries* is off, the run needs folders.'), 'showInTaskPicker' => false],
            ['key' => 'memory_limit_mb', 'type' => 'number', 'label' => 'Worker Memory Limit', 'unit' => 'MB', 'description' => 'PHP worker memory is limited to this many MB, capped by the memory available on this host.'],
            ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
        ];
        $scanDefaults = [
            'run_all'         => false,
            'library_ids'     => [],
            'memory_limit_mb' => SettingsRegistry::SYSTEM_SCAN_MEMORY_LIMIT_MB,
            'run_time_limit_seconds' => SettingsRegistry::SYSTEM_SCAN_RUN_TIME_LIMIT_SECONDS,
        ];

        $definitions[] = new TaskDefinition(
            'bb3ab062',
            \App\Tasks\System\LibraryScanSystemTask::class,
            'Library Scan',
            'The files on disk are compared with the library\'s records, and each new or changed title is filled in from MediaInfo, Sonarr, Radarr, Lidarr, the media servers, TMDB, and TVDB, with a title that no source names matched by its name.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            $scanSchema,
            $scanDefaults,
            'fa-magnifying-glass',
            'system',
            true,   // supportsMultiSelect
            false,  // offersUndo
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            scanPreset: 'scan',
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::Yes,
            toolsFor: self::scanTools('scan'),
        );

        $definitions[] = new TaskDefinition(
            'df67aee3',
            \App\Tasks\System\LibraryScanSystemTask::class,
            'Scan & Update',
            'Files are reconciled, missing MediaInfo is filled, and every title is refreshed from the media managers, the media servers, TMDB, and TVDB. Jellyfin and Emby are read only for what changed since their last full read.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            $scanSchema,
            $scanDefaults,
            'fa-bolt',
            'system',
            true,   // supportsMultiSelect
            false,  // offersUndo
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            scanPreset: 'scan-and-update',
            toolsFor: self::scanTools('scan-and-update'),
            // Two scans over one library would each settle the other's changed files with the
            // media servers and race on the same rows, so the scan presets never overlap.
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::Yes,
            conflictsWith: self::keysOfScanPresets($definitions, ['scan']),
        );

        $definitions[] = new TaskDefinition(
            '46b98506',
            \App\Tasks\System\LibraryScanSystemTask::class,
            'Deep Scan & Update',
            'Everything Tabularr holds about the titles in scope is checked again against every source except MediaInfo, and only what is out of date or wrong is corrected: every media manager and media server is read in full, every title is fetched again from TMDB and TVDB, and every NFO file is read again. It suits an occasional scheduled run that catches anything Scan & Update missed.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            $scanSchema,
            $scanDefaults,
            'fa-magnifying-glass-plus',
            'system',
            true,
            false,
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            scanPreset: 'deep-scan-and-update',
            toolsFor: self::scanTools('deep-scan-and-update'),
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::Yes,
            conflictsWith: self::keysOfScanPresets($definitions, ['scan', 'scan-and-update']),
        );

        $definitions[] = new TaskDefinition(
            '0a44d5f0',
            \App\Tasks\System\LibraryScanSystemTask::class,
            'Get Latest from Media Managers',
            'The latest data for every title in scope is read from Sonarr, Radarr, and Lidarr. No file discovery or MediaInfo runs, and no media manager is asked to rescan.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            $scanSchema,
            $scanDefaults,
            'fa-download',
            'system',
            true,   // supportsMultiSelect
            false,  // offersUndo
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            scanPreset: 'force-populate-servarr',
            toolsFor: self::scanTools('force-populate-servarr'),
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::Yes,
            requiredConnections: [ConnectionRole::MediaManager],
        );

        $definitions[] = new TaskDefinition(
            '7c1de84a',
            \App\Tasks\System\LibraryScanSystemTask::class,
            'Get Latest from NFO Files',
            'Every NFO file in scope is read again, in the library paths that read NFO files. No file discovery or MediaInfo runs.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            $scanSchema,
            $scanDefaults,
            'fa-file-arrow-down',
            'system',
            true,   // supportsMultiSelect
            false,  // offersUndo
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            scanPreset: ScanGates::FORCE_READ_NFO,
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::Yes,
            toolsFor: self::scanTools(ScanGates::FORCE_READ_NFO),
        );

        $definitions[] = new TaskDefinition(
            '0f412423',
            \App\Tasks\System\LibraryScanSystemTask::class,
            'Re-read Absolute Numbers',
            'Filenames are reread, and missing canonical absolute episode numbers are filled for every file in scope.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            $scanSchema,
            $scanDefaults,
            'fa-hashtag',
            'system',
            true,
            false,
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            scanPreset: 'force-absolute-numbers',
            schedulable: Schedulable::RepairAfterAChange,
            triggerable: Triggerable::Yes,
            toolsFor: self::scanTools('force-absolute-numbers'),
        );

        $definitions[] = new TaskDefinition(
            '05b7ea32',
            \App\Tasks\System\RereadReleaseFactsSystemTask::class,
            'Re-read Release Facts',
            'The release details in each filename, such as the release group and the resolution, are read again where they are missing or were read by an older version of Tabularr.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_REREAD_RELEASE_FACTS_RUN_TIME_LIMIT_SECONDS],
            'fa-receipt',
            'system',
            true,
            false,
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            schedulable: Schedulable::RepairAfterAChange,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'every library',
        );

        $definitions[] = new TaskDefinition(
            'e6bac94b',
            \App\Tasks\System\RebuildMusicCreditsSystemTask::class,
            'Rebuild Music Credits',
            'Music credits are rebuilt from stored tags for albums with conflicting artist IDs and titles linked to repaired people.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'all_music', 'type' => 'checkbox', 'label' => 'Rebuild All Music Titles', 'description' => 'Every title with music tags is rebuilt, including titles with matching artist IDs.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['all_music' => SettingsRegistry::SYSTEM_MUSIC_CREDIT_REBUILD_ALL_MUSIC,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_MUSIC_CREDIT_REBUILD_RUN_TIME_LIMIT_SECONDS],
            'fa-users',
            'system',
            true,
            false,
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            schedulable: Schedulable::RepairAfterAChange,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'every music library',
        );

        // One Get Latest task per media server type, in catalog order. A type whose
        // descriptor mints no key has none.
        foreach (ConnectionRole::MediaServer->types() as $type) {
            $updateTaskKey = ConnectionTypes::find($type)->updateTaskKey ?? null;
            if ($updateTaskKey === null) {
                continue;
            }
            $definitions[] = new TaskDefinition(
                $updateTaskKey,
                \App\Tasks\System\LibraryScanSystemTask::class,
                'Get Latest from ' . self::mediaServerLabel($type),
                self::latestDataDescription($type),
                false,
                false,
                1,
                TaskDefinition::SCOPE_SYSTEM,
                $scanSchema,
                $scanDefaults,
                ConnectionTypes::find($type)->updateTaskIcon ?? 'fa-photo-film',
                'system',
                true,   // supportsMultiSelect
                false,  // offersUndo
                showInTaskPicker: true,
                systemEffect: TaskEffect::LibraryData,
                writesFiles: false,
                scanPreset: ScanGates::mediaServerPreset($type),
                toolsFor: self::scanTools(ScanGates::mediaServerPreset($type)),
                mediaServerType: $type,
                schedulable: Schedulable::Yes,
                triggerable: Triggerable::Yes,
                requiredConnections: [ConnectionRole::MediaServer],
            );
        }

        // One Get Latest task per metadata provider type, in catalog order. Turning a
        // provider on queues it, and it fetches every movie and series in scope.
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $updateTaskKey = ConnectionTypes::find($type)->updateTaskKey ?? null;
            if ($updateTaskKey === null) {
                continue;
            }
            $definitions[] = new TaskDefinition(
                $updateTaskKey,
                \App\Tasks\System\LibraryScanSystemTask::class,
                'Get Latest from ' . self::mediaServerLabel($type),
                self::latestDataDescription($type),
                false,
                false,
                1,
                TaskDefinition::SCOPE_SYSTEM,
                $scanSchema,
                $scanDefaults,
                ConnectionTypes::find($type)->updateTaskIcon ?? 'fa-database',
                'system',
                true,   // supportsMultiSelect
                false,  // offersUndo
                showInTaskPicker: true,
                systemEffect: TaskEffect::LibraryData,
                requiredConnections: [ConnectionRole::MetadataProvider],
                providerType: $type,
                writesFiles: false,
                scanPreset: ScanGates::mediaServerPreset($type),
                schedulable: Schedulable::Yes,
                triggerable: Triggerable::Yes,
                toolsFor: self::scanTools(ScanGates::mediaServerPreset($type)),
            );
        }

        $definitions[] = new TaskDefinition(
            'dd26fdf5',
            \App\Tasks\System\LibraryScanSystemTask::class,
            'Get Recent Changes from Metadata Providers',
            'Titles each metadata provider changed since the last refresh are fetched again, read from the provider\'s change feed. Nothing runs when no metadata provider connection is enabled.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            $scanSchema,
            $scanDefaults,
            'fa-square-rss',
            'system',
            true,   // supportsMultiSelect
            false,  // offersUndo
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            scanPreset: ScanGates::REFRESH_METADATA_PROVIDERS,
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'every title a metadata provider changed',
            toolsFor: self::scanTools(ScanGates::REFRESH_METADATA_PROVIDERS),
        );

        $definitions[] = new TaskDefinition(
            '02abd637',
            \App\Tasks\System\UpdateLibraryStatisticsSystemTask::class,
            'Update Library Statistics',
            'The statistics at the top of each library\'s page, such as its counts of titles and files, are counted again and stored.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'library_id', 'type' => 'number', RowReference::KEY => RowReference::Library, 'label' => 'Library to Measure', 'description' => 'Statistics are computed for this library. Empty covers every library.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'library_id'      => \App\Tasks\System\UpdateLibraryStatisticsSystemTask::ALL_LIBRARIES,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_UPDATE_LIBRARY_STATISTICS_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-chart-bar',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::Yes,
            writesFiles: false,
        );

        $definitions[] = new TaskDefinition(
            'ea85805a',
            \App\Tasks\System\RebuildTitleMetadataSystemTask::class,
            'Rebuild Title Metadata',
            NameMark::fromStars('Every title takes its details again from the sources Tabularr already holds, in the order of *Metadata Priority* on the ') . NameMark::of(SettingsPath::Metadata->value) . ' page. Tabularr asks no media manager or media server, and no sync is needed.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\RebuildTitleMetadataSystemTask::OWED_ONLY, 'type' => 'checkbox', 'label' => 'Merge Only Waiting Titles', 'description' => 'Only the titles that a connection turned on or off, or the data of a source that went away, left waiting are merged, and every other title stays as it is. Tabularr turns this on itself when a connection is turned on or off.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [\App\Tasks\System\RebuildTitleMetadataSystemTask::OWED_ONLY => SettingsRegistry::SYSTEM_REBUILD_TITLE_METADATA_OWED_ONLY,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_REBUILD_TITLE_METADATA_RUN_TIME_LIMIT_SECONDS],
            'fa-hammer',
            'system',
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            schedulable: Schedulable::RepairAfterAChange,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'every title',
        );

        // Registered before the tasks that conflict with every writer of a connection's rows, so it
        // waits for them as Rebuild Title Metadata does. It conflicts with Rebuild Title Metadata
        // too, so the merge a change of a connection's use queues behind it waits until the files
        // are dated, as it did when one run did both, and the save spawns one worker, not two.
        $definitions[] = new TaskDefinition(
            'a37d48ec',
            \App\Tasks\System\RebuildFileAddedDatesSystemTask::class,
            'Rebuild File Added Dates',
            'The files of each media server that was turned on or off, or deleted, take their File Added date again from the media servers in use. Tabularr starts it by itself after such a change, and it asks no media server anything.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long, and the next run goes on from there. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_REBUILD_FILE_ADDED_DATES_RUN_TIME_LIMIT_SECONDS],
            'fa-calendar',
            'system',
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'the files of each media server turned on or off',
            conflictsWith: self::keysOfClasses($definitions, [\App\Tasks\System\RebuildTitleMetadataSystemTask::class]),
        );

        $definitions[] = new TaskDefinition(
            '15411cb5',
            \App\Tasks\System\SyncTitleTagsSystemTask::class,
            'Sync Title Tags',
            NameMark::fromStars('Queued *Auto Tagging* rules are applied, then every enabled tag mapping is pushed and pulled against Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, which adds and removes tags on both sides. Unknown metadata never removes a tag.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'dry_run', 'type' => 'checkbox', 'label' => 'Preview Changes Only', 'description' => 'The preview reads connected applications and reports what each sync imports and pushes without changing any tag in Tabularr or connected applications. The pull side is counted only when the sync runs.'],
                ['key' => 'refresh_remote', 'type' => 'checkbox', 'label' => 'Fetch Tags from Connections', 'description' => 'When the option is on, the task reads the tags of each connected application again and imports the tags that are new there. When it is off, the task compares against the copy of the tags that Tabularr already holds and imports no new tag, which gives a scheduled run less work.'],
                ['key' => 'connection_ids', 'type' => 'tag-input', 'suggest' => ValueCatalog::Connection, RowReference::KEY => RowReference::Connection, 'label' => 'Connections to Sync', 'description' => 'Only these connections are synced. Empty covers every connection.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'dry_run' => false,
                'refresh_remote' => true,
                'connection_ids' => [],
                'run_time_limit_seconds' => SettingsRegistry::SYNC_TITLE_TAGS_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-tags',
            'system',
            showInTaskPicker: true,
            systemEffect: TaskEffect::ConnectedApps,
            writesFiles: false,
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'every tag mapping',
        );

        $definitions[] = new TaskDefinition(
            '3dd385ff',
            \App\Tasks\System\RereadMediaInfoSystemTask::class,
            'Re-read MediaInfo',
            'Every file in the target paths is read by MediaInfo from scratch. This is rarely needed, because a scan matches each file by its size, modification time, and edge hash and reads a changed one again.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'target_paths', 'type' => 'tag-input', 'label' => 'Folders to Re-read', 'description' => 'The refresh covers these folder paths.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['target_paths' => [], 'run_time_limit_seconds' => SettingsRegistry::SYSTEM_REREAD_MEDIAINFO_RUN_TIME_LIMIT_SECONDS],
            'fa-arrows-rotate',
            'system',
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            requiredTools: [ExternalTool::MediaInfo],
            schedulable: Schedulable::RepairAfterAChange,
            triggerable: Triggerable::Yes,
            writesFiles: false,
        );

        // The read a fast scan leaves for later. Its system schedule starts it with no target, which
        // reads every waiting file, and Run Task starts it on chosen files and folders.
        $definitions[] = new TaskDefinition(
            '344efb6d',
            \App\Tasks\System\ReadDetailedMediaInfoSystemTask::class,
            'Read Detailed MediaInfo',
            'Each file that a scan read fast is read in detail, newest files first and as many at once as a library scan reads them, so the audio and video details a fast read can leave empty or wrong are set right. With no target paths, every such file in every library is read, and the run pauses while a library scan runs.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'target_paths', 'type' => 'tag-input', 'label' => 'Folders to Read', 'description' => 'Only files in these folders are read. Leave empty to read every file that waits.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['target_paths' => [], 'run_time_limit_seconds' => SettingsRegistry::SYSTEM_READ_DETAILED_MEDIAINFO_RUN_TIME_LIMIT_SECONDS],
            'fa-binoculars',
            'system',
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            requiredTools: [ExternalTool::MediaInfo],
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::Yes,
            writesFiles: false,
        );

        $definitions[] = new TaskDefinition(
            'a5f0a296',
            \App\Tasks\System\DatabaseOptimizeSystemTask::class,
            'Optimize Databases',
            'Stale rows are pruned, search indexes are compacted, and the SQLite databases are vacuumed. A scheduled run vacuums only a database whose file is a tenth free or more. This covers metadata caches, task history, and the main library.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_DATABASE_OPTIMIZE_RUN_TIME_LIMIT_SECONDS],
            'fa-gears',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::Yes,
            conflictsWith: self::keysOfScanPresets($definitions, SettingsRegistry::SCHEDULE_SCAN_PRESETS),
        );

        // One recurring housekeeping task over several services. See PruneHistoryAndLogsSystemTask.
        // It is one task rather than one per chore, so the pruning chores are folded in here.
        $definitions[] = new TaskDefinition(
            '748b6b6d',
            \App\Tasks\System\PruneHistoryAndLogsSystemTask::class,
            'Prune History and Logs',
            'Maintenance prunes per-run task and event history from runtime.db, prunes old task metadata, expired sign-in attempts, and expired MediaInfo History from the main database, deletes expired metadata provider data, images, and credits, people no credit names, and overviews and encoder settings nothing uses, compresses rotated log files, deletes expired logs, refreshes the Automatic naming formats from Sonarr and Radarr, and rebuilds query planner statistics. Running tasks and media identity stay unchanged.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_PRUNE_HISTORY_AND_LOGS_RUN_TIME_LIMIT_SECONDS],
            'fa-calendar-xmark',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::Yes,
            writesFiles: false,
        );

        // The filesystem sibling of Prune History and Logs, a separate task on a separate
        // schedule. Every step here deletes files, which is a different blast radius from
        // pruning rows, and a streaming-heavy install wants the sweeps more often than
        // daily.
        $definitions[] = new TaskDefinition(
            'aa11a5b7',
            \App\Tasks\System\FileCleanupSystemTask::class,
            'Clean Up Tabularr Data',
            'Data folder cleanup caps raw runtime logs, removes abandoned worker temp folders and HLS sessions, expires idle sessions, cached artwork, and icons, and deletes artifacts of retired components. It deletes the unfinished output of tasks that died from the .tmp folders beside library files, applies trash retention, which is off by default, records the drive each trash copy is on, and measures folder sizes for ' . NameMark::of(SettingsPath::Status->value) . '.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_FILE_CLEANUP_RUN_TIME_LIMIT_SECONDS],
            'fa-soap',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::Yes,
            readsTrash: true,
        );

        // The "Measure Now" button on Settings, Trash. It is the last step of
        // Clean Up Tabularr Data on its own, so a user refreshes the sizes, and clears a stale
        // trash-size warning, without also running seven sweeps that delete files. It is
        // never scheduled, because file cleanup already measures on its own cadence.
        $definitions[] = new TaskDefinition(
            '82ba9f5d',
            \App\Tasks\System\MeasureFolderSizesSystemTask::class,
            'Measure Folder Sizes',
            'The size and file count of Tabularr\'s data folders are recorded for ' . NameMark::of(SettingsPath::Status->value) . ' and the trash-size warning. It measures each of databases, logs, backups, runtime, temp, transcode, cache, and trash that exists, and deletes nothing.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_MEASURE_FOLDER_SIZES_RUN_TIME_LIMIT_SECONDS],
            'fa-ruler-combined',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::Yes,
            readsTrash: true,
        );

        // The developer-only blind calibration of the metadata provider matcher. It is never
        // in the picker and refuses to run unless development_mode is on. See
        // App\MetadataProvider\Calibration\MatcherCalibration.
        $definitions[] = new TaskDefinition(
            'afd4e3e8',
            \App\Tasks\System\MatcherCalibrationSystemTask::class,
            'Matcher Calibration',
            'The metadata provider matcher searches for movies and series with their IDs hidden from it, and each answer is graded against those IDs. Every provider answer is recorded in runtime.db, so a rescore sends no search, and asks only for the details of a title that an older run did not record. Nothing is written to the library. It runs only with development_mode on.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'level', 'type' => 'text', 'label' => 'ID Hiding Level', 'description' => 'full hides every ID from the matcher. folder hides only the ID in the title folder name, so the sources answer first.'],
                ['key' => 'name_styles', 'type' => 'tag-input', 'label' => 'Search Name Styles', 'description' => 'Each title is searched under each style: as_named, no_year, release_name, lower_case, article_moved, localized, and typo.'],
                ['key' => 'scope', 'type' => 'text', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::CalibrationScope, 'label' => 'Title Scope', 'description' => 'sample draws a stratified sample, all covers every movie and series title, and path:N covers library path N.'],
                ['key' => 'sample_size', 'type' => 'number', 'label' => 'Sample Size', 'unit' => 'titles', 'description' => 'The titles a sample draws.', 'min' => 1],
                ['key' => 'seed', 'type' => 'text', 'label' => 'Sample Seed', 'description' => 'The same seed draws the same sample.'],
                ['key' => 'provider', 'type' => 'text', 'label' => 'Metadata Provider', 'description' => 'The connection type the matcher asks. Empty asks the first metadata provider with a usable connection.'],
                ['key' => 'rescore_run', 'type' => 'number', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::CalibrationRun, 'label' => 'Run to Rescore', 'description' => 'The run this grades again from its recorded answers, with the current weights and thresholds. 0 starts a new run.', 'min' => 0],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'level' => SettingsRegistry::METADATA_PROVIDER_CALIBRATION_LEVEL,
                'name_styles' => [SettingsRegistry::METADATA_PROVIDER_CALIBRATION_NAME_STYLE],
                'scope' => SettingsRegistry::METADATA_PROVIDER_CALIBRATION_SCOPE,
                'sample_size' => SettingsRegistry::METADATA_PROVIDER_CALIBRATION_SAMPLE_SIZE,
                'seed' => SettingsRegistry::METADATA_PROVIDER_CALIBRATION_SEED,
                'provider' => SettingsRegistry::METADATA_PROVIDER_CALIBRATION_PROVIDER,
                'rescore_run' => \App\Tasks\System\MatcherCalibrationSystemTask::NEW_RUN,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_MATCHER_CALIBRATION_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-bullseye',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::OneOffAction,
            writesFiles: false,
        );

        // One Sync task per media server type, in catalog order, with the options its
        // descriptor declares before the time limit. A type whose descriptor mints no key
        // has none.
        foreach (ConnectionRole::MediaServer->types() as $type) {
            $syncTaskKey = ConnectionTypes::find($type)->syncTaskKey ?? null;
            if ($syncTaskKey === null) {
                continue;
            }
            $label = self::mediaServerLabel($type);
            $syncOptions = ConnectionTypes::find($type)->syncOptions ?? [];
            $definitions[] = new TaskDefinition(
                $syncTaskKey,
                \App\Tasks\System\MediaServerSyncSystemTask::class,
                'Get Latest from All ' . $label . ' Libraries',
                'Metadata is pulled from every enabled ' . $label . ' connection, and the metadata priority order is reapplied to the titles it covers. No file discovery runs.',
                false,
                false,
                1,
                TaskDefinition::SCOPE_SYSTEM,
                [
                    ...array_map(static fn(MediaServerSyncOption $option): array => $option->schemaRow($label), $syncOptions),
                    ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
                ],
                [
                    ...array_fill_keys(array_map(static fn(MediaServerSyncOption $option): string => $option->value, $syncOptions), false),
                    'run_time_limit_seconds' => SettingsRegistry::SYSTEM_MEDIA_SERVER_SYNC_RUN_TIME_LIMIT_SECONDS,
                ],
                ConnectionTypes::find($type)->syncTaskIcon ?? 'fa-photo-film',
                'system',
                showInTaskPicker: false,
                writesFiles: false,
                schedulable: Schedulable::Yes,
                mediaServerType: $type,
            );
        }

        $definitions[] = new TaskDefinition(
            'aaae34bd',
            \App\Tasks\System\FinishMediaServerReadsSystemTask::class,
            'Finish Media Server Reads',
            'Titles that changed on Plex, Jellyfin, or Emby are read again from it once the read that was put off for each of them is due.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_MEDIA_SERVER_SYNC_RUN_TIME_LIMIT_SECONDS],
            'fa-flag-checkered',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::StartedByTabularr,
            writesFiles: false,
        );

        // Reads each connection's own record of what it changed and acts on it between scans.
        // It conflicts with every scan-family task, because both read media manager titles
        // and settle their owed reads.
        $definitions[] = new TaskDefinition(
            '8f33f57a',
            \App\Tasks\System\RecentChangesSyncSystemTask::class,
            'Get Recent Changes from Managers and Servers',
            'Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby are asked what changed since the last run. Each changed title the library holds is read again from that connection, a changed file that no library scan has seen yet starts a scan of its folder, and media manager reads that are due run too. A file a media server has not listed is read again once the server has scanned the library that holds it.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'only_connection', 'type' => 'text', 'label' => 'Only Connection', 'description' => 'Only the recent changes of this connection are read, named by its connection key. Empty reads every connection.', 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'only_connection' => SettingsRegistry::SYSTEM_RECENT_CHANGES_ONLY_CONNECTION,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_RECENT_CHANGES_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-rss',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::Yes,
            conflictsWith: self::scanFamilyKeys($definitions),
            // With no media manager or media server there is nothing to ask, so its schedule
            // says so on System Schedules and runs nothing until one is added.
            requiredConnections: [ConnectionRole::MediaManager, ConnectionRole::MediaServer],
            anyRequiredConnection: true,
        );

        $definitions[] = new TaskDefinition(
            '82dce7a0',
            \App\Tasks\System\CleanUpAfterUpgradesSystemTask::class,
            'Clean Up After Media Manager Upgrades',
            'A file that a task renamed moves to the trash when Sonarr, Radarr, or Lidarr upgrades it, because the media manager deletes the file only by the name it had before the task renamed it, so the renamed file would stay behind as a second copy.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'upgrades_json', 'type' => 'text', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::Upgrades, 'label' => 'Upgrade Records', 'description' => 'These files were replaced by the completed upgrade.', 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['upgrades_json' => '', 'run_time_limit_seconds' => SettingsRegistry::SYSTEM_CLEAN_UP_AFTER_UPGRADES_RUN_TIME_LIMIT_SECONDS],
            'fa-recycle',
            'system',
            schedulable: Schedulable::StartedByTabularr,
            showInTaskPicker: false,
        );

        $definitions[] = new TaskDefinition(
            '8e1ef84d',
            \App\Tasks\System\FinishRestoresSystemTask::class,
            'Finish Restores',
            'Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby are asked to scan each restored file again, and the monitoring that moving the file to the trash turned off in its media manager is turned back on.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'restored_media_file_id', 'type' => 'number', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::MediaFile, 'label' => 'Restored File', 'description' => 'This file receives the restore updates.', 'min' => 1, 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'restored_media_file_id' => SettingsRegistry::SYSTEM_FINISH_RESTORES_MEDIA_FILE_ID,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_FINISH_RESTORES_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-trash-arrow-up',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::StartedByTabularr,
            writesFiles: false,
        );

        // Purge Scanned Data deletes the files and titles of a library a batch at a time, so it
        // conflicts with every task that writes the rows of a scan or a connection, and no scan
        // of the library runs while its purge does.
        $definitions[] = new TaskDefinition(
            'b4631100',
            \App\Tasks\System\PurgeScannedDataSystemTask::class,
            'Purge Scanned Data',
            'The scanned data of one library, one library path, a work folder, the files no library claims, the empty titles, or the albums without audio or video is deleted for good, a library a batch at a time. The libraries, their settings, the files on disk, and the copies in the trash stay. It starts once you confirm a purge on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page or the ' . NameMark::of(SettingsPath::Database->value) . ' page.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'purge_library_id', 'type' => 'number', RowReference::KEY => RowReference::Library, 'label' => 'Library to Purge', 'description' => 'The scanned data of this library is purged. 0 names no library.', 'min' => 0, 'zero_label' => 'None', 'showInTaskPicker' => false],
                ['key' => 'purge_path', 'type' => 'text', 'label' => 'Path to Purge', 'description' => 'The scanned data of the files under this library path or work folder is purged. Empty names no path.', 'showInTaskPicker' => false],
                ['key' => 'purge_orphaned_files', 'type' => 'checkbox', 'label' => 'Purge Orphaned Files', 'description' => 'The scanned data of the files no library claims, and the titles that name no folder, is purged.', 'showInTaskPicker' => false],
                ['key' => 'purge_titles', 'type' => 'select', 'label' => 'Titles to Purge', 'description' => NameMark::fromStars('*Empty Titles* purges the titles that hold no file, and *Albums Without Audio or Video* purges the albums whose files hold no audio or video. None purges a library, a path, or the orphaned files.'), 'options' => \App\Tasks\System\PurgeScannedDataSystemTask::TITLE_CHOICES, 'showInTaskPicker' => false],
                ['key' => 'purge_title_ids', 'type' => 'text', RowReference::KEY => RowReference::Record, 'label' => 'Titles Checked', 'description' => 'The IDs of the titles you checked in the dialog, separated by commas. An empty title that holds your tags or choices is purged only when it is checked here.', 'count_of' => ['title', 'titles'], 'showInTaskPicker' => false],
                ['key' => 'then_remove', 'type' => 'select', 'label' => 'Remove After the Purge', 'description' => 'What the purge removes from the settings once it succeeds: the library, the library path, or the work folder. None removes nothing.', 'options' => \App\Tasks\System\PurgeScannedDataSystemTask::REMOVE_CHOICES, 'showInTaskPicker' => false],
                ['key' => 'remove_key', 'type' => 'text', 'label' => 'Key of What Is Removed', 'description' => 'The key of the library that is removed or that holds the path, or the ID of the work folder.', 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'purge_library_id'       => SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_LIBRARY_ID,
                'purge_path'             => SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_PATH,
                'purge_orphaned_files'   => SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_ORPHANED_FILES,
                'purge_titles'           => SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_TITLES,
                'purge_title_ids'        => SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_TITLE_IDS,
                'then_remove'            => SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_THEN_REMOVE,
                'remove_key'             => SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_REMOVE_KEY,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_PURGE_SCANNED_DATA_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-fire',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::NeedsItsDialog,
            conflictsWith: self::connectionRowWriterKeys($definitions),
        );

        // Mark as Checked of the New Subtitles page, for a selection too large to mark inside the
        // request. Its target is the page's filters, which the launch carries in `filter`, so it
        // never shows in Run Task.
        $definitions[] = new TaskDefinition(
            'd6082dac',
            \App\Tasks\System\MarkNewSubtitlesCheckedSystemTask::class,
            'Mark New Subtitles as Checked',
            NameMark::fromStars('Every subtitle that waits on the *New Subtitles* page and matches its filters is marked as checked. The page starts this task when *Mark as Checked* takes more subtitles than it marks at once.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\MarkNewSubtitlesCheckedSystemTask::OPTION_FILTER, 'type' => 'text', 'label' => 'Page Filters', 'description' => NameMark::fromStars('The filters of the *New Subtitles* page whose waiting subtitles are marked, as the page\'s query string. *Mark as Checked* on the page fills it.'), 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL, 'folded' => true],
            ],
            [
                \App\Tasks\System\MarkNewSubtitlesCheckedSystemTask::OPTION_FILTER => SettingsRegistry::SYSTEM_MARK_NEW_SUBTITLES_CHECKED_FILTER,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_MARK_NEW_SUBTITLES_CHECKED_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-check-double',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::NeedsItsDialog,
        );

        // The read of New Subtitles' rows that the page would otherwise make after it draws, which
        // the background runner's ReadNewSubtitlesDuty starts once a subtitle is listed, so it
        // never shows in Run Task.
        $definitions[] = new TaskDefinition(
            'ea79ef4f',
            \App\Tasks\System\ReadNewSubtitlesSystemTask::class,
            'Read New Subtitles',
            NameMark::fromStars('Each subtitle listed on the *New Subtitles* page is read once, newest first, so the page shows its alerts as soon as it is opened and its *Alerts* filter finds it. The run pauses while a library scan runs.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL, 'folded' => true],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_READ_NEW_SUBTITLES_RUN_TIME_LIMIT_SECONDS],
            'fa-inbox',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
        );

        // The read of the audio of each video whose profile a subtitle check asked for, which
        // the background runner's ReadSpeechProfilesDuty starts while an ask waits, so it never
        // shows in Run Task.
        $definitions[] = new TaskDefinition(
            '55d2172f',
            \App\Tasks\System\ReadSpeechProfilesSystemTask::class,
            'Read Audio for Subtitle Checks',
            'The audio of each video a subtitle check asked for is read once, the latest ask first, and kept as a speech profile, so the check can line the subtitle up with the speech. The run pauses while a library scan runs.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL, 'folded' => true],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_READ_SPEECH_PROFILES_RUN_TIME_LIMIT_SECONDS],
            'fa-wave-square',
            'system',
            showInTaskPicker: false,
            requiredTools: [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
        );

        // The save of the posters of the titles a scan or Get Latest fetched, which the background
        // runner's SavePostersDuty starts while one of them is not saved, so it never shows in
        // Run Task.
        $definitions[] = new TaskDefinition(
            'a858a242',
            \App\Tasks\System\SavePostersSystemTask::class,
            'Save Posters',
            'The poster of each title a library scan or Get Latest fetched is saved ahead of the pages, the newest title first, so a page shows it without waiting. The run pauses while a library scan runs. When the space Tabularr keeps for artwork is full, only the 1,000 newest titles still get their posters saved, and older pictures are dropped to make room for them. A poster that is not saved loads when a page first shows it.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL, 'folded' => true],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_SAVE_POSTERS_RUN_TIME_LIMIT_SECONDS],
            'fa-image',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
        );

        // Delete and Blacklist and Ask Bazarr to Sync of the New Subtitles page, sent to the
        // subtitle manager from the worker. Its target is the page's requests, which the launch
        // carries in `requests`, so it never shows in Run Task.
        $definitions[] = new TaskDefinition(
            '86b07fbf',
            \App\Tasks\System\AskSubtitleManagerSystemTask::class,
            'Ask the Subtitle Manager',
            'Sends the subtitle manager, such as Bazarr, what a person asked on the New Subtitles page: Delete and Blacklist, which deletes a subtitle, keeps it from being downloaded again, and searches for another, and a sync of a subtitle with the sound of its video.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\AskSubtitleManagerSystemTask::OPTION_REQUESTS, 'type' => 'text', 'label' => 'Requests', 'description' => NameMark::fromStars('The requests of the *New Subtitles* page to send, by their numbers. *Delete and Blacklist* and *Ask Bazarr to Sync* fill it.'), 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL, 'folded' => true],
            ],
            [
                \App\Tasks\System\AskSubtitleManagerSystemTask::OPTION_REQUESTS => SettingsRegistry::SYSTEM_ASK_SUBTITLE_MANAGER_REQUESTS,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_ASK_SUBTITLE_MANAGER_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-closed-captioning',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::NeedsItsDialog,
        );

        $definitions[] = new TaskDefinition(
            '397a792f',
            \App\Tasks\System\FileRestoreSystemTask::class,
            'Restore File Version',
            'An earlier version of a file moves back to its path and becomes the current file. Before that, the version that replaced it and any file at the path move to the trash, so the restore can be undone. For a track edit made in place, the old track values are written back instead.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'restore_media_file_id', 'type' => 'number', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::MediaFile, 'label' => 'Version to Restore', 'description' => 'This version returns to its path.', 'min' => 1, 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'restore_media_file_id' => SettingsRegistry::SYSTEM_FILE_RESTORE_MEDIA_FILE_ID,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_FILE_RESTORE_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-code-branch',
            'system',
            schedulable: Schedulable::NeedsItsDialog,
            showInTaskPicker: false,
        );

        $definitions[] = new TaskDefinition(
            '7a631241',
            \App\Tasks\System\BackupCopyRestoreSystemTask::class,
            'Restore Backup Copy',
            'A backup copy a task kept in the trash moves back into the library, or a rejected output returns to Staged Files for review. A file already at the path moves to the trash first, so the restore can be undone.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'restore_copy_id', 'type' => 'number', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::TrashCopy, 'label' => 'Copy to Restore', 'description' => 'This copy leaves the trash.', 'min' => 1, 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'restore_copy_id' => SettingsRegistry::SYSTEM_BACKUP_COPY_RESTORE_COPY_ID,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_BACKUP_COPY_RESTORE_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-rotate-left',
            'system',
            schedulable: Schedulable::NeedsItsDialog,
            showInTaskPicker: false,
        );

        $definitions[] = new TaskDefinition(
            'a7e6fd3d',
            \App\Tasks\System\TrashEmptySystemTask::class,
            'Empty Trash',
            NameMark::fromStars('The trash copies chosen with *Delete* on the *Trash* page are deleted for good, and their records say so. A copy whose trash folder does not answer stays with its record.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'trash_search', 'type' => 'text', 'label' => 'Trash Name Search', 'description' => 'Only copies whose name or folder holds this text are deleted. Empty matches every copy.', 'showInTaskPicker' => false],
                ['key' => 'trash_source', 'type' => 'text', 'label' => 'Trash Source', 'description' => 'Only copies from this source are deleted: user, task, or backup-copies. Empty matches every source.', 'showInTaskPicker' => false],
                ['key' => 'trash_task', 'type' => 'text', 'label' => 'Trashed by Task', 'description' => 'Only copies this task put in the trash are deleted. Empty matches every task.', 'showInTaskPicker' => false],
                ['key' => 'trash_selection', 'type' => 'text', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::TrashRows, 'label' => 'Selected Trash Rows', 'description' => 'Only these rows are deleted, as a JSON list of row keys. Empty leaves the filters to decide.', 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'trash_search' => SettingsRegistry::SYSTEM_TRASH_EMPTY_SEARCH,
                'trash_source' => SettingsRegistry::SYSTEM_TRASH_EMPTY_SOURCE,
                'trash_task' => SettingsRegistry::SYSTEM_TRASH_EMPTY_TASK,
                'trash_selection' => SettingsRegistry::SYSTEM_TRASH_EMPTY_SELECTION,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_TRASH_EMPTY_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-trash-can',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::NeedsItsDialog,
            readsTrash: true,
        );

        $definitions[] = new TaskDefinition(
            '07c478db',
            \App\Tasks\System\FindTrashFoldersSystemTask::class,
            'Record Trash Drives',
            'The drive or share each trash copy is on is recorded for every copy that has none, so that when another disk takes a disk\'s place, its trash copies are never taken for lost.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_FIND_TRASH_FOLDERS_RUN_TIME_LIMIT_SECONDS],
            'fa-hard-drive',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
            readsTrash: true,
        );

        $definitions[] = new TaskDefinition(
            '8edff3d9',
            \App\Tasks\System\BackUpDatabaseSystemTask::class,
            'Back Up Database',
            NameMark::fromStars('The library database is copied with SQLite\'s VACUUM INTO, checked for damage, and compressed unless *Compress Backups* is off on the ') . NameMark::of(SettingsPath::Backups->value) . NameMark::fromStars(' page. The oldest backups beyond the *Retention Count* are then deleted. The run history and caches in runtime.db are left out.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_BACK_UP_DATABASE_RUN_TIME_LIMIT_SECONDS],
            'fa-box-archive',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            // A backup waits in the queue while Optimize Databases rewrites the file it copies,
            // and Optimize Databases waits for a backup that runs. The seeded Optimize Databases
            // at 00:30 on a large library can still run when the backup at 01:00 is due.
            schedulable: Schedulable::Yes,
            conflictsWith: self::keysOfClasses($definitions, [\App\Tasks\System\DatabaseOptimizeSystemTask::class]),
        );

        // Queued by bin/migrate.php once an update has finished, so the compression of the
        // backup the update made runs as a task a person sees rather than in the process that
        // migrated. A person may start it from Run Task too, as after a run they stopped.
        $definitions[] = new TaskDefinition(
            '54e25720',
            \App\Tasks\System\CompressUpdateBackupsSystemTask::class,
            'Compress Update Backups',
            NameMark::fromStars('Each backup that Tabularr made before an update changed the database is compressed in the backup folder, unless *Compress Backups* is off on the ') . NameMark::of(SettingsPath::Backups->value) . ' page. The update leaves the backup uncompressed, so Tabularr serves its pages again sooner.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_COMPRESS_UPDATE_BACKUPS_RUN_TIME_LIMIT_SECONDS],
            'fa-compress',
            'system',
            showInTaskPicker: true,
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
            fixedTarget: 'every backup made before an update',
            triggerable: Triggerable::WorksOnAFixedTarget,
            // Each backup is replaced by its archive, which holds the same data and restores the
            // same, and no media file is touched, so Run Task labels it as a task on Tabularr's files.
            systemEffect: TaskEffect::TabularrFiles,
        );

        // The shareable counterpart to the backup above: the same copy without any
        // credential. See SupportExportService for why a backup cannot be the artifact a
        // user sends to someone for troubleshooting.
        $definitions[] = new TaskDefinition(
            'a7825133',
            \App\Tasks\System\CreateSupportExportSystemTask::class,
            'Export Support Database',
            'A database copy and the task logs are written to two compressed files with the stored credentials removed. File paths and names stay in them, and they replace any previous support export.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_CREATE_SUPPORT_EXPORT_RUN_TIME_LIMIT_SECONDS],
            'fa-life-ring',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::OneOffAction,
            writesFiles: false,
        );

        $definitions[] = new TaskDefinition(
            'd1f1d7e4',
            \App\Tasks\System\SupportLogsExportSystemTask::class,
            'Export Support Logs',
            "Tabularr's recent combined log and the errors it recorded when it could not start are compressed into one file to share. Databases, older rotated logs, process logs, and task logs are left out.",
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_SUPPORT_LOGS_EXPORT_RUN_TIME_LIMIT_SECONDS],
            'fa-file-zipper',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::OneOffAction,
            writesFiles: false,
        );

        // Export Library List on Settings, Backups. It writes the titles and files of a day
        // for a rebuild after losing the media, and runs after each backup when
        // `backups.export_library_list` is on, through BackUpDatabaseSystemTask.
        $definitions[] = new TaskDefinition(
            'f1a3180f',
            \App\Tasks\System\LibraryListExportSystemTask::class,
            'Export Library List',
            'Every title and file the library held on a day is written as CSV files with the IDs of each title, beside the list files Radarr, Sonarr, and Lidarr import.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\LibraryListExportSystemTask::OPTION_DATE, 'type' => 'text', 'label' => 'As-of Date', 'description' => 'The library is listed as it was at the end of this day, written as 2026-09-15. Blank lists it as it is today.'],
                ['key' => \App\Tasks\System\LibraryListExportSystemTask::OPTION_REMOVED_ONLY, 'type' => 'checkbox', 'label' => 'Write Removed Files Only', 'description' => 'Only the files and titles removed since the date are written.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                \App\Tasks\System\LibraryListExportSystemTask::OPTION_DATE => '',
                \App\Tasks\System\LibraryListExportSystemTask::OPTION_REMOVED_ONLY => false,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_LIBRARY_LIST_EXPORT_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-table-list',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::Yes,
            writesFiles: false,
        );

        // Save Watch History, on Settings, Backups, from Run Task, and on a schedule. It only reads
        // the media servers. The accounts option is the dialog's, because a person picks names there.
        $definitions[] = new TaskDefinition(
            'eaed39c0',
            \App\Tasks\System\WatchHistorySaveSystemTask::class,
            'Save Watch History',
            'What each person has watched on Plex, Jellyfin, and Emby is saved to a file only Tabularr can read: the watched marks, play counts, last play, position, and star rating. Nothing changes on the server.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\WatchHistorySaveSystemTask::OPTION_CONNECTIONS, 'type' => 'tag-input', 'suggest' => ValueCatalog::Connection, RowReference::KEY => RowReference::Connection, 'label' => 'Media Servers to Save', 'description' => 'Only these media servers are saved. Empty saves every one.'],
                ['key' => \App\Tasks\System\WatchHistorySaveSystemTask::OPTION_ACCOUNTS, 'type' => 'tag-input', 'label' => 'Accounts to Save', 'description' => 'Only the accounts with these IDs are saved. Empty saves every account. The dialog on ' . NameMark::of(SettingsPath::Backups->value) . ' fills it.', 'showInTaskPicker' => false],
                ['key' => \App\Tasks\System\WatchHistorySaveSystemTask::OPTION_KEEP, 'type' => 'number', 'label' => 'Saves to Keep', 'unit' => 'saves', 'description' => 'After a run, the oldest saves of each media server are deleted until only this many are left. The save with the most marks of an account stays while a newer save holds less than half of them, so a server that lost its watch history does not push out the last full save. A save of chosen titles is never deleted. 0 keeps every save.', 'min' => 0, 'max' => 1000],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL, 'folded' => true],
            ],
            [
                \App\Tasks\System\WatchHistorySaveSystemTask::OPTION_CONNECTIONS => [],
                \App\Tasks\System\WatchHistorySaveSystemTask::OPTION_ACCOUNTS => [],
                \App\Tasks\System\WatchHistorySaveSystemTask::OPTION_KEEP => SettingsRegistry::WATCH_HISTORY_SAVES_KEPT,
                'run_time_limit_seconds' => SettingsRegistry::WATCH_HISTORY_SAVE_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-floppy-disk',
            'system',
            showInTaskPicker: true,
            systemEffect: TaskEffect::TabularrFiles,
            writesFiles: false,
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'the media servers',
        );

        // Restore Watch History, from the dialog of a save on Settings, Backups, which shows a dry run first.
        $definitions[] = new TaskDefinition(
            '56b77da5',
            \App\Tasks\System\WatchHistoryRestoreSystemTask::class,
            'Restore Watch History',
            'A saved watch history is put back on its media server. A file renamed, moved, or replaced since is found by the episode it holds, and what is already so is left alone.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_SAVE, 'type' => 'text', RowReference::KEY => RowReference::Record, 'label' => 'Save to Restore', 'description' => 'The folder name of the save to restore.'],
                ['key' => \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_ACCOUNTS, 'type' => 'tag-input', 'label' => 'Accounts to Restore', 'description' => 'Only the accounts with these IDs are restored. Empty restores every account of the save.'],
                ['key' => \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_TITLES, 'type' => 'tag-input', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::Title, 'label' => 'Titles to Restore', 'description' => 'Only the titles with these IDs are restored. Empty restores every title of the save.'],
                ['key' => \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_CLEAR, 'type' => 'checkbox', 'label' => 'Remove Marks Since Saved', 'description' => 'An episode is also marked unwatched, or its count, position, or rating lowered, where the save says so. When this is off, the restore only adds marks.'],
                ['key' => \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_DRY_RUN, 'type' => 'checkbox', 'label' => 'Preview Changes Only', 'description' => 'The media server is compared with the save, and nothing is changed.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_SAVE => '',
                \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_ACCOUNTS => [],
                \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_TITLES => [],
                \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_CLEAR => false,
                \App\Tasks\System\WatchHistoryRestoreSystemTask::OPTION_DRY_RUN => false,
                'run_time_limit_seconds' => SettingsRegistry::WATCH_HISTORY_RESTORE_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-eye',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            // The save registered just before it, so neither reads what the other writes.
            conflictsWith: [$definitions[array_key_last($definitions)]->getKey()],
            schedulable: Schedulable::NeedsItsDialog,
            changesConnectedApps: true,
        );

        // Set Episode Order in Media Servers, from a series, Metadata Matches, or a selection, whose dialog previews it.
        $definitions[] = new TaskDefinition(
            '79e7bc1a',
            \App\Tasks\System\SetEpisodeOrderSystemTask::class,
            'Set Episode Order in Media Servers',
            'The episode order a media server shows series in is set, in Plex, Jellyfin, or Emby. Watch history is saved first, and what the change moved is put back.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_CONNECTION, 'type' => 'tag-input', 'suggest' => ValueCatalog::Connection, RowReference::KEY => RowReference::Connection, 'label' => 'Media Server Connection', 'description' => 'The connection of the Plex, Jellyfin, or Emby server the series are set on.'],
                ['key' => \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_SERIES, 'type' => 'tag-input', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::SeriesOrder, 'label' => 'Series and Orders', 'description' => NameMark::fromStars('Each series by its ID, with the order it is to follow. The *Set Episode Order* dialog fills it in.')],
                ['key' => \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_SAVE, 'type' => 'checkbox', 'label' => 'Save Watch History First', 'description' => 'Every account\'s watch history of the series is saved before the first change.'],
                ['key' => \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_PUT_BACK, 'type' => 'checkbox', 'label' => 'Restore Watch History After', 'description' => 'The watch marks that the change moved are put back from the save. When this is off, they are only counted.'],
                ['key' => \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_PRESERVE, 'type' => 'tag-input', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::Title, 'label' => 'Series to Preserve', 'description' => NameMark::fromStars('The series whose watch history is saved and put back, by ID, when only some of them can have their marks moved. Empty means every series. The *Set Episode Order* dialog fills it in.')],
                ['key' => \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_DRY_RUN, 'type' => 'checkbox', 'label' => 'Preview Changes Only', 'description' => 'Each series is compared with its order, and nothing is changed.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_CONNECTION => [],
                \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_SERIES => [],
                \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_SAVE => true,
                \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_PUT_BACK => false,
                \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_PRESERVE => [],
                \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_DRY_RUN => false,
                'run_time_limit_seconds' => SettingsRegistry::EPISODE_ORDER_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-sort',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            // The two watch history tasks registered just before it, which write or read what it compares.
            conflictsWith: [$definitions[array_key_last($definitions)]->getKey(), $definitions[array_key_last($definitions) - 1]->getKey()],
            schedulable: Schedulable::NeedsItsDialog,
            changesConnectedApps: true,
        );

        // Restore Watch History After Renames, which the background runner queues after a run that gave a
        // series' files other episode numbers, however that run ended.
        $definitions[] = new TaskDefinition(
            '6f3d725e',
            \App\Tasks\System\WatchPutBackSystemTask::class,
            'Restore Watch History After Renames',
            NameMark::fromStars('After a rename to an episode order, or a *Set Episode Order in Media Servers* run that stopped partway, what people watched is put back on the files it was saved from.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::WATCH_PUT_BACK_RUN_TIME_LIMIT_SECONDS],
            'fa-user-clock',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            // The save, the restore, and Set Episode Order in Media Servers, registered just before it: it writes what they read or write.
            conflictsWith: array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), array_slice($definitions, -3)),
            schedulable: Schedulable::StartedByTabularr,
            changesConnectedApps: true,
        );

        // Look for New Orders, from the Set Episode Order in Media Servers dialog, which fetches the series' orders from TMDB
        // and TVDB again and asks the media server to refresh each, so a dialog of many series holds no web worker.
        $definitions[] = new TaskDefinition(
            'bc2eaf70',
            \App\Tasks\System\LookForNewOrdersSystemTask::class,
            'Look for New Orders',
            'The orders of series are fetched from TMDB and TVDB again, and the media server is asked for a metadata refresh of each series, which is when Plex adds an order TMDB offers. The Set Episode Order in Media Servers dialog starts this task and reads the series again when it ends.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\LookForNewOrdersSystemTask::OPTION_CONNECTION, 'type' => 'tag-input', 'suggest' => ValueCatalog::Connection, RowReference::KEY => RowReference::Connection, 'label' => 'Media Server Connection', 'description' => 'The Plex, Jellyfin, or Emby connection that is asked for a metadata refresh of the series.'],
                ['key' => \App\Tasks\System\LookForNewOrdersSystemTask::OPTION_SERIES, 'type' => 'tag-input', RowReference::KEY => RowReference::Record, RecordKind::KEY => RecordKind::Title, 'label' => 'Series', 'description' => NameMark::fromStars('Each series by its ID. The *Set Episode Order* dialog fills it in.')],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                \App\Tasks\System\LookForNewOrdersSystemTask::OPTION_CONNECTION => [],
                \App\Tasks\System\LookForNewOrdersSystemTask::OPTION_SERIES => [],
                'run_time_limit_seconds' => SettingsRegistry::EPISODE_ORDER_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-list-check',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            // Set Episode Order in Media Servers, which reads and sets the same series.
            conflictsWith: [$definitions[array_key_last($definitions) - 1]->getKey()],
            schedulable: Schedulable::NeedsItsDialog,
            changesConnectedApps: true,
        );

        // Fetch Other Orders, from Run Task: the episode orders TMDB and TVDB offer for every series
        // whose orders were never fetched, so a library scanned before every series held every
        // order catches up once. It asks only for what Tabularr does not hold.
        $definitions[] = new TaskDefinition(
            '6e993606',
            \App\Tasks\System\FetchOtherOrdersSystemTask::class,
            'Fetch Other Orders',
            'The episode orders TMDB and TVDB offer are fetched for every series whose orders Tabularr does not hold yet, so its Episode Matching card counts the files in each. A scan fetches them for each series it finds, so this is for a library scanned before that, and a series whose orders Tabularr holds costs no request.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long, and the next run fetches the rest. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::EPISODE_ORDER_RUN_TIME_LIMIT_SECONDS],
            'fa-list-ol',
            'system',
            showInTaskPicker: true,
            systemEffect: TaskEffect::LibraryData,
            writesFiles: false,
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'every series of the library',
        );

        // Rebuild Episode Matches, which the background runner starts by itself after an update that
        // changed how Tabularr matches files to episodes, until every series is matched again.
        $definitions[] = new TaskDefinition(
            '2546dd68',
            \App\Tasks\System\RebuildEpisodeMatchesSystemTask::class,
            'Rebuild Episode Matches',
            'Every series that an earlier version of Tabularr matched to its episodes is matched again, from what Tabularr already stores, so its Episode Matching card shows what this version answers. Tabularr starts it by itself after an update that changed how it matches, and it asks no provider or server anything.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long, and the next run matches the rest. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::REBUILD_EPISODE_MATCHES_RUN_TIME_LIMIT_SECONDS],
            'fa-code-compare',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
        );

        // Record Trash Moves, which the background runner queues once a run that moved files to
        // the trash ended before it recorded them.
        $definitions[] = new TaskDefinition(
            '54415b89',
            \App\Tasks\System\RecordTrashMovesSystemTask::class,
            'Record Trash Moves',
            NameMark::fromStars('Files a stopped task left in the trash are recorded, so *Trash* lists them and *Restore* can put them back. A title *Delete Title* did not finish gets its files put back.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::OWED_TRASH_RECORD_RUN_TIME_LIMIT_SECONDS],
            'fa-route',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::StartedByTabularr,
            writesFiles: false,
        );

        // Finish Stopped Renames, which the background runner queues once a run ended in the middle
        // of a rename.
        $definitions[] = new TaskDefinition(
            'c5a94e17',
            \App\Tasks\System\FinishStoppedRenamesSystemTask::class,
            'Finish Stopped Renames',
            'Files that a stopped task left in the middle of a rename get their file names, and so do the subtitles and other files beside them. Sonarr, Radarr, and Lidarr get the details of renamed files back where they could not take them at the time. Tabularr starts it by itself.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::STOPPED_RENAME_RUN_TIME_LIMIT_SECONDS],
            'fa-right-left',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::StartedByTabularr,
            writesFiles: false,
        );

        // Find Unrecorded Trash Files, from Run Task. It lists by default, and records or deletes
        // only when the run asks.
        $definitions[] = new TaskDefinition(
            'ee46c31f',
            \App\Tasks\System\FindUnrecordedTrashSystemTask::class,
            'Find Unrecorded Trash Files',
            NameMark::fromStars('Files in the trash that no record names are listed, so *Trash* can show them. A run can record them, so *Restore* can put them back, or delete them.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\FindUnrecordedTrashSystemTask::OPTION_FOUND_FILES, 'type' => 'select', 'label' => 'Found Files', 'description' => NameMark::fromStars('*List Only* names each file in the log and changes nothing. *Record in Trash* lists them in *Trash*. Delete removes them for good.'), 'options' => \App\Tasks\System\FindUnrecordedTrashSystemTask::CHOICES],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                \App\Tasks\System\FindUnrecordedTrashSystemTask::OPTION_FOUND_FILES => \App\Tasks\System\FindUnrecordedTrashSystemTask::LIST,
                'run_time_limit_seconds' => SettingsRegistry::OWED_TRASH_RECORD_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-dumpster',
            'system',
            showInTaskPicker: true,
            systemEffect: TaskEffect::Irreversible,
            writesFiles: false,
            readsTrash: true,
            schedulable: Schedulable::Yes,
            triggerable: Triggerable::WorksOnAFixedTarget,
            fixedTarget: 'every trash folder',
        );

        // Export Table View as CSV, from Run Task on the Media page. Its target is the table's view, which
        // the launch carries in `view` rather than as files or folders, so the folder step and
        // the dashboard never offer it.
        $definitions[] = new TaskDefinition(
            '09d9afa7',
            \App\Tasks\System\ExportAsCsvSystemTask::class,
            'Export Table View as CSV',
            NameMark::fromStars('The media table\'s rows are saved as a CSV file, with the columns, filter, and sort the table shows, and the *Task Monitor* offers the file for download.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => \App\Tasks\System\ExportAsCsvSystemTask::OPTION_VIEW, 'type' => 'text', 'label' => 'Table View', 'description' => NameMark::fromStars('The media table view to export, as the table\'s query string. *Run Task* fills it from the *Media Table*.'), 'showInTaskPicker' => false, 'shown_as' => \App\Tasks\System\ExportAsCsvSystemTask::OPTION_VIEW_SUMMARY],
                ['key' => \App\Tasks\System\ExportAsCsvSystemTask::OPTION_VIEW_SUMMARY, 'type' => 'text', 'label' => 'Table View in Words', 'description' => NameMark::fromStars('The view\'s filter, sort, and columns in words, which *Run Task* fills in and the *Task Monitor* shows as the *Table View*. The export reads only the *Table View*.'), 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL, 'folded' => true],
            ],
            [
                \App\Tasks\System\ExportAsCsvSystemTask::OPTION_VIEW => '',
                \App\Tasks\System\ExportAsCsvSystemTask::OPTION_VIEW_SUMMARY => '',
                'run_time_limit_seconds' => SettingsRegistry::EXPORT_AS_CSV_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-file-csv',
            'export',
            true,   // supportsMultiSelect
            false,  // offersUndo
            mutatesFiles: false,
            showInTaskPicker: true,
            systemEffect: TaskEffect::TabularrFiles,
            writesFiles: false,
            schedulable: Schedulable::NeedsItsDialog,
            triggerable: Triggerable::NeedsItsDialog,
            targetsTableView: true,
            // Run Task opens from a right-clicked folder or row too, and the export still takes
            // the whole view, so the dialog says so before the run starts.
            notice: [
                'message' => 'This task exports every row of the table view, with its filter, sort, and columns, and not only the folder or the files you clicked.',
                'type'    => 'info',
            ],
        );

        // The Install buttons on Settings, Media Tools. `package` is empty by default, which
        // the task reads as all three, the state a box with none of them is in. It is a
        // per-run option rather than three tasks, because the work, the progress and the
        // failure wording are identical for all of them and only the payload differs.
        $definitions[] = new TaskDefinition(
            '34c8eda0',
            \App\Tasks\System\InstallExternalToolsSystemTask::class,
            'Install External Tools',
            'A pinned FFmpeg, MediaInfo, MKVToolNix, dovi_tool, or speech language model build, or a set of Tesseract language models, is downloaded from its official source and installed in Tabularr\'s data folder. FFmpeg, MediaInfo, and MKVToolNix are installed on Windows only, and dovi_tool, the speech language model, and the Tesseract models on every system.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'package', 'type' => 'text', 'label' => 'Tool Package', 'description' => 'The named package is installed: ffmpeg, mediainfo, mkvtoolnix, dovi_tool, speech_language_model, tesseract for the English model of Tesseract, or tesseract-languages for the models of the other subtitle languages. Empty installs each of the first three this system does not already provide.'],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            [
                'package'         => \App\Tasks\System\InstallExternalToolsSystemTask::ALL_PACKAGES,
                'run_time_limit_seconds' => SettingsRegistry::SYSTEM_INSTALL_EXTERNAL_TOOLS_RUN_TIME_LIMIT_SECONDS,
            ],
            'fa-screwdriver-wrench',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::OneOffAction,
            writesFiles: false,
        );

        // Reads the release feed and records what it found. It runs daily on a schedule and
        // behind "Check Now" on Settings, Status. It takes no options: what to check is the
        // feed URL and the channel, both settings, and a per-run override of either would be
        // a second place they can be decided.
        $definitions[] = new TaskDefinition(
            '67c2f357',
            \App\Tasks\System\UpdateCheckSystemTask::class,
            'Check for Updates',
            'The configured release feed is read, and the availability of a newer Tabularr version is recorded. Nothing is downloaded or installed.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_UPDATE_CHECK_RUN_TIME_LIMIT_SECONDS],
            'fa-circle-arrow-up',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::Yes,
            writesFiles: false,
        );

        // This one ends by starting an installer that stops the app it runs in. It is never
        // scheduled and never runs on its own, and only a press of Install Update on the
        // Updates card of Settings, Status reaches it.
        $definitions[] = new TaskDefinition(
            'a41edb3f',
            \App\Tasks\System\InstallUpdateSystemTask::class,
            'Install Update',
            'The newest release is downloaded, checked against the signed release feed, and installed, and Tabularr restarts on the new version.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_INSTALL_UPDATE_RUN_TIME_LIMIT_SECONDS],
            'fa-cloud-arrow-down',
            'system',
            showInTaskPicker: false,
            schedulable: Schedulable::OneOffAction,
            writesFiles: false,
        );

        // It empties the rows of one connection, so every task that writes or merges a
        // connection's rows waits for it, and it waits for the one running.
        $definitions[] = new TaskDefinition(
            'c1ea4d0a',
            \App\Tasks\System\ConnectionDataClearSystemTask::class,
            'Clear Connection Data',
            'The data that a deleted connection, or a connection whose data you cleared, supplied is deleted a few rows at a time. Titles keep only what another source supplied. Files, titles, tags, and confirmed matches stay.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_CONNECTION_DATA_CLEAR_RUN_TIME_LIMIT_SECONDS],
            'fa-plug-circle-xmark',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
            conflictsWith: self::connectionRowWriterKeys($definitions),
        );

        // It empties the Details rows of the connections that keep Standard, so every task that
        // writes a connection's rows waits for it, and it waits for the one running.
        $definitions[] = new TaskDefinition(
            '5e7bdd12',
            \App\Tasks\System\DeleteProviderDetailsSystemTask::class,
            'Delete Provider Details',
            NameMark::fromStars('The keywords, companies, ratings, and official lists that a TMDB or TVDB connection kept while its *Details* to *Keep* was Detailed are deleted a range of titles at a time. Everything else the connection fetched stays.'),
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_DELETE_PROVIDER_DETAILS_RUN_TIME_LIMIT_SECONDS],
            'fa-rectangle-xmark',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::StartedByTabularr,
            conflictsWith: self::connectionRowWriterKeys($definitions),
        );

        // It rewrites every stored path under one location, so it conflicts with every task
        // registered before it, which is every other task. A scan or a file task waits until
        // the move has committed, and the move waits for any task already running.
        $definitions[] = new TaskDefinition(
            'f728f9a2',
            \App\Tasks\System\ChangeMediaLocationSystemTask::class,
            'Change Media Location',
            'Tabularr follows files you moved to a new location. Every stored path under the current location takes the new one, so files keep their history, MediaInfo, and matches, nothing is rescanned, and no file on disk moves.',
            false,
            false,
            1,
            TaskDefinition::SCOPE_SYSTEM,
            [
                ['key' => 'old_prefix', 'type' => 'text', 'label' => 'Current Location', 'description' => 'Stored paths at or under this folder change.', 'showInTaskPicker' => false],
                ['key' => 'new_prefix', 'type' => 'text', 'label' => 'New Location', 'description' => 'The changed paths start with this folder.', 'showInTaskPicker' => false],
                ['key' => 'library_id', 'type' => 'number', RowReference::KEY => RowReference::Library, 'label' => 'Library to Change', 'description' => 'The one library whose paths change, or 0 for every library.', 'min' => 0, 'showInTaskPicker' => false],
                ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => MasterOptions::UNLIMITED_LABEL],
            ],
            ['old_prefix' => '', 'new_prefix' => '', 'library_id' => 0, 'run_time_limit_seconds' => SettingsRegistry::SYSTEM_CHANGE_MEDIA_LOCATION_RUN_TIME_LIMIT_SECONDS],
            'fa-folder-tree',
            'system',
            showInTaskPicker: false,
            writesFiles: false,
            schedulable: Schedulable::RepairAfterAChange,
            conflictsWith: array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $definitions),
        );

        return $definitions;
    }

    /**
     * The keys of every task that writes, merges, or sweeps the rows a connection supplied.
     *
     * @param list<TaskDefinition> $definitions
     * @return list<string>
     */
    private static function connectionRowWriterKeys(array $definitions): array
    {
        $writers = [
            \App\Tasks\System\RebuildTitleMetadataSystemTask::class,
            \App\Tasks\System\RebuildFileAddedDatesSystemTask::class,
            \App\Tasks\System\SyncTitleTagsSystemTask::class,
            \App\Tasks\System\DatabaseOptimizeSystemTask::class,
            \App\Tasks\System\PruneHistoryAndLogsSystemTask::class,
            \App\Tasks\System\FinishMediaServerReadsSystemTask::class,
            \App\Tasks\System\RecentChangesSyncSystemTask::class,
            \App\Tasks\System\CleanUpAfterUpgradesSystemTask::class,
            \App\Tasks\System\FinishRestoresSystemTask::class,
            \App\Tasks\System\RebuildMusicCreditsSystemTask::class,
        ];
        $keys = [];
        foreach ($definitions as $definition) {
            if ($definition->getScanPreset() !== null || ($definition->getMediaServerType() !== null && $definition->getScope() === TaskDefinition::SCOPE_SYSTEM) || in_array($definition->getClassName(), $writers, true)) {
                $keys[] = $definition->getKey();
            }
        }

        return $keys;
    }

    /**
     * The keys of the tasks among `$definitions` that run one of `$classes`.
     *
     * @param list<TaskDefinition> $definitions
     * @param list<class-string> $classes
     * @return list<string>
     */
    private static function keysOfClasses(array $definitions, array $classes): array
    {
        $keys = [];
        foreach ($definitions as $definition) {
            if (in_array($definition->getClassName(), $classes, true)) {
                $keys[] = $definition->getKey();
            }
        }
        return $keys;
    }

    /**
     * The keys of every scan-family task among `$definitions`.
     *
     * @param list<TaskDefinition> $definitions
     * @return list<string>
     */
    private static function scanFamilyKeys(array $definitions): array
    {
        $keys = [];
        foreach ($definitions as $definition) {
            if ($definition->getScanPreset() !== null) {
                $keys[] = $definition->getKey();
            }
        }
        return $keys;
    }

    /**
     * The keys of the scan-family tasks among `$definitions` that run one of `$presets`.
     *
     * @param list<TaskDefinition> $definitions
     * @param list<string> $presets
     * @return list<string>
     */
    private static function keysOfScanPresets(array $definitions, array $presets): array
    {
        $keys = [];
        foreach ($definitions as $definition) {
            if (in_array($definition->getScanPreset(), $presets, true)) {
                $keys[] = $definition->getKey();
            }
        }
        return $keys;
    }

    /** A media server's or metadata provider's label, in the product's own casing. */
    /**
     * The tools a scan-family task runs for some files, from what its preset reads: MediaInfo for
     * a file whose media information it fills in, and FFprobe where MediaInfo reads no tracks.
     *
     * @return array<string, list<ExternalTool>>
     */
    private static function scanTools(string $preset): array
    {
        $gates = ScanGates::fromString($preset);
        $files = match (true) {
            $gates->forcePopulateMediaInfo => 'Every file in its folders',
            $gates->populateMediaInfo      => ToolFiles::UNREAD,
            default                        => null,
        };

        return $files === null ? [] : [
            $files                         => [ExternalTool::MediaInfo],
            ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
        ];
    }

    private static function mediaServerLabel(string $type): string
    {
        return ConnectionTypes::find($type)->label ?? $type;
    }

    /**
     * The description of a media server's Get Latest task: its descriptor's own sentence, or
     * the shared sentence that names the work the task leaves out, the other media servers
     * among it.
     */
    private static function latestDataDescription(string $type): string
    {
        $own = ConnectionTypes::find($type)->updateDescription ?? null;
        if ($own !== null) {
            return $own;
        }

        $skipped = ['file discovery', 'MediaInfo'];
        foreach (ConnectionRole::MediaServer->types() as $other) {
            if ($other !== $type) {
                $skipped[] = self::mediaServerLabel($other);
            }
        }

        return self::mediaServerLabel($type) . ' data is read again for every library in scope that overlaps a Tabularr library. No '
            . ListWords::joined($skipped, 'or') . ' work runs.';
    }
}
