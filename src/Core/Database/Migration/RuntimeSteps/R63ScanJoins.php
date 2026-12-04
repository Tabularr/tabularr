<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Adds `runtime.scan_joins`, how many launches of each trigger source joined a queued scan. */
final class R63ScanJoins implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 63;
    }

    public function describe(): string
    {
        return 'Recording the launches that joined each queued scan';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::scanJoinStatements() as $sql) {
            /* sql-identifier: scanJoinStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.scan_joins: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('runtime.scan_joins created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
