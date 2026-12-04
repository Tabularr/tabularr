<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v157 to v158: a task preset name is unique within its task, ignoring case, rather than across
 * every task. Names unique across every task are unique per task, so no row changes. The names
 * V148 suffixed stay. See docs/TASK_ENGINE.md "Task presets".
 */
final class V158TaskPresetNamesPerTask implements MigrationStep
{
    private const string INDEX_SQL = 'CREATE UNIQUE INDEX IF NOT EXISTS idx_task_presets_task_name ON task_presets(task_key, preset_name COLLATE NOCASE)';

    public function targetVersion(): int
    {
        return 158;
    }

    public function describe(): string
    {
        return 'Making task preset names unique per task';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $ok = $db->exec('DROP INDEX IF EXISTS idx_task_presets_name') !== false
            && $db->exec(self::INDEX_SQL) !== false;
        if (!$ok) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not make task preset names unique per task: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info('Task preset names are unique per task.', LogCategory::forClass(self::class));

        return Result::success('Task preset names are unique per task.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
