<?php

declare(strict_types=1);

namespace App\Tasks\Cli;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;

/**
 * The tasks the command line and the batch runners can name, split into user and system
 * tasks, read from {@see TaskRegistry} at every call.
 *
 * The registry holds the built-in tasks and the scripts that are switched on, so a script
 * switched on after this process started is a user task here at its next request.
 */
final class CliTaskCatalog
{
    public function __construct(private readonly TaskRegistry $taskRegistry) {}

    public function isSystem(string $taskKey): bool
    {
        return $this->taskRegistry->get($taskKey)?->isSystemTask() ?? false;
    }

    public function isUser(string $taskKey): bool
    {
        return $this->userTask($taskKey) !== null;
    }

    /** The user task with this key, or null when the key names a system task or nothing. */
    public function userTask(string $taskKey): ?TaskDefinition
    {
        $definition = $this->taskRegistry->get($taskKey);

        return $definition !== null && !$definition->isSystemTask() ? $definition : null;
    }

    /** @return array<int|string, mixed> */
    public function getDefaults(string $taskKey): array
    {
        return $this->taskRegistry->get($taskKey)?->getDefaultOptions() ?? [];
    }

    /** @return list<string> The keys of the user tasks. */
    public function listUserKeys(): array
    {
        return array_keys(array_filter($this->taskRegistry->all(), static fn(TaskDefinition $definition): bool => !$definition->isSystemTask()));
    }

    /** @return list<string> The keys of the system tasks. */
    public function listSystemKeys(): array
    {
        return array_keys(array_filter($this->taskRegistry->all(), static fn(TaskDefinition $definition): bool => $definition->isSystemTask()));
    }

    /**
     * The handles that start with the given prefix, as suggestions for a mistyped task.
     *
     * @return list<string>
     */
    public function suggest(string $prefix): array
    {
        $handles = array_map(static fn(TaskDefinition $definition): string => $definition->handle(), array_values($this->taskRegistry->all()));

        return array_values(array_filter($handles, static fn(string $handle): bool => str_starts_with($handle, $prefix)));
    }
}
