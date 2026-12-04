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

/** Records each library path's folder count and whether it fit under the kernel's watch limit. */
final class R40WatchScopePaths implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 40;
    }

    public function describe(): string
    {
        return 'Recording the watch scope of each library path';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::watchScopeStatements() as $sql) {
            /* sql-identifier: watchScopeStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the watch scope record: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The watch scope record was created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
