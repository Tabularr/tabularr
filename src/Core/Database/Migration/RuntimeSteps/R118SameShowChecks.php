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
 * Creates `runtime.mediaserver_same_show_checks`, which keeps what a sync found when it checked
 * whether a new GUID Plex gave a series names the same show, so a later sync reads Plex's list again
 * only where Plex gives the item another GUID or other IDs. The table starts empty, so the first sync
 * after the step checks each held series once.
 */
final class R118SameShowChecks implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 118;
    }

    public function describe(): string
    {
        return 'Keeping what a sync found of each new GUID a media server gave a series';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::sameShowCheckStatements() as $sql) {
            /* sql-identifier: sameShowCheckStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the same show checks: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_same_show_checks is ready.', LogLevel::Debug)->withCategory($category);
    }
}
