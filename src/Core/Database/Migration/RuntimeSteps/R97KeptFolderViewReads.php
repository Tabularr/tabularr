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
 * Creates `runtime.cache_folder_view_reads`, where a page writes the Folder view it read with its
 * queries, so a task run builds the views read in the last day as it starts, see
 * {@see \App\Web\Query\KeptFolderViews::buildBeforeRun()}. It starts empty, so a view is built
 * before a run once a page read it after the update.
 */
final class R97KeptFolderViewReads implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 97;
    }

    public function describe(): string
    {
        return 'Remembering the Folder views a page read, so a task run builds them as it starts';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::keptFolderViewReadStatements() as $sql) {
            /* sql-identifier: keptFolderViewReadStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the Folder views a page read: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The table of the Folder views a page read is ready.', LogLevel::Debug)->withCategory($category);
    }
}
