<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Moves every run's files into the narrow `job_file_list` and keeps a `job_files` row only
 * for a file with something to say, in one transaction.
 *
 * Each run's files are numbered in `id` order. A no-op file whose report is one sentence
 * keeps that sentence once per run in `job_file_reasons`. `job_files` is rebuilt with the
 * rows it keeps, under their ids, without `outcome` and `sort_name`, and its id sequence
 * carries on from where it was, so no id a log marker or a ledger names is handed out again.
 * A file a finished run never reached becomes skipped, and a canceled run says why.
 * docs/TASK_FILE_REPORTS.md "The run's file list" hold the rules.
 */
final class R31TaskFileList implements RuntimeMigrationStep
{
    /** The reason a canceled run gives a file it never reached. */
    private const string CANCELED_REASON = 'Not reached before the run was canceled';

    /** The JobFileState code of a v30 row under alias `jf`, the rule its `outcome` column stated. */
    private const string STATE = "(CASE
        WHEN lower(trim(jf.status)) IN ('failed', 'errored') THEN 5
        WHEN lower(trim(jf.status)) = 'skipped' THEN 4
        WHEN lower(trim(jf.status)) = 'queued' THEN 0
        WHEN lower(trim(jf.status)) IN ('processing', 'running', 'starting') THEN 1
        WHEN COALESCE(jf.effect, '') = 'staged' THEN 6
        WHEN (COALESCE(jf.effect, '') IN ('changed', 'would_change')
            OR COALESCE(jf.matched, 0) = 1
            OR (jf.effect IS NULL AND (COALESCE(jf.new_media_file_id, 0) > 0
                OR lower(trim(jf.status)) IN ('changed', 'found', 'matched')))) THEN 2
        ELSE 3 END)";

    /** Whether the report under alias `jf` is one sentence with no details and no code. */
    private const string SENTENCE_ONLY = "(json_valid(jf.report_json)
        AND json_type(jf.report_json, '$.summary') = 'text'
        AND trim(json_extract(jf.report_json, '$.summary')) <> ''
        AND COALESCE(json_array_length(jf.report_json, '$.details'), 0) = 0
        AND json_extract(jf.report_json, '$.code') IS NULL)";

    /** Every column the rebuilt `job_files` keeps, in its order. */
    private const string COLUMNS = 'id, job_id, media_file_id, file_path, new_media_file_id, output_media_file_ids_json,
        status, matched, effect, resolved_at, report_json, trash_files_json, data_group_id, data_json, raw_output, created_at';

    public function targetVersion(): int
    {
        return 31;
    }

    public function describe(): string
    {
        return 'Listing each run\'s files narrowly and keeping detail rows only for files with something to say';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A crash between the commit and the version stamp runs the step again over a
        // database it already moved, and that database has no sort_name left to move from.
        if (!$ddl->columnExists($main, 'job_files', 'sort_name')) {
            return Result::success('The task file list is already in place.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        // A runtime.db older than R16 gets its `job_files` from the current RuntimeSchema, which
        // no longer has the column this step copies, so it is added here for R38 to drop.
        if (!$ddl->addColumnIfMissing($main, 'job_files', 'trash_files_json', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.job_files.trash_files_json: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (!$main->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the task file list migration: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        // A main database with no run statuses, such as a bare test database, has no finished
        // run to sweep, so its unreached files stay as they were.
        $hasRuns = (int) $main->querySingle(
            "SELECT COUNT(*) FROM pragma_table_info('jobs', 'main') WHERE name = 'status'",
        ) === 1;

        foreach ($this->statements($hasRuns) as $label => $sql) {
            /* sql-identifier: statements() returns literal DDL and DML built from this class's constants */
            if ($main->exec($sql)) {
                continue;
            }
            $message = $main->lastErrorMsg();
            $main->exec('ROLLBACK');

            return Result::databaseFailure(sprintf('Could not %s: %s', LogText::name($label), $message))
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (!$main->exec('COMMIT')) {
            $message = $main->lastErrorMsg();
            $main->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the task file list migration: ' . $message)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $logger->verbose('Task files moved to the narrow list.', LogCategory::forClass(self::class));

        return Result::success('Task file list built.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The step's statements in order, keyed by what each does for the failure message.
     *
     * @return array<string, string>
     */
    private function statements(bool $hasRuns): array
    {
        $keep = '(' . self::STATE . " IN (2, 5, 6)
            OR jf.effect IS NOT NULL
            OR jf.media_file_id = 0
            OR jf.raw_output IS NOT NULL
            OR COALESCE(jf.trash_files_json, '') NOT IN ('', '[]')
            OR jf.data_json IS NOT NULL
            OR jf.data_group_id IS NOT NULL
            OR COALESCE(jf.matched, 0) = 1
            OR COALESCE(jf.new_media_file_id, 0) > 0
            OR jf.output_media_file_ids_json IS NOT NULL
            OR (jf.report_json IS NOT NULL AND NOT " . self::SENTENCE_ONLY . '))';
        $reason = '(' . self::STATE . ' IN (3, 4) AND ' . self::SENTENCE_ONLY . ')';
        $terminal = "('completed', 'completed_with_errors', 'failed', 'canceled')";

        $move = [
            'create the task file list' => 'CREATE TABLE IF NOT EXISTS "runtime"."job_file_list" (
                job_id        INTEGER NOT NULL,
                seq           INTEGER NOT NULL,
                media_file_id INTEGER NOT NULL,
                state         INTEGER NOT NULL DEFAULT 0,
                reason_id     INTEGER,
                job_file_id   INTEGER,
                PRIMARY KEY (job_id, seq)
            ) WITHOUT ROWID',
            'create the task file reasons' => 'CREATE TABLE IF NOT EXISTS "runtime"."job_file_reasons" (
                job_id    INTEGER NOT NULL,
                reason_id INTEGER NOT NULL,
                summary   TEXT    NOT NULL,
                PRIMARY KEY (job_id, reason_id)
            ) WITHOUT ROWID',
            'store each run\'s reasons' => 'INSERT INTO "runtime"."job_file_reasons" (job_id, reason_id, summary)
                SELECT job_id, ROW_NUMBER() OVER (PARTITION BY job_id ORDER BY first_id), summary
                FROM (
                    SELECT jf.job_id, json_extract(jf.report_json, \'$.summary\') AS summary, MIN(jf.id) AS first_id
                    FROM "runtime"."job_files" jf
                    WHERE ' . $reason . '
                    GROUP BY jf.job_id, summary
                )',
            'index the task file reasons' => 'CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_file_reasons_summary
                ON job_file_reasons(job_id, summary)',
            'list each run\'s files' => 'INSERT INTO "runtime"."job_file_list" (job_id, seq, media_file_id, state, reason_id, job_file_id)
                SELECT jf.job_id,
                       ROW_NUMBER() OVER (PARTITION BY jf.job_id ORDER BY jf.id),
                       jf.media_file_id,
                       ' . self::STATE . ',
                       CASE WHEN ' . $reason . ' THEN (
                           SELECT r.reason_id FROM "runtime"."job_file_reasons" r
                           WHERE r.job_id = jf.job_id AND r.summary = json_extract(jf.report_json, \'$.summary\')
                       ) END,
                       CASE WHEN ' . $keep . ' THEN jf.id END
                FROM "runtime"."job_files" jf',
            'create the kept task file rows' => 'CREATE TABLE "runtime"."job_files_r31" (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id            INTEGER NOT NULL,
                media_file_id     INTEGER NOT NULL,
                file_path         TEXT,
                new_media_file_id INTEGER,
                output_media_file_ids_json TEXT,
                status            TEXT    NOT NULL DEFAULT \'queued\',
                matched           INTEGER,
                effect            TEXT,
                resolved_at       TEXT,
                report_json       TEXT,
                trash_files_json  TEXT,
                data_group_id     INTEGER,
                data_json         TEXT,
                raw_output        TEXT,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            // A no-op's one-sentence report is now a reason, so a kept no-op row drops it.
            'copy the kept task file rows' => 'INSERT INTO "runtime"."job_files_r31" (' . self::COLUMNS . ')
                SELECT jf.id, jf.job_id, jf.media_file_id, jf.file_path, jf.new_media_file_id, jf.output_media_file_ids_json,
                       jf.status, jf.matched, jf.effect, jf.resolved_at,
                       CASE WHEN ' . $reason . ' THEN NULL ELSE jf.report_json END,
                       jf.trash_files_json, jf.data_group_id, jf.data_json, jf.raw_output, jf.created_at
                FROM "runtime"."job_files" jf
                WHERE ' . $keep,
            'remember the task file ID sequence' => 'CREATE TEMP TABLE r31_sequence AS
                SELECT seq FROM "runtime"."sqlite_sequence" WHERE name = \'job_files\'',
            'drop the wide task file rows' => 'DROP TABLE "runtime"."job_files"',
            'rename the kept task file rows' => 'ALTER TABLE "runtime"."job_files_r31" RENAME TO "job_files"',
            'carry the task file ID sequence' => 'UPDATE "runtime"."sqlite_sequence"
                SET seq = MAX(seq, COALESCE((SELECT seq FROM temp.r31_sequence), 0))
                WHERE name = \'job_files\'',
            'forget the task file ID sequence' => 'DROP TABLE temp.r31_sequence',
            'index the kept task file rows' => 'CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_files_job_media
                ON job_files(job_id, media_file_id) WHERE media_file_id > 0',
            'index the kept task file paths' => 'CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_files_job_path
                ON job_files(job_id, file_path) WHERE media_file_id = 0 AND file_path IS NOT NULL',
            'index the kept task file runs' => 'CREATE INDEX IF NOT EXISTS runtime.idx_job_files_job ON job_files(job_id)',
            'index the kept task file media' => 'CREATE INDEX IF NOT EXISTS runtime.idx_job_files_media ON job_files(media_file_id)',
            'index the kept task file groups' => 'CREATE INDEX IF NOT EXISTS runtime.idx_job_files_group
                ON job_files(job_id, data_group_id) WHERE data_group_id IS NOT NULL',
            'index the task file list by file' => 'CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_file_list_media
                ON job_file_list(media_file_id, job_id) WHERE media_file_id > 0',
            'index the task file list by state' => 'CREATE INDEX IF NOT EXISTS runtime.idx_job_file_list_state
                ON job_file_list(job_id, state, seq)',
            'index the task file list by path' => 'CREATE INDEX IF NOT EXISTS runtime.idx_job_file_list_path
                ON job_file_list(job_id, job_file_id) WHERE media_file_id = 0',
        ];
        if (!$hasRuns) {
            return $move;
        }

        return $move + [
            'give canceled runs their reason' => 'INSERT OR IGNORE INTO "runtime"."job_file_reasons" (job_id, reason_id, summary)
                SELECT l.job_id,
                       COALESCE((SELECT MAX(r.reason_id) FROM "runtime"."job_file_reasons" r WHERE r.job_id = l.job_id), 0) + 1,
                       \'' . self::CANCELED_REASON . '\'
                FROM (SELECT DISTINCT job_id FROM "runtime"."job_file_list" WHERE state IN (0, 1)) l
                JOIN main.jobs j ON j.id = l.job_id AND j.status = \'canceled\'',
            'mark the unreached kept rows skipped' => 'UPDATE "runtime"."job_files" SET status = \'skipped\'
                WHERE id IN (
                    SELECT l.job_file_id FROM "runtime"."job_file_list" l
                    JOIN main.jobs j ON j.id = l.job_id AND j.status IN ' . $terminal . '
                    WHERE l.state IN (0, 1) AND l.job_file_id IS NOT NULL
                )',
            'skip the files finished runs never reached' => 'UPDATE "runtime"."job_file_list"
                SET state = 4,
                    reason_id = (
                        SELECT r.reason_id FROM "runtime"."job_file_reasons" r
                        JOIN main.jobs j ON j.id = r.job_id AND j.status = \'canceled\'
                        WHERE r.job_id = job_file_list.job_id AND r.summary = \'' . self::CANCELED_REASON . '\'
                    )
                WHERE state IN (0, 1)
                  AND job_id IN (SELECT id FROM main.jobs WHERE status IN ' . $terminal . ')',
        ];
    }
}
