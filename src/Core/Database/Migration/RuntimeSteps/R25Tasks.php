<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Adds `runtime.tasks`, the key, handle, label and category of every task, for reading SQL. */
final class R25Tasks implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 25;
    }

    public function describe(): string
    {
        return 'Recording the key, handle, and label of every task';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."tasks" (
                task_key TEXT PRIMARY KEY,
                handle   TEXT NOT NULL,
                label    TEXT NOT NULL,
                category TEXT NOT NULL
            ) WITHOUT ROWID')) {
            return Result::databaseFailure('Could not create runtime.tasks: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.tasks created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
