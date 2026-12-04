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
 * Creates `runtime.job_settings`, the option values each run took from a default.
 *
 * It is a step rather than left to the final sweep, because
 * {@see R15MediaManagerOptionKeys} rewrites rows in it before that sweep runs.
 */
final class R13JobSettings implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 13;
    }

    public function describe(): string
    {
        return 'Recording where each task option of a run came from';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $created = $main->exec('CREATE TABLE IF NOT EXISTS "runtime"."job_settings" (
                job_id        INTEGER PRIMARY KEY,
                settings_json TEXT    NOT NULL,
                created_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )');
        if ($created === false) {
            return Result::databaseFailure('Could not create runtime.job_settings: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.job_settings created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
