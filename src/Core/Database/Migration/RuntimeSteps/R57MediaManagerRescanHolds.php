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

/** Adds when each title was first held back from its rescan, and the runs that hold it. */
final class R57MediaManagerRescanHolds implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 57;
    }

    public function describe(): string
    {
        return 'Recording when each title was first held back from its rescan';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::mediaManagerRescanHoldStatements() as $sql) {
            /* sql-identifier: mediaManagerRescanHoldStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the rescan hold tables: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The rescan hold tables were created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
