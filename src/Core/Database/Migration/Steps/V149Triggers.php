<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * Adds `triggers` and `trigger_task_presets`, which hold the stored webhooks.
 *
 * An existing install starts with no trigger. Its webhook URLs name the retired
 * `/api/v1/hooks` routes, which answer 410 and say to create a trigger.
 */
final class V149Triggers implements MigrationStep
{
    /** @var list<string> The tables as this step made them, under the names they had then. */
    private const array TABLES = [
        'CREATE TABLE IF NOT EXISTS triggers (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT    NOT NULL,
            source     TEXT    NOT NULL,
            task_key   TEXT    NOT NULL,
            token_id   INTEGER,
            is_enabled INTEGER NOT NULL DEFAULT 1 CHECK (is_enabled IN (0, 1)),
            created_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            connection_key TEXT,
            FOREIGN KEY (token_id) REFERENCES api_tokens(id) ON DELETE SET NULL
        )',
        'CREATE UNIQUE INDEX IF NOT EXISTS idx_triggers_name ON triggers(name COLLATE NOCASE)',
        'CREATE TABLE IF NOT EXISTS trigger_task_presets (
            trigger_id INTEGER NOT NULL,
            position   INTEGER NOT NULL,
            preset_id  INTEGER NOT NULL,
            PRIMARY KEY (trigger_id, position),
            UNIQUE (trigger_id, preset_id),
            FOREIGN KEY (trigger_id) REFERENCES triggers(id) ON DELETE CASCADE,
            FOREIGN KEY (preset_id) REFERENCES task_presets(id) ON DELETE RESTRICT
        )',
    ];

    public function targetVersion(): int
    {
        return 149;
    }

    public function describe(): string
    {
        return 'Adding the triggers that start tasks from other apps';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::TABLES as $sql) {
            /* sql-identifier: the constant above holds only literal DDL */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create the trigger tables: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Trigger tables are present.')->withCategory(LogCategory::forClass(self::class));
    }
}
