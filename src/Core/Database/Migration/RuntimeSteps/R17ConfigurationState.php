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

/** Moves library statistics into runtime.db and names the connection health key. */
final class R17ConfigurationState implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 17;
    }

    public function describe(): string
    {
        return 'Moving library statistics and renaming the connection health key';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($ddl->columnExists($main, 'connection_health', 'connection_id')
            && !$main->exec('ALTER TABLE "runtime"."connection_health" RENAME COLUMN connection_id TO connection_config_key')) {
            return Result::databaseFailure('Could not rename connection health key: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        if (!$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."library_statistics" (
                library_id INTEGER PRIMARY KEY, payload_json TEXT NOT NULL)')) {
            return Result::databaseFailure('Could not create library statistics: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Configuration state prepared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
