<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;

/**
 * The view `stored_runs`, which a test inserts a run into with its list of files and its plan in one
 * row, as `INSERT INTO stored_runs (id, task_key, target_paths_json, plan_json) VALUES (…)`.
 *
 * The run goes to `jobs` with the marks the launch gives it, and the list, the plan, and the option
 * `watched_files` go to `job_inputs`, and the entries of the plan to `job_plan_entries`, as a launch stores
 * them, so a plan read whole is the plan the insert gave. A column the insert leaves out takes the default `jobs` gives it. The view belongs to
 * the connection, and `last_insert_rowid()` does not see an insert through it, so a test names the id.
 */
final class StoredRuns
{
    public static function open(SqliteConnection $db): void
    {
        $db->exec(CurrentSchema::JOB_INPUTS);
        foreach (CurrentSchema::JOB_PLAN_ENTRIES as $sql) {
            $db->exec($sql);
        }
        $columns = $db->query('PRAGMA table_info(jobs)');
        \assert($columns !== false);
        $names = [];
        $values = [];
        while (is_array($row = $columns->fetchArray(SQLITE3_ASSOC))) {
            $name = RowCast::string($row['name'] ?? null);
            $default = $row['dflt_value'] ?? null;
            $names[] = $name;
            $values[] = match ($name) {
                'target_count' => "CASE WHEN COALESCE(NEW.target_paths_json, '[]') = '[]' THEN 0 WHEN json_valid(NEW.target_paths_json) THEN json_array_length(NEW.target_paths_json) ELSE 1 END",
                'has_plan'     => 'NEW.plan_json IS NOT NULL',
                'options_json' => "CASE WHEN json_valid(NEW.options_json) THEN json_remove(NEW.options_json, '$.watched_files') ELSE COALESCE(NEW.options_json, '{}') END",
                default        => $default === null ? 'NEW.' . $name : 'COALESCE(NEW.' . $name . ', ' . RowCast::string($default) . ')',
            };
        }
        $columns->finalize();
        $watched = in_array('options_json', $names, true) ? "CASE WHEN json_valid(NEW.options_json) THEN NEW.options_json -> '$.watched_files' END" : 'NULL';
        $made = $db->exec('CREATE TEMP VIEW IF NOT EXISTS stored_runs AS SELECT j.*, i.target_paths_json, i.watched_files_json, i.plan_json FROM main.jobs j LEFT JOIN main.job_inputs i ON i.job_id = j.id')
            && $db->exec('CREATE TEMP TRIGGER IF NOT EXISTS stored_runs_insert INSTEAD OF INSERT ON stored_runs BEGIN
                INSERT INTO jobs (' . implode(', ', $names) . ') VALUES (' . implode(', ', $values) . ");
                INSERT OR REPLACE INTO job_inputs (job_id, target_paths_json, watched_files_json, plan_json)
                SELECT * FROM (SELECT COALESCE(NEW.id, last_insert_rowid()) AS job_id, NULLIF(NEW.target_paths_json, '[]') AS targets, " . $watched . " AS watched, NEW.plan_json AS plan)
                 WHERE COALESCE(targets, watched, plan) IS NOT NULL;
                INSERT INTO job_plan_entries (job_id, seq, path_key, to_folder_key, entry_json)
                SELECT COALESCE(NEW.id, last_insert_rowid()), e.key, COALESCE(json_extract(e.value, '$.path'), ''), NULL, e.value
                  FROM json_each(CASE WHEN json_valid(NEW.plan_json) AND json_type(NEW.plan_json, '$.entries') = 'array' THEN NEW.plan_json ELSE '{}' END, '$.entries') AS e;
                UPDATE job_inputs SET plan_json = json_remove(plan_json, '$.entries')
                 WHERE job_id = COALESCE(NEW.id, last_insert_rowid()) AND json_valid(plan_json) AND json_array_length(plan_json, '$.entries') > 0;
              END");
        \assert($made, $db->lastErrorMsg());
    }

    /** Gives a stored run a list of files, as the JSON text of the column. */
    public static function giveTargets(SqliteConnection|\SQLite3 $db, int $jobId, string $targetPathsJson): void
    {
        $db->exec(CurrentSchema::JOB_INPUTS);
        $json = \SQLite3::escapeString($targetPathsJson);
        $given = $db->exec("INSERT INTO job_inputs (job_id, target_paths_json) VALUES ({$jobId}, '{$json}') ON CONFLICT(job_id) DO UPDATE SET target_paths_json = excluded.target_paths_json")
            && $db->exec("UPDATE jobs SET target_count = json_array_length('{$json}') WHERE id = {$jobId}");
        \assert($given, $db->lastErrorMsg());
    }
}
