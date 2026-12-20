<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v349 to v350: the folders waiting scans owe move out of the queued scan jobs into
 * `scan_owed_folders`, and the merge debts of `scan_owed_merges` into the ledger `scan_owed_work_items`.
 *
 * A queued scan that another launch could join held its folders in `target_paths_json`, and a
 * running scan took the folders it walked out of that list. Each such job now holds none: every
 * folder it named becomes a row that names the job, its trigger source the row's source, and the
 * job is marked as one whose folders wait in the table. The jobs that keep their folders are the
 * same ones no launch joined before: a schedule's run, a retry, a Run for Real, a run with a plan,
 * and a scan of every library. A job is a scan when its options record `scan_gates`, which every
 * launch of a scan writes.
 *
 * Each row of `scan_owed_merges` becomes an `scan_owed_work_items` row of the reason `canonical-merge` whose
 * subject is the job, and the old table goes. RuntimeSteps\R121OwedWorkFromRuntime moves the owed
 * rows of runtime.db once the main schema is current.
 */
final class V350OwedWork implements MigrationStep
{
    public function targetVersion(): int
    {
        return 350;
    }

    public function describe(): string
    {
        return 'Moving the folders waiting scans owe and the scan\'s owed merges into their own tables';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::owedWorkStatements() as $sql) {
            /* sql-identifier: owedWorkStatements() returns only literal DDL */
            if (!$db->exec($sql)) {
                return Result::databaseFailure('Could not create the owed work tables: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        // An update that makes the jobs table anew makes it as it is now, where no job holds a folder.
        $statements = !$ddl->columnExists('jobs', 'target_paths_json') || !$ddl->columnExists('jobs', 'plan_json') ? [] : [
            // The jobs whose folders move, remembered for the three statements that follow.
            "CREATE TEMP TABLE v350_owed_jobs AS
                SELECT id FROM jobs
                 WHERE status = 'queued'
                   AND json_valid(options_json) AND json_type(options_json, '$.scan_gates') IS NOT NULL
                   AND schedule_id IS NULL AND COALESCE(origin, '') NOT IN ('schedule', 'schedule-manual', 'schedule-catchup')
                   AND retry_of_job_id IS NULL AND real_run_of_job_id IS NULL
                   AND COALESCE(plan_json, '') IN ('', '[]', '{}')
                   AND json_valid(target_paths_json) AND json_array_length(target_paths_json) > 0",
            "UPDATE scan_owed_sequences SET value = value + 1 WHERE name = 'scan_owed_folders'",
            "INSERT OR IGNORE INTO scan_owed_folders (job_id, folder, source, written_seq, written_at)
                SELECT j.id, p.value, CASE WHEN COALESCE(j.trigger_source, '') = '' THEN 'manual' ELSE j.trigger_source END,
                       (SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_folders'), COALESCE(j.updated_at, j.queued_at, CURRENT_TIMESTAMP)
                  FROM jobs j, json_each(j.target_paths_json) p
                 WHERE j.id IN (SELECT id FROM v350_owed_jobs) AND p.type = 'text' AND p.value <> ''",
            "UPDATE jobs SET target_paths_json = '[]', options_json = json_set(options_json, '$.owed_folders', json('true'))
              WHERE id IN (SELECT id FROM v350_owed_jobs)",
            'DROP TABLE v350_owed_jobs',
        ];
        if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'scan_owed_merges'") !== null) {
            $statements[] = "UPDATE scan_owed_sequences SET value = value + 1 WHERE name = 'scan_owed_work_items'";
            $statements[] = "INSERT OR IGNORE INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq)
                SELECT 'canonical-merge', '', job_id, '', owed_at, (SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_work_items') FROM scan_owed_merges";
            $statements[] = 'DROP TABLE scan_owed_merges';
        }
        foreach ($statements as $sql) {
            /* sql-identifier: every statement is a literal above */
            if (!$db->exec($sql)) {
                return Result::databaseFailure('Could not move the owed work into its tables: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The folders waiting scans owe and the scan\'s owed merges are in their own tables.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
