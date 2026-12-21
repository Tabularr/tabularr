<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\TrackEdit\TrackEditLeftStateRepository;
use App\Tasks\TrackEdit\TrackRevertRepository;

/**
 * Prunes per-run task data from runtime.db to keep it lean.
 *
 * The split of task storage makes this simple. Durable data lives in the main database and
 * is never pruned here: `jobs` for metadata, `media_file_events` for file changes and
 * `task_processed_files` for the skip-processed memory. runtime.db holds only the prunable
 * per-run bulk: `job_listed_files` for each file's state in its run, `job_file_reasons` for why
 * a file was skipped or left unchanged, `job_files` for the files that need more,
 * `job_data_groups` for find-task results, and `job_logs` and `job_files.raw_output` for
 * raw log output.
 *
 * For every job that finished before the no-op cutoff, its skipped and unchanged files and
 * their reasons are deleted. For every job that finished before the age cutoff, all of its
 * run data is deleted wholesale. No keep-modified or keep-failed exception is needed, because
 * file changes are already recorded durably in `media_file_events`. The job keeps its counts,
 * so the monitor still says how many files a pruned run skipped or left unchanged.
 *
 * Nothing here is a ledger. The backup copies a run kept in the trash are recorded in
 * `task_trash_copies` and an in-place track edit's undo in `task_track_reverts`, both in the
 * main database, so a run's rows prune at the cutoff like any other. The one main-database
 * write here is {@see TrackRevertRepository::deleteSpent()}, which drops the track edit
 * records whose output is no longer the live version, because Restore refuses them.
 *
 * Edit Tracks' memory of the tracks a schedule or a trigger left, in
 * `runtime.task_track_edit_left_states`, goes after the same age cutoff as a run's data, through
 * {@see TrackEditLeftStateRepository::deleteLeftBefore()}: a row that no run has found for that long
 * belongs to a file or a preset that is gone, and a row deleted too early costs one more change of
 * a file at its next run.
 *
 * Three settings in `app_settings` govern it. `tasks.prune.enabled` is a bool defaulting to
 * true. `tasks.prune.age_days` and `tasks.prune.noop_age_days` are ints defaulting to 30, and
 * {@see TaskResultRetention} reads the no-op cutoff the same way for the monitor.
 *
 * The `maintenance` schedule owns the cadence, and its Prune History and Logs task calls
 * {@see run()} as one of its steps. This class holds no throttle of its own.
 */
