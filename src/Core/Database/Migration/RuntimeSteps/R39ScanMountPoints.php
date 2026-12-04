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

/** Records the mounts a scan saw inside a library path, so an emptied mount point reads as a share that is away. */
final class R39ScanMountPoints implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 39;
    }

    public function describe(): string
    {
        return 'Recording the mounts a scan saw inside a library path';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::mountPointStatements() as $sql) {
            /* sql-identifier: mountPointStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the mount point record: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The mount point record was created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
