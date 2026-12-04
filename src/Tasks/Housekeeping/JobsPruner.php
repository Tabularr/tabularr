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
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\System\ViewExport\ViewCsvFileSweeper;

/**
 * Prunes old terminal job metadata rows from the main database's `jobs` table.
 *
 * A job whose `finished_at` is older than the age cutoff is deleted, as is a
 * terminal-status job that never recorded a `finished_at` and is therefore aged by its last
 * write instead. An active job, meaning one that is queued, starting, running or
 * cancel_requested, is never touched: a NULL finished_at alone is not enough, and the
 * status must be terminal.
 *
 * A deleted job's `job_settings` row and path locks go with it through their foreign keys.
 * After deleting job rows, any `job_path_locks` whose job no longer exists is swept, which
 * covers a database written with foreign keys off. Then the file each pruned Export Table View as CSV
 * run saved under the data root's exports folder is deleted through {@see ViewCsvFileSweeper}.
 *
 * Media identity is never touched, per docs/MEDIA_IDENTITY.md. The durable
 * `media_file_events` change log and the `task_processed_files` memory keep their rows, and
 * their foreign keys clear the job they named. This pruner removes disposable run metadata
 * alone.
 *
 * {@see TaskHistoryPruner} owns the per-run bulk in runtime.db, meaning `job_files`,
 * `job_data_groups` and `job_logs`. Its default age of 30 days is far shorter than this
 * pruner's default of 90, so that data is already gone by the time a job row becomes
 * eligible here.
 *
 * A job that still owns staged output is kept at any age. Staged output has no expiry, and
 * Accept reads the options the staging run used from its job, and the Staged Files page
 * links to it. The foreign key on `staged_outputs.job_id` refuses the delete otherwise. A job
 * whose rejected output can still return to Staged Files is kept the same way, until the last
 * copy of that output leaves the trash.
 *
 * The backup copies a deleted job kept in the trash stay recorded. `task_trash_copies` names
 * its job by id without a foreign key and carries the task key, so {@see TrashRetentionSweeper}
 * and Empty still reach those files.
 *
 * Two settings in `app_settings` govern it. `jobs.prune.enabled` is a bool defaulting to
 * true. `jobs.prune.age_days` is an int defaulting to 90.
 *
 * This service owns no cadence. The `maintenance` schedule triggers it as one step of the
 * Prune History and Logs task.
 */
class JobsPruner
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                        $mainDatabase,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly LoggerInterface       $logger,
        SqliteRunnerFactory                    $sqliteRunnerFactory,
        private readonly ResultHandler         $resultHandler,
        private readonly ViewCsvFileSweeper    $viewCsvFileSweeper,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Run the prune, honoring the `jobs.prune.enabled` policy setting.
     *
     * @return Result<int> number of job rows deleted
     */
    public function run(): Result
    {
        if (!$this->readBoolSetting('jobs.prune.enabled')) {
            return Result::successWithInt(0, 'Pruning is disabled via settings.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $ageDays = $this->readIntSetting('jobs.prune.age_days');
        if ($ageDays <= 0) {
            return Result::successWithInt(0, 'Nothing is pruned because the age cutoff is non-positive.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $cutoff = DbClock::fromTimestamp(time() - $ageDays * 86400);
        $this->logger->debug('Running jobs-metadata prune (cutoff=' . $cutoff . ').', LogCategory::forClass(self::class));

        // The second clause repairs a job that ended without a finished_at. A progress emit
        // carrying a terminal status used to trip markFinished()'s
        // first-terminal-write-wins WHERE and leave the column NULL forever. That is fixed
        // in TaskJobLifecycleRepository::updateProgress(), but rows written before it
        // persist. Such a row is terminal, so it is finished, and it simply cannot say
        // when. The first clause alone would never delete it, so it and its
        // runtime.job_logs are immortal.
        //
        // It is aged by updated_at, the last write it did receive, falling back to
        // created_at. It is restricted to terminal statuses, which is the whole safety
        // property: a queued, starting, running or cancel_requested job also has a NULL
        // finished_at, and deleting a live job's row mid-run is what the original predicate
        // existed to prevent.
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $deleteStmt = $this->db->prepare(
            'DELETE FROM jobs
              WHERE ((finished_at IS NOT NULL AND finished_at < :cutoff)
                 OR (finished_at IS NULL
                     AND status IN (' . JobLifecycle::terminalSqlList() . ')
                     AND COALESCE(updated_at, created_at) < :cutoff))
                AND id NOT IN (SELECT job_id FROM staged_outputs)
                AND id NOT IN (SELECT job_id FROM staged_output_rejections)',
        );
        if ($deleteStmt === false) {
            return Result::databaseFailure('Failed to prepare jobs delete: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $deleteStmt->bindValue(':cutoff', $cutoff, SQLITE3_TEXT);
        if ($this->sqliteStatementRunner->executeWrite($deleteStmt, 'JobsPruner prune jobs') === false) {
            return Result::databaseFailure('Failed to delete old jobs: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $deleted = $this->db->changes();

        // Sweep any path lock whose job no longer exists. These are strays, because a lock
        // is normally released on terminal status.
        $lockStmt = $this->db->prepare('DELETE FROM job_path_locks WHERE job_id NOT IN (SELECT id FROM jobs)');
        if ($lockStmt === false) {
            return Result::databaseFailure('Failed to prepare orphan lock sweep: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->sqliteStatementRunner->executeWrite($lockStmt, 'JobsPruner sweep orphan locks') === false) {
            return Result::databaseFailure('Failed to sweep orphan path locks: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        // A pruned Export Table View as CSV run leaves the file it saved, which nothing offers any more.
        $this->viewCsvFileSweeper->removeFilesOfGoneRuns()->log($this->resultHandler, __METHOD__);

        return Result::successWithInt($deleted, sprintf('Pruned %s jobs finished more than %d days ago.', CountFormatter::format($deleted), $ageDays), $deleted > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
