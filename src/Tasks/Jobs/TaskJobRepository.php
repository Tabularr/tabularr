<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Database\LikePattern;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskRegistry;

/**
 * Read/stats surface of the task system (job lists, counts, status summaries,
 * single-job reads, discovery lookups, and admin bulk maintenance). The
 * lifecycle-write cluster lives in {@see TaskJobLifecycleRepository} and the
 * queue/claim/path-lock cluster in {@see TaskQueueRepository}.
 */
class TaskJobRepository
{
    /**
     * The job's target paths, for a query that reads them with the row: its own list, and for a queued
     * scan whose folders wait in `scan_owed_folders` those folders, in the order they were asked for.
     * Such a job holds none of its own until its worker takes them, see
     * {@see ScanFoldersOwedRepository::takeForRun()}, and every reader of a job sees what it will scan.
     */
    public const string TARGET_PATHS_COLUMN = 'COALESCE((SELECT i.target_paths_json FROM job_inputs i WHERE i.job_id = jobs.id),'
        . ' (SELECT json_group_array(folder) FROM (SELECT o.folder FROM scan_owed_folders o WHERE o.job_id = jobs.id ORDER BY o.id))) AS target_paths_json';

    /**
     * Every stored column used to build a TaskJob. What the run was launched on, its list of files and
     * its plan, is in `job_inputs`, which the run reads when it is asked for them, see {@see JobInputs}.
     */
    public const string JOB_COLUMNS = 'id, task_key, status, percent, trigger_source, origin, writer_handover, not_before, target_summary, latest_log_line, error_message, scope_file_count, result_total, result_evaluated, result_failed, result_skipped, result_deferred, result_changed, result_matched, result_would_change, options_json, target_count, has_plan, result_columns_json, result_snapshot_json, worker_pid, worker_start_mark, cancel_requested_at, canceled_at, queued_at, started_at, finished_at, created_at, updated_at, deadline_clock, deadline_reason, reviewed_at, review_source, retry_of_job_id, current_media_file_id, real_run_of_job_id, report_unit, unit_counts_json, options_version, message_is_failure_count';

