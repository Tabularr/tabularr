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

/**
 * Adds `job_files.matched` and renames the `found` status to `evaluated`.
 *
 * A `found` row was a file the task's filter matched, so it becomes an evaluated row with
 * `matched = 1`.
 */
final class R10JobFileMatch implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 10;
    }

    public function describe(): string
    {
        return 'Recording whether each job file matched the task filter';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing($main, 'job_files', 'matched', 'INTEGER')) {
            return Result::databaseFailure('Could not add runtime.job_files.matched: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($main->exec("UPDATE \"runtime\".\"job_files\" SET matched = 1, status = 'evaluated' WHERE status = 'found'") === false) {
            return Result::databaseFailure('Could not convert the found job files: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.job_files.matched added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
