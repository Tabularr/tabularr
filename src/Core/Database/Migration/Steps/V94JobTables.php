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
use App\Core\Utils\CountFormatter;

/**
 * v93 to v94: the job and task tables gain their foreign keys and take the schema naming
 * standard, and `job_settings` moves into this database.
 *
 * A reference that history outlives is set to NULL when its row goes: an event, a processed
 * marker, a job's schedule, a schedule's last job and a snapshot's source preset. A path lock
 * and a job's settings go with their job. A staged output keeps its job, because Accept reads
 * the options that run recorded. An event and a marker name their file with no delete
 * action, because the library purge removes them first. SQLite cannot add a foreign key in
 * place, so each table is rebuilt in one `BEGIN IMMEDIATE` transaction with foreign keys off,
 * keeping every id, each AUTOINCREMENT sequence and each carried index's `sqlite_stat1` row.
 *
 * A row whose job or schedule is already gone copies with that reference NULL. A path lock or
 * snapshot of a deleted job is dropped, and so is an event or marker of a deleted file. A
 * staged output whose job was deleted is dropped with a warning, and the temp sweepers remove
 * its files, as they do any output temp no staged row holds. R18 copies
 * `runtime.job_settings` into the table created here. See
 * docs/DATABASE.md "Schema and migrations".
 */