    /**
     * @param float $cutoff A reading of the steady clock the deadlines are stored on.
     * @return Result<list<TaskJob>> Running jobs whose deadline is before the cutoff.
     */
    public function pastDeadlines(float $cutoff): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT ' . self::JOB_COLUMNS . " FROM jobs WHERE status = 'running' AND deadline_clock < :cutoff
             AND worker_pid > 0",
            [':cutoff' => [$cutoff, SQLITE3_FLOAT]],
            'pastDeadlines',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $decodedRows = [];
        $inputs = $this->inputs->ofOneRead($rows->getValue(), $this->resultHandler);
        foreach ($rows->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__, $inputs);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $decodedRows[] = $decoded->getValue();
        }
        return Result::successWithArray($decodedRows);
    }

    /**
     * The running jobs whose worker has written nothing to the row since `$before`.
     *
     * @return Result<list<TaskJob>>
     */
    public function quietRunningJobs(string $before): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT ' . self::JOB_COLUMNS . " FROM jobs WHERE status = 'running' AND worker_pid > 0 AND updated_at <= :before",
            [':before' => [$before, SQLITE3_TEXT]],
            'quietRunningJobs',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $decodedRows = [];
        $inputs = $this->inputs->ofOneRead($rows->getValue(), $this->resultHandler);
        foreach ($rows->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__, $inputs);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $decodedRows[] = $decoded->getValue();
        }
        return Result::successWithArray($decodedRows);
    }

    /**
     * The runs whose worker started and has not ended them, running or asked to stop, with the
     * worker each stored and when each last wrote its row, oldest first.
     *
     * @return Result<list<StartedRunWorker>>
     */
    public function startedRunWorkers(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT id, worker_pid, worker_start_mark, updated_at FROM jobs WHERE status IN ('running', 'cancel_requested') AND worker_pid > 0 ORDER BY +id ASC",
            [],
            'startedRunWorkers',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $workers = [];
        foreach ($rows->getValue() as $row) {
            $workers[] = new StartedRunWorker(
                RowCast::int($row['id'] ?? 0),
                new ProcessIdentity(RowCast::int($row['worker_pid'] ?? 0), RowCast::string($row['worker_start_mark'] ?? '')),
                RowCast::string($row['updated_at'] ?? ''),
            );
        }

        return Result::successWithArray($workers);
    }

    /**
     * The runs that have started and not ended, starting, running, or asked to stop, oldest
     * first, each with its id, its task key, and the process ID of the worker its row names, 0
     * while no worker has recorded itself.
     *
     * @return Result<list<array{id: int, taskKey: string, workerPid: int}>>
     */
    public function liveRuns(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT id, task_key, worker_pid FROM jobs WHERE status IN ('starting', 'running', 'cancel_requested') ORDER BY +id ASC",
            [],
            'liveRuns',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $runs = [];
        foreach ($rows->getValue() as $row) {
            $runs[] = ['id' => RowCast::int($row['id'] ?? 0), 'taskKey' => RowCast::string($row['task_key'] ?? ''), 'workerPid' => max(0, RowCast::int($row['worker_pid'] ?? 0))];
        }

        return Result::successWithArray($runs, 'Read the runs that have not ended.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of the runs that ended at or after `$since`, a naive-UTC time, newest first and at
     * most `$limit`. {@see \App\Tasks\Execution\RunWorkerPulseDuty} reads it every 15 seconds, and it seeks
     * `idx_jobs_finished`, because every way a run ends writes its `finished_at`.
     *
     * @return Result<list<int>>
     */
    public function runsEndedSince(string $since, int $limit): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT id FROM jobs WHERE finished_at IS NOT NULL AND finished_at >= :since ORDER BY finished_at DESC LIMIT :limit',
            [':since' => [$since, SQLITE3_TEXT], ':limit' => [max(0, $limit), SQLITE3_INTEGER]],
            'runsEndedSince',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? 0), $rows->getValue()));
    }

    /**
     * Raw job statuses considered "active" (not yet terminal).
     * @return list<string>
     */
    private static function activeStatuses(): array
    {
        return array_map(
            static fn(JobLifecycle $status): string => $status->value,
            array_values(array_filter(
                JobLifecycle::cases(),
                static fn(JobLifecycle $status): bool => $status->isUnfinished(),
            )),
        );
    }

    /** @return Result<list<ScheduleRun>> Recent finished runs belonging to this schedule. */
    public function scheduleRuns(int $scheduleId, int $limit): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT started_at, finished_at, result_total, result_changed FROM jobs
             WHERE schedule_id = :schedule_id AND status IN (:completed, :with_errors)
               AND started_at IS NOT NULL AND finished_at IS NOT NULL
             ORDER BY id DESC LIMIT :limit',
            [
                ':schedule_id' => [$scheduleId, SQLITE3_INTEGER],
                ':completed' => [JobLifecycle::Completed->value, SQLITE3_TEXT],
                ':with_errors' => [JobLifecycle::CompletedWithErrors->value, SQLITE3_TEXT],
                ':limit' => [max(1, $limit), SQLITE3_INTEGER],
            ],
            'scheduleRuns',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        return Result::successWithArray(array_map(ScheduleRun::fromRow(...), $rows->getValue()));
    }

    /** Pseudo status value accepted by listJobs()/countJobs() to mean "any of activeStatuses()". */
    private const string ACTIVE_PSEUDO_STATUS = 'active';

    /** Raw job statuses represented by the dashboard's combined Errors filter, and the ones the reviewed mark applies to. */
    public const array ERROR_STATUSES = ['failed', 'completed_with_errors'];

    /** Pseudo status value accepted by listJobs()/countJobs() to mean "any of ERROR_STATUSES". */
    public const string ERROR_PSEUDO_STATUS = 'errors';

    /**
     * The statement behind {@see laterSuccessesFor()}. The status list spells ERROR_STATUSES.
     *
     * A row's paths compare through `replace()`, which turns JSON-escaped backslashes into
     * forward slashes and drops a separator before a closing quote. No paths compare as ''.
     * It walks the jobs after the oldest page row once by rowid. A job that names another number of
     * paths is passed by before its list is read. The row-value `IN` filters
     * them through an ephemeral index on the page, whatever the statistics say, and only the
     * matches meet the page rows. The unary `+` keeps `idx_jobs_status` out of both status
     * tests, which the planner otherwise picks and then walks every completed run.
     */
    private const string LATER_SUCCESS_SQL = <<<'SQL'
        WITH page AS MATERIALIZED (
            SELECT j.id, j.task_key, j.target_count,
                   COALESCE(replace(replace(i.target_paths_json, '\\', '/'), '/"', '"'), '') AS paths_key
              FROM json_each(:ids) AS p JOIN "jobs" AS j ON j.id = p.value LEFT JOIN job_inputs AS i ON i.job_id = j.id
             WHERE +j.status IN ('failed', 'completed_with_errors') AND j.reviewed_at IS NULL
        )
        SELECT page.id AS job_id, MIN(later.id) AS success_id
          FROM (
            SELECT c.id, c.task_key,
                   COALESCE(replace(replace(i.target_paths_json, '\\', '/'), '/"', '"'), '') AS paths_key
              FROM "jobs" AS c LEFT JOIN job_inputs AS i ON i.job_id = c.id
             WHERE c.id > (SELECT MIN(id) FROM page)
               AND +c.status = 'completed' AND c.error_message IS NULL
               AND COALESCE(json_extract(c.options_json, '$.dry_run'), 0) = 0
               AND (c.task_key, c.target_count) IN (SELECT task_key, target_count FROM page)
               AND (c.task_key, COALESCE(replace(replace(i.target_paths_json, '\\', '/'), '/"', '"'), ''))
                   IN (SELECT task_key, paths_key FROM page)
          ) AS later CROSS JOIN page
         WHERE later.task_key = page.task_key AND later.paths_key = page.paths_key AND later.id > page.id
         GROUP BY page.id
        SQL;

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;
    private readonly JobInputRepository $inputs;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->inputs = JobInputRepository::on($this->sqliteStatementRunner);
    }

    /**
     * Gives run `$jobId` the plan it made when it started, in one transaction, see
     * {@see JobInputRepository::replacePlan()}.
     *
     * @param array<string, mixed> $plan
     * @param (\Closure(array<string, mixed>): ?string)|null $folderOf
     * @return Result<int>
     */
    public function replacePlan(int $jobId, array $plan, ?\Closure $folderOf = null): Result
    {
        return $this->transactionRunner->runSavepoint(fn(): Result => $this->inputs->replacePlan($jobId, $plan, $folderOf), 'replace plan');
    }

    /**
     * The entries of the runs' plans, which a run whose task reads its plan in pages reads and writes
     * through, see {@see JobPlanEntryRepository}.
     */
    public function planEntries(): JobPlanEntryRepository
    {
        return JobPlanEntryRepository::on($this->sqliteStatementRunner);
    }

    /**
     * The files a watcher's events named on the job, each once and in the order the events came. A
     * job without them names none. See {@see JobInputRepository::watchedFiles()}.
     *
     * @return Result<list<string>>
     */
    public function watchedFiles(int $jobId): Result
    {
        return $this->inputs->watchedFiles([$jobId]);
    }

    /** @return Result<TaskJob> */

    public function getById(int $jobId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'getById',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('Task run not found: ' . $jobId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $decoded = $this->decodeWithSnapshots($row, $this->inputs->ofOneRead([$row], $this->resultHandler));
        if ($decoded->isFailure()) {
            return $decoded;
        }
        /** @var Result<TaskJob> $jobResult */
        $jobResult = Result::successWithObject($decoded->getValue(), 'Job loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $jobResult;
    }

    /**
     * @param string|null $status Filter by status (null = any).
     * @param int $limit Page size.
     * @param string|null $triggerSource Filter by trigger source (null = any).
     * @param int $offset Page offset.
     * @param string|null $search Optional LIKE term matched against task_key,
     *                                   job id (with optional # prefix), log/error text,
     *                                   and target_paths_json.
     * @param string|null $historySince Inclusive UTC cutoff for terminal jobs;
     *                                  active jobs are never hidden by it.
     * @param TaskDashboardKind $kind Whether user tasks, system tasks or both are listed.
     * @param list<string> $matchingTaskKeys Task keys whose labels match the search.
     * @return Result<list<TaskJob>>
     */
    public function listJobs(
        ?string $status = null,
        int $limit = 50,
        ?string $triggerSource = null,
        int $offset = 0,
        ?string $search = null,
        ?string $historySince = null,
        TaskDashboardKind $kind = TaskDashboardKind::All,
        array $matchingTaskKeys = [],
    ): Result {
        return $this->listHistory(
            new TaskHistoryFilter($status, $triggerSource, $search, $historySince, $kind, $matchingTaskKeys, showReviewed: true),
            $limit,
            $offset,
        );
    }

    /**
     * One page of the runs a history filter matches, newest first.
     *
     * @return Result<list<TaskJob>>
     */
    public function listHistory(TaskHistoryFilter $filter, int $limit = 50, int $offset = 0): Result
    {
        $startedAt = $this->monotonicClock->now();
        $where = [];
        $params = [];
        $this->addHistoryFilter($where, $params, $filter);
        // The page is found by its ids alone, because a sort of whole rows reads the plan and the
        // paths of every run in the history, 7 s with 30 runs of 50,000 files in it.
        $page = 'SELECT id FROM "jobs"' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY updated_at DESC, id DESC LIMIT :limit OFFSET :offset';
        $sql = 'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" WHERE id IN (' . $page . ') ORDER BY updated_at DESC, id DESC';
        $params[':limit'] = [max(1, $limit), SQLITE3_INTEGER];
        $params[':offset'] = [max(0, $offset), SQLITE3_INTEGER];

        $result = $this->fetchJobs($sql, $params, 'listJobs');
        if ($result->isFailure()) {
            return $result;
        }

        $status = $filter->normalizedStatus();
        $triggerSource = $filter->triggerSource !== null ? trim($filter->triggerSource) : '';
        $searchTerm = $filter->search !== null ? trim($filter->search) : '';
        $this->logger->verbose(sprintf(
            'listJobs completed in %.2f ms (rows=%s status=%s trigger_source=%s search=%s limit=%d).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            CountFormatter::format(count($result->getValue())),
            $status === '' ? 'any' : $status,
            $triggerSource === '' ? 'any' : $triggerSource,
            $searchTerm === '' ? 'none' : $searchTerm,
            max(1, $limit),
        ), LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * One page of the runs a filter matches, newest first by id, holding the runs whose id is
     * below `$beforeId`. The public API pages by this key, because `updated_at` moves while a
     * run is live and an offset drifts as runs are queued.
     *
     * @return Result<list<TaskJob>>
     */
    public function listBeforeId(TaskHistoryFilter $filter, ?int $beforeId, int $limit): Result
    {
        $sql = 'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs"';
        $where = [];
        $params = [];
        $this->addHistoryFilter($where, $params, $filter);
        if ($beforeId !== null) {
            $where[] = 'id < :before_id';
            $params[':before_id'] = [$beforeId, SQLITE3_INTEGER];
        }
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT :limit';
        $params[':limit'] = [max(1, $limit), SQLITE3_INTEGER];

        return $this->fetchJobs($sql, $params, 'listBeforeId');
    }

    /**
     * Runs a job query and decodes each row with its preset names.
     *
     * @param array<string, array{0: int|string|float|null, 1: int}> $params
     * @return Result<list<TaskJob>>
     */
    private function fetchJobs(string $sql, array $params, string $operation): Result
    {
        /* sql-identifier: the WHERE is a literal predicate list built by the caller, with every value bound */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $sql,
            $params,
            $operation,
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        /** @var list<TaskJob> $rows */
        $rows = [];
        $inputs = $this->inputs->ofOneRead($fetchResult->getValue(), $this->resultHandler);
        foreach ($fetchResult->getValue() as $row) {
            $decoded = $this->decodeWithSnapshots($row, $inputs);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $rows[] = $decoded->getValue();
        }

        /** @var Result<list<TaskJob>> $result */
        $result = Result::successWithArray($rows, 'Jobs listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * The ids of every run a history filter matches, newest first. Review All and the bulk
     * actions with `scope=matching` act on this set. The jobs table holds tens of thousands of
     * rows, so the whole list fits in memory.
     *
     * @return Result<list<int>>
     */
    public function historyJobIds(TaskHistoryFilter $filter): Result
    {
        $sql = 'SELECT id FROM "jobs"';
        $where = [];
        $params = [];
        $this->addHistoryFilter($where, $params, $filter);
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY updated_at DESC, id DESC';

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        return $this->sqliteStatementRunner->fetchColumnList($sql, $params, 'historyJobIds', LogCategory::forClass(self::class));
    }

    /**
     * Every active job, meaning running, queued or starting, unpaginated. The "Active Now"
     * dashboard section reads it, so its count does not depend on where an active job falls
     * inside a separate paginated history query. Active jobs are bounded by worker and
     * queue concurrency rather than by row volume, so one generous limit is safe.
     *
     * @return Result<list<TaskJob>>
     */
    public function listActiveJobs(int $limit = 200): Result
    {
        /* sql-identifier: lifecycle values come from JobLifecycle enum cases */
        return $this->fetchJobs(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" WHERE status IN (' . self::activeStatusList() . ') ORDER BY id DESC LIMIT :limit',
            [':limit' => [max(1, $limit), SQLITE3_INTEGER]],
            'listActiveJobs',
        );
    }

    /**
     * The runs that have not ended and do not wait for a start time, newest first and at most
     * `$limit`, which are the runs a page that shows what runs now shows. The runs that wait for
     * their start time, as {@see StartTimeWait} decides, are left out before the limit, because
     * hundreds of them, such as a webhook's runs for a large import, would otherwise fill the
     * limit and push a run that works now out of the page.
     *
     * @return Result<list<TaskJob>>
     */
    public function listRunsDueNow(int $limit = 200): Result
    {
        return $this->fetchJobs(
            self::runsDueNowListSql(),
            [':limit' => [max(1, $limit), SQLITE3_INTEGER]],
            'listRunsDueNow',
        );
    }

    /**
     * The count of {@see self::countRunsDueNow()}, which names the status index, because the
     * planner otherwise reads the whole history for the CASE over the wait condition, 5 ms on a
     * copy of 6,000 runs on 2026-12-16 and more with every run kept, on every page load.
     */
    private static function runsDueNowCountSql(): string
    {
        $ahead = StartTimeWait::aheadSql();

        /* sql-identifier: lifecycle values come from JobLifecycle enum cases, and the wait condition from StartTimeWait */
        return 'SELECT COALESCE(SUM(CASE WHEN ' . $ahead . ' THEN 0 ELSE 1 END), 0) AS due, MIN(CASE WHEN ' . $ahead . ' THEN not_before END) AS next_start
            FROM "jobs" INDEXED BY idx_jobs_status WHERE status IN (' . JobLifecycle::activeSqlList(includeQueued: true) . ')';
    }

    /**
     * The list of {@see self::listRunsDueNow()}, which names the status index, because the planner
     * otherwise walks the history newest first for its order and reads all of it when fewer runs
     * than the limit are due, which hundreds of newer waiting runs make the usual case.
     */
    private static function runsDueNowListSql(): string
    {
        /* sql-identifier: lifecycle values come from JobLifecycle enum cases, and the wait condition from StartTimeWait */
        return 'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" INDEXED BY idx_jobs_status WHERE status IN (' . self::activeStatusList() . ') AND '
            . StartTimeWait::dueSql() . ' ORDER BY id DESC LIMIT :limit';
    }

    /**
     * The queued runs that wait for their start time, soonest start first and at most `$limit`. A
     * page that leaves them out reads the first one's start to read itself again then, and Active
     * Now draws their cards hidden so their events find them.
     *
     * @return Result<list<TaskJob>>
     */
    public function listStartTimeWaits(int $limit = 200): Result
    {
        /* sql-identifier: the wait condition comes from StartTimeWait */
        return $this->fetchJobs(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" WHERE ' . StartTimeWait::aheadSql() . ' ORDER BY not_before, id LIMIT :limit',
            [':limit' => [max(1, $limit), SQLITE3_INTEGER]],
            'listStartTimeWaits',
        );
    }

    /**
     * The runs that ended at or after `$since`, a naive-UTC time, newest first and at most
     * `$limit`, which the Task Dashboard's Active Now keeps a card for a while after they end. It
     * seeks `idx_jobs_finished`, because every way a run ends writes its `finished_at`.
     *
     * @return Result<list<TaskJob>>
     */
    public function listJobsEndedSince(string $since, int $limit = 50): Result
    {
        /* sql-identifier: lifecycle values come from JobLifecycle enum cases */
        return $this->fetchJobs(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" WHERE finished_at IS NOT NULL AND finished_at >= :since AND status NOT IN (' . self::activeStatusList() . ') ORDER BY id DESC LIMIT :limit',
            [':since' => [$since, SQLITE3_TEXT], ':limit' => [max(1, $limit), SQLITE3_INTEGER]],
            'listJobsEndedSince',
        );
    }

    /**
     * Every active job that none of `$triggerSources` queued, the newest first and with no limit.
     *
     * {@see FirstScanHold} looks for a first scan that a person, Setup, a script, or the API
     * queued, which can wait behind any number of runs that the watcher and the triggers queued,
     * so a limit would miss it. Those runs are left out in the query, because each job that is
     * read costs a decode and a read of its presets, and thousands of them made every question
     * of the hold slow while a library waited for its first scan.
     *
     * @param list<string> $triggerSources
     * @return Result<list<TaskJob>>
     */
    public function listActiveJobsNotTriggeredBy(array $triggerSources): Result
    {
        $params = [];
        foreach (array_values($triggerSources) as $index => $source) {
            $params[':source_' . $index] = [$source, SQLITE3_TEXT];
        }
        $others = $params === [] ? '' : ' AND trigger_source NOT IN (' . implode(', ', array_keys($params)) . ')';

        /* sql-identifier: lifecycle values come from JobLifecycle enum cases, and the sources are a run of named placeholders */
        return $this->fetchJobs(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" WHERE status IN (' . self::activeStatusList() . ')' . $others . ' ORDER BY id DESC',
            $params,
            'listActiveJobsNotTriggeredBy',
        );
    }

    /** The active statuses as a quoted SQL list, each a {@see JobLifecycle} value. */
    private static function activeStatusList(): string
    {
        return implode(', ', array_map(static fn(string $status): string => "'" . $status . "'", self::activeStatuses()));
    }

    /** @return Result<list<string>> */
    /**
     * The job a row holds, with the names of the presets it was launched with and the uid of
     * each that is still here.
     *
     * @param array<string, mixed> $row
     * @return Result<TaskJob>
     */
    private function decodeWithSnapshots(array $row, JobInputs $inputs): Result
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT s.preset_name, p.uid FROM job_preset_snapshots s
               LEFT JOIN task_presets p ON p.id = s.source_preset_id
              WHERE s.job_id = :job_id ORDER BY s.position ASC',
            [':job_id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER]],
            'decodeWithSnapshots',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }
        $names = [];
        $uids = [];
        foreach ($result->getValue() as $snapshot) {
            $name = RowCast::string($snapshot['preset_name'] ?? null);
            if ($name !== '') {
                $names[] = $name;
                $uids[] = RowCast::nullableString($snapshot['uid'] ?? null);
            }
        }
        $row['preset_names_json'] = Json::encodeValue($names, JSON_UNESCAPED_SLASHES);
        if ($row['preset_names_json'] === null) {
            return Result::invalidJsonFailure('Could not encode task preset names.');
        }
        $decoded = $this->readJob($row, __METHOD__, $inputs);

        return $decoded->isFailure() ? $decoded : Result::successWithObject($decoded->getValue()->withPresetUids($uids));
    }

    /**
     * The options of the preset a run was started with, as launch froze them, or [] for a
     * run started without one. The task monitor tells a preset value from a per-run value
     * with it.
     *
     * @return Result<array<string, mixed>>
     */
    public function presetSnapshotOptions(int $jobId): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT options_json, task_key FROM job_preset_snapshots WHERE job_id = :job_id AND position = 0',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'presetSnapshotOptions',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }
        $row = $result->getValue();
        $optionsJson = RowCast::string($row['options_json'] ?? null);
        $options = trim($optionsJson) === '' ? [] : Json::decodeStored($optionsJson, $jsonError);
        if (!is_array($options) || array_filter(array_keys($options), is_int(...)) !== []) {
            $this->logger->warning(StoredJsonProblem::row('job_preset_snapshots', 'options_json', $jobId . ':position=0', $jsonError ?? 'Expected an array or object.', 'no options'), LogCategory::forClass(self::class));
            $options = [];
        }
        $options = SavedTaskOptions::asRan($this->taskRegistry->get(RowCast::string($row['task_key'] ?? null)), Cast::toStringKeyedArray($options));

        /** @var Result<array<string, mixed>> $success */
        $success = Result::successWithArray($options, 'Preset snapshot options loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $success;
    }

    /**
     * Run counts per status within a source, range and kind.
     *
     * @return Result<array<string, int>>
     */
    public function summarizeByStatus(
        ?string $triggerSource = null,
        ?string $historySince = null,
        TaskDashboardKind $kind = TaskDashboardKind::All,
    ): Result {
        $summary = $this->summarizeHistory(new TaskHistoryFilter(triggerSource: $triggerSource, historySince: $historySince, kind: $kind));
        if ($summary->isFailure()) {
            return $summary;
        }

        return Result::successWithArray($summary->getValue()->counts, 'Status summary built.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The counts the Task Dashboard shows beside a history filter.
     *
     * The status counts and the unreviewed error counts read the source, range and kind and
     * ignore the status and the search, so the chips stay put while the list changes. The
     * reviewed and older counts read the whole filter, and only an error filter asks for them.
     *
     * @return Result<TaskHistorySummary>
     */
    public function summarizeHistory(TaskHistoryFilter $filter): Result
    {
        $startedAt = $this->monotonicClock->now();
        $sql = 'SELECT status, COUNT(1) AS cnt, SUM(reviewed_at IS NULL) AS unreviewed FROM "jobs"';
        $where = [];
        $params = [];
        $this->addTriggerSourceFilter($where, $params, $filter->triggerSource);
        $this->addHistoryRangeFilter($where, $params, $filter->historySince);
        $this->addKindFilter($where, $params, $filter->kind);
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' GROUP BY status';

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $sql,
            $params,
            'summarizeByStatus',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $counts = [];
        $unreviewed = [];
        foreach ($fetchResult->getValue() as $row) {
            $status = RowCast::string($row['status'] ?? '');
            $counts[$status] = RowCast::int($row['cnt'] ?? 0);
            if (in_array($status, self::ERROR_STATUSES, true)) {
                $unreviewed[$status] = RowCast::int($row['unreviewed'] ?? 0);
            }
        }

        $reviewedMatching = 0;
        $olderUnreviewed = 0;
        if ($filter->isErrorFilter()) {
            $reviewedResult = $this->countReviewMatches($filter, true, $filter->historySince, false);
            if ($reviewedResult->isFailure()) {
                return $reviewedResult;
            }
            $reviewedMatching = $reviewedResult->getValue();

            $since = $filter->historySince !== null ? trim($filter->historySince) : '';
            if ($since !== '') {
                $olderResult = $this->countReviewMatches($filter, false, $since, true);
                if ($olderResult->isFailure()) {
                    return $olderResult;
                }
                $olderUnreviewed = $olderResult->getValue();
            }
        }

        $this->logger->debug(sprintf(
            'summarizeByStatus completed in %.2f ms (trigger_source=%s statuses=%s).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            $filter->triggerSource === null || trim($filter->triggerSource) === '' ? 'any' : trim($filter->triggerSource),
            CountFormatter::format(count($counts)),
        ), LogCategory::forClass(self::class));

        return Result::successWithObject(
            new TaskHistorySummary($counts, $unreviewed, $reviewedMatching, $olderUnreviewed),
            'Status summary built.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Counts the runs an error filter matches that are reviewed, or unreviewed, within the
     * range or, with `$beforeRange`, finished before it.
     *
     * @return Result<int>
     */
    private function countReviewMatches(TaskHistoryFilter $filter, bool $reviewed, ?string $since, bool $beforeRange): Result
    {
        $where = [];
        $params = [];
        $this->addStatusFilter($where, $params, $filter->normalizedStatus());
        $this->addTriggerSourceFilter($where, $params, $filter->triggerSource);
        $this->addSearchFilter($where, $params, $filter->search !== null ? trim($filter->search) : '', $filter->matchingTaskKeys);
        $this->addKindFilter($where, $params, $filter->kind);
        $where[] = $reviewed ? 'reviewed_at IS NOT NULL' : 'reviewed_at IS NULL';
        if ($beforeRange) {
            $where[] = 'COALESCE(finished_at, canceled_at, updated_at, created_at) < :history_since';
            $params[':history_since'] = [trim((string) $since), SQLITE3_TEXT];
        } else {
            $this->addHistoryRangeFilter($where, $params, $since);
        }

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(1) AS cnt FROM "jobs" WHERE ' . implode(' AND ', $where),
            $params,
            $reviewed ? 'countReviewedMatches' : 'countOlderUnreviewed',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @param string|null $status Filter by status (null = any).
     * @param string|null $triggerSource Filter by trigger source (null = any).
     * @param string|null $search Optional LIKE term matched against task_key,
     *                                   job id (with optional # prefix), log/error text,
     *                                   and target_paths_json.
     * @param string|null $historySince Inclusive UTC cutoff for terminal jobs;
     *                                  active jobs are never hidden by it.
     * @param TaskDashboardKind $kind Whether user tasks, system tasks or both are counted.
     * @param list<string> $matchingTaskKeys Task keys whose labels match the search.
     * @return Result<int>
     */
    public function countJobs(
        ?string $status = null,
        ?string $triggerSource = null,
        ?string $search = null,
        ?string $historySince = null,
        TaskDashboardKind $kind = TaskDashboardKind::All,
        array $matchingTaskKeys = [],
    ): Result {
        return $this->countHistory(new TaskHistoryFilter($status, $triggerSource, $search, $historySince, $kind, $matchingTaskKeys, showReviewed: true));
    }

    /** @return Result<int> The number of runs a history filter matches. */
    public function countHistory(TaskHistoryFilter $filter): Result
    {
        $sql = 'SELECT COUNT(1) AS cnt FROM "jobs"';
        $where = [];
        $params = [];
        $this->addHistoryFilter($where, $params, $filter);
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        return $this->sqliteStatementRunner->fetchScalarInt(
            $sql,
            $params,
            'countJobs',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Adds every predicate of a history filter, the reviewed mark included.
     *
     * @param list<string> $where
     * @param array<string, array{0: int|string|float|null, 1: int}> $params
     */
    private function addHistoryFilter(array &$where, array &$params, TaskHistoryFilter $filter): void
    {
        $this->addStatusFilter($where, $params, $filter->normalizedStatus());
        $this->addTriggerSourceFilter($where, $params, $filter->triggerSource);
        $this->addSearchFilter($where, $params, $filter->search !== null ? trim($filter->search) : '', $filter->matchingTaskKeys);
        $this->addHistoryRangeFilter($where, $params, $filter->historySince);
        $this->addKindFilter($where, $params, $filter->kind);
        if ($filter->hidesReviewed()) {
            $where[] = 'reviewed_at IS NULL';
        }
    }

    /**
     * @param list<string> $where
     * @param array<string, array{0: int|string|float|null, 1: int}> $params
     */
    private function addTriggerSourceFilter(array &$where, array &$params, ?string $triggerSource): void
    {
        if ($triggerSource === null || trim($triggerSource) === '') {
            return;
        }
        $where[] = 'trigger_source = :trigger_source';
        $params[':trigger_source'] = [trim($triggerSource), SQLITE3_TEXT];
    }

    /**
     * Match stored task keys and text alongside the task labels resolved by the registry.
     *
     * Every word matches independently, and double quotes keep a phrase together.
     * Error runs also match the failure text of their retained failed files.
     *
     * @param list<string> $where
     * @param array<string, array{0: int|string|float|null, 1: int}> $params
     * @param list<string> $matchingTaskKeys
     */
    private function addSearchFilter(array &$where, array &$params, string $searchTerm, array $matchingTaskKeys): void
    {
        if ($searchTerm === '') {
            return;
        }

        $allocator = new SqlPlaceholderAllocator('history_search');
        $definitions = $this->taskRegistry->all();
        foreach (TaskHistorySearch::words($searchTerm) as $word) {
            $like = $allocator->next();
            $idLike = $allocator->next();
            $params[$like] = [LikePattern::contains($word), SQLITE3_TEXT];
            $params[$idLike] = [LikePattern::contains(ltrim($word, '#')), SQLITE3_TEXT];
            $matches = ['CAST(id AS TEXT) LIKE ' . $idLike . " ESCAPE '\\'"];
            $text = "concat_ws(char(10), task_key, error_message, latest_log_line, (SELECT i.target_paths_json FROM job_inputs i WHERE i.job_id = jobs.id), target_summary, failure_cause, deadline_reason, trigger_source, replace(status, '_', ' '), review_source)";
            $matches[] = $text . ' LIKE ' . $like . " ESCAPE '\\'";
            if (preg_match('/[0-9]/', $word) === 1) {
                $matches[] = 'concat_ws(char(10), created_at, updated_at, started_at, finished_at, not_before) LIKE ' . $like . " ESCAPE '\\'";
            }
            $matches[] = 'CAST(retry_of_job_id AS TEXT) LIKE ' . $idLike . " ESCAPE '\\'";
            $matches[] = '(schedule_id IS NOT NULL AND EXISTS (SELECT 1 FROM schedules hs WHERE hs.id = jobs.schedule_id AND hs.schedule_name LIKE ' . $like . " ESCAPE '\\'))";
            if (stripos('Reviewed', $word) !== false) {
                $matches[] = 'reviewed_at IS NOT NULL';
            }
            if (stripos('Dry run', $word) !== false) {
                $matches[] = "COALESCE(json_extract(options_json, '$.dry_run'), 0) = 1";
            }
            $keys = $matchingTaskKeys;
            foreach ($definitions as $definition) {
                if (stripos($definition->getLabel(), $word) !== false) {
                    $keys[] = $definition->getKey();
                }
            }
            if ($keys !== []) {
                $in = SqlFragment::inList('task_key', array_values(array_unique($keys)), $allocator);
                $params += $in->bindings;
                $matches[] = $in->sql;
            }
            $origins = TaskHistorySearch::origins($word);
            if ($origins !== []) {
                $in = SqlFragment::inList('origin', $origins, $allocator);
                $params += $in->bindings;
                $matches[] = $in->sql;
            }
            $matches[] = "(status IN ('" . implode("', '", self::ERROR_STATUSES) . "')"
                . ' AND EXISTS (SELECT 1 FROM "runtime"."job_listed_files" l JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id'
                . ' WHERE l.job_id = jobs.id AND ' . TaskMonitorTab::Failed->predicate()
                . ' AND (tfh.report_json LIKE ' . $like . " ESCAPE '\\' OR tfh.raw_output LIKE " . $like . " ESCAPE '\\')))";
            $where[] = '(' . implode(' OR ', $matches) . ')';
        }
    }

    /**
     * Add the dashboard's rolling terminal-history cutoff while keeping every
     * currently active job visible, even when it began before the range.
     *
     * @param list<string> $where
     * @param array<string, array{0: int|string|float|null, 1: int}> $params
     */
    private function addHistoryRangeFilter(array &$where, array &$params, ?string $historySince): void
    {
        $historySince = $historySince !== null ? trim($historySince) : '';
        if ($historySince === '') {
            return;
        }

        $where[] = '(status IN (' . implode(', ', array_map(
            static fn(string $status): string => "'" . $status . "'",
            self::activeStatuses(),
        )) . ') OR COALESCE(finished_at, canceled_at, updated_at, created_at) >= :history_since)';
        $params[':history_since'] = [$historySince, SQLITE3_TEXT];
    }

    /**
     * Adds the dashboard's user or system task filter, which matches the registry's system keys.
     *
     * @param list<string> $where
     * @param array<string, array{0: int|string|float|null, 1: int}> $params
     */
    private function addKindFilter(array &$where, array &$params, TaskDashboardKind $kind): void
    {
        if ($kind === TaskDashboardKind::All) {
            return;
        }

        $systemKeys = $this->taskRegistry->systemKeys();
        if ($systemKeys === []) {
            $where[] = $kind === TaskDashboardKind::System ? '0' : '1';
            return;
        }
        $in = SqlFragment::placeholders($systemKeys, new SqlPlaceholderAllocator('system_key'), SQLITE3_TEXT);
        $where[] = 'task_key ' . ($kind === TaskDashboardKind::System ? 'IN' : 'NOT IN') . ' (' . $in->sql . ')';
        $params = [...$params, ...$in->bindings];
    }

    /**
     * Add one literal status predicate or one of the dashboard's grouped predicates.
     *
     * @param list<string> $where
     * @param array<string, array{0: int|string|float|null, 1: int}> $params
     */
    private function addStatusFilter(array &$where, array &$params, string $status): void
    {
        if ($status === '') {
            return;
        }

        if ($status === self::ACTIVE_PSEUDO_STATUS || $status === self::ERROR_PSEUDO_STATUS) {
            $statuses = $status === self::ACTIVE_PSEUDO_STATUS ? self::activeStatuses() : self::ERROR_STATUSES;
            $where[] = 'status IN (' . implode(', ', array_map(
                static fn(string $value): string => "'" . $value . "'",
                $statuses,
            )) . ')';
            return;
        }

        $where[] = 'status = :status';
        $params[':status'] = [$status, SQLITE3_TEXT];
    }

    /** @return Result<int> */

    public function countActiveJobs(): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(1) AS cnt FROM \"jobs\" WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ status IN (" . JobLifecycle::activeSqlList(includeQueued: true) . ")",
            [],
            'countActiveJobs',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many runs are running or waiting to run now, and when the first run that waits for its
     * start time starts, one seek of the status index. The top bar's count reads it, which leaves
     * out a run that waits for its start time, as {@see StartTimeWait} decides, because that run
     * is not supposed to run yet. {@see self::countActiveJobs()} still counts every unfinished run.
     *
     * @return Result<RunsDueNow>
     */
    public function countRunsDueNow(): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            /* sql-identifier: the whole statement is built by runsDueNowCountSql() from JobLifecycle enum cases and StartTimeWait */
            self::runsDueNowCountSql(),
            [],
            'countRunsDueNow',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue() ?? [];
        $nextStart = RowCast::nullableString($found['next_start'] ?? null);

        return Result::successWithObject(
            new RunsDueNow(RowCast::int($found['due'] ?? null), $nextStart === null ? null : DbClock::parse($nextStart)),
            'Runs due now counted.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a run is running now, not waiting in the queue, one seek of the status index.
     *
     * @return Result<bool>
     */
    public function hasRunningRun(): Result
    {
        $read = $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT EXISTS (SELECT 1 FROM \"jobs\" WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ status IN (" . JobLifecycle::activeSqlList() . "))",
            [],
            'hasRunningRun',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithBool($read->getValue() === 1);
    }

    /**
     * The ID of the newest job, or 0 when there is none, one seek of the primary key, so a
     * caller looking every few seconds can tell that a job came and went between two looks.
     *
     * @return Result<int>
     */
    public function newestJobId(): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COALESCE(MAX(id), 0) AS cnt FROM "jobs"',
            [],
            'newestJobId',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */

    public function countActiveByTaskKey(string $taskKey): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(1) AS cnt FROM \"jobs\" WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ task_key = :task_key AND status IN (" . JobLifecycle::activeSqlList(includeQueued: true) . ")",
            [':task_key' => [$taskKey, SQLITE3_TEXT]],
            'countActiveByTaskKey',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every run of a task that has not ended, queued ones included, with no limit, because a
     * caller keeps the files each one still waits for.
     *
     * @return Result<list<TaskJob>>
     */
    public function unfinishedOf(string $taskKey): Result
    {
        /* sql-identifier: lifecycle values come from JobLifecycle enum cases */
        return $this->fetchJobs(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" WHERE task_key = :task_key AND status IN (' . JobLifecycle::activeSqlList(includeQueued: true) . ') ORDER BY id',
            [':task_key' => [$taskKey, SQLITE3_TEXT]],
            'unfinishedOf',
        );
    }

    /**
     * Every run of these tasks that has not ended and does not wait for a start time, the first
     * queued in front and with no limit, because the page that asks shows each run a series is part
     * of, and a limit would leave one out while many others wait.
     *
     * @param list<string> $taskKeys
     * @return Result<list<TaskJob>>
     */
    public function listDueNowOf(array $taskKeys): Result
    {
        if ($taskKeys === []) {
            return Result::successWithArray([], 'No task asked about.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $keys = SqlFragment::inList('task_key', $taskKeys, new SqlPlaceholderAllocator());

        /* sql-identifier: lifecycle values come from JobLifecycle enum cases, the wait condition from StartTimeWait, and the keys are a bound list */
        return $this->fetchJobs(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" INDEXED BY idx_jobs_status WHERE status IN (' . self::activeStatusList() . ') AND '
                . StartTimeWait::dueSql() . ' AND ' . $keys->sql . ' ORDER BY id',
            $keys->bindings,
            'listDueNowOf',
        );
    }

    /**
     * Whether the newest run of a task that has ended failed. A task with no ended run has not
     * failed.
     *
     * @return Result<bool>
     */
    public function lastEndedRunFailed(string $taskKey): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT status FROM "jobs" WHERE task_key = :task_key AND finished_at IS NOT NULL ORDER BY id DESC',
            [':task_key' => [$taskKey, SQLITE3_TEXT]],
            'lastEndedRunFailed',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        $failed = $found !== null && RowCast::string($found['status'] ?? null) === JobLifecycle::Failed->value;

        return Result::successWithBool($failed, 'The newest ended run of the task read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many runs wait in the queue and how many are working, which counts starting and
     * winding down. Both seek `idx_jobs_status`. A queued run that waits for its start time, as
     * {@see StartTimeWait} decides, is not counted, because it is not supposed to run yet, so the
     * API's system summary never shows a dashboard a task that waits all day for midnight.
     *
     * @return Result<array{queued: int, running: int}>
     */
    public function countUnfinished(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT status, COUNT(1) AS cnt FROM "jobs" WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases, and the wait condition from StartTimeWait */ status IN ('
                . JobLifecycle::activeSqlList(includeQueued: true) . ') AND ' . StartTimeWait::dueSql() . ' GROUP BY status',
            [],
            'countUnfinished',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $counts = ['queued' => 0, 'running' => 0];
        foreach ($rows->getValue() as $row) {
            $bucket = RowCast::string($row['status'] ?? null) === JobLifecycle::Queued->value ? 'queued' : 'running';
            $counts[$bucket] += RowCast::int($row['cnt'] ?? null);
        }

        return Result::successWithArray($counts, 'Unfinished runs counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run that finished last, a canceled one included, or null before any has. It seeks
     * `idx_jobs_finished`.
     *
     * @return Result<TaskJob|null>
     */
    public function latestFinished(): Result
    {
        $id = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM "jobs" WHERE finished_at IS NOT NULL ORDER BY finished_at DESC, id DESC',
            [],
            'latestFinished',
            LogCategory::forClass(self::class),
        );
        if ($id->isFailure()) {
            return $id;
        }
        $row = $id->getValue();
        if (!is_array($row)) {
            return Result::successWithNullableObject(null, TaskJob::class, 'No run has finished.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $job = $this->getById(RowCast::int($row['id'] ?? null));
        if ($job->isFailure()) {
            return $job;
        }

        return Result::successWithNullableObject($job->getValue(), TaskJob::class, 'Latest finished run read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The progress of the library scan working now, the furthest along when several are, or
     * null when none is. A queued scan is not working yet.
     *
     * @return Result<int|null>
     */
    public function activeScanPercent(): Result
    {
        $scanKeys = array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $this->taskRegistry->scanFamily());
        if ($scanKeys === []) {
            return Result::successWithNullableInt(null, 'No scan task is registered.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($scanKeys, new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(1) AS cnt, MAX(percent) AS percent FROM "jobs"
              WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ status IN (' . JobLifecycle::activeSqlList() . ')
                AND task_key IN (' . $in->sql . ')',
            $in->bindings,
            'activeScanPercent',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue() ?? [];
        if (RowCast::int($found['cnt'] ?? null) === 0) {
            return Result::successWithNullableInt(null, 'No scan is working.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithNullableInt(RowCast::int($found['percent'] ?? null), 'A scan is working.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many failed runs and runs that ended with errors nobody marked reviewed, the count
     * the Task Dashboard's review filter shows. It seeks `idx_jobs_status` for the two statuses.
     * The partial `idx_jobs_unreviewed_errors` stays out of reach, because the unary `+` that
     * would keep `idx_jobs_status` out also hides the condition the partial index needs.
     *
     * @return Result<int>
     */
    public function countUnreviewedFailures(): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(1) AS cnt FROM \"jobs\" WHERE status IN ('failed', 'completed_with_errors') AND reviewed_at IS NULL",
            [],
            'countUnreviewedFailures',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Counts jobs of a task that reached a terminal state within the last $seconds.
     *
     * It pairs with {@see self::countActiveByTaskKey()} to answer whether this task ran
     * recently, which is the question a self-relaunching auto trigger asks, because nothing
     * being active is also true in the instant between two runs of a spin loop.
     * The timestamps are written as `CURRENT_TIMESTAMP`, so the comparison is
     * UTC-to-UTC; the COALESCE mirrors the history filter, because a canceled job
     * carries `canceled_at` and only a crashed one falls through to `updated_at`.
     *
     * @return Result<int>
     */
    public function countFinishedWithinSeconds(string $taskKey, int $seconds): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(1) AS cnt FROM "jobs"
              WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ task_key = :task_key
                AND status NOT IN (' . implode(', ', array_map(
                static fn(string $status): string => "'" . $status . "'",
                self::activeStatuses(),
            )) . ')
                AND COALESCE(finished_at, canceled_at, updated_at, created_at) >= datetime(\'now\', :cutoff)',
            [
                ':task_key' => [$taskKey, SQLITE3_TEXT],
                ':cutoff' => ['-' . max(0, $seconds) . ' seconds', SQLITE3_TEXT],
            ],
            'countFinishedWithinSeconds',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The scan-family run that finished last with its work done, completed or completed with
     * errors, with its task key and the time it finished, or an empty array before any has.
     * A failed or canceled scan is left out, because it did not settle what it read.
     * {@see \App\Tasks\System\ScanFeedFollowUpDuty} reads it every 15 seconds, and it seeks
     * `idx_jobs_finished`.
     *
     * @return Result<array{id: int, task_key: string, finished_at: string}|array{}>
     */
    public function latestFinishedScan(): Result
    {
        $scanKeys = array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $this->taskRegistry->scanFamily());
        if ($scanKeys === []) {
            return Result::successWithArray([], 'No scan task is registered.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($scanKeys, new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, task_key, finished_at FROM "jobs"
              WHERE finished_at IS NOT NULL
                AND status IN (\'completed\', \'completed_with_errors\')
                AND task_key IN (' . $in->sql . ')
              ORDER BY finished_at DESC, id DESC',
            $in->bindings,
            'latestFinishedScan',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if (!is_array($found) || $found === []) {
            return Result::successWithArray([], 'No scan has finished.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(
            ['id' => RowCast::int($found['id'] ?? null), 'task_key' => RowCast::string($found['task_key'] ?? null), 'finished_at' => RowCast::string($found['finished_at'] ?? null)],
            'Latest finished scan read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many runs of a task were queued or started at or after `$since`, a naive-UTC time.
     *
     * @return Result<int>
     */
    public function countCreatedSince(string $taskKey, string $since): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(1) AS cnt FROM "jobs" WHERE task_key = :task_key AND created_at >= :since',
            [':task_key' => [$taskKey, SQLITE3_TEXT], ':since' => [$since, SQLITE3_TEXT]],
            'countCreatedSince',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The runs of a task that were queued or started at or after `$since`, a naive-UTC time, oldest first.
     *
     * @return Result<list<TaskJob>>
     */
    public function createdSince(string $taskKey, string $since): Result
    {
        return $this->fetchJobs(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs" WHERE task_key = :task_key AND created_at >= :since ORDER BY id',
            [':task_key' => [$taskKey, SQLITE3_TEXT], ':since' => [$since, SQLITE3_TEXT]],
            'createdSince',
        );
    }

    /**
     * When the run of the task that a person stopped last started, a DbClock time, or when it was
     * stopped for one that never started, and '' when a person stopped no run of it. What was owed to
     * the task by then is what the person stopped. A run that ended because Tabularr was stopped or
     * updated is canceled too, but nobody asked for its end, so it is left out.
     *
     * @return Result<string>
     */
    public function latestStopByAPerson(string $taskKey): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT MAX(COALESCE(started_at, canceled_at, finished_at, created_at)) AS at FROM "jobs" WHERE task_key = :task_key AND status = :canceled AND cancel_requested_at IS NOT NULL',
            [':task_key' => [$taskKey, SQLITE3_TEXT], ':canceled' => [JobLifecycle::Canceled->value, SQLITE3_TEXT]],
            'latestStopByAPerson',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithString(RowCast::string($row->getValue()['at'] ?? null));
    }

    /**
     * The most recent scan-family job that ran to completion, or null when none ever has.
     *
     * This is what lets the media table tell its two empty states apart. No rows has two
     * causes that look identical: nothing has scanned yet, and a scan ran and indexed
     * nothing. An overlay showing the first message for both tells a user who has just
     * scanned 942 files that the scan has not started, and sends them looking for a scan
     * that finished.
     *
     * `result_skipped` rides along, because it is the difference between an empty library
     * and one where every file was refused, which
     * {@see \App\Library\Scanner\ScanOutcomeSentence} words, and the id rides along
     * because the closing sentence explaining why lives on that job.
     *
     * Only `completed` counts, because a failed or canceled scan proves nothing about the
     * library.
     *
     * @return Result<array{id: int, skipped: int}|array{}> Empty when no scan has ever
     *         completed, which is the genuine "Scan not started." case.
     */
    public function latestCompletedScanJob(): Result
    {
        $scanKeys = array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $this->taskRegistry->scanFamily());
        if ($scanKeys === []) {
            return Result::successWithArray([], 'No scan task is registered.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($scanKeys, new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, result_skipped FROM "jobs"
              WHERE status = \'completed\'
                AND task_key IN (' . $in->sql . ')
              ORDER BY COALESCE(finished_at, updated_at, created_at) DESC',
            $in->bindings,
            'latestCompletedScanJob',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if (!is_array($row) || $row === []) {
            return Result::successWithArray([], 'No completed scan job yet.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(
            ['id' => RowCast::int($row['id'] ?? null), 'skipped' => RowCast::int($row['result_skipped'] ?? null)],
            'Latest completed scan job read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The scans that ended failed, canceled, or completed with errors at or after `$since`, a
     * naive-UTC time, newest first and at most 1,000, which {@see UnfinishedFirstScans} reads to
     * tell whether a scan cut off a first scan that has started. A scan that completed with
     * errors is read, because a root it could not open stays unstamped. A completed scan is left
     * out, because it proves the scan reached its end.
     *
     * @return Result<list<TaskJob>>
     */
    public function scansEndedShortSince(string $since): Result
    {
        $scanKeys = array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $this->taskRegistry->scanFamily());
        if ($scanKeys === []) {
            /** @var Result<list<TaskJob>> $none */
            $none = Result::successWithArray([], 'No scan task is registered.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $none;
        }
        $in = SqlFragment::placeholders($scanKeys, new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT ' . self::JOB_COLUMNS . ' FROM "jobs"
              WHERE status IN (:failed, :canceled, :with_errors)
                AND task_key IN (' . $in->sql . ')
                AND finished_at >= :since
              ORDER BY id DESC LIMIT 1000',
            $in->bindings + [
                ':failed'      => [JobLifecycle::Failed->value, SQLITE3_TEXT],
                ':canceled'    => [JobLifecycle::Canceled->value, SQLITE3_TEXT],
                ':with_errors' => [JobLifecycle::CompletedWithErrors->value, SQLITE3_TEXT],
                ':since'       => [$since, SQLITE3_TEXT],
            ],
            'scansEndedShortSince',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $jobs = [];
        $inputs = $this->inputs->ofOneRead($fetched->getValue(), $this->resultHandler);
        foreach ($fetched->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__, $inputs);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $jobs[] = $decoded->getValue();
        }

        /** @var Result<list<TaskJob>> $result */
        $result = Result::successWithArray($jobs, 'Scans that ended short listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The ended runs of some tasks and the paths each was given, newest first and at most 500.
     * `$workingAt` keeps the runs that were at work at that UTC moment, both ends included.
     *
     * @param non-empty-list<string> $taskKeys
     * @return Result<list<array{id: int, created_at: string, target_paths: list<string>}>>
     */
    public function endedRunsOf(array $taskKeys, ?string $workingAt = null): Result
    {
        $in = SqlFragment::placeholders($taskKeys, new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, created_at, ' . self::TARGET_PATHS_COLUMN . ' FROM "jobs"
              WHERE finished_at IS NOT NULL
                AND task_key IN (' . $in->sql . ')
                AND (:working_at IS NULL OR (started_at <= :working_at AND finished_at >= :working_at))
              ORDER BY id DESC LIMIT 500',
            $in->bindings + [':working_at' => $workingAt === null ? [null, SQLITE3_NULL] : [$workingAt, SQLITE3_TEXT]],
            'endedRunsOf',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $runs = [];
        $inputs = $this->inputs->ofOneRead($fetched->getValue(), $this->resultHandler);
        foreach ($fetched->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__, $inputs);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $job = $decoded->getValue();
            $runs[] = ['id' => $job->id, 'created_at' => $job->createdAt, 'target_paths' => $job->targetPaths];
        }

        return Result::successWithArray($runs, 'Ended runs listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Sets a stuck run's status by hand, for a run whose worker is gone. It changes only
     * unfinished runs, and leaves a finished run and a run whose worker may be alive as
     * they are, so it never rewrites history or orphans a live worker. Cancel stops a live one.
     *
     * @param list<int> $jobIds
     * @param string $status One of: completed, failed, canceled.
     * @return Result<array{changed: int, finished: int, live: int}> Runs changed, runs left
     *     because they had finished, and runs left because their worker may be alive.
     */
    public function bulkSetStatus(array $jobIds, string $status): Result
    {
        $normalized = strtolower(trim($status));
        if (!in_array($normalized, ['completed', 'failed', 'canceled'], true)) {
            return Result::invalidArgumentFailure('bulkSetStatus: status must be completed, failed, or canceled.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $jobIds = array_values(array_unique(array_filter(array_map(static fn($v): int => Cast::toInt($v), $jobIds), static fn(int $id): bool => $id > 0)));
        if ($jobIds === []) {
            /** @var Result<array{changed: int, finished: int, live: int}> $none */
            $none = Result::successWithArray(['changed' => 0, 'finished' => 0, 'live' => 0], 'bulkSetStatus: no job IDs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $none;
        }

        $jobIdsJson = Json::encodeValue($jobIds);
        if ($jobIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode SQL parameter job IDs as JSON: ' . json_last_error_msg());
        }

        // The read, the liveness probe and the write share one write transaction, so a worker
        // that claims a queued run in between cannot have its fresh claim overwritten.
        /** @var Result<array{changed: int, finished: int, live: int}> $result */
        $result = $this->transactionRunner->runSavepoint(
            fn(): Result => $this->setStuckRunsStatus($jobIdsJson, $normalized),
            'TaskJobRepository bulkSetStatus',
        );
        if ($result->isFailure()) {
            return $result;
        }
        $counts = $result->getValue();
        $this->logger->log($counts['changed'] > 0 ? LogLevel::Info : LogLevel::Debug, sprintf('Changed %s jobs to %s. Left %s finished jobs and %s jobs whose workers may still be alive.', CountFormatter::format($counts['changed']), $normalized, CountFormatter::format($counts['finished']), CountFormatter::format($counts['live'])), LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * The body of {@see bulkSetStatus()}, which runs inside its transaction.
     *
     * @return Result<array{changed: int, finished: int, live: int}>
     */
    private function setStuckRunsStatus(string $idsJson, string $status): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, status, worker_pid, worker_start_mark, updated_at, deadline_clock FROM "jobs" WHERE id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$idsJson, SQLITE3_TEXT]],
            'bulkSetStatus read',
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $now = time();
        $stuck = [];
        $finished = 0;
        $live = 0;
        foreach ($rowsResult->getValue() as $row) {
            $rowStatus = JobLifecycle::tryFrom(RowCast::string($row['status'] ?? ''));
            if ($rowStatus === null || !$rowStatus->isUnfinished()) {
                $finished++;
                continue;
            }
            // A queued run has no worker yet, so only a claimed one can still be working.
            if ($rowStatus->isActive() && RunWorkerLiveness::mayBeAlive(
                new ProcessIdentity(RowCast::int($row['worker_pid'] ?? 0), RowCast::string($row['worker_start_mark'] ?? '')),
                RowCast::string($row['updated_at'] ?? ''),
                $now,
                RunWorkerLiveness::startBy($rowStatus, $row),
            )) {
                $live++;
                continue;
            }
            $stuck[] = RowCast::int($row['id'] ?? 0);
        }
        if ($stuck === []) {
            /** @var Result<array{changed: int, finished: int, live: int}> $unchanged */
            $unchanged = Result::successWithArray(['changed' => 0, 'finished' => $finished, 'live' => $live], 'No stuck runs to change.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $unchanged;
        }

        // A run marked completed reads 100 percent, and one marked failed or canceled keeps
        // how far it got.
        $endsFull = JobLifecycle::statusEndsAtFullPercent($status);
        $canceledClause = $status === 'canceled'
            ? ', cancel_requested_at = COALESCE(cancel_requested_at, CURRENT_TIMESTAMP), canceled_at = COALESCE(canceled_at, CURRENT_TIMESTAMP)'
            : '';
        $unfinished = JobLifecycle::activeSqlList(true);

        $stuckIdsJson = Json::encodeValue($stuck);
        if ($stuckIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        /* sql-identifier: the clause is one of two literals, and JobLifecycle::activeSqlList() spells its own enum cases */
        $updateResult = $this->sqliteStatementRunner->execute(
            'UPDATE "jobs"
                SET status = :status, percent = CASE WHEN :ends_full = 1 THEN 100 ELSE percent END, finished_at = COALESCE(finished_at, CURRENT_TIMESTAMP), updated_at = CURRENT_TIMESTAMP'
            . $canceledClause
            . ' WHERE id IN (SELECT value FROM json_each(:ids)) AND status IN (' . $unfinished . ')',
            [
                ':status'  => [$status, SQLITE3_TEXT],
                ':ends_full' => [$endsFull ? 1 : 0, SQLITE3_INTEGER],
                ':ids'     => [$stuckIdsJson, SQLITE3_TEXT],
            ],
            'bulkSetStatus',
            LogCategory::forClass(self::class),
        );
        if ($updateResult->isFailure()) {
            return $updateResult;
        }

        /** @var Result<array{changed: int, finished: int, live: int}> $changed */
        $changed = Result::successWithArray(
            ['changed' => $updateResult->getValue(), 'finished' => $finished, 'live' => $live],
            'Bulk status updated.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $changed;
    }

    /**
     * Marks runs reviewed, or clears the mark, and returns how many rows changed.
     *
     * Marking touches only failed and completed-with-errors runs that are unreviewed, so a run
     * reviewed earlier keeps its first source. Clearing touches only reviewed error runs.
     * Neither changes `updated_at`, because the history sorts by it and the run itself did not
     * change.
     *
     * @param list<int> $jobIds
     * @return Result<int>
     */
    public function setReviewed(array $jobIds, bool $reviewed, ReviewSource $source): Result
    {
        $jobIds = array_values(array_unique(array_filter($jobIds, static fn(int $id): bool => $id > 0)));
        if ($jobIds === []) {
            return Result::successWithInt(0, 'setReviewed: no job IDs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $errorStatuses = "'" . implode("', '", self::ERROR_STATUSES) . "'";
        $jobIdsJson = Json::encodeValue($jobIds);
        if ($jobIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        $params = [':ids' => [$jobIdsJson, SQLITE3_TEXT]];
        if ($reviewed) {
            $sql = 'UPDATE "jobs" SET reviewed_at = CURRENT_TIMESTAMP, review_source = :source
                     WHERE id IN (SELECT value FROM json_each(:ids))
                       AND status IN (' . $errorStatuses . ') AND reviewed_at IS NULL';
            $params[':source'] = [$source->value, SQLITE3_TEXT];
        } else {
            $sql = 'UPDATE "jobs" SET reviewed_at = NULL, review_source = NULL
                     WHERE id IN (SELECT value FROM json_each(:ids))
                       AND status IN (' . $errorStatuses . ') AND reviewed_at IS NOT NULL';
        }

        /* sql-identifier: the status list spells the ERROR_STATUSES constant as literals */
        $result = $this->sqliteStatementRunner->execute($sql, $params, 'setReviewed', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            return $result;
        }

        $this->logger->log($result->getValue() > 0 ? LogLevel::Info : LogLevel::Debug, sprintf('%s of %s jobs were %s.', CountFormatter::format($result->getValue()), CountFormatter::format(count($jobIds)), $reviewed ? 'marked reviewed' : 'marked unreviewed'), LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * The retries of each given run, newest first, keyed by the run they retry.
     *
     * One read over `idx_jobs_retry_of` serves a page of history rows or one monitor.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, list<int>>>
     */
    public function retryIdsFor(array $jobIds): Result
    {
        $jobIds = array_values(array_unique(array_filter($jobIds, static fn(int $id): bool => $id > 0)));
        if ($jobIds === []) {
            return Result::successWithArray([], 'retryIdsFor: no job IDs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $jobIdsJson = Json::encodeValue($jobIds);
        if ($jobIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT retry_of_job_id, id FROM "jobs"
              WHERE retry_of_job_id IN (SELECT value FROM json_each(:ids))
              ORDER BY id DESC',
            [':ids' => [$jobIdsJson, SQLITE3_TEXT]],
            'retryIdsFor',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $retries = [];
        foreach ($rows->getValue() as $row) {
            $retries[RowCast::int($row['retry_of_job_id'] ?? null)][] = RowCast::int($row['id'] ?? null);
        }

        return Result::successWithArray($retries, 'Retries read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The retries of the given runs that Run Again started, see {@see TaskJob::RUN_AGAIN_OPTION}, so
     * a run's row and Run card say it ran again as them where a retry of some files says it was
     * retried. One read over `idx_jobs_retry_of`, as {@see retryIdsFor()} makes.
     *
     * @param list<int> $jobIds
     * @return Result<list<int>>
     */
    public function ranAgainIdsFor(array $jobIds): Result
    {
        $jobIds = array_values(array_unique(array_filter($jobIds, static fn(int $id): bool => $id > 0)));
        if ($jobIds === []) {
            return Result::successWithArray([], 'ranAgainIdsFor: no job IDs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $jobIdsJson = Json::encodeValue($jobIds);
        if ($jobIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT id FROM \"jobs\"
              WHERE retry_of_job_id IN (SELECT value FROM json_each(:ids))
                AND json_valid(options_json)
                AND json_extract(options_json, '$." . TaskJob::RUN_AGAIN_OPTION . "') = 1
              ORDER BY id DESC",
            [':ids' => [$jobIdsJson, SQLITE3_TEXT]],
            'ranAgainIdsFor',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue());

        return Result::successWithArray(array_values($ids), NameMark::fromStars('Runs started by *Run Again* read.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The runs that carry out the dry run `$jobId` for real, newest first. A dry run that Run
     * for Real stopped opens the newest one from its monitor, over `idx_jobs_real_run_of`.
     *
     * @return Result<list<int>>
     */
    public function realRunIdsOf(int $jobId): Result
    {
        if ($jobId < 1) {
            return Result::successWithArray([], 'realRunIdsOf: no job ID.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT id FROM "jobs" WHERE real_run_of_job_id = :id ORDER BY id DESC',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'realRunIdsOf',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue());

        return Result::successWithArray($ids, 'Real runs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The first clean later run of each given unreviewed error run, keyed by that run.
     *
     * A clean later run has the same task and target paths, a larger id, the status
     * `completed`, no error message and no dry run. The paths compare in their stored order
     * with backslashes and a trailing separator folded, which is what {@see PathNormalizer::normalize()}
     * changes. Reviewed runs and runs that are not errors get no entry.
     *
     * One statement answers the whole page, see LATER_SUCCESS_SQL. On a 30,000-job history,
     * 2026-10-17: 0.1 ms for the newest 100 runs, 19 ms for a month of errors, 66 ms for 100
     * errors reaching back to the oldest job. A per-row lookup through an index on
     * `(task_key, id)` measured 16 times slower, because a per-file task has thousands of
     * clean runs with other paths.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, int>>
     */
    public function laterSuccessesFor(array $jobIds): Result
    {
        $jobIds = array_values(array_unique(array_filter($jobIds, static fn(int $id): bool => $id > 0)));
        if ($jobIds === []) {
            return Result::successWithArray([], 'laterSuccessesFor: no job IDs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $jobIdsJson = Json::encodeValue($jobIds);
        if ($jobIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        $rows = $this->sqliteStatementRunner->fetchAll(
            self::LATER_SUCCESS_SQL,
            [':ids' => [$jobIdsJson, SQLITE3_TEXT]],
            'laterSuccessesFor',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $successes = [];
        foreach ($rows->getValue() as $row) {
            $successes[RowCast::int($row['job_id'] ?? null)] = RowCast::int($row['success_id'] ?? null);
        }

        return Result::successWithArray($successes, 'Later successes read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Permanently deletes finished jobs and their run data, and keeps every job that is still
     * active, still holds a staged output, or holds a rejected output that can still return.
     *
     * An active job's worker still writes its run, and a staged output's Accept runs with the
     * options its job recorded, so the foreign keys on `staged_outputs.job_id` and
     * `staged_output_rejections.job_id` refuse both deletes. One transaction chooses the jobs and deletes their run data and rows, so a job
     * kept here keeps its history too. A job's `job_settings` row, path locks and preset
     * snapshots go with it through their foreign keys.
     *
     * @param list<int> $jobIds
     * @return Result<array{deleted: int, kept: int, active: int}> The jobs deleted, the requested jobs kept for their staged outputs, and those kept because they are still active.
     */
    public function bulkDelete(array $jobIds): Result
    {
        $jobIds = array_values(array_filter(array_map(static fn($v): int => Cast::toInt($v), $jobIds), static fn(int $id): bool => $id > 0));
        if ($jobIds === []) {
            /** @var Result<array{deleted: int, kept: int, active: int}> $none */
            $none = Result::successWithArray(['deleted' => 0, 'kept' => 0, 'active' => 0], 'bulkDelete: no job IDs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $none;
        }

        $idsJson = Json::encodeValue($jobIds);
        if ($idsJson === null) {
            return Result::invalidJsonFailure('Could not encode SQL parameter job IDs as JSON: ' . json_last_error_msg());
        }

        $failure = null;
        $counts = null;
        $committed = $this->transactionRunner->runImmediate(
            function () use ($idsJson, &$failure, &$counts): bool {
                $deleted = $this->deleteFinishedJobs($idsJson);
                if ($deleted->isFailure()) {
                    $failure = $deleted;
                    return false;
                }
                $counts = $deleted->getValue();

                return true;
            },
            'TaskJobRepository bulkDelete',
        );
        if ($failure !== null) {
            return $failure;
        }
        if ($committed === false || $counts === null) {
            return Result::databaseFailure(
                $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'bulkDelete'),
            );
        }

        $this->logger->log($counts['deleted'] > 0 ? LogLevel::Info : LogLevel::Debug, sprintf('Deleted %s jobs. Kept %s jobs with staged outputs and %s active jobs.', CountFormatter::format($counts['deleted']), CountFormatter::format($counts['kept']), CountFormatter::format($counts['active'])), LogCategory::forClass(self::class));

        /** @var Result<array{deleted: int, kept: int, active: int}> $result */
        $result = Result::successWithArray($counts, 'Jobs deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The body of {@see bulkDelete()}, which runs inside its transaction.
     *
     * @return Result<array{deleted: int, kept: int, active: int}>
     */
    private function deleteFinishedJobs(string $idsJson): Result
    {
        $terminal = JobLifecycle::terminalSqlList();

        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $keptResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT COALESCE(SUM(status NOT IN (' . $terminal . ')), 0) AS active,
                    COALESCE(SUM(status IN (' . $terminal . ') AND (id IN (SELECT job_id FROM staged_outputs) OR id IN (SELECT job_id FROM staged_output_rejections))), 0) AS kept
               FROM "jobs" WHERE id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$idsJson, SQLITE3_TEXT]],
            'bulkDelete kept',
            LogCategory::forClass(self::class),
        );
        if ($keptResult->isFailure()) {
            return $keptResult;
        }
        $keptRow = $keptResult->getValue() ?? [];

        $deletable = 'SELECT id FROM "jobs" WHERE id IN (SELECT value FROM json_each(:ids))'
            . ' AND status IN (' . $terminal . ') AND id NOT IN (SELECT job_id FROM staged_outputs)'
            . ' AND id NOT IN (SELECT job_id FROM staged_output_rejections)';

        // The run data in runtime.db goes first, because nothing there references the job.
        foreach (['job_listed_files', 'job_file_reasons', 'job_files', 'job_data_groups', 'job_data_group_items', 'job_logs', 'job_awaited_outages'] as $childTable) {
            /* sql-identifier: the child tables are the literal list above, and the predicate is built from literals */
            $childStmt = $this->db->prepare('DELETE FROM "runtime"."' . $childTable . '" WHERE job_id IN (' . $deletable . ')');
            if ($childStmt === false) {
                return Result::databaseFailure('bulkDelete ' . $childTable . ' prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $childStmt->bindValue(':ids', $idsJson, SQLITE3_TEXT);
            if ($this->sqliteStatementRunner->executeWrite($childStmt, 'TaskJobRepository bulkDelete ' . $childTable) === false) {
                return Result::databaseFailure('bulkDelete ' . $childTable . ' failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        /* sql-identifier: the predicate is built from literals */
        $jobsStmt = $this->db->prepare('DELETE FROM "jobs" WHERE id IN (' . $deletable . ')');
        if ($jobsStmt === false) {
            return Result::databaseFailure('bulkDelete jobs prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $jobsStmt->bindValue(':ids', $idsJson, SQLITE3_TEXT);
        if ($this->sqliteStatementRunner->executeWrite($jobsStmt, 'TaskJobRepository bulkDelete jobs') === false) {
            return Result::databaseFailure('bulkDelete jobs failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<array{deleted: int, kept: int, active: int}> $result */
        $result = Result::successWithArray([
            'deleted' => $this->db->changes(),
            'kept'    => RowCast::int($keptRow['kept'] ?? null),
            'active'  => RowCast::int($keptRow['active'] ?? null),
        ], 'Jobs deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Produce an actionable error message, especially for SQLITE_READONLY
     * (permission) errors that will be shown directly to the end user.
     */
    private function formatDatabaseError(int $errorCode, string $rawMessage, string $operation): string
    {
        $dbPath = $this->mainDatabase->getDatabasePath();

        // Log detailed technical context server-side
        if (SqliteBusyRetry::isReadOnlyError($errorCode, $rawMessage)) {
            $this->logger->error(sprintf(
                'Database is read-only. Check file permissions. '
                . 'DB path: %s, operation: %s, SQLite error: (%d) %s',
                LogText::path($dbPath),
                $operation,
                $errorCode,
                $rawMessage,
            ), LogCategory::forClass(self::class));
        } else {
            $this->logger->error(sprintf(
                'Database error during "%s" on %s: (%d) %s',
                $operation,
                LogText::path($dbPath),
                $errorCode,
                $rawMessage,
            ), LogCategory::forClass(self::class));
        }

        // Delegate user-facing message to the shared helper
        return SqliteBusyRetry::formatUserError($errorCode, $rawMessage, $dbPath, $operation);
    }

    /**
     * The library IDs of the first `$limit` files of a run's list, in the list's order, for the
     * discovery accelerator a run sends once its list is whole.
     *
     * @return Result<list<int>>
     */
    public function firstListedFileIds(int $jobId, int $limit): Result
    {
        $rows = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT media_file_id FROM "runtime"."job_listed_files" WHERE job_id = :job_id AND media_file_id > 0 ORDER BY seq LIMIT :limit',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':limit' => [$limit, SQLITE3_INTEGER]],
            'firstListedFileIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'First listed files read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns media_files rows for the given paths, keyed by file_path. It resolves the
     * id, filename and extension for a queue-file page slice.
     *
     * @param array<int, string> $paths
     * @return Result<array<string, array<string, mixed>>>
     */
    public function getMediaFileRowsByPaths(array $paths): Result
    {
        $paths = array_values(array_filter(
            $paths,
            static fn(string $p): bool => !PathNormalizer::isBlank($p),
        ));
        if ($paths === []) {
            return Result::successWithArray([], 'No paths provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Large sets (a directory scan's whole file list) resolve far cheaper by
        // reading the shared directory once than by parsing/binding a giant
        // IN-list and probing the index once per path. Falls back to the IN-list
        // whenever the prefix is too broad to be a win.
        if (count($paths) >= SettingsRegistry::TASK_PATH_RESOLVE_RANGE_MIN_PATHS) {
            $rangeMap = $this->fetchRowsByCommonPrefixRange($paths);
            if ($rangeMap !== null) {
                return Result::successWithArray($rangeMap, 'Media file rows by path loaded (range scan).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        // Chunked, and streamed straight into the map. This is the fallback the
        // range scan declines (a filtered run whose paths are scattered across
        // the library), so the set here can be the whole eligible file list: one
        // placeholder per path exceeds SQLITE_MAX_VARIABLE_NUMBER (32766) and
        // fails to prepare, after building a multi-MB SQL string to do it.
        $map = [];
        foreach (array_chunk($paths, 500) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_TEXT);

            $streamResult = $this->sqliteStatementRunner->fetchUntil(
                'SELECT id, file_path, filename, file_extension, deleted_at
                 FROM media_files
                 WHERE file_path IN (' . $in->sql . ')',
                $in->bindings,
                'getMediaFileRowsByPaths',
                static function (array $row) use (&$map): bool {
                    $path = RowCast::string($row['file_path'] ?? '');
                    if ($path !== '') {
                        self::keepLiveRow($map, $path, $row);
                    }

                    return true;
                },
                LogCategory::forClass(self::class),
            );

            if ($streamResult->isFailure()) {
                return $streamResult;
            }
        }

        return Result::successWithArray($map, 'Media file rows by path loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Puts `$row` in `$map` under `$path` unless a live row of that path is there already. A path
     * a file left and came back to, as a title folder renamed and renamed back, holds a
     * soft-deleted row and a live one, and the live one is the file a run works on, whichever
     * the query reads first. A path with only soft-deleted rows keeps one, which callers filter.
     *
     * @param array<string, array<string, mixed>> $map
     * @param array<string, mixed> $row
     */
    private static function keepLiveRow(array &$map, string $path, array $row): void
    {
        $held = $map[$path] ?? null;
        if ($held !== null && ($held['deleted_at'] ?? null) === null && ($row['deleted_at'] ?? null) !== null) {
            return;
        }
        $map[$path] = $row;
    }

    /**
     * The range-scan variant of {@see getMediaFileRowsByPaths()}. It derives the paths'
     * common directory, reads every media_files row under it in one indexed range scan and
     * keeps only the requested paths. The range is `>= dir.'/' AND < dir.'0'`, where '0' is
     * the character after '/', so the half-open interval covers the paths with that
     * directory prefix. The row shape and the inclusion semantics match the IN-list, so
     * soft-deleted rows are included and callers filter them.
     *
     * It returns null, meaning the caller uses the IN-list, when the common prefix is
     * degenerate, when the range would read disproportionately more rows than were asked
     * for, or on a query failure. The fallback's own Result carries that failure.
     *
     * @param non-empty-list<string> $paths
     * @return array<string, array<string, mixed>>|null
     */
    private function fetchRowsByCommonPrefixRange(array $paths): ?array
    {
        // The lexicographic min and max share the whole set's longest common prefix.
        $minPath = min($paths);
        $maxPath = max($paths);
        $limit = min(strlen($minPath), strlen($maxPath));
        $common = 0;
        while ($common < $limit && $minPath[$common] === $maxPath[$common]) {
            $common++;
        }
        $cut = strrpos(substr($minPath, 0, $common), '/');
        if ($cut === false || $cut < 1) {
            return null; // No shared directory, or only the root, so the IN-list wins.
        }
        $directory = substr($minPath, 0, $cut);
        $rangeLow = $directory . '/';
        $rangeHigh = $directory . '0';

        $countResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_files WHERE file_path >= :lo AND file_path < :hi',
            [':lo' => [$rangeLow, SQLITE3_TEXT], ':hi' => [$rangeHigh, SQLITE3_TEXT]],
            'getMediaFileRowsByPaths(range-count)',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return null;
        }
        // A scan's file list is normally ≈ the directory's row count; a much
        // larger superset means the shared prefix is too broad to be a win.
        if ($countResult->getValue() > count($paths) * 2 + 1000) {
            return null;
        }

        // `/* bulk-read-allow */` covers a bare path range, and the COUNT(*) above is what
        // bounds it. The range is abandoned unless it holds at most
        // `count($paths) * 2 + 1000` rows, so the read is tied to the caller's own path
        // list rather than to the size of the subtree. The guard is in PHP, so no static
        // check sees it, and deleting it reinstates the fetchFolderGrowth shape.
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ id, file_path, filename, file_extension, deleted_at
             FROM media_files
             WHERE file_path >= :lo AND file_path < :hi',
            [':lo' => [$rangeLow, SQLITE3_TEXT], ':hi' => [$rangeHigh, SQLITE3_TEXT]],
            'getMediaFileRowsByPaths(range)',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return null;
        }

        $wanted = array_fill_keys($paths, true);
        $map = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = RowCast::string($row['file_path'] ?? '');
            if ($path !== '' && isset($wanted[$path])) {
                self::keepLiveRow($map, $path, $row);
            }
        }

        return $map;
    }

    /**
     * Lists up to $limit completed result runs per task, including finders with no findings.
     * @return Result<list<TaskJob>>
     */
    public function listRecentCompletedWithResults(int $limit = 25): Result
    {
        $finderKeys = array_keys(array_filter(
            $this->taskRegistry->all(),
            static fn(TaskDefinition $definition): bool => $definition->getResultProfile() === TaskResultProfile::Finder,
        ));
        $finders = SqlFragment::inList('j.task_key', $finderKeys, new SqlPlaceholderAllocator('finder'));
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "WITH ranked AS (
                 SELECT j.id, ROW_NUMBER() OVER (
                     PARTITION BY j.task_key ORDER BY j.finished_at DESC, j.id DESC
                 ) AS run_rank
                 FROM \"jobs\" j
                 WHERE j.status IN ('completed', 'completed_with_errors')
                   AND ({$finders->sql} OR EXISTS (
                       SELECT 1 FROM \"runtime\".\"job_files\" jf
                       WHERE jf.job_id = j.id
                         AND (jf.matched = 1 OR jf.data_group_id IS NOT NULL OR jf.data_json IS NOT NULL)
                   ))
             ) SELECT " . self::JOB_COLUMNS . " FROM jobs
             WHERE id IN (SELECT id FROM ranked WHERE run_rank <= :limit)
             ORDER BY finished_at DESC, id DESC",
            $finders->bindings + [':limit' => [max(1, min($limit, 100)), SQLITE3_INTEGER]],
            'listRecentCompletedWithResults',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $jobs = [];
        $inputs = $this->inputs->ofOneRead($fetchResult->getValue(), $this->resultHandler);
        foreach ($fetchResult->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__, $inputs);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $jobs[] = $decoded->getValue();
        }
        return Result::successWithArray($jobs, 'Recent completed result jobs listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Finds the newest completed run launched after this run over the same target paths.
     * Path order and duplicate paths do not change the scope.
     * @return Result<?int>
     */
    public function newerCompletedForScope(TaskJob $job): Result
    {
        if (TaskRunScope::paths($job) === []) {
            return Result::successWithNullableInt(null);
        }
        $beforeId = PHP_INT_MAX;
        do {
            $fetched = $this->sqliteStatementRunner->fetchAll(
                'SELECT id, task_key, ' . self::TARGET_PATHS_COLUMN . " FROM jobs
                 WHERE id > :job_id AND id < :before_id AND task_key = :task_key
                   AND status IN ('completed', 'completed_with_errors')
                 ORDER BY id DESC LIMIT :page_size",
                [
                    ':job_id' => [$job->id, SQLITE3_INTEGER],
                    ':before_id' => [$beforeId, SQLITE3_INTEGER],
                    ':task_key' => [$job->taskKey, SQLITE3_TEXT],
                    ':page_size' => [100, SQLITE3_INTEGER],
                ],
                'newerCompletedForScope',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__);
            if ($fetched->isFailure()) {
                return $fetched;
            }
            $rows = $fetched->getValue();
            $inputs = $this->inputs->ofOneRead($rows, $this->resultHandler);
            foreach ($rows as $row) {
                $decoded = $this->readJob($row, __METHOD__, $inputs);
                if ($decoded->isFailure()) {
                    return $decoded;
                }
                $candidate = $decoded->getValue();
                $beforeId = $candidate->id;
                if (TaskRunScope::sameTaskAndScope($job, $candidate)) {
                    return Result::successWithNullableInt($candidate->id);
                }
            }
        } while (count($rows) === 100);

        return Result::successWithNullableInt(null);
    }

    /**
     * One job's stored stage checklist, or an empty snapshot when it has none.
     *
     * This is what makes the monitor correct in its first paint. The panel is opened during
     * a long run, which is what it is for, so the reader arrives between events with the
     * next one up to a second away. Rendering from the stored copy makes the checklist right
     * at once rather than blank and filling in, which would recreate the impression that
     * nothing is happening. A run that waits in the queue reads with every unfinished stage as
     * waiting, as {@see StageSnapshot::waiting()} says, because it runs nothing while it waits.
     *
     * @return Result<StageSnapshot>
     */
    public function progressStages(int $jobId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT status, progress_stages_json FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'progressStages',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }

        $row = $fetchResult->getValue();

        $snapshot = StageSnapshot::fromJson(is_array($row) ? Cast::toStringOrNull($row['progress_stages_json'] ?? null) : null, $problem);
        if (is_array($row) && ($row['status'] ?? null) === JobLifecycle::Queued->value) {
            $snapshot = $snapshot->waiting();
        }
        return Result::successWithObject(
            $snapshot,
            $problem === null ? 'Stage checklist loaded.' : StoredJsonProblem::row('jobs', 'progress_stages_json', $jobId, $problem, 'an empty stage checklist'),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Bounded snapshot of the unreviewed runs the health badge warns about: failed or
     * completed-with-errors rows newer than $sinceId, the dismissal cursor, where 0 means no
     * dismissal is stored. With a cause it counts only the runs that failed for it, and
     * without one only the runs that failed here. Both queries read `idx_jobs_unreviewed_errors`.
     *
     * @return Result<array{
     *     count: int,
     *     max_id: int,
     *     failed: int,
     *     completed_with_errors: int,
     *     latest: ?array{id: int, task_key: string, status: string,
     *                    error_message: ?string, result_failed: int, result_total: int}
     * }>
     */
    public function alertableFailureSnapshot(int $sinceId, ?FailureCause $cause = null): Result
    {
        $sinceId = max(0, $sinceId);
        $bindings = [
            ':since_id' => [$sinceId, SQLITE3_INTEGER],
            ':cause'    => [$cause?->value, $cause === null ? SQLITE3_NULL : SQLITE3_TEXT],
        ];

        $aggregate = $this->sqliteStatementRunner->fetchOne(
            "SELECT COUNT(*) AS n,
                    MAX(id) AS max_id,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN status = 'completed_with_errors' THEN 1 ELSE 0 END) AS completed_with_errors
               FROM jobs
              WHERE status IN ('failed', 'completed_with_errors')
                AND reviewed_at IS NULL
                AND id > :since_id
                AND failure_cause IS :cause",
            $bindings,
            'alertableFailureSnapshot.aggregate',
            LogCategory::forClass(self::class),
        );
        if ($aggregate->isFailure()) {
            return $aggregate;
        }

        $row = $aggregate->getValue();
        $count = RowCast::int(is_array($row) ? ($row['n'] ?? 0) : 0);
        $failed = RowCast::int(is_array($row) ? ($row['failed'] ?? 0) : 0);
        $withErrors = RowCast::int(is_array($row) ? ($row['completed_with_errors'] ?? 0) : 0);
        $maxId = RowCast::int(is_array($row) ? ($row['max_id'] ?? 0) : 0);

        $latest = null;
        if ($count > 0) {
            $latestResult = $this->sqliteStatementRunner->fetchOne(
                "SELECT id, task_key, status, error_message, result_failed, result_total
                   FROM jobs
                  WHERE status IN ('failed', 'completed_with_errors')
                    AND reviewed_at IS NULL
                    AND id > :since_id
                    AND failure_cause IS :cause
                  ORDER BY id DESC",
                $bindings,
                'alertableFailureSnapshot.latest',
                LogCategory::forClass(self::class),
            );
            if ($latestResult->isFailure()) {
                return $latestResult;
            }
            $latestRow = $latestResult->getValue();
            if ($latestRow !== null) {
                $latest = [
                    'id'             => RowCast::int($latestRow['id'] ?? 0),
                    'task_key'        => RowCast::string($latestRow['task_key'] ?? null),
                    'status'         => RowCast::string($latestRow['status'] ?? null),
                    'error_message'  => RowCast::nullableString($latestRow['error_message'] ?? null),
                    'result_failed'  => RowCast::int($latestRow['result_failed'] ?? 0),
                    'result_total'   => RowCast::int($latestRow['result_total'] ?? 0),
                ];
            }
        }

        return Result::successWithArray(
            [
                'count'                  => $count,
                'max_id'                 => $maxId,
                'failed'                 => $failed,
                'completed_with_errors'  => $withErrors,
                'latest'                 => $latest,
            ],
            'Alertable failure snapshot loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of the unreviewed error runs above `$afterId` and at or below `$throughId` that
     * failed for `$cause`, or here when it is null. These are the runs one Health item counts
     * between its dismissal cursor and the fingerprint a page rendered.
     *
     * @return Result<list<int>>
     */
    public function alertedFailureIds(int $afterId, int $throughId, ?FailureCause $cause = null): Result
    {
        $afterId = max(0, $afterId);
        if ($throughId <= $afterId) {
            /** @var Result<list<int>> $none */
            $none = Result::successWithArray([], 'alertedFailureIds: empty range.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $none;
        }

        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT id
               FROM jobs
              WHERE status IN ('failed', 'completed_with_errors')
                AND reviewed_at IS NULL
                AND id > :after_id
                AND id <= :through_id
                AND failure_cause IS :cause
              ORDER BY id",
            [
                ':after_id'   => [$afterId, SQLITE3_INTEGER],
                ':through_id' => [$throughId, SQLITE3_INTEGER],
                ':cause'      => [$cause?->value, $cause === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'alertedFailureIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $ids = [];
        foreach ($rows->getValue() as $row) {
            $ids[] = RowCast::int($row['id'] ?? 0);
        }

        /** @var Result<list<int>> $result */
        $result = Result::successWithArray($ids, 'Alerted failure IDs loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The run a row holds, with its options read as this version names them. See
     * {@see SavedTaskOptions::job()}.
     *
     * @param array<string, mixed> $row
     * @return Result<TaskJob>
     */
    private function readJob(array $row, string $context, JobInputs $inputs): Result
    {
        $decoded = TaskJob::fromRow($row, $inputs)->log($this->resultHandler, $context);
        if ($decoded->isFailure()) {
            return $decoded;
        }

        /** @var Result<TaskJob> */
        return Result::successWithObject(SavedTaskOptions::job($decoded->getValue(), $this->taskRegistry), 'Run read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
