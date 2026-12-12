<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * The script half of the task registry, read from `script_tasks` and never from a script file.
 *
 * A definition is built from the declaration the user approved when switching the script on,
 * so a web worker never loads the code it describes. Every read goes through `VersionedCache`
 * under {@see CacheNamespace::SCRIPT_TASKS}, which {@see ScriptTaskRepository} bumps on every
 * state change. A failed read is answered as no scripts and is not cached. While
 * {@see ScriptTaskMasterSwitch} is off, no script is switched on, whatever its row says. The rows
 * and their labels stay readable, because the task history names a script by them.
 */
class ScriptTaskCatalog
{
    /** Why a script does not run, with its label, the built-in task's label, and "key" or "name". */
    public const string CLASH = '%s does not run, because the built-in task %s already has its %s.';

    private const string ROWS = 'rows';
    private const string SWITCHED_ON = 'switched-on';
    private const string DECLARED = 'declared';

    public function __construct(
        private readonly ScriptTaskRepository $repository,
        private readonly VersionedCache $cache,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly ScriptTaskMasterSwitch $masterSwitch,
    ) {}

    /** Why the script with this key does not run while script tasks are off, or null. */
    public function masterSwitchRefusal(string $key): ?string
    {
        if ($this->masterSwitch->isOn()) {
            return null;
        }
        $label = $this->labelOf($key);

        return $label === null ? null : sprintf(ScriptTaskMasterSwitch::OFF, $label);
    }

    /**
     * The definitions of the scripts that are switched on. A script whose key or handle a
     * built-in task or an earlier script already holds is left out with a warning, so a
     * duplicate never replaces a task that runs.
     *
     * @param list<TaskDefinition> $builtIn
     * @return list<TaskDefinition>
     */
    public function switchedOn(array $builtIn): array
    {
        if (!$this->masterSwitch->isOn()) {
            return [];
        }

        return $this->cache->get(
            CacheNamespace::SCRIPT_TASKS,
            self::SWITCHED_ON,
            fn(): ?array => $this->buildSwitchedOn($builtIn),
            static fn(?array $definitions): bool => $definitions !== null,
        ) ?? [];
    }

    /**
     * A definition for every row that holds a declaration, whatever its state, from the
     * approved declaration or else the latest probe's. `runtime.tasks` keeps their labels,
     * so the task history still names a script that is switched off or gone.
     *
     * @return list<TaskDefinition>
     */
    public function declared(): array
    {
        return $this->cache->get(
            CacheNamespace::SCRIPT_TASKS,
            self::DECLARED,
            fn(): ?array => $this->buildDeclared(),
            static fn(?array $definitions): bool => $definitions !== null,
        ) ?? [];
    }

    /** Whether a `script_tasks` row holds this key, whatever its state. */
    public function holdsKey(string $key): bool
    {
        foreach ($this->rows() as $row) {
            if ($row->taskKey === $key) {
                return true;
            }
        }
        return false;
    }

    /**
     * Why the script that declares this key does not run because a built-in task holds its key
     * or its name, or null when none does.
     *
     * @param list<TaskDefinition> $builtIn
     */
    public function clashOf(string $key, array $builtIn): ?string
    {
        foreach ($this->declared() as $definition) {
            if ($definition->getKey() === $key) {
                return self::clash($definition, $builtIn);
            }
        }
        return null;
    }

    /**
     * Each On script that a built-in task's key or name keeps out of the registry, with why, by
     * file name. {@see ScriptTaskSwitch::failClashes()} moves each one to Failed.
     *
     * @param list<TaskDefinition> $builtIn
     * @return array<string, string>
     */
    public function clashes(array $builtIn): array
    {
        if (!$this->masterSwitch->isOn()) {
            return [];
        }

        $clashes = [];
        foreach ($this->rows() as $row) {
            $definition = $row->state === ScriptTaskState::On ? $this->definitionOf($row, $row->approvedDefinition) : null;
            $clash = $definition === null ? null : self::clash($definition, $builtIn);
            if ($clash !== null) {
                $clashes[$row->fileName] = $clash;
            }
        }
        return $clashes;
    }