final class V94JobTables implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The columns of the index named by `s.idx`, in key order, as a JSON array. */
    private const string INDEX_COLUMNS_SQL = '(SELECT json_group_array(c.name) FROM (SELECT name FROM pragma_index_info(s.idx) ORDER BY seqno) c)';

    /** A job id copied only while its job exists. */
    private const string LIVE_JOB = 'CASE WHEN EXISTS (SELECT 1 FROM jobs p WHERE p.id = old.job_id) THEN old.job_id END';

    /** The condition a row naming one file needs to be copied: the file still exists. */
    private const string LIVE_FILE = 'EXISTS (SELECT 1 FROM media_files p WHERE p.id = old.media_file_id)';

    /**
     * Per old table, its new name, its DDL under the `_v94` staging name, its columns as new
     * name to the old expression, the condition a row needs to be copied, and its indexes.
     *
     * @var array<string, array{table: string, ddl: string, columns: array<string, string>, where: string, indexes: list<string>}>
     */
    private const array TABLES = [
        'jobs' => [
            'table' => 'jobs',
            'ddl' => "CREATE TABLE jobs_v94 (
                id                   INTEGER PRIMARY KEY AUTOINCREMENT,
                task_id              TEXT    NOT NULL,
                status               TEXT    NOT NULL DEFAULT 'queued',
                percent              INTEGER NOT NULL DEFAULT 0,
                target_paths_json    TEXT,
                trigger_source       TEXT    NOT NULL DEFAULT 'manual',
                schedule_id          INTEGER,
                writer_handover      INTEGER NOT NULL DEFAULT 0,
                not_before           TEXT,
                latest_log_line      TEXT,
                progress_stages_json TEXT,
                error_message        TEXT,
                scope_file_count     INTEGER NOT NULL DEFAULT 0,
                result_total         INTEGER NOT NULL DEFAULT 0,
                result_evaluated     INTEGER NOT NULL DEFAULT 0,
                result_failed        INTEGER NOT NULL DEFAULT 0,
                result_skipped       INTEGER NOT NULL DEFAULT 0,
                result_changed       INTEGER NOT NULL DEFAULT 0,
                result_matched       INTEGER NOT NULL DEFAULT 0,
                result_would_change  INTEGER NOT NULL DEFAULT 0,
                options_json         TEXT    NOT NULL DEFAULT '{}',
                plan_json            TEXT,
                result_columns_json  TEXT,
                worker_pid           INTEGER,
                cancel_requested_at  TEXT,
                canceled_at          TEXT,
                queued_at            TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                started_at           TEXT,
                finished_at          TEXT,
                created_at           TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at           TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE SET NULL
            )",
            'columns' => [
                'id' => 'old.id', 'task_id' => 'old.task_id', 'status' => 'old.status', 'percent' => 'old.percent',
                'target_paths_json' => 'old.target_paths_json', 'trigger_source' => 'old.trigger_source',
                'schedule_id' => 'CASE WHEN EXISTS (SELECT 1 FROM schedules p WHERE p.id = old.schedule_id) THEN old.schedule_id END',
                'writer_handover' => 'old.writer_handover', 'not_before' => 'old.not_before',
                'latest_log_line' => 'old.latest_log_line', 'progress_stages_json' => 'old.progress_stages',
                'error_message' => 'old.error_message', 'scope_file_count' => 'old.scope_file_count',
                'result_total' => 'old.result_total', 'result_evaluated' => 'old.result_evaluated',
                'result_failed' => 'old.result_failed', 'result_skipped' => 'old.result_skipped',
                'result_changed' => 'old.result_changed', 'result_matched' => 'old.result_matched',
                'result_would_change' => 'old.result_would_change', 'options_json' => 'old.options_json',
                'plan_json' => 'old.plan_json', 'result_columns_json' => 'old.result_columns_json',
                'worker_pid' => 'old.worker_pid', 'cancel_requested_at' => 'old.cancel_requested_at',
                'canceled_at' => 'old.canceled_at', 'queued_at' => 'old.queued_at', 'started_at' => 'old.started_at',
                'finished_at' => 'old.finished_at', 'created_at' => 'old.created_at', 'updated_at' => 'old.updated_at',
            ],
            'where' => '1',
            'indexes' => [
                'CREATE INDEX idx_jobs_status  ON jobs(status, queued_at)',
                'CREATE INDEX idx_jobs_trigger ON jobs(trigger_source, queued_at)',
            ],
        ],
        'schedules' => [
            'table' => 'schedules',
            'ddl' => "CREATE TABLE schedules_v94 (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                schedule_name     TEXT    NOT NULL,
                kind              TEXT    NOT NULL DEFAULT 'user',
                system_key        TEXT    UNIQUE,
                task_id           TEXT    NOT NULL,
                options_json      TEXT    NOT NULL DEFAULT '{}',
                target_paths_json TEXT    NOT NULL DEFAULT '[]',
                interval_value    INTEGER NOT NULL DEFAULT 1,
                interval_unit     TEXT    NOT NULL DEFAULT 'days',
                anchor_time       TEXT,
                enabled           INTEGER NOT NULL DEFAULT 1,
                next_due_at       TEXT    NOT NULL,
                last_run_at       TEXT,
                last_job_id       INTEGER,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (last_job_id) REFERENCES jobs(id) ON DELETE SET NULL
            )",
            'columns' => [
                'id' => 'old.id', 'schedule_name' => 'old.schedule_name', 'kind' => 'old.kind',
                'system_key' => 'old.system_key', 'task_id' => 'old.task_id', 'options_json' => 'old.options_json',
                'target_paths_json' => 'old.target_paths_json', 'interval_value' => 'old.interval_value',
                'interval_unit' => 'old.interval_unit', 'anchor_time' => 'old.anchor_time', 'enabled' => 'old.enabled',
                'next_due_at' => 'old.next_due_at', 'last_run_at' => 'old.last_run_at',
                'last_job_id' => 'CASE WHEN EXISTS (SELECT 1 FROM jobs p WHERE p.id = old.last_job_id) THEN old.last_job_id END',
                'created_at' => 'old.created_at', 'updated_at' => 'old.updated_at',
            ],
            'where' => '1',
            'indexes' => [
                'CREATE INDEX idx_schedules_enabled_due ON schedules(enabled, next_due_at)',
            ],
        ],
        'job_preset_snapshots' => [
            'table' => 'job_preset_snapshots',
            'ddl' => 'CREATE TABLE job_preset_snapshots_v94 (
                job_id           INTEGER NOT NULL,
                position         INTEGER NOT NULL,
                source_preset_id INTEGER,
                preset_name      TEXT NOT NULL,
                task_id          TEXT NOT NULL,
                options_json     TEXT NOT NULL,
                created_at       TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (job_id, position),
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
                FOREIGN KEY (source_preset_id) REFERENCES task_presets(id) ON DELETE SET NULL
            )',
            'columns' => [
                'job_id' => 'old.job_id', 'position' => 'old.position',
                'source_preset_id' => 'CASE WHEN EXISTS (SELECT 1 FROM task_presets p WHERE p.id = old.source_preset_id) THEN old.source_preset_id END',
                'preset_name' => 'old.preset_name', 'task_id' => 'old.task_id', 'options_json' => 'old.options_json',
                'created_at' => 'old.created_at',
            ],
            'where' => 'EXISTS (SELECT 1 FROM jobs p WHERE p.id = old.job_id)',
            'indexes' => [
                'CREATE INDEX idx_job_preset_snapshots_source ON job_preset_snapshots(source_preset_id, job_id)',
            ],
        ],
        'job_path_locks' => [
            'table' => 'job_path_locks',
            'ddl' => 'CREATE TABLE job_path_locks_v94 (
                path        TEXT    NOT NULL PRIMARY KEY,
                job_id      INTEGER NOT NULL,
                worker_pid  INTEGER NOT NULL DEFAULT 0,
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
            )',
            'columns' => [
                'path' => 'old.path', 'job_id' => 'old.job_id', 'worker_pid' => 'old.worker_pid',
                'created_at' => 'old.created_at',
            ],
            'where' => 'EXISTS (SELECT 1 FROM jobs p WHERE p.id = old.job_id)',
            'indexes' => [
                'CREATE INDEX idx_job_path_locks_job ON job_path_locks(job_id)',
            ],
        ],
        'media_file_events' => [
            'table' => 'media_file_events',
            'ddl' => 'CREATE TABLE media_file_events_v94 (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id     INTEGER NOT NULL,
                new_media_file_id INTEGER,
                job_id            INTEGER,
                task_id           TEXT,
                kind              TEXT    NOT NULL,
                details_json      TEXT,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id),
                FOREIGN KEY (new_media_file_id) REFERENCES media_files(id)
            )',
            'columns' => [
                'id' => 'old.id', 'media_file_id' => 'old.media_file_id',
                'new_media_file_id' => 'CASE WHEN EXISTS (SELECT 1 FROM media_files p WHERE p.id = old.new_media_file_id) THEN old.new_media_file_id END',
                'job_id' => self::LIVE_JOB, 'task_id' => 'old.task_id', 'kind' => 'old.event_type',
                'details_json' => 'old.details_json', 'created_at' => 'old.created_at',
            ],
            'where' => self::LIVE_FILE,
            'indexes' => [
                'CREATE INDEX idx_media_file_events_file     ON media_file_events(media_file_id)',
                'CREATE INDEX idx_media_file_events_new_file ON media_file_events(new_media_file_id)',
                'CREATE INDEX idx_media_file_events_job      ON media_file_events(job_id)',
            ],
        ],
        'task_file_processed' => [
            'table' => 'task_processed_files',
            'ddl' => 'CREATE TABLE task_processed_files_v94 (
                task_id       TEXT    NOT NULL,
                media_file_id INTEGER NOT NULL,
                status        TEXT    NOT NULL,
                job_id        INTEGER,
                updated_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (task_id, media_file_id),
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id)
            )',
            'columns' => [
                'task_id' => 'old.task_id', 'media_file_id' => 'old.media_file_id', 'status' => 'old.status',
                'job_id' => self::LIVE_JOB, 'updated_at' => 'old.updated_at',
            ],
            'where' => self::LIVE_FILE,
            'indexes' => [
                'CREATE INDEX idx_task_processed_files_file ON task_processed_files(media_file_id)',
                'CREATE INDEX idx_task_processed_files_job  ON task_processed_files(job_id)',
            ],
        ],
        'staged_outputs' => [
            'table' => 'staged_outputs',
            'ddl' => 'CREATE TABLE staged_outputs_v94 (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id        INTEGER NOT NULL,
                task_id       TEXT    NOT NULL,
                media_file_id INTEGER NOT NULL,
                source_path   TEXT    NOT NULL,
                source_size   INTEGER NOT NULL,
                source_mtime  INTEGER NOT NULL,
                outputs_json  TEXT    NOT NULL,
                report_json   TEXT,
                bytes         INTEGER NOT NULL DEFAULT 0,
                staged_at     TEXT    NOT NULL,
                review_reason TEXT,
                UNIQUE (task_id, media_file_id),
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT
            )',
            'columns' => [
                'id' => 'old.id', 'job_id' => 'old.job_id', 'task_id' => 'old.task_id',
                'media_file_id' => 'old.media_file_id', 'source_path' => 'old.source_path',
                'source_size' => 'old.source_size', 'source_mtime' => 'old.source_mtime',
                'outputs_json' => 'old.outputs_json', 'report_json' => 'old.report_json', 'bytes' => 'old.bytes',
                'staged_at' => 'old.staged_at', 'review_reason' => 'old.review_reason',
            ],
            'where' => 'EXISTS (SELECT 1 FROM jobs p WHERE p.id = old.job_id)',
            'indexes' => [
                'CREATE INDEX idx_staged_outputs_job ON staged_outputs(job_id)',
            ],
        ],
    ];

    /** The option values a run took from a default, one row per job. R18 fills it. */
    private const string JOB_SETTINGS_DDL = 'CREATE TABLE IF NOT EXISTS job_settings (
                job_id        INTEGER PRIMARY KEY,
                settings_json TEXT    NOT NULL,
                created_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
            )';

    public function targetVersion(): int
    {
        return 94;
    }

    public function describe(): string
    {
        return 'Adding foreign keys to the job and task tables, renaming their nonstandard names, and adding job_settings';
    }

    /**
     * Foreign keys are off for the rebuild, because dropping `jobs` with them on deletes every
     * snapshot that cascades from it.
     *
     * @return Result<null>
     */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $foreignKeys = $db->querySingle('PRAGMA foreign_keys') === 1;
        if ($foreignKeys && $db->exec('PRAGMA foreign_keys = OFF') === false) {
            return Result::databaseFailure('Could not turn foreign keys off: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        try {
            return $this->applyInTransaction($db, $ddl, $logger);
        } finally {
            if ($foreignKeys) {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /** @return Result<null> */
    private function applyInTransaction(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // task_processed_files exists only once this step has committed, because every table
        // is rebuilt in the one transaction below.
        if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'task_processed_files'") === 1) {
            return Result::success('Job tables already rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $applied = $this->applySteps($db, $logger);
        if ($applied->isFailure()) {
            $db->exec('ROLLBACK');
            return $applied;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Job tables rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function applySteps(SqliteConnection $db, LoggerInterface $logger): Result
    {
        $statistics = $this->readStatistics($db);
        if ($statistics->isFailure()) {
            return $statistics;
        }

        $strandedStagedOutputs = $db->querySingle('SELECT COUNT(*) FROM staged_outputs old WHERE NOT (' . self::TABLES['staged_outputs']['where'] . ')');
        if (!is_int($strandedStagedOutputs)) {
            return Result::databaseFailure('Could not count the staged outputs without a job: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $summary = [];
        foreach (self::TABLES as $oldTable => $spec) {
            $rebuilt = $this->rebuild($db, $oldTable, $spec);
            if ($rebuilt->isFailure()) {
                return $rebuilt;
            }
            $summary[] = $rebuilt->getValue();
        }

        if ($db->exec(self::JOB_SETTINGS_DDL) === false) {
            return Result::databaseFailure('Could not create job_settings: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $restored = $this->restoreStatistics($db, $statistics->getValue());
        if ($restored->isFailure()) {
            return $restored;
        }

        foreach ([...array_column(self::TABLES, 'table'), 'job_settings'] as $table) {
            $violation = $db->querySingle('SELECT COUNT(*) FROM pragma_foreign_key_check(\'' . $table . '\')');
            if ($violation !== 0) {
                return Result::databaseFailure(sprintf('The rebuilt %s holds a reference to a missing row.', $table))->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        if ($strandedStagedOutputs > 0) {
            $logger->warning(sprintf(
                'Dropped %s whose job had been deleted. Run the task again to stage them anew.',
                CountFormatter::withNoun($strandedStagedOutputs, 'staged output', 'staged outputs'),
            ), LogCategory::forClass(self::CATEGORY));
        }
        $logger->info('Rebuilt the job tables: ' . implode(', ', $summary) . '.', LogCategory::forClass(self::CATEGORY));

        return Result::success('Job tables rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Rebuilds one table under its new name and returns its row counts, as `table before to
     * after`.
     *
     * @param array{table: string, ddl: string, columns: array<string, string>, where: string, indexes: list<string>} $spec
     * @return Result<string>
     */
    private function rebuild(SqliteConnection $db, string $oldTable, array $spec): Result
    {
        $table = $spec['table'];
        $staging = $table . '_v94';
        $before = $db->querySingle('SELECT COUNT(*) FROM ' . $oldTable);
        if (!is_int($before)) {
            return Result::databaseFailure('Could not count ' . $oldTable . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $sequence = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = '" . $oldTable . "'");

        if ($db->exec($spec['ddl']) === false) {
            return Result::databaseFailure('Could not create ' . $staging . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $copy = '/* plan-audit-allow */ INSERT INTO ' . $staging . ' (' . implode(', ', array_keys($spec['columns'])) . ')'
            . ' SELECT ' . implode(', ', $spec['columns']) . ' FROM ' . $oldTable . ' old WHERE ' . $spec['where'];
        if ($db->exec($copy) === false) {
            return Result::databaseFailure('Could not copy ' . $oldTable . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $after = $db->querySingle('SELECT COUNT(*) FROM ' . $staging);
        if (!is_int($after)) {
            return Result::databaseFailure('Could not count ' . $staging . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('DROP TABLE ' . $oldTable) === false
            || $db->exec('ALTER TABLE ' . $staging . ' RENAME TO ' . $table) === false
        ) {
            return Result::databaseFailure('Could not replace ' . $oldTable . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if (is_int($sequence)) {
            $carried = $db->exec(
                "INSERT INTO sqlite_sequence (name, seq) SELECT '" . $table . "', 0"
                . " WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = '" . $table . "')",
            ) && $db->exec(
                'UPDATE sqlite_sequence SET seq = MAX(seq, ' . $sequence . ") WHERE name = '" . $table . "'",
            );
            if (!$carried) {
                return Result::databaseFailure('Could not carry the sequence of ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        foreach ($spec['indexes'] as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not index ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::successWithString(sprintf('%s %d to %d', $table, $before, $after), 'Rebuilt ' . $table . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The `sqlite_stat1` rows of the rebuilt tables under the new table, index and column
     * names. `DROP TABLE` deletes a table's rows, and an index with no statistics can change
     * a plan until the weekly optimize runs ANALYZE again.
     *
     * @return Result<list<array{tbl: string, idx: string|null, stat: string, columns: list<string>}>>
     */
    private function readStatistics(SqliteConnection $db): Result
    {
        if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_stat1'") !== 1) {
            return Result::successWithArray([], 'No statistics table.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rows = $this->jsonRows($db, 'SELECT s.tbl AS tbl, s.idx AS idx, s.stat AS stat, ' . self::INDEX_COLUMNS_SQL . ' AS columns'
            . ' FROM sqlite_stat1 s WHERE s.tbl IN (' . $this->tableList(array_keys(self::TABLES)) . ')');
        if ($rows->isFailure()) {
            return $rows;
        }

        $statistics = [];
        foreach ($rows->getValue() as $row) {
            $oldTable = is_string($row['tbl'] ?? null) ? $row['tbl'] : '';
            $table = self::TABLES[$oldTable]['table'] ?? $oldTable;
            $renames = [];
            foreach (self::TABLES[$oldTable]['columns'] ?? [] as $column => $expression) {
                if (str_starts_with($expression, 'old.')) {
                    $renames[substr($expression, 4)] = $column;
                }
            }
            $columns = [];
            foreach ($this->decodeColumns($row['columns'] ?? null) as $column) {
                $columns[] = $renames[$column] ?? $column;
            }
            $index = is_string($row['idx'] ?? null) ? $row['idx'] : null;
            if ($index !== null && $table !== $oldTable) {
                $index = str_replace('_' . $oldTable . '_', '_' . $table . '_', $index);
            }
            $statistics[] = [
                'tbl'     => $table,
                'idx'     => $index,
                'stat'    => is_string($row['stat'] ?? null) ? $row['stat'] : '',
                'columns' => $columns,
            ];
        }

        return Result::successWithArray($statistics, 'Statistics read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Writes each row back when its index was rebuilt under the carried name on the same
     * columns, and skips a row whose index changed shape.
     *
     * @param list<array{tbl: string, idx: string|null, stat: string, columns: list<string>}> $statistics
     * @return Result<null>
     */
    private function restoreStatistics(SqliteConnection $db, array $statistics): Result
    {
        if ($statistics === []) {
            return Result::success('No statistics to carry.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $tables = $this->tableList(array_column(self::TABLES, 'table'));
        $indexes = $this->jsonRows($db, 'SELECT s.tbl_name AS tbl, s.name AS idx, NULL AS stat, ' . str_replace('s.idx', 's.name', self::INDEX_COLUMNS_SQL) . ' AS columns'
            . " FROM sqlite_master s WHERE s.type = 'index' AND s.tbl_name IN (" . $tables . ')');
        if ($indexes->isFailure()) {
            return $indexes;
        }
        $current = [];
        foreach ($indexes->getValue() as $row) {
            $current[(is_string($row['tbl'] ?? null) ? $row['tbl'] : '') . "\0" . (is_string($row['idx'] ?? null) ? $row['idx'] : '')] = $this->decodeColumns($row['columns'] ?? null);
        }

        if ($db->exec('DELETE FROM sqlite_stat1 WHERE tbl IN (' . $tables . ', ' . $this->tableList(array_keys(self::TABLES)) . ')') === false) {
            return Result::databaseFailure('Could not clear the job table statistics: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $insert = $db->prepare('INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES (:tbl, :idx, :stat)');
        if ($insert === false) {
            return Result::databaseFailure('Could not prepare the statistics copy: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ($statistics as $row) {
            if ($row['idx'] !== null && ($current[$row['tbl'] . "\0" . $row['idx']] ?? null) !== $row['columns']) {
                continue;
            }
            $insert->reset();
            $insert->bindValue(':tbl', $row['tbl'], SQLITE3_TEXT);
            $insert->bindValue(':idx', $row['idx'], $row['idx'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->bindValue(':stat', $row['stat'], SQLITE3_TEXT);
            if ($insert->execute() === false) {
                $insert->close();
                return Result::databaseFailure('Could not copy the statistics of ' . $row['tbl'] . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $insert->close();

        return Result::success('Statistics carried.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The given table names as a quoted SQL list. Each name is a constant of this step.
     *
     * @param list<string> $tables
     */
    private function tableList(array $tables): string
    {
        return "'" . implode("', '", $tables) . "'";
    }

    /** @return list<string> */
    private function decodeColumns(mixed $json): array
    {
        $columns = is_string($json) ? json_decode($json, true) : null;

        return is_array($columns) ? array_values(array_filter($columns, 'is_string')) : [];
    }

    /**
     * The `tbl`, `idx`, `stat` and `columns` of each row of $sql, read in one statement.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function jsonRows(SqliteConnection $db, string $sql): Result
    {
        $json = $db->querySingle("SELECT COALESCE(json_group_array(json_object('tbl', tbl, 'idx', idx, 'stat', stat, 'columns', columns)), '[]') FROM ({$sql})");
        if (!is_string($json) || !json_validate($json)) {
            return Result::databaseFailure('Could not read ' . $sql . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $rows = json_decode($json, true);
        if (!is_array($rows)) {
            return Result::invalidJsonFailure('Rows of ' . $sql . ' did not decode to a list.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        /** @var list<array<string, mixed>> $rows */
        return Result::successWithArray($rows, 'Rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
