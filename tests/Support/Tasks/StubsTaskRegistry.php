<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\DataFolder\HandFilledFolder;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Scripts\ScriptTaskLoader;
use App\Tasks\Scripts\ScriptTaskRepository;

/**
 * A registry stub that holds exactly the given definitions, answering `all()`, `get()` and
 * `builtIn()` from them, and a loader that builds built-in tasks through a given instantiator,
 * for a test that drives code which reads tasks from the registry and builds them.
 */
trait StubsTaskRegistry
{
    protected function registryOf(TaskDefinition ...$definitions): TaskRegistry
    {
        $byKey = [];
        foreach ($definitions as $definition) {
            $byKey[$definition->getKey()] = $definition;
        }

        $registry = self::createStub(TaskRegistry::class);
        $registry->method('all')->willReturn($byKey);
        $registry->method('builtIn')->willReturn(array_filter($byKey, static fn(TaskDefinition $definition): bool => !$definition->isScript()));
        $registry->method('get')->willReturnCallback(static fn(string $key): ?TaskDefinition => $byKey[$key] ?? null);

        return $registry;
    }

    /** A loader whose built-in tasks come from $instantiator. It loads no script. */
    protected function builtInLoader(?TaskInstantiator $instantiator = null): ScriptTaskLoader
    {
        return new ScriptTaskLoader(
            new HandFilledFolder(sys_get_temp_dir() . '/no-script-tasks'),
            self::createStub(ScriptTaskRepository::class),
            $instantiator ?? self::createStub(TaskInstantiator::class),
            self::createStub(ResultHandler::class),
            self::createStub(\App\Tasks\Scripts\ScriptTaskSwitch::class),
            self::createStub(\App\Tasks\Scripts\ScriptTaskMasterSwitch::class),
        );
    }

    /**
     * A user task with these defaults, for a test that needs a definition and not its class.
     *
     * @param array<int|string, mixed> $defaults
     */
    protected static function userTask(string $key, string $class, string $label = 'Test Task', array $defaults = []): TaskDefinition
    {
        return new TaskDefinition($key, $class, $label, '', true, false, 1, TaskDefinition::SCOPE_USER, [], $defaults);
    }
}
