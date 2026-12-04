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

/** Adds `runtime.scan_watch_intake_reads`, when each running library scan read the queued watch scans. */
final class R55ScanWatchIntakeReads implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 55;
    }

    public function describe(): string
    {
        return 'Recording when each running library scan read the queued watch scans';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::scanWatchIntakeStatements() as $sql) {
            /* sql-identifier: scanWatchIntakeStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.scan_watch_intake_reads: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('runtime.scan_watch_intake_reads created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
