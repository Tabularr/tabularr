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
 * Creates `runtime.cache_folder_views`, `cache_folder_view_dirs`, and `cache_folder_view_members`, where the
 * counts of a Folder view are kept across a scan's writes and brought up to date from the files that
 * changed, see {@see \App\Web\Query\KeptFolderViews}. They start empty, so a view is kept from the
 * first time it is counted while a scan runs, or as a run ends.
 */
final class R94KeptFolderViews implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 94;
    }

    public function describe(): string
    {
        return 'Keeping the counts of Folder views across the writes of a scan';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::keptFolderViewStatements() as $sql) {
            /* sql-identifier: keptFolderViewStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the tables of the kept Folder views: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The tables of the kept Folder views are ready.', LogLevel::Debug)->withCategory($category);
    }
}