class TaskHistoryPruner
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase       $mainDatabase,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly LoggerInterface       $logger,
        SqliteRunnerFactory   $sqliteRunnerFactory,
        private readonly ResultHandler         $resultHandler,
        private readonly TrackRevertRepository $trackReverts,
        private readonly TrackEditLeftStateRepository $trackEditLeftStates,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Run the prune, honoring the `tasks.prune.enabled` policy setting alone, since the
     * schedule owns the cadence. This is the entry point the scheduled Prune History and Logs
     * task's task-history step uses.
     *
     * @return Result<int> number of run-data rows deleted
     */
    public function run(): Result
    {
        if (!$this->readBoolSetting('tasks.prune.enabled')) {
            return Result::successWithInt(0, 'Pruning is disabled via settings.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->debug('Running task-history prune...', LogCategory::forClass(self::class));
        return $this->prune();
    }

    /**
     * Clears the skipped and unchanged files of runs past the no-op cutoff, then every
     * per-run row of runs past the result cutoff, then the rows whose job is gone. The job
     * rows in the main database are kept, because they are small and useful history.
     *
     * @return Result<int> number of rows deleted
     */
    private function prune(): Result
    {
        $ageDays = $this->readIntSetting('tasks.prune.age_days');
        if ($ageDays <= 0) {
            return Result::successWithInt(0, 'Nothing is pruned because the age cutoff is non-positive.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $noopDays = $this->readIntSetting('tasks.prune.noop_age_days');
        $now = time();

        $totalDeleted = 0;
        $failed = false;
        $count = static function (?int $deleted) use (&$totalDeleted, &$failed): void {
            if ($deleted === null) {
                $failed = true;
                return;
            }
            $totalDeleted += $deleted;
        };

        // The no-op pass. Reasons belong only to skipped and unchanged files, so a run's
        // reasons go with them. A no-op's job_files row goes first, while its list row still
        // names it.
        $noopCutoff = [':cutoff' => [TaskResultRetention::cutoff($noopDays, $now), SQLITE3_TEXT]];
        $noopStates = JobFileState::Unchanged->value . ', ' . JobFileState::Skipped->value;
        $endedJobs = self::jobsEndedBeforeCutoff();
        $count($this->delete(
            "DELETE FROM \"runtime\".\"job_files\"
             WHERE id IN (
                 SELECT l.job_file_id FROM \"runtime\".\"job_listed_files\" l
                 WHERE l.job_id IN ({$endedJobs}) AND l.state IN ({$noopStates})
                   AND l.job_file_id IS NOT NULL
             )",
            $noopCutoff,
            'no-op prune',
            'job_files',
        ));
        $count($this->delete(
            "DELETE FROM \"runtime\".\"job_listed_files\" WHERE job_id IN ({$endedJobs}) AND state IN ({$noopStates})",
            $noopCutoff,
            'no-op prune',
            'job_listed_files',
        ));
        $count($this->delete(
            "DELETE FROM \"runtime\".\"job_file_reasons\" WHERE job_id IN ({$endedJobs})",
            $noopCutoff,
            'no-op prune',
            'job_file_reasons',
        ));

        // The result pass.
        $resultCutoff = [':cutoff' => [TaskResultRetention::cutoff($ageDays, $now), SQLITE3_TEXT]];
        foreach (['job_listed_files', 'job_file_reasons', 'job_files', 'job_data_groups', 'job_data_group_items', 'job_logs'] as $table) {
            /* sql-identifier: the table is one of the literal list above */
            $count($this->delete(
                "DELETE FROM \"runtime\".\"{$table}\" WHERE job_id IN ({$endedJobs})",
                $resultCutoff,
                'prune',
                $table,
            ));
        }

        // Also drop rows whose job no longer exists at all, left behind by a bulk job
        // delete.
        //
        // This carries `/* plan-audit-allow */`. An orphan sweep has no predicate to seek,
        // because asking whether a job_id is absent from `jobs` is a question about every
        // row, so QueryPlanAuditor's SCAN advisory can never be actioned here.
        //
        // Which scan runs can be fixed. Unhinted, SQLite reads the base table, meaning every
        // raw_output blob, to test a column the (job_id, …) index already covers. Naming
        // that index keeps the whole WHERE on the index and touches table pages only for
        // rows that match. Measured on a 500K-row, 400-job synthetic runtime.db built to
        // this schema, at 262 MB, the shape a month of batch runs reaches:
        //
        // no orphans, which is every run after the first: 159.7 ms to 27.6 ms.
        // 20 orphaned jobs and 25K rows to delete: 286.4 ms to 169.4 ms.
        //
        // `NOT IN` stays. `NOT EXISTS` measured worse, at 303.7 ms and 133.0 ms, and the
        // usual NULL trap cannot fire: `jobs.id` is INTEGER PRIMARY KEY, so the subquery
        // cannot yield the NULL that would make `NOT IN` match nothing and retire this
        // sweep without saying so.
        //
        // The list and the reasons lead their primary keys with job_id and carry nothing
        // wide, so they need no hint. job_logs has no index on job_id at all, so it gets no
        // hint. INDEXED BY is a hard constraint, and naming a missing index fails prepare().
        $orphanIndexHints = [
            'job_listed_files' => '',
            'job_file_reasons' => '',
            'job_files' => ' INDEXED BY idx_job_files_job',
            'job_data_groups' => ' INDEXED BY idx_job_data_groups_job_key',
            'job_data_group_items' => ' INDEXED BY idx_job_data_group_items_job',
            'job_logs' => '',
            'job_awaited_outages' => '',
        ];
        foreach ($orphanIndexHints as $table => $hint) {
            /* sql-identifier: the table and hint are the literals of the map above */
            $count($this->delete(
                "DELETE /* plan-audit-allow */ FROM \"runtime\".\"{$table}\"{$hint}
                 WHERE job_id IS NOT NULL
                   AND job_id NOT IN (SELECT id FROM jobs)",
                [],
                'orphan-prune',
                $table,
            ));
        }

        $spent = $this->trackReverts->deleteSpent();
        $this->resultHandler->log($spent, __METHOD__);
        $count($spent->isFailure() ? null : $spent->getValue());

        $leftStates = $this->trackEditLeftStates->deleteLeftBefore($now - $ageDays * 86400);
        $this->resultHandler->log($leftStates, __METHOD__);
        $count($leftStates->isFailure() ? null : $leftStates->getValue());

        if ($failed) {
            return Result::databaseFailure('One or more prune statements failed.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($totalDeleted, sprintf('Pruned saved task history for jobs finished more than %2$d days ago, and their skipped and unchanged files after %3$d days, removing %1$s records.', CountFormatter::format($totalDeleted), $ageDays, $noopDays), $totalDeleted > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of jobs that ended before `:cutoff`. The second clause matches
     * {@see JobsPruner}. A job that ended without a finished_at is still finished, and
     * without this clause its run data is immortal. It covers terminal statuses alone,
     * because a queued or running job has a NULL finished_at too and its run data must
     * survive.
     */
    private static function jobsEndedBeforeCutoff(): string
    {
        return 'SELECT id FROM jobs
            WHERE (finished_at IS NOT NULL AND finished_at < :cutoff)
               OR (finished_at IS NULL
                   AND status IN (' . JobLifecycle::terminalSqlList() . ')
                   AND COALESCE(updated_at, created_at) < :cutoff)';
    }

    /**
     * Runs one prune statement and returns the rows it deleted, or null after logging why
     * it failed. `$step` names the pass in the log lines, such as `orphan-prune`.
     *
     * @param array<string, array{0: string, 1: int}> $params
     */
    private function delete(string $sql, array $params, string $step, string $table): ?int
    {
        /* sql-identifier: every caller builds $sql from this class's literals, JobFileState values and JobLifecycle::terminalSqlList() */
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            $this->logger->error('Failed to prepare ' . $step . ' statement for ' . $table . ': ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return null;
        }
        foreach ($params as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $writeResult = $this->sqliteStatementRunner->executeWrite($stmt, 'TaskHistoryPruner ' . $step . ' ' . $table);
        if ($writeResult === false) {
            $this->logger->error(ucfirst($step) . ' write failed for ' . $table . ': ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return null;
        }
        $writeResult->finalize();
        $deleted = $this->db->changes();
        if ($deleted > 0) {
            $this->logger->debug(sprintf('Pruned %s from runtime.%s in the %s pass.', CountFormatter::withNoun($deleted, 'row', 'rows'), $table, $step), LogCategory::forClass(self::class));
        }

        return $deleted;
    }

    private function readBoolSetting(string $key): bool
    {
        $result = $this->appSettingsRepository->getByKey($key);
        $this->resultHandler->log($result, __METHOD__);
        if ($result->isFailure() || $result->getValue() === []) {
            return SettingsRegistry::defaultBool($key);
        }
        $value = $result->getValue()['value'] ?? null;
        if ($value === null) {
            return SettingsRegistry::defaultBool($key);
        }
        $raw = strtolower(trim(Cast::toString($value)));
        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    private function readIntSetting(string $key): int
    {
        $result = $this->appSettingsRepository->getByKey($key);
        $this->resultHandler->log($result, __METHOD__);
        if ($result->isFailure()) {
            return SettingsRegistry::defaultInt($key);
        }
        $row = $result->getValue();
        $value = Cast::toInt($row['value'] ?? 0);
        return $value > 0 ? $value : SettingsRegistry::defaultInt($key);
    }
}
