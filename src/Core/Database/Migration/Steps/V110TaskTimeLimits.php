<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * Rewrites stored task limits across launch options and run settings.
 * Scan rows drop the old limit so the new unlimited default applies.
 */
final class V110TaskTimeLimits implements MigrationStep
{
    public function targetVersion(): int
    {
        return 110;
    }

    public function describe(): string
    {
        return 'Replacing task timeouts with file and run time limits';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin time limit migration: ' . $db->lastErrorMsg());
        }
        $error = $this->rewrite($db, $logger);
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not migrate task time limits: ' . $error);
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit time limit migration: ' . $error);
        }
        return Result::success('Task time limits migrated.');
    }

    /** Returns the database error, or null after every stored key is rewritten. */
    private function rewrite(SqliteConnection $db, LoggerInterface $logger): ?string
    {
        $error = $this->execute(
            $db,
            $logger,
            'UPDATE OR REPLACE app_settings SET setting_key = :new WHERE setting_key = :old',
            [':new' => 'tasks.default_file_time_limit_seconds', ':old' => 'tasks.default_timeout_seconds'],
        );
        if ($error !== null) {
            return $error;
        }
        foreach ([
            'task_presets' => 'options_json',
            'jobs' => 'options_json',
            'job_settings' => 'settings_json',
            'job_preset_snapshots' => 'options_json',
            'schedules' => 'options_json',
        ] as $table => $column) {
            $name = SqlIdentifier::quote($table);
            $json = SqlIdentifier::quote($column);
            $task = SqlFragment::raw($table === 'job_settings'
                ? '(SELECT task_id FROM jobs WHERE jobs.id = job_settings.job_id)'
                : 'task_id');
            $sql = "UPDATE {$name} SET {$json} = json_remove(CASE
                WHEN json_type({$json}, :old) IS NULL THEN {$json}
                WHEN {$task->sql} IN (:scan, :update, :deep, :servarr, :absolute, :plex, :jellyfin, :emby) THEN {$json}
                WHEN substr({$task->sql}, 1, 7) = 'system-' THEN
                    CASE WHEN json_type({$json}, :run) IS NOT NULL THEN {$json}
                         ELSE json_set({$json}, :run, json_extract({$json}, :old)) END
                ELSE CASE WHEN json_type({$json}, :file) IS NOT NULL THEN {$json}
                          ELSE json_set({$json}, :file, json_extract({$json}, :old)) END
                END, :old, :integrity)
                WHERE json_valid({$json}) AND
                    (json_type({$json}, :old) IS NOT NULL OR json_type({$json}, :integrity) IS NOT NULL)";
            $error = $this->execute($db, $logger, $sql, [
                ':old' => '$.timeout_seconds', ':run' => '$.run_time_limit_seconds',
                ':file' => '$.file_time_limit_seconds', ':integrity' => '$.integrity_timeout_seconds',
                ':scan' => 'system-library-scan', ':update' => 'system-scan-and-update',
                ':deep' => 'system-deep-scan-and-update', ':servarr' => 'system-force-servarr',
                ':absolute' => 'system-force-absolute-numbers', ':plex' => 'system-force-plex',
                ':jellyfin' => 'system-force-jellyfin', ':emby' => 'system-force-emby',
            ]);
            if ($error !== null) {
                return $error;
            }
        }
        return null;
    }

    /** @param array<string, string> $bindings */
    private function execute(SqliteConnection $db, LoggerInterface $logger, string $sql, array $bindings): ?string
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            $logger->error('Could not prepare time limit migration: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return $db->lastErrorMsg();
        }
        foreach ($bindings as $key => $value) {
            $statement->bindValue($key, $value, SQLITE3_TEXT);
        }
        $result = $statement->execute();
        $error = $result === false ? $db->lastErrorMsg() : null;
        if ($result !== false) {
            $result->finalize();
        }
        $statement->close();
        return $error;
    }
}
