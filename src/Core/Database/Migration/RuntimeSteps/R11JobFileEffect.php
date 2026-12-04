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
 * Adds `job_files.effect` and `job_files.resolved_at`.
 *
 * An existing resolved row takes its `created_at` as `resolved_at`, which is the best time it
 * has. A row written before `effect` existed stays NULL, and the task monitor falls back to
 * its successor id.
 */
final class R11JobFileEffect implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 11;
    }

    public function describe(): string
    {
        return 'Recording what each job file run accomplished and when it resolved';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (['effect', 'resolved_at'] as $column) {
            if (!$ddl->addColumnIfMissing($main, 'job_files', $column, 'TEXT')) {
                return Result::databaseFailure('Could not add runtime.job_files.' . $column . ': ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        $backfilled = $main->exec("UPDATE \"runtime\".\"job_files\" SET resolved_at = created_at
            WHERE resolved_at IS NULL AND lower(status) NOT IN ('queued', 'processing', 'running', 'starting')");
        if ($backfilled === false) {
            return Result::databaseFailure('Could not backfill runtime.job_files.resolved_at: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.job_files.effect and resolved_at added.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
