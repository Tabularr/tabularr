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

/** Adds the two tables the title folder warning reads. */
final class R30TitleFolderEvidence implements RuntimeMigrationStep
{
    /** @var list<string> The tables as this step made them, under the names they had then. */
    private const array TABLES = [
        'CREATE TABLE IF NOT EXISTS "runtime"."title_folder_root_reads" (
            connection_config_key TEXT PRIMARY KEY,
            connection_name       TEXT NOT NULL,
            item_label            TEXT NOT NULL,
            title_depth           INTEGER NOT NULL,
            root_folders          TEXT NOT NULL,
            read_at               TEXT NOT NULL
        ) WITHOUT ROWID',
        'CREATE TABLE IF NOT EXISTS "runtime"."title_folder_tagged_subfolders" (
            subfolder_path TEXT PRIMARY KEY,
            noted_at       TEXT NOT NULL
        ) WITHOUT ROWID',
    ];

    public function targetVersion(): int
    {
        return 30;
    }

    public function describe(): string
    {
        return 'Recording the root folders and tagged subfolders the title folder warning reads';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::TABLES as $sql) {
            /* sql-identifier: the constant above holds only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the title folder evidence tables: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The title folder evidence tables were created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
