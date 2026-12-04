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

/** Adds `runtime.recent_change_cursors`, how far Sync Recent Changes has read each connection. */
final class R51RecentChangeCursors implements RuntimeMigrationStep
{
    /** @var list<string> The tables as this step made them, under the names they had then. */
    private const array TABLES = [
        "CREATE TABLE IF NOT EXISTS \"runtime\".\"recent_change_cursors\" (
            connection_key TEXT    PRIMARY KEY,
            since          INTEGER NOT NULL,
            seen_json      TEXT    NOT NULL DEFAULT '[]',
            state_json     TEXT    NOT NULL DEFAULT '{}',
            read_at        TEXT    NOT NULL
        ) WITHOUT ROWID",
    ];

    public function targetVersion(): int
    {
        return 51;
    }

    public function describe(): string
    {
        return 'Recording how far each connection\'s recent changes were read';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::TABLES as $sql) {
            /* sql-identifier: the constant above holds only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.recent_change_cursors: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('runtime.recent_change_cursors created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
