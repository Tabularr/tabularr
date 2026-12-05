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

/**
 * Creates `runtime.mediamanager_read_paces`, where a Lidarr pass that walks artists keeps its
 * connection's pace, so a scan's bar prices that connection's owed reads by it, see
 * {@see \App\MediaManager\MediaManagerReadPaces}. It starts empty, so each connection is priced
 * at its type's constants until its first pass after the update.
 */
final class R99MediaManagerReadPaces implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 99;
    }

    public function describe(): string
    {
        return 'Keeping how fast each Lidarr connection answers, so the scan bar times it';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::mediaManagerReadPaceStatements() as $sql) {
            /* sql-identifier: mediaManagerReadPaceStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure("Could not create the table of the Lidarr connections' paces: " . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success("The table of the Lidarr connections' paces is ready.", LogLevel::Debug)->withCategory($category);
    }
}