    /** The label of the script task a row with this key declares, or null when no row holds it. */
    public function labelOf(string $key): ?string
    {
        foreach ($this->declared() as $definition) {
            if ($definition->getKey() === $key) {
                return $definition->getLabel();
            }
        }
        return null;
    }

    /**
     * Every `script_tasks` row, through the cache, or none when the table could not be read.
     *
     * @return list<ScriptTask>
     */
    public function rows(): array
    {
        return $this->rowsIfRead() ?? [];
    }

    /**
     * Every `script_tasks` row, through the cache, or null when the table could not be read,
     * which the health check tells from none. A read that fails is not kept, so the next asks again.
     *
     * @return list<ScriptTask>|null
     */
    public function rowsIfRead(): ?array
    {
        return $this->cache->get(
            CacheNamespace::SCRIPT_TASKS,
            self::ROWS,
            fn(): ?array => $this->readRows(),
            static fn(?array $rows): bool => $rows !== null,
        );
    }

    /** @return list<ScriptTask>|null Null when the table could not be read. */
    private function readRows(): ?array
    {
        $rows = $this->repository->all()->log($this->resultHandler, __METHOD__);

        return $rows->isSuccess() ? $rows->getValue() : null;
    }

    /**
     * @param list<TaskDefinition> $builtIn
     * @return list<TaskDefinition>|null
     */
    private function buildSwitchedOn(array $builtIn): ?array
    {
        $rows = $this->readRows();
        if ($rows === null) {
            return null;
        }

        $owners = [];
        foreach ($builtIn as $definition) {
            $owners['key:' . $definition->getKey()] = $definition->getLabel();
            $owners['handle:' . $definition->handle()] = $definition->getLabel();
        }

        $definitions = [];
        foreach ($rows as $row) {
            if ($row->state !== ScriptTaskState::On) {
                continue;
            }
            $definition = $this->definitionOf($row, $row->approvedDefinition);
            if ($definition === null) {
                continue;
            }
            $owner = $owners['key:' . $definition->getKey()] ?? $owners['handle:' . $definition->handle()] ?? null;
            if ($owner !== null) {
                $this->logger->warning(
                    'The script task ' . LogText::name($row->fileName) . ' does not run, because ' . $owner . ' already has its key or name.',
                    LogCategory::forClass(self::class),
                );
                continue;
            }
            $owners['key:' . $definition->getKey()] = $definition->getLabel();
            $owners['handle:' . $definition->handle()] = $definition->getLabel();
            $definitions[] = $definition;
        }

        return $definitions;
    }

    /** @return list<TaskDefinition>|null */
    private function buildDeclared(): ?array
    {
        $rows = $this->readRows();
        if ($rows === null) {
            return null;
        }

        $definitions = [];
        foreach ($rows as $row) {
            $definition = $this->definitionOf($row, $row->approvedDefinition ?? $row->probeDefinition);
            if ($definition !== null) {
                $definitions[] = $definition;
            }
        }

        return $definitions;
    }

    /**
     * Why $script does not run when a built-in task holds its key or its name, or null.
     *
     * @param list<TaskDefinition> $builtIn
     */
    private static function clash(TaskDefinition $script, array $builtIn): ?string
    {
        foreach ($builtIn as $definition) {
            $taken = match (true) {
                $definition->getKey() === $script->getKey() => 'key',
                $definition->handle() === $script->handle() => 'name',
                default => null,
            };
            if ($taken !== null) {
                return sprintf(self::CLASH, $script->getLabel(), $definition->getLabel(), $taken);
            }
        }
        return null;
    }

    /** @param array<mixed>|null $stored A declaration as `script_tasks` stores it. */
    private function definitionOf(ScriptTask $row, ?array $stored): ?TaskDefinition
    {
        if ($stored === null) {
            return null;
        }
        $declaration = ScriptTaskDeclaration::fromArray($stored)->log($this->resultHandler, __METHOD__);
        if ($declaration->isFailure()) {
            return null;
        }

        return $declaration->getValue()->definition($row->fileName);
    }
}
