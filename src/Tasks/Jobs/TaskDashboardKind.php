<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * Which tasks the task dashboard's history lists: every task, only user tasks, or only
 * system tasks.
 *
 * A system task is one whose key {@see \App\Tasks\Execution\TaskRegistry::systemKeys()} lists.
 */
enum TaskDashboardKind: string
{
    case All = 'all';
    case User = 'user';
    case System = 'system';

    /** Resolves untrusted request input, defaulting to every task. */
    public static function fromInput(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::All;
    }

    /** The name on the dashboard's button for this kind of task. */
    public function label(): string
    {
        return match ($this) {
            self::All => 'All Tasks',
            self::User => 'User Tasks',
            self::System => 'System Tasks',
        };
    }
}
