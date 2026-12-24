<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Files\EndedOutputTemps;
use App\Core\Lifecycle\StopRecord;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Process\ProcessProbeTime;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Scanner\Parallel\JobCancelRequests;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\History\JobFileResult;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\History\JobReportUnitRepository;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\ClosingRunUpdate;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\WorkerBootstrapLog;
use App\Tasks\Execution\WorkerStartFailure;
use App\Tasks\Logging\StoppedRunLog;
use Override;

/**
 * The task system's lifecycle-write surface: job creation, discovery inserts,
 * per-file and per-job status transitions, result-count/column persistence, the
 * cancel-request writes, and the orphaned-job reconcile sweep.
 *
 * TaskJobRepository owns the reads and stats and TaskQueueRepository owns the queue, the
 * claim and the path locks, so the three concerns do not share one class. Two contracts
 * here do not change:
 *
 *  - `markFinished` enforces first-terminal-write-wins. Its WHERE refuses an
 *    already-terminal row, and a 0-row update is logged at warning, so a cancel racing the
 *    worker cannot be overwritten by a late `completed`. See docs/TASK_OUTCOMES.md
 *    "Terminal status". `TaskWorkerService` is the only job-level
 *    terminal-status owner. The other half of the contract lives in
 *    {@see updateProgress()}, which refuses to write a terminal status at all, because a
 *    progress emit that could move the row into a terminal state would beat
 *    `markFinished` to it and cost the job its `finished_at`.
 *  - Every terminal transition releases the job's per-file locks through
 *    {@see TaskQueueRepository::releasePathLocks()}. The queue repo owns the lock table,
 *    which is the other half of the claim lifecycle.
 */
class TaskJobLifecycleRepository implements JobCancelRequests
{
    /**
     * Stores the active limit without reviving a finished job.
     *
     * @param int|null $clock The steady clock's reading at which the limit passes.
     * @return Result<int>
     */
    public function updateDeadline(int $jobId, ?int $clock, ?string $reason): Result
    {
        $result = $this->sqliteStatementRunner->execute(
            "UPDATE jobs SET deadline_clock = :clock, deadline_reason = :reason
             WHERE id = :id AND (status = 'running' OR :clock IS NULL)",
            [
                ':id' => [$jobId, SQLITE3_INTEGER],
                ':clock' => [$clock, $clock === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':reason' => [$reason, $reason === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'updateDeadline',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }
        return Result::successWithInt($result->getValue());
    }

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;

    /**
     * When the last reconcile sweep ran, or null for never. It is the throttle behind
     * {@see reconcileOrphanedActiveJobs()}.
     *
     * It is a timestamp rather than a boolean saying the sweep already ran this request.
     * In FrankenPHP worker mode this object is a singleton, so such a boolean latches on
     * the first request a worker serves and never clears, and the sweep then runs once per
     * process for the life of that process. A job orphaned a second later is never reaped
     * by the web tier, only by the scheduler's forced tick or by the next task launch. Give
     * the scheduler the same reason to be dead, since the same launcher spawns it through
     * the same interpreter, and nothing reaps it, which is how a scan comes to sit at
     * `starting` forever.
     */
    private ?float $lastReconcileAt = null;

    private readonly StopRecord $stopRecord;

    /** @var \Closure(): ProcessProbeTime The time a page's check may spend asking about processes, made new for each check. */
    private readonly \Closure $probeTimeOf;

    /**
     * @param StopRecord|null $stopRecord Null reads the record of the install this process resolves.
     * @param ?\Closure(): ProcessProbeTime $probeTimeOf Makes the time each page's check may spend
     *        starting programs to ask about processes, {@see ProcessProbeTime::forOneCheck()} when null.
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
        private readonly TaskQueueRepository $taskQueueRepository,
        private readonly JobListedFileRepository $jobListedFiles,
        private readonly TaskEndNotifier $taskEnds,
        private readonly StoppedRunLog $stoppedRunLog,
        private readonly StoppedRunEvent $stoppedRunEvent,
        private readonly ClosingRunUpdate $closingUpdates,
        private readonly UnfinishedFirstScans $unfinishedFirstScans,
        ?StopRecord         $stopRecord = null,
        ?\Closure $probeTimeOf = null,
        private readonly ?EndedOutputTemps $endedOutputs = null,
        /** The unit rows of a run that reports by season or title, which the end of a run settles too. */
        private readonly ?JobReportUnitRepository $reportUnits = null,
    ) {
        $this->stopRecord = $stopRecord ?? StopRecord::forThisInstall();
        $this->probeTimeOf = $probeTimeOf ?? ProcessProbeTime::forOneCheck(...);
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<int> */
    public function updateTargetSummary(int $jobId, string $summary): Result
    {
        return $this->sqliteStatementRunner->execute(
            "UPDATE jobs SET target_summary = :summary WHERE id = :id AND status = 'queued'",
            [':summary' => [$summary, SQLITE3_TEXT], ':id' => [$jobId, SQLITE3_INTEGER]],
            'updateTargetSummary',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Makes a job that still waits one started from `$origin`, when a person's launch folded
     * into it. A scan the watcher or Get Recent Changes from Managers and Servers queued is never taken over, because
     * folders nobody asked for may join it while it waits.
     *
     * @return Result<int> The number of rows changed, 0 when the job is not this launch's to take.
     */
    public function takeOverQueuedJob(int $jobId, string $origin): Result
    {
        return $this->sqliteStatementRunner->execute(
            "UPDATE jobs SET origin = :origin WHERE id = :id AND status = 'queued' AND trigger_source NOT IN (:watch, :changes)",
            [
                ':origin' => [$origin, SQLITE3_TEXT],
                ':id' => [$jobId, SQLITE3_INTEGER],
                ':watch' => [TaskQueueRepository::WATCH_TRIGGER, SQLITE3_TEXT],
                ':changes' => [TaskQueueRepository::RECENT_CHANGES_TRIGGER, SQLITE3_TEXT],
            ],
            'takeOverQueuedJob',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Makes a job that still waits vouch for its files as a launch that joined it left them. A
     * job on other files than the launch named must not be renewed, see
     * {@see \App\Library\FileUse\WriterHandoverRegistry}.
     *
     * @return Result<int> The number of rows changed, 0 when the job has started.
     */
    public function renewHandover(int $jobId): Result
    {
        return $this->sqliteStatementRunner->execute(
            "UPDATE jobs SET writer_handover = 1, queued_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status = 'queued'",
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'renewHandover',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Names the run a queued job retries, when a retry launch folded into that job rather
     * than creating its own. A job that already names a run keeps it.
     *
     * @return Result<int> The number of rows changed, 0 or 1.
     */
    public function recordRetryOrigin(int $jobId, int $retryOfJobId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE jobs SET retry_of_job_id = :retry_of WHERE id = :id AND retry_of_job_id IS NULL AND id <> :retry_of',
            [':retry_of' => [$retryOfJobId, SQLITE3_INTEGER], ':id' => [$jobId, SQLITE3_INTEGER]],
            'recordRetryOrigin',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Names the dry run a queued job carries out, when a Run for Real folded into that job
     * rather than creating its own. A job that already names a dry run keeps it.
     *
     * @return Result<int> The number of rows changed, 0 or 1.
     */
    public function recordRealRunOrigin(int $jobId, int $realRunOfJobId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE jobs SET real_run_of_job_id = :dry_run WHERE id = :id AND real_run_of_job_id IS NULL AND id <> :dry_run',
            [':dry_run' => [$realRunOfJobId, SQLITE3_INTEGER], ':id' => [$jobId, SQLITE3_INTEGER]],
            'recordRealRunOrigin',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The answer to a Run for Real of a dry run that already has its real run, which names that
     * run so the person can open it.
     */
    public static function alreadyRunForReal(int $realRunId, int $dryRunId): string
    {
        return 'Task #' . $realRunId . ' already runs dry run #' . $dryRunId . ' for real.';
    }

    /** @param array<string, mixed> $payload *
     * @return Result<int>
     */
    public function createJob(array $payload): Result
    {
        $startedAt = $this->monotonicClock->now();
        $targetPaths = isset($payload['target_paths']) && is_array($payload['target_paths']) ? $payload['target_paths'] : [];

        // Encode target paths as JSON array
        $targetPathsJson = null;
        $targetCount = 0;
        if (!empty($targetPaths)) {
            // Stored as given, because a name may end in a space and the plan keeps it whole.
            $cleanedPaths = array_filter(array_map(static fn(mixed $p): string => Cast::toString($p), (array) $targetPaths), static fn(string $p): bool => !PathNormalizer::isBlank($p));
            if (!empty($cleanedPaths)) {
                $targetCount = count($cleanedPaths);
                $targetPathsJson = Json::encodeStored(array_values($cleanedPaths));
                if ($targetPathsJson === null) {
                    return Result::invalidJsonFailure('Could not encode job_inputs.target_paths_json as JSON: ' . json_last_error_msg());
                }
            }
        }

        // Whitelisted per-run option overrides (e.g. {"update_version_tag": false}). Stored as a
        // JSON object; default '{}' means "no overrides".
        $optionsJson = '{}';
        $watchedFilesJson = null;
        if (isset($payload['options']) && is_array($payload['options']) && $payload['options'] !== []) {
            /** @var array<string, mixed> $optionsArray */
            $optionsArray = $payload['options'];
            // The files a folder watcher's events named can be many megabytes, so they are stored
            // apart from the options, which every progress update of the run writes again.
            $watchedFiles = TaskJob::watchedFilesOf($optionsArray);
            unset($optionsArray[TaskJob::WATCHED_FILES_OPTION]);
            if ($watchedFiles !== []) {
                $watchedFilesJson = Json::encodeStored($watchedFiles);
                if ($watchedFilesJson === null) {
                    return Result::invalidJsonFailure('Could not encode job_inputs.watched_files_json as JSON: ' . json_last_error_msg());
                }
            }
            $optionsJson = $optionsArray === [] ? '{}' : Json::encodeStored($optionsArray);
            if ($optionsJson === null) {
                return Result::invalidJsonFailure('Could not encode jobs.options_json as JSON: ' . json_last_error_msg());
            }
        }

        // The structured, per-file plan (validated at launch by the task's planClass
        // DTO). Its entries become rows of job_plan_entries, the entries of the draft of this
        // connection when the launch wrote them there, and the rest is stored as a JSON object.
        $plan = null;
        if (isset($payload['plan']) && is_array($payload['plan']) && $payload['plan'] !== []) {
            /** @var array<string, mixed> $plan */
            $plan = $payload['plan'];
        }
        $planFromDraft = $plan !== null && ($payload['plan_from_draft'] ?? false) === true;
        $planFolderOf = ($payload['plan_entry_folder'] ?? null) instanceof \Closure ? $payload['plan_entry_folder'] : null;

        // The task's result words, layout and declared columns, so the run reads as it ran
        // after the task changes. A generic Find run declares its columns once it runs. A run
        // without a snapshot is refused, so only a run from before V147 reads its task's words.
        $snapshot = $payload['result_snapshot'] ?? null;
        if (!$snapshot instanceof TaskResultSnapshot) {
            return Result::invalidArgumentFailure('A task run needs the result snapshot of its task.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $snapshotJson = Json::encodeValue($snapshot->toArray());
        if ($snapshotJson === null) {
            return Result::invalidJsonFailure('Could not encode jobs.result_snapshot_json as JSON: ' . json_last_error_msg());
        }
        $columnsJson = null;
        if (isset($payload['result_columns']) && is_array($payload['result_columns']) && $payload['result_columns'] !== []) {
            $columnsJson = Json::encodeValue(array_values($payload['result_columns']));
            if ($columnsJson === null) {
                return Result::invalidJsonFailure('Could not encode jobs.result_columns_json as JSON: ' . json_last_error_msg());
            }
        }

        $stmt = $this->db->prepare(
            'INSERT INTO "jobs" (task_key, status, percent, target_count, has_plan, trigger_source, origin, writer_handover, not_before, target_summary, schedule_id, retry_of_job_id, real_run_of_job_id, latest_log_line, error_message, options_json, options_version, result_columns_json, result_snapshot_json, worker_pid, worker_start_mark, started_at, queued_at, created_at, updated_at)
             VALUES (:task_key, :status, :percent, :target_count, :has_plan, :trigger_source, :origin, :writer_handover, :not_before, :target_summary, :schedule_id, :retry_of_job_id, :real_run_of_job_id, :queue_message, NULL, :options_json, :options_version, :result_columns_json, :result_snapshot_json, :worker_pid, :worker_start_mark,
                 CASE WHEN :status = \'running\' THEN CURRENT_TIMESTAMP END, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare the task run creation statement.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':target_summary', Cast::toString($payload['target_summary'] ?? ''), SQLITE3_TEXT);
        $stmt->bindValue(':task_key', Cast::toString($payload['task_key'] ?? ''), SQLITE3_TEXT);
        $stmt->bindValue(':status', Cast::toString($payload['status'] ?? 'queued'), SQLITE3_TEXT);
        // The process that runs the run, which only a run opened as running names. A command
        // line run is opened running with its own process, so no drain can claim it between
        // the row and a later mark, and the sweep of orphaned runs judges it by that process.
        $worker = $payload['worker'] ?? null;
        if ($worker instanceof ProcessIdentity && $worker->isSet()) {
            $stmt->bindValue(':worker_pid', $worker->pid, SQLITE3_INTEGER);
            $stmt->bindValue(':worker_start_mark', $worker->startMark, SQLITE3_TEXT);
        } else {
            $stmt->bindValue(':worker_pid', null, SQLITE3_NULL);
            $stmt->bindValue(':worker_start_mark', '', SQLITE3_TEXT);
        }
        $stmt->bindValue(':percent', Cast::toInt($payload['percent'] ?? 0), SQLITE3_INTEGER);
        $queueMessage = isset($payload['queue_message'])
            ? DisplayUtils::stripColor(Cast::toString($payload['queue_message'])) : null;
        $stmt->bindValue(':queue_message', $queueMessage, $queueMessage === null ? SQLITE3_NULL : SQLITE3_TEXT);
        // The list and the plan themselves go to job_inputs, in the transaction that inserts this row.
        $stmt->bindValue(':target_count', $targetCount, SQLITE3_INTEGER);
        $stmt->bindValue(':has_plan', $plan === null ? 0 : 1, SQLITE3_INTEGER);
        $triggerSource = Cast::toString($payload['trigger_source'] ?? 'manual');
        $stmt->bindValue(':trigger_source', $triggerSource, SQLITE3_TEXT);
        // The launch's origin, which a route whose caller picks the label sets. Every other
        // launch sets its label itself, so the label is its origin too.
        $origin = trim(Cast::toString($payload['origin'] ?? ''));
        $stmt->bindValue(':origin', $origin !== '' ? $origin : $triggerSource, SQLITE3_TEXT);
        // An absent key stores 0, meaning nobody vouched for these files. Every internal
        // launch, whether manual, watch, schedule, cli or auto, therefore records the
        // pre-handover behavior without saying anything, and only a caller that declares
        // completion can exempt a path from the mtime probe's recency rule.
        $stmt->bindValue(':writer_handover', Cast::toBool($payload['writer_handover'] ?? false) ? 1 : 0, SQLITE3_INTEGER);
        // NULL means claimable now, which is every launch but a directory webhook's. The
        // value is canonical naive-UTC text, so the claim compares it lexically against
        // CURRENT_TIMESTAMP.
        $notBefore = trim(Cast::toString($payload['not_before'] ?? ''));
        if ($notBefore === '') {
            $stmt->bindValue(':not_before', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':not_before', $notBefore, SQLITE3_TEXT);
        }
        $scheduleIdValue = $payload['schedule_id'] ?? null;
        if ($scheduleIdValue === null || Cast::toInt($scheduleIdValue) <= 0) {
            $stmt->bindValue(':schedule_id', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':schedule_id', Cast::toInt($scheduleIdValue), SQLITE3_INTEGER);
        }
        // The run this one retries, which only TaskLifecycleService names. NULL for every other launch.
        $retryOfJobId = Cast::toInt($payload['retry_of_job_id'] ?? 0);
        if ($retryOfJobId > 0) {
            $stmt->bindValue(':retry_of_job_id', $retryOfJobId, SQLITE3_INTEGER);
        } else {
            $stmt->bindValue(':retry_of_job_id', null, SQLITE3_NULL);
        }
        // The dry run a Run for Real carries out, which only TaskLifecycleService names.
        $realRunOfJobId = Cast::toInt($payload['real_run_of_job_id'] ?? 0);
        if ($realRunOfJobId > 0) {
            $stmt->bindValue(':real_run_of_job_id', $realRunOfJobId, SQLITE3_INTEGER);
        } else {
            $stmt->bindValue(':real_run_of_job_id', null, SQLITE3_NULL);
        }
        $stmt->bindValue(':options_json', $optionsJson, SQLITE3_TEXT);
        $stmt->bindValue(':options_version', TaskOptionHistory::VERSION, SQLITE3_INTEGER);
        $stmt->bindValue(':result_columns_json', $columnsJson, $columnsJson === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':result_snapshot_json', $snapshotJson, SQLITE3_TEXT);

        $existingRealRunId = 0;
        $create = function () use ($stmt, $payload, $targetPathsJson, $watchedFilesJson, $plan, $planFromDraft, $planFolderOf, $realRunOfJobId, &$existingRealRunId): Result {
            // A dry run is run for real once. The read sits inside the write transaction, so
            // two presses that both found no real run before their launch still make one.
            if ($realRunOfJobId > 0) {
                $existing = $this->sqliteStatementRunner->fetchOne(
                    'SELECT id FROM jobs WHERE real_run_of_job_id = :dry_run ORDER BY id DESC',
                    [':dry_run' => [$realRunOfJobId, SQLITE3_INTEGER]],
                    'createJob real run of',
                    LogCategory::forClass(self::class),
                );
                if ($existing->isFailure()) {
                    return $existing;
                }
                $existingRow = $existing->getValue();
                if (is_array($existingRow)) {
                    $existingRealRunId = RowCast::int($existingRow['id'] ?? null);

                    return Result::noOp(self::alreadyRunForReal($existingRealRunId, $realRunOfJobId), LogLevel::Notice)
                        ->withCategory(LogCategory::forClass(self::class));
                }
            }
            $writeResult = $this->sqliteStatementRunner->executeWrite($stmt, 'TaskJobLifecycleRepository createJob');
            if ($writeResult === false) {
                return Result::databaseFailure(
                    $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'create job'),
                )->withCategory(LogCategory::forClass(self::class));
            }
            $writeResult->finalize();

            $jobId = (int) $this->db->lastInsertRowID();
            $given = JobInputRepository::on($this->sqliteStatementRunner)->insert($jobId, $targetPathsJson, $watchedFilesJson, $plan, $planFromDraft, $planFolderOf);
            if ($given->isFailure()) {
                return $given;
            }
            $snapshotResult = $this->insertPresetSnapshots(
                $jobId,
                $this->normalizePresetSnapshots($payload['preset_snapshots'] ?? null),
            );
            if ($snapshotResult->isFailure()) {
                return $snapshotResult;
            }
            return Result::successWithInt($jobId, 'Job and preset snapshots created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        };
        $result = $this->inOwnOrOpenTransaction($create);
        if ($result->isFailureOrNoOp()) {
            return $result;
        }

        $this->logger->debug(sprintf(
            'createJob completed in %.2f ms (task_key=%s paths=%s trigger_source=%s).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            Cast::toString($payload['task_key'] ?? ''),
            CountFormatter::format(count($targetPaths)),
            Cast::toString($payload['trigger_source'] ?? 'manual'),
        ), LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * Runs `$create` in a write transaction of its own, or in a savepoint of the transaction the caller holds
     * open, as a launch that finds or queues its waiting scan inside one write transaction does. A failure or
     * a no-op writes nothing.
     *
     * @param \Closure(): Result<int> $create
     * @return Result<int>
     */
    private function inOwnOrOpenTransaction(\Closure $create): Result
    {
        if ($this->db->inTransaction()) {
            return $this->transactionRunner->runSavepoint($create, 'createJob');
        }
        $outcome = null;
        $committed = $this->transactionRunner->runImmediate(
            static function () use ($create, &$outcome): Result|false {
                $outcome = $create();

                return $outcome->isFailureOrNoOp() ? false : $outcome;
            },
            'createJob',
        );
        if ($committed instanceof Result) {
            return $committed;
        }

        return $outcome !== null && $outcome->isFailureOrNoOp() ? $outcome : Result::databaseFailure(
            $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'create job'),
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<array<string, mixed>> $snapshots
     * @return Result<null>
     */
    private function insertPresetSnapshots(int $jobId, array $snapshots): Result
    {
        if ($snapshots === []) {
            return Result::success('No preset snapshots to persist.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            'INSERT INTO job_preset_snapshots
                (job_id, position, source_preset_id, preset_name, task_key, options_json, options_version)
             VALUES (:job_id, :position, :source_preset_id, :preset_name, :task_key, :options_json, :options_version)',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare preset snapshot insertion.')->withCategory(LogCategory::forClass(self::class));
        }

        foreach (array_values($snapshots) as $position => $snapshot) {
            $options = [];
            $rawOptions = $snapshot['options'] ?? null;
            if (is_array($rawOptions)) {
                foreach ($rawOptions as $key => $value) {
                    if (is_string($key)) {
                        $options[$key] = $value;
                    }
                }
            }
            $sourceId = Cast::toInt($snapshot['source_preset_id'] ?? 0, 0);
            $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
            $stmt->bindValue(':position', $position, SQLITE3_INTEGER);
            if ($sourceId > 0) {
                $stmt->bindValue(':source_preset_id', $sourceId, SQLITE3_INTEGER);
            } else {
                $stmt->bindValue(':source_preset_id', null, SQLITE3_NULL);
            }
            $stmt->bindValue(':preset_name', Cast::toString($snapshot['preset_name'] ?? ''), SQLITE3_TEXT);
            $stmt->bindValue(':task_key', Cast::toString($snapshot['task_key'] ?? ''), SQLITE3_TEXT);
            $snapshotOptionsJson = Json::encodeStored($options);
            if ($snapshotOptionsJson === null) {
                return Result::invalidJsonFailure('Could not encode options_json as JSON: ' . json_last_error_msg());
            }

            $stmt->bindValue(':options_json', $snapshotOptionsJson, SQLITE3_TEXT);
            $stmt->bindValue(':options_version', TaskOptionHistory::VERSION, SQLITE3_INTEGER);
            $writeResult = $this->sqliteStatementRunner->executeWrite($stmt, 'TaskJobLifecycleRepository insertPresetSnapshots');
            if ($writeResult === false) {
                return Result::databaseFailure('Failed to persist preset snapshot.')->withCategory(LogCategory::forClass(self::class));
            }
            $writeResult->finalize();
            $stmt->reset();
        }

        return Result::success('Preset snapshots persisted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<array<string, mixed>> */
    private function normalizePresetSnapshots(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $snapshots = [];
        foreach ($raw as $snapshot) {
            if (!is_array($snapshot)) {
                continue;
            }
            $snapshots[] = Cast::toStringKeyedArray($snapshot);
        }
        return $snapshots;
    }

    /**
     * Lists a run's discovered files as queued, in the order given, so the task monitor shows
     * them all before processing starts. A file with no media_files id yet is listed by its
     * path, a `mediaFileId` of 0, and a file with a `unitId` in that season or title row.
     *
     * @param list<array{mediaFileId: int, path: string, unitId?: int}> $files
     * @return Result<int> How many files were added.
     */
    public function seedJobFiles(int $jobId, array $files): Result
    {
        $startedAt = $this->monotonicClock->now();
        $seeded = $this->jobListedFiles->seed($jobId, $files);
        if ($seeded->isSuccess() && $seeded->getValue() > 0) {
            $this->logger->debug(sprintf(
                'seedJobFiles completed in %.2f ms (inserted=%d job_id=%d).',
                ($this->monotonicClock->now() - $startedAt) * 1000,
                $seeded->getValue(),
                $jobId,
            ), LogCategory::forClass(self::class));
        }

        return $seeded;
    }

    /**
     * Lists the files a run's working table holds after place `$afterSeq` up to place
     * `$lastSeq`, as {@see JobListedFileRepository::seedFromWorkingTable()} says.
     *
     * @return Result<int> How many files were added.
     */
    public function seedJobFilesFromWorkingTable(int $jobId, int $afterSeq, int $lastSeq): Result
    {
        return $this->jobListedFiles->seedFromWorkingTable($jobId, $afterSeq, $lastSeq);
    }

    /**
     * Records one file's result in the run's list. `$effect` is what the run accomplished on it
     * and `$reportJson` its FileReport.
     *
     * @return Result<int> The file's `job_files` row id, or 0 when it keeps none.
     */
    public function updateJobFileStatus(int $jobId, int $mediaFileId, string $status, ?bool $matched = null, ?JobFileEffect $effect = null, ?string $reportJson = null): Result
    {
        if ($mediaFileId < 1) {
            return Result::successWithInt(0, 'No media_file_id for status update.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->jobListedFiles->resolve($jobId, new JobFileResult($mediaFileId, $status, $effect, $matched, $reportJson));
    }

    /**
     * Link accepted outputs to their input row after the reconciler assigns media file ids.
     *
     * @param list<int> $outputIds
     * @return Result<int>
     */
    public function updateJobFileOutputs(int $jobId, int $mediaFileId, array $outputIds): Result
    {
        if ($jobId < 1 || $mediaFileId < 1 || $outputIds === []) {
            return Result::successWithInt(0, 'No accepted outputs to link.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $singleId = count($outputIds) === 1 ? $outputIds[0] : null;

        $outputIdsJson = Json::encodeValue($outputIds);
        if ($outputIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode runtime.job_files.output_media_file_ids_json as JSON: ' . json_last_error_msg());
        }

        $detailId = $this->jobListedFiles->detailRowId($jobId, $mediaFileId);
        if ($detailId->isFailure() || $detailId->getValue() < 1) {
            return $detailId;
        }

        return $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."job_files"
             SET new_media_file_id = :new_media_file_id,
                 output_media_file_ids_json = :output_ids
             WHERE id = :id',
            [
                ':new_media_file_id' => [$singleId, $singleId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':output_ids' => [$outputIdsJson, SQLITE3_TEXT],
                ':id' => [$detailId->getValue(), SQLITE3_INTEGER],
            ],
            'updateJobFileOutputs',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Records the result of a file listed by its path, one that has no media_files id.
     * `$reportJson` is the file's FileReport.
     *
     * @return Result<int> The file's `job_files` row id.
     */
    public function updateJobFileStatusByPath(int $jobId, string $path, string $status, ?string $reportJson = null, ?bool $matched = null, ?JobFileEffect $effect = null): Result
    {
        if (PathNormalizer::isBlank($path)) {
            return Result::successWithInt(0, 'Empty path for status update.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->jobListedFiles->resolve($jobId, new JobFileResult(0, $status, $effect, $matched, $reportJson, $path));
    }

    /**
     * Give a file listed by its path the media_files id it was registered under, so every
     * later write keyed on the id finds it. A run that already lists that id keeps its row,
     * and the path row is left for the terminal sweep.
     *
     * @return Result<int> the number of rows rebound
     */
    public function rebindJobFileByPath(int $jobId, string $path, int $mediaFileId): Result
    {
        return $this->jobListedFiles->rebindPath($jobId, $path, $mediaFileId);
    }

    /**
     * Lists a file that moved while the run worked at its new place, as
     * {@see JobListedFileRepository::followFile()} says.
     *
     * @return Result<bool> Whether the file is the run's to work on there.
     */
    public function followJobFile(int $jobId, int $mediaFileId, string $path, int $newMediaFileId): Result
    {
        return $this->jobListedFiles->followFile($jobId, $mediaFileId, $path, $newMediaFileId);
    }

    /**
     * Records the run's worker with its start mark, so a later process given the same pid is
     * never taken for it.
     *
     * @return Result<int>
     */
    public function updateWorkerPid(int $jobId, ProcessIdentity $worker): Result
    {
        return $this->sqliteStatementRunner->execute('UPDATE "jobs" SET worker_pid = :worker_pid, worker_start_mark = :mark, updated_at = CURRENT_TIMESTAMP WHERE id = :id', [
            ":worker_pid" => [$worker->pid, SQLITE3_INTEGER],
            ":mark"       => [$worker->startMark, SQLITE3_TEXT],
            ":id"         => [$jobId, SQLITE3_INTEGER],
        ], "updateWorkerPid", LogCategory::forClass(self::class));
    }

    /**
     * Marks a claimed job running. A job that ended before its worker got here stays ended, and
     * its worker must not run it, because its files are no longer locked for it.
     *
     * @return Result<int> The rows changed, 0 for a job that has ended.
     */
    public function markRunning(int $jobId): Result
    {
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        return $this->sqliteStatementRunner->execute('UPDATE "jobs" SET status = :status, started_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP, deadline_clock = NULL
            WHERE id = :id AND status NOT IN (' . JobLifecycle::terminalSqlList() . ')', [
            ':status' => ['running', SQLITE3_TEXT],
            ':id'     => [$jobId, SQLITE3_INTEGER],
        ], 'markRunning', LogCategory::forClass(self::class));
    }

    /**
     * Marks a claimed run running, for the worker that was started for it. It changes only a
     * run at `starting`, so a run that ended before its worker got here stays ended, and a run
     * that the sweep of orphaned runs queued again because its launcher stopped first is left
     * to the next claim. In both cases the worker must not run it, and when two workers were
     * started for one claim, only the first to arrive runs it. A run that went back to the queue
     * to wait keeps the time it first started, so its row counts the whole wait.
     *
     * @return Result<int> The rows changed, 0 for a run that is not waiting for its worker.
     */
    public function markClaimedRunning(int $jobId): Result
    {
        return $this->sqliteStatementRunner->execute("UPDATE \"jobs\" SET status = 'running', started_at = COALESCE(started_at, CURRENT_TIMESTAMP), updated_at = CURRENT_TIMESTAMP,
                deadline_clock = NULL, launcher_pid = 0, launcher_start_mark = ''
            WHERE id = :id AND status = 'starting'", [
            ':id' => [$jobId, SQLITE3_INTEGER],
        ], 'markClaimedRunning', LogCategory::forClass(self::class));
    }

    /**
     * Puts a running run back in the queue as the same run, to look again at `$notBefore`, a
     * naive-UTC time, with `$line` as the sentence its row shows meanwhile. It changes the row only
     * while the run is running and no stop was asked of it, so a stop that came first ends the
     * run as it would any other. The run keeps its `started_at`, so its row says how long it has
     * waited, and its path locks are released, because a run in the queue works on nothing. Its
     * stage checklist shows every stage it has not finished as waiting, as
     * {@see StageSnapshot::waiting()} says, so the Stages list agrees with the Queued its row
     * shows.
     *
     * @return Result<bool> Whether the run went back to the queue.
     */
    public function returnToQueue(int $jobId, string $notBefore, string $line): Result
    {
        $stagesJson = $this->waitingStagesJson($jobId);
        /* sql-identifier: the options without the mark are an expression over options_json with a constant key */
        $result = $this->sqliteStatementRunner->execute("UPDATE \"jobs\"
            SET status = 'queued',
                not_before = :not_before,
                options_json = " . TaskQueueRepository::withoutStartupWaitMark() . ",
                latest_log_line = :line,
                progress_stages_json = CASE WHEN :has_stages = 1 THEN :stages ELSE progress_stages_json END,
                percent = 0,
                worker_pid = NULL,
                worker_start_mark = '',
                launcher_pid = 0,
                launcher_start_mark = '',
                deadline_clock = NULL,
                deadline_reason = NULL,
                current_media_file_id = NULL,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND status = 'running' AND cancel_requested_at IS NULL", [
            ':not_before' => [$notBefore, SQLITE3_TEXT],
            ':line'       => [DisplayUtils::stripColor($line), SQLITE3_TEXT],
            ':has_stages' => [$stagesJson === null ? 0 : 1, SQLITE3_INTEGER],
            ':stages'     => [$stagesJson, $stagesJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ':id'         => [$jobId, SQLITE3_INTEGER],
        ], 'returnToQueue', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            return $result;
        }
        $returned = $result->getValue() > 0;
        if ($returned) {
            $this->taskQueueRepository->releasePathLocks($jobId);
        }

        return Result::successWithBool($returned, $returned ? 'The run went back to the queue.' : 'The run was no longer running, so it stayed as it was.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored checklist of a run as it reads while the run waits in the queue, or null when
     * the run has none or it cannot be read, which leaves the stored column as it is.
     */
    private function waitingStagesJson(int $jobId): ?string
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT progress_stages_json FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'waitingStagesJson',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return null;
        }
        $value = $row->getValue();
        $snapshot = StageSnapshot::fromJson(is_array($value) ? Cast::toStringOrNull($value['progress_stages_json'] ?? null) : null, $problem);
        if ($problem !== null || $snapshot->isEmpty()) {
            return null;
        }

        return Json::encodeDisplayValue($snapshot->waiting()->toArray());
    }

    /**
     * Records the worker a launcher started for a run it claimed, and that the launcher's part
     * is done, so the sweep of orphaned runs no longer judges the run by the launcher. A spawn
     * that reports no pid, as on Windows, records no worker, and the worker records itself when
     * it starts, inside the grace a starting worker gets. A run that is no longer at `starting`
     * is left alone, because its worker has already recorded itself.
     *
     * @return Result<int> The rows changed.
     */
    public function recordStartedWorker(int $jobId, ProcessIdentity $worker): Result
    {
        return $this->sqliteStatementRunner->execute("UPDATE \"jobs\" SET worker_pid = :worker_pid, worker_start_mark = :mark,
                launcher_pid = 0, launcher_start_mark = '', updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND status = 'starting'", [
            ':worker_pid' => [$worker->pid, SQLITE3_INTEGER],
            ':mark'       => [$worker->startMark, SQLITE3_TEXT],
            ':id'         => [$jobId, SQLITE3_INTEGER],
        ], 'recordStartedWorker', LogCategory::forClass(self::class));
    }

    /**
     * How many times the sweep of orphaned runs queued the run again because the process that
     * was starting it stopped before it started a worker.
     *
     * @return Result<int>
     */
    public function launchRetriesOf(int $jobId): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT launch_retries FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'launchRetriesOf',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        $value = $row->getValue();

        return Result::successWithInt(RowCast::int(is_array($value) ? ($value['launch_retries'] ?? 0) : 0), '', LogLevel::Debug);
    }

    /**
     * Moves a job to a terminal status. The first terminal write wins: the WHERE clause
     * refuses to overwrite an already-terminal job, so a cancel racing the worker, such as
     * a `canceled` the cancel flow set, cannot be overwritten by a late `completed`. A
     * 0-row update is logged at warning, so a rejected double-finalization is visible, and at
     * debug when the job already has the status asked for, because nothing was rejected then.
     * The write that wins raises the job's notification. $cause is kept for a failure whose
     * cause lies outside this machine, and $messageIsFailureCount says whether $error is the
     * failure count sentence alone, which the Task Dashboard reads to show the run's leading
     * failure reason in its place.
     *
     * @return Result<null>
     */
    public function markFinished(int $jobId, string $status, ?string $error = null, ?FailureCause $cause = null, bool $messageIsFailureCount = false): Result
    {
        $won = $this->finishRow($jobId, $status, $error, $cause, $messageIsFailureCount);
        if ($won->isFailure()) {
            return $won;
        }

        return Result::success('Job marked finished.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * {@see markFinished()}, answering whether this write is the one that ended the job, so a
     * caller that keeps the run's log keeps it once.
     *
     * @return Result<bool>
     */
    private function finishRow(int $jobId, string $status, ?string $error, ?FailureCause $cause, bool $messageIsFailureCount = false): Result
    {
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $stmt = $this->db->prepare("UPDATE \"jobs\"
            SET status = :status,
                percent = CASE WHEN :ends_full = 1 THEN 100 ELSE percent END,
                error_message = :error_message,
                message_is_failure_count = :failure_count,
                failure_cause = :failure_cause,
                canceled_at = CASE WHEN :status = 'canceled' THEN CURRENT_TIMESTAMP ELSE canceled_at END,
                current_media_file_id = NULL,
                finished_at = CURRENT_TIMESTAMP,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id
              AND status NOT IN (" . JobLifecycle::terminalSqlList() . ')');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare markFinished statement: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->bindValue(':ends_full', JobLifecycle::statusEndsAtFullPercent($status) ? 1 : 0, SQLITE3_INTEGER);
        // The run's sentence names files and folders, and every place that shows it reads it
        // here, so a direction override in a name is stored as its escape.
        $error = $error === null ? null : LogText::directionSafe($error);
        $stmt->bindValue(':error_message', $error, $error === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':failure_cause', $cause?->value, $cause === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':failure_count', $messageIsFailureCount && $error !== null ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $jobId, SQLITE3_INTEGER);

        $result = $this->sqliteStatementRunner->executeWrite($stmt, 'TaskJobLifecycleRepository markFinished');
        if ($result === false) {
            return Result::databaseFailure(
                $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'mark finished'),
            );
        }

        $won = $this->db->changes() > 0;
        if ($won) {
            $this->noteUnfinishedFirstScan($jobId, $status);
        }
        if (!$won) {
            // A stop and the run itself both record a cancel, and the second finds its own answer.
            $kept = $this->sqliteStatementRunner->fetchOne('SELECT status FROM "jobs" WHERE id = :id', [':id' => [$jobId, SQLITE3_INTEGER]], 'markFinished kept status');
            $this->logger->log(
                $kept->isSuccess() && ($kept->getValue()['status'] ?? null) === $status ? LogLevel::Debug : LogLevel::Warning,
                sprintf(
                    'markFinished(job=%d, status=%s) updates 0 rows. The task is already terminal or missing. The first terminal write wins.',
                    $jobId,
                    $status,
                ),
                LogCategory::forClass(self::class),
            );
        } else {
            $this->taskEnds->ended($jobId, $status);
        }

        // Free any per-file lock this job held. Every terminal transition flows through
        // here, whether completed, failed or canceled, and reconciliation calls this too,
        // so a finished job cannot keep a file reserved. It is a no-op when the job held no
        // lock, as a non-mutating task does, or when the lock was already released.
        // TaskQueueRepository owns the lock table, which is the other half of the claim.
        $this->taskQueueRepository->releasePathLocks($jobId);

        return Result::successWithBool($won, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds to the message of a scan that just ended failed or canceled the sentence that names
     * the libraries whose first scan it leaves unfinished, so the run's card, its history row,
     * and its closing update say what the person has to do. Only the write that ended the run
     * calls it, so the sentence is added once, and a failed write leaves the message as it was.
     * See docs/LIBRARY_SCAN_CONTRACT.md "A first scan that did not finish".
     */
    private function noteUnfinishedFirstScan(int $jobId, string $status): void
    {
        $note = $this->unfinishedFirstScans->jobNote($jobId, $status);
        if ($note === null) {
            return;
        }
        $noted = $this->sqliteStatementRunner->execute(
            "UPDATE \"jobs\" SET error_message = CASE WHEN error_message IS NULL OR trim(error_message) = '' THEN :note ELSE error_message || ' ' || :note END, message_is_failure_count = 0 WHERE id = :id",
            [':note' => [$note, SQLITE3_TEXT], ':id' => [$jobId, SQLITE3_INTEGER]],
            'noteUnfinishedFirstScan',
            LogCategory::forClass(self::class),
        );
        if ($noted->isFailure()) {
            $this->logger->warning(sprintf('Could not add the unfinished first scan to the message of task run #%d: %s', $jobId, $noted->getMessage()), LogCategory::forClass(self::class));
        }
    }

    /**
     * Marks every file a finished run never reached as skipped. This makes the list
     * self-healing when a disposition path was missed, the worker died, or an item threw
     * before writing its result. `$terminalStatus` is the status the run ends with, and a
     * canceled run gives those files the reasons of docs/TASK_FILE_REPORTS.md "The run's file
     * list": the file it was working on says it was canceled then, and the others that it never
     * reached them. The file in work is `$fileInFlight`, which a caller reads with
     * {@see fileInFlight()} before a write of its own that ends the job clears it, or the job's
     * own when it is null.
     *
     * @return Result<int> Payload: number of swept files.
     */
    public function finalizeUnresolvedJobFiles(int $jobId, string $terminalStatus, ?int $fileInFlight = null): Result
    {
        $canceled = $terminalStatus === JobLifecycle::Canceled->value;

        // A batch run that ended before its list of files was whole keeps none of the rows that
        // listing wrote, because a count of files not reached that is only how far the listing
        // got reads as the run's size. A run that waited and looks again keeps the rows its first
        // look worked on, which are then swept as any run's are.
        if ($this->stillFindingFiles($jobId)) {
            $dropped = $this->dropUnfinishedList($jobId);
            if ($dropped->isFailure() || $dropped->getValue() === 0) {
                return $dropped->isFailure() ? $dropped : Result::successWithInt(0, 'The run ended while it was finding files, so it keeps no file rows.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        $swept = $canceled
            ? $this->jobListedFiles->resolveUnreached($jobId, JobListedFileRepository::CANCELED_REASON, JobListedFileRepository::CANCELED_WHILE_WORKING_REASON, $fileInFlight ?? $this->fileInFlight($jobId))
            : $this->jobListedFiles->resolveUnreached($jobId, null);
        // A season or title the run never reached, or left in flight, takes the state of its
        // files once they are swept, and the job counts its units again.
        if ($swept->isSuccess() && $this->reportUnits !== null) {
            $settled = $this->reportUnits->settleUnfinished($jobId);
            if ($settled->isFailure()) {
                $this->logger->warning(sprintf('Could not settle the unfinished units of task run #%d: %s', $jobId, $settled->getMessage()), LogCategory::forClass(self::class));
            }
        }

        return $swept;
    }

    /**
     * The media file the job's last progress write named as in work, or 0 when it named none, as
     * after the file ended or once a write ended the job, or when the read failed. A failed read is
     * logged, and the sweep then says of every file it sweeps that the run never reached it.
     */
    public function fileInFlight(int $jobId): int
    {
        $read = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COALESCE(current_media_file_id, 0) FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'fileInFlight',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            $this->logger->warning(sprintf('Could not read which file task run #%d was working on, so every file it did not finish reads as not reached: %s', $jobId, $read->getMessage()), LogCategory::forClass(self::class));
            return 0;
        }

        return max(0, $read->getValue());
    }

    /**
     * Whether the job's stored stage list says it had not finished finding its files. A read that
     * fails answers false, so the run's rows are swept as before rather than removed.
     */
    private function stillFindingFiles(int $jobId): bool
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT progress_stages_json FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'stillFindingFiles',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure() || !is_array($row->getValue())) {
            return false;
        }

        $problem = null;

        return BatchRunStages::stillFindingFiles(StageSnapshot::fromJson(Cast::toStringOrNull($row->getValue()['progress_stages_json'] ?? null), $problem));
    }

    /**
     * Removes the file rows and the season or title rows that the listing of a run wrote before
     * the run ended while it was still listing its files, so it keeps none of them, as a run that
     * ended before it listed any keeps none. The rows that hold a result stay, with the season or
     * title rows they name, as {@see JobListedFileRepository::dropList()} says.
     *
     * @return Result<int> Payload: how many file rows are left, 0 when the run keeps none.
     */
    private function dropUnfinishedList(int $jobId): Result
    {
        $dropped = $this->jobListedFiles->dropList($jobId);
        if ($dropped->isFailure()) {
            return $dropped;
        }
        $left = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT count(*) FROM "runtime"."job_listed_files" WHERE job_id = :job_id',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'dropUnfinishedList left',
            LogCategory::forClass(self::class),
        );
        if ($left->isFailure()) {
            return $left;
        }
        if ($this->reportUnits !== null) {
            $units = $left->getValue() === 0 ? $this->reportUnits->dropUnits($jobId) : $this->reportUnits->dropUnitsWithoutFiles($jobId);
            if ($units->isFailure()) {
                $this->logger->warning(sprintf('Could not remove the season or title rows of task run #%d, which ended while it was finding files: %s', $jobId, $units->getMessage()), LogCategory::forClass(self::class));
            }
        }

        return Result::successWithInt($left->getValue(), 'The rows the unfinished listing wrote were removed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Updates `jobs.latest_log_line` after the initial queue message.
     *
     * The line arrives from a task's progress emit rather than from the logging sinks, so
     * it is the one persisted log text {@see \App\Core\Logging\FileLogSink} and
     * {@see \App\Core\Logging\TaskLogCapture} do not clean, and it is shown in three
     * places: the task-log modal's "Last:" header, the dashboard activity cards and the
     * media-row snippet. It is stripped here, at the one choke point.
     *
     * A progress emit never moves a job into a terminal state. The percent and the log line
     * are progress, `status` is lifecycle, and lifecycle has one writer,
     * {@see markFinished()}. A terminal status arriving here is recorded as progress,
     * meaning the percent, the message and the Mercure event, and leaves the column alone.
     *
     * That guard is required rather than defensive. Every task emits its own closing
     * `completed` line before returning, and the worker calls `markFinished()` after
     * `execute()` returns, so writing `status = 'completed'` here trips
     * `markFinished()`'s first-terminal-write-wins WHERE, which updates 0 rows and leaves
     * `finished_at` NULL. The dashboard reads a NULL `finished_at` as still running and
     * renders `now - started_at`, so a job that took three minutes displays as "37h" once
     * the page is opened a day and a half later. `JobsPruner` deletes only a row that has a
     * `finished_at`, so it can never clean those up.
     *
     * @param int $percent How far the run is. A failed or canceled run's closing write leaves
     *        the stored percent alone, so its row keeps how far it got, as
     *        {@see JobLifecycle::endsAtFullPercent()} says.
     * @param ?string $stagesJson This run's stage checklist, or null to leave the stored one
     *        alone. It rides this statement rather than getting its own, because the emit it
     *        comes from is already coalesced to one write per cadence window and a second
     *        UPDATE per emit would double the scan's progress write rate for nothing. Null
     *        means no news rather than clear it, so a task without stages does not blank the
     *        column a staged task filled.
     * @param ?int $currentMediaFileId The file the run is processing, or null to leave the
     *        stored one alone. It rides this statement for the same reason. A terminal
     *        status clears it here as {@see markFinished()} does, because the worker's
     *        closing emit lands after markFinished().
     * @param ?TaskRunSummary $resultCounts The run's tally so far, or null to leave the stored
     *        counts alone. It rides this statement for the same reason, so a dashboard read
     *        shows a running job's counts without counting its file rows. Only an unfinished
     *        row takes it, because {@see updateResultCounts()} writes the final tally and a
     *        closing emit carries an older one.
     * @param bool $unlessBusy Whether the write waits at most
     *        {@see SettingsRegistry::TASK_PROGRESS_WRITE_WAIT_MS} for the main database's write
     *        lock and is left out after it, which a run's progress between its milestones takes,
     *        because the next write carries the same row and a scan's per-file progress would
     *        otherwise wait out the whole busy timeout while a media server step writes. A left
     *        out write answers a no-op at debug level.
     * @return Result<int>
     */
    public function updateProgress(
        int     $jobId,
        string  $status,
        int     $percent,
        ?string $latestLogLine,
        ?string $rawOutput = null,
        ?string $stagesJson = null,
        ?int    $currentMediaFileId = null,
        ?TaskRunSummary $resultCounts = null,
        bool    $unlessBusy = false,
    ): Result {
        $latestLogLine = $latestLogLine === null ? null : DisplayUtils::stripColor($latestLogLine);
        $isTerminal = JobLifecycle::tryFrom(strtolower(trim($status)))?->isTerminal() ?? false;
        // A failed or canceled run's closing write keeps the percent the run reached.
        $keepsPercent = $isTerminal && !JobLifecycle::statusEndsAtFullPercent($status);
        $takesCounts = '(:has_counts = 1 AND :is_terminal = 0 AND finished_at IS NULL)';

        $sql = "UPDATE \"jobs\"
            SET status = CASE WHEN :is_terminal = 1 THEN status ELSE :status END,
                percent = CASE WHEN :keeps_percent = 1 THEN percent ELSE :percent END,
                latest_log_line = :latest_log_line,
                progress_stages_json = CASE WHEN :has_stages = 1 THEN :progress_stages_json ELSE progress_stages_json END,
                current_media_file_id = CASE
                    WHEN :is_terminal = 1 THEN NULL
                    WHEN :has_current_file = 1 THEN :current_media_file_id
                    ELSE current_media_file_id
                END,
                result_evaluated = CASE WHEN {$takesCounts} THEN :result_evaluated ELSE result_evaluated END,
                result_failed = CASE WHEN {$takesCounts} THEN :result_failed ELSE result_failed END,
                result_skipped = CASE WHEN {$takesCounts} THEN :result_skipped ELSE result_skipped END,
                result_deferred = CASE WHEN {$takesCounts} THEN :result_deferred ELSE result_deferred END,
                result_changed = CASE WHEN {$takesCounts} THEN :result_changed ELSE result_changed END,
                result_matched = CASE WHEN {$takesCounts} THEN :result_matched ELSE result_matched END,
                result_would_change = CASE WHEN {$takesCounts} THEN :result_would_change ELSE result_would_change END,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id";
        $bindings = [
            ":is_terminal"     => [$isTerminal ? 1 : 0, SQLITE3_INTEGER],
            ":keeps_percent"   => [$keepsPercent ? 1 : 0, SQLITE3_INTEGER],
            ":status"          => [$status, SQLITE3_TEXT],
            ":percent"         => [max(0, min(100, $percent)), SQLITE3_INTEGER],
            ":latest_log_line" => [$latestLogLine, $latestLogLine === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ":has_stages"      => [$stagesJson === null ? 0 : 1, SQLITE3_INTEGER],
            ":progress_stages_json" => [$stagesJson, $stagesJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ":has_current_file" => [$currentMediaFileId === null ? 0 : 1, SQLITE3_INTEGER],
            ":current_media_file_id" => [$currentMediaFileId, $currentMediaFileId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ":has_counts"      => [$resultCounts === null ? 0 : 1, SQLITE3_INTEGER],
            ":result_evaluated" => [max(0, $resultCounts->evaluated ?? 0), SQLITE3_INTEGER],
            ":result_failed"   => [max(0, $resultCounts->failed ?? 0), SQLITE3_INTEGER],
            ":result_skipped"  => [max(0, $resultCounts->skipped ?? 0), SQLITE3_INTEGER],
            ":result_deferred" => [max(0, $resultCounts->deferred ?? 0), SQLITE3_INTEGER],
            ":result_changed"  => [max(0, $resultCounts->changed ?? 0), SQLITE3_INTEGER],
            ":result_matched"  => [max(0, $resultCounts->matched ?? 0), SQLITE3_INTEGER],
            ":result_would_change" => [max(0, $resultCounts->wouldChange ?? 0), SQLITE3_INTEGER],
            ":id"              => [$jobId, SQLITE3_INTEGER],
        ];
        if (!$unlessBusy) {
            return $this->sqliteStatementRunner->execute($sql, $bindings, 'updateProgress', LogCategory::forClass(self::class));
        }

        $written = null;
        $this->transactionRunner->runImmediateOnUnlessBusy('main', 'jobs', function () use ($sql, $bindings, &$written): bool {
            $written = $this->sqliteStatementRunner->execute($sql, $bindings, 'updateProgress', LogCategory::forClass(self::class));

            return $written->isSuccess();
        }, 'updateProgress', SettingsRegistry::TASK_PROGRESS_WRITE_WAIT_MS);

        return $written ?? Result::noOp('The progress of the run was not written, because another connection is writing the database, so the next progress write writes it.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Names the file a running batch works on in the run's row, so a Cancel that ends the worker
     * finds it there. It waits for the database's write lock no longer than a progress write does.
     *
     * @return Result<int>
     */
    public function writeFileInWork(int $jobId, int $mediaFileId): Result
    {
        $written = null;
        $this->transactionRunner->runImmediateOnUnlessBusy('main', 'jobs', function () use ($jobId, $mediaFileId, &$written): bool {
            $written = $this->sqliteStatementRunner->execute(
                'UPDATE "jobs" SET current_media_file_id = :file WHERE id = :id AND finished_at IS NULL',
                [':file' => [$mediaFileId, SQLITE3_INTEGER], ':id' => [$jobId, SQLITE3_INTEGER]],
                'writeFileInWork',
                LogCategory::forClass(self::class),
            );

            return $written->isSuccess();
        }, 'writeFileInWork', SettingsRegistry::TASK_PROGRESS_WRITE_WAIT_MS);

        return $written ?? Result::noOp('The file in work was not written, because another connection is writing the database, so the next progress write writes it.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes a running batch's tally so far to its job while the run has not finished, as a stop
     * that ends the worker does with the tally its last flush did not carry, so the job holds the
     * count the run reached when the canceled write after it makes the run's sentence.
     *
     * @return Result<int>
     */
    public function updateRunningCounts(int $jobId, TaskRunSummary $counts): Result
    {
        return $this->sqliteStatementRunner->execute('UPDATE "jobs"
            SET result_evaluated = :result_evaluated,
                result_failed = :result_failed,
                result_skipped = :result_skipped,
                result_deferred = :result_deferred,
                result_changed = :result_changed,
                result_matched = :result_matched,
                result_would_change = :result_would_change,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND finished_at IS NULL', [
            ':result_evaluated'    => [max(0, $counts->evaluated), SQLITE3_INTEGER],
            ':result_failed'       => [max(0, $counts->failed), SQLITE3_INTEGER],
            ':result_skipped'      => [max(0, $counts->skipped), SQLITE3_INTEGER],
            ':result_deferred'     => [max(0, $counts->deferred), SQLITE3_INTEGER],
            ':result_changed'      => [max(0, $counts->changed), SQLITE3_INTEGER],
            ':result_matched'      => [max(0, $counts->matched), SQLITE3_INTEGER],
            ':result_would_change' => [max(0, $counts->wouldChange), SQLITE3_INTEGER],
            ':id'                  => [$jobId, SQLITE3_INTEGER],
        ], 'updateRunningCounts', LogCategory::forClass(self::class));
    }

    /**
     * Writes a line and its percent to a run that has not finished, inside whatever transaction
     * the caller holds on the main database, for {@see \App\Tasks\Execution\Support\TaskProgressReporter::writeCommittedLine()}.
     * A finished run keeps the line it ended with.
     *
     * @return Result<int>
     */
    public function writeCommittedLine(int $jobId, int $percent, string $latestLogLine): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE "jobs" SET latest_log_line = :latest_log_line, percent = :percent, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND finished_at IS NULL',
            [
                ':latest_log_line' => [DisplayUtils::stripColor($latestLogLine), SQLITE3_TEXT],
                ':percent'         => [max(0, min(100, $percent)), SQLITE3_INTEGER],
                ':id'              => [$jobId, SQLITE3_INTEGER],
            ],
            'writeCommittedLine',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The percent stored for the job, which a closing event for a failed or canceled run
     * carries so it says what the row says, or null when the row cannot be read. The
     * statement runner logs a failed read.
     */
    public function storedPercent(int $jobId): ?int
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT percent FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'storedPercent',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return null;
        }
        $value = $row->getValue();

        return is_array($value) ? max(0, min(100, RowCast::int($value['percent'] ?? 0))) : null;
    }

    /**
     * The message of a job that failed or ended with failed files, or null for any other job and
     * for a row that cannot be read. The statement runner logs a failed read.
     */
    public function storedFailure(int $jobId): ?string
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT status, error_message FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'storedFailure',
            LogCategory::forClass(self::class),
        );
        $value = $row->isFailure() ? null : $row->getValue();
        if (!is_array($value) || !JobLifecycle::reportsFailure(RowCast::string($value['status'] ?? ''))) {
            return null;
        }
        $message = trim(RowCast::string($value['error_message'] ?? ''));

        return $message === '' ? 'The run ended with errors.' : $message;
    }

    /**
     * Puts a line on a running job that its worker cannot write, such as while the worker
     * waits in a kernel call, and only while the worker has written nothing since `$seenUpdatedAt`.
     *
     * It leaves `updated_at` alone, because that column is when the worker last wrote, and
     * the caller reads it to decide whether the worker is still quiet.
     *
     * @return Result<int> The rows changed, 0 when the worker wrote or the job moved on.
     */
    public function updateQuietLine(int $jobId, string $seenUpdatedAt, string $latestLogLine): Result
    {
        return $this->sqliteStatementRunner->execute('UPDATE "jobs" SET latest_log_line = :latest_log_line
            WHERE id = :id AND status = :status AND updated_at = :seen_updated_at', [
            ':latest_log_line' => [$latestLogLine, SQLITE3_TEXT],
            ':id'              => [$jobId, SQLITE3_INTEGER],
            ':status'          => [JobLifecycle::Running->value, SQLITE3_TEXT],
            ':seen_updated_at' => [$seenUpdatedAt, SQLITE3_TEXT],
        ], 'updateQuietLine', LogCategory::forClass(self::class));
    }

    /** @param array<string, int> $counts *
     * @return Result<int>
     */
    public function updateResultCounts(int $jobId, array $counts): Result
    {
        return $this->sqliteStatementRunner->execute('UPDATE "jobs"
            SET result_total = :result_total,
                scope_file_count = :scope_file_count,
                result_evaluated = :result_evaluated,
                result_failed = :result_failed,
                result_skipped = :result_skipped,
                result_deferred = :result_deferred,
                result_changed = :result_changed,
                result_matched = :result_matched,
                result_would_change = :result_would_change,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id', [
            ':result_total'        => [max(0, Cast::toInt($counts['total'] ?? 0)), SQLITE3_INTEGER],
            ':scope_file_count'    => [max(0, Cast::toInt($counts['scope_file_count'] ?? 0)), SQLITE3_INTEGER],
            ':result_evaluated'    => [max(0, Cast::toInt($counts['evaluated'] ?? 0)), SQLITE3_INTEGER],
            ':result_failed'       => [max(0, Cast::toInt($counts['failed'] ?? 0)), SQLITE3_INTEGER],
            ':result_skipped'      => [max(0, Cast::toInt($counts['skipped'] ?? 0)), SQLITE3_INTEGER],
            ':result_deferred'     => [max(0, Cast::toInt($counts['deferred'] ?? 0)), SQLITE3_INTEGER],
            ':result_changed'      => [max(0, Cast::toInt($counts['changed'] ?? 0)), SQLITE3_INTEGER],
            ':result_matched'      => [max(0, Cast::toInt($counts['matched'] ?? 0)), SQLITE3_INTEGER],
            ':result_would_change' => [max(0, Cast::toInt($counts['would_change'] ?? 0)), SQLITE3_INTEGER],
            ':id'                  => [$jobId, SQLITE3_INTEGER],
        ], 'updateResultCounts', LogCategory::forClass(self::class));
    }

    /**
     * Replace the run's result snapshot, which a system task's closing count does, because its
     * noun and verb are known only once the run has counted, as "1 of 12 titles changed".
     *
     * @return Result<int>
     */
    public function updateResultSnapshot(int $jobId, TaskResultSnapshot $snapshot): Result
    {
        $json = Json::encodeValue($snapshot->toArray());
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode jobs.result_snapshot_json as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->execute(
            'UPDATE "jobs" SET result_snapshot_json = :result_snapshot_json, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [
                ':result_snapshot_json' => [$json, SQLITE3_TEXT],
                ':id'                   => [$jobId, SQLITE3_INTEGER],
            ],
            'updateResultSnapshot',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Persist the whole a running system task counts toward, so its row reads "3 of 12 checked"
     * under the results bar while it runs.
     *
     * @return Result<int>
     */
    public function updateResultTotal(int $jobId, int $total): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE "jobs" SET result_total = :result_total, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND finished_at IS NULL',
            [
                ':result_total' => [max(0, $total), SQLITE3_INTEGER],
                ':id'           => [$jobId, SQLITE3_INTEGER],
            ],
            'updateResultTotal',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Writes a running job's stage list and nothing else, at once, so the list on the job row
     * says where the run is before the run goes on. A batch run writes it before it lists its
     * files and again once the list is whole, and while it says Find Files the Task Monitor shows
     * no rows and a run that ends there keeps none. A finished job's row is left alone.
     *
     * @return Result<int>
     */
    public function updateStages(int $jobId, string $stagesJson): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE "jobs" SET progress_stages_json = :stages, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND finished_at IS NULL',
            [
                ':stages' => [$stagesJson, SQLITE3_TEXT],
                ':id'     => [$jobId, SQLITE3_INTEGER],
            ],
            'updateStages',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Persist discovery accounting as soon as the candidate list is known so an
     * open task monitor can explain pre-filter files before the job finishes.
     *
     * @return Result<int>
     */
    public function updateDiscoveryCounts(int $jobId, int $scopeFileCount, int $eligibleFileCount): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE "jobs"
             SET scope_file_count = :scope_file_count,
                 result_total = :result_total,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id',
            [
                ':scope_file_count' => [max(0, $scopeFileCount), SQLITE3_INTEGER],
                ':result_total'     => [max(0, $eligibleFileCount), SQLITE3_INTEGER],
                ':id'               => [$jobId, SQLITE3_INTEGER],
            ],
            'updateDiscoveryCounts',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Persist the job's result-column snapshot (result_columns_json). The launch writes the
     * task's declared columns, and the first recorded result writes the run's columns again,
     * which is how a generic Find run carries its per-preset columns.
     *
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $columns
     * @return Result<int>
     */
    public function updateResultColumns(int $jobId, array $columns): Result
    {
        $columnsJson = Json::encodeValue(array_values($columns));
        if ($columnsJson === null) {
            return Result::invalidJsonFailure('Could not encode jobs.result_columns_json as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->execute(
            'UPDATE "jobs" SET result_columns_json = :cols, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [
                ':cols' => [$columnsJson, SQLITE3_TEXT],
                ':id'   => [$jobId, SQLITE3_INTEGER],
            ],
            'updateResultColumns',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function requestCancel(int $jobId): Result
    {
        $terminalList = JobLifecycle::terminalSqlList();
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $result = $this->sqliteStatementRunner->execute("UPDATE \"jobs\"
            SET status = CASE WHEN status = 'queued' THEN 'canceled' ELSE status END,
                cancel_requested_at = CURRENT_TIMESTAMP,
                canceled_at = CASE WHEN status = 'queued' THEN CURRENT_TIMESTAMP ELSE canceled_at END,
                finished_at = CASE WHEN status = 'queued' THEN CURRENT_TIMESTAMP ELSE finished_at END,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND canceled_at IS NULL AND status NOT IN ($terminalList)", [
            ':id' => [$jobId, SQLITE3_INTEGER],
        ], 'requestCancel', LogCategory::forClass(self::class));

        // No WAL checkpoint here: the statement runner has already committed the UPDATE,
        // and in WAL mode a committed write is visible to every other connection's NEXT
        // read transaction without any checkpoint. The worker polls the cancel flag via
        // isCancelRequested(), which opens a FRESH single-statement read each time (not a
        // held-open snapshot), so it sees the flag on its next poll. A
        // wal_checkpoint(TRUNCATE) bought nothing for visibility and, on this user-facing
        // cancel path against the main DB, would block until every reader snapshot drained
        // (web reads hold the main DB open far more than runtime.db).
        $this->logger->debug('requestCancel: jobId=' . $jobId . ' rowsAffected=' . $this->db->changes(), LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * Stores a stop request on a run that is past its time limit, but only while the run is
     * still going with the worker and the limit that {@see \App\Tasks\Execution\JobDeadlineDuty}
     * read. The check and the request are one write, so a run that ended since that read
     * changes no row, and a run the request reached is the last run its worker takes, which
     * {@see \App\Tasks\Execution\TaskWorkerService::runJob()} holds. The duty signals the
     * worker only after a write that changed the row.
     *
     * @return Result<int> The rows changed, 0 for a run that ended or moved on since the read.
     */
    public function requestStopOfOverdueRun(int $jobId, ProcessIdentity $worker, int $deadlineClock): Result
    {
        return $this->sqliteStatementRunner->execute(
            "UPDATE jobs SET cancel_requested_at = COALESCE(cancel_requested_at, CURRENT_TIMESTAMP), updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = 'running' AND worker_pid = :pid AND worker_start_mark = :mark
               AND deadline_clock = :clock",
            [
                ':id'    => [$jobId, SQLITE3_INTEGER],
                ':pid'   => [$worker->pid, SQLITE3_INTEGER],
                ':mark'  => [$worker->startMark, SQLITE3_TEXT],
                ':clock' => [$deadlineClock, SQLITE3_INTEGER],
            ],
            'requestStopOfOverdueRun',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function forceCancelFinalize(int $jobId, ?string $message = null): Result
    {
        // The write below clears the file the run was working on, which the sweep after it names.
        $fileInFlight = $this->fileInFlight($jobId);
        $terminalList = JobLifecycle::terminalSqlList();
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $result = $this->sqliteStatementRunner->execute("UPDATE \"jobs\"
            SET status = 'canceled',
                error_message = CASE
                    WHEN :error_message IS NULL OR trim(:error_message) = '' THEN error_message
                    ELSE :error_message
                END,
                message_is_failure_count = CASE
                    WHEN :error_message IS NULL OR trim(:error_message) = '' THEN message_is_failure_count
                    ELSE 0
                END,
                cancel_requested_at = COALESCE(cancel_requested_at, CURRENT_TIMESTAMP),
                canceled_at = COALESCE(canceled_at, CURRENT_TIMESTAMP),
                current_media_file_id = NULL,
                finished_at = COALESCE(finished_at, CURRENT_TIMESTAMP),
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND status NOT IN ($terminalList)", [
            ':id'            => [$jobId, SQLITE3_INTEGER],
            ':error_message' => [$message === null ? null : LogText::directionSafe($message), $message === null ? SQLITE3_NULL : SQLITE3_TEXT],
        ], 'forceCancelFinalize', LogCategory::forClass(self::class));

        $rowsAffected = $this->db->changes();
        $this->logger->debug('forceCancelFinalize: jobId=' . $jobId . ' rowsAffected=' . $rowsAffected, LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            return $result;
        }
        if ($rowsAffected > 0) {
            $this->noteUnfinishedFirstScan($jobId, JobLifecycle::Canceled->value);
            $this->taskEnds->ended($jobId, JobLifecycle::Canceled->value);
        }

        // The killed worker never reaches its own terminal sweep, so the cancel sweeps here.
        $swept = $this->finalizeUnresolvedJobFiles($jobId, JobLifecycle::Canceled->value, $fileInFlight);
        if ($swept->isFailure()) {
            return $swept;
        }

        return $result;
    }

    /** @return Result<bool> */
    #[Override]
    public function isCancelRequested(int $jobId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT cancel_requested_at FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'isCancelRequested',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('Task run not found for the cancellation check.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(!empty($row['cancel_requested_at']), 'Cancellation check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Self-heal: mark orphaned active jobs (whose worker PID is dead) terminal, and
     * sweep any per-file lock not backed by a still-active job. A self-heal write
     * whose consumers are the per-request and per-launch reads in WebRuntimeBootstrapper
     * and TaskHandler. It lives here because it drives {@see markFinished()} and the lock
     * sweep.
     *
     * This is the only thing that ends a run nobody is running. A worker that dies before
     * it can write a status, whether from a missing interpreter, a fatal at include time,
     * an OOM kill or a reboot, leaves its job at `starting`, `running` or `cancel_requested`
     * with a dead PID, and nothing else in the app touches that row.
     * {@see \App\Web\Services\WebRuntimeBootstrapper::beginRequest()} therefore calls the
     * sweep on every request, and it throttles itself here. Calling it once per worker boot
     * is a self-heal that cannot heal anything breaking after boot.
     *
     * @param bool $force Bypass the throttle. Web callers leave this false. The
     *        long-lived scheduler passes true so every tick re-checks for orphaned
     *        jobs regardless of when a web worker last swept, and it may start a program
     *        to read a worker's start mark, which macOS needs.
     * @return Result<int>
     */
    public function reconcileOrphanedActiveJobs(bool $force = false): Result
    {
        $now = $this->monotonicClock->now();
        if (!$force
            && $this->lastReconcileAt !== null
            && ($now - $this->lastReconcileAt) < SettingsRegistry::ORPHANED_JOB_RECONCILE_INTERVAL_SECONDS
        ) {
            // An empty message is intentional silence to
            // {@see \App\Core\Utils\ResultHandler::log()}. The throttle is the steady state,
            // because this runs on every web request, about 50 of them per Media Table page
            // load with one per cover image, and a line each would say only that nothing
            // happened. It is still a Success carrying 0 rather than a NoOp, because the
            // declared Result<int> is what a caller unwraps and a NoOp would hand it null.
            return Result::successWithInt(0, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (!$force) {
            $this->lastReconcileAt = $now;
        }

        // Answered by `idx_jobs_status`, but only while the planner's statistics are
        // current: `jobs` churns, and with a stale `sqlite_stat1` claiming nine rows the
        // planner declines the index and scans the whole table on every sweep, at 5.0 ms
        // against 0.037 ms, over rows made wide by four JSON columns. Keeping those numbers
        // true is {@see \App\Core\Database\PlannerStatisticsRefresher}'s job. The `ORDER BY`
        // costs a temp b-tree over what is always a handful of rows and buys deterministic
        // oldest-first reconciliation. Its `+id` keeps the rowid order from choosing the
        // plan. SQLite before 3.46, which the Mac app's runtime ships, scans every run to skip
        // that sort while the active statuses look like 40% of the table, as they do live.
        /* sql-identifier: the status list is JobLifecycle's own literal list */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, status, worker_pid, worker_start_mark, cancel_requested_at
                , updated_at, started_at, deadline_clock, launcher_pid, launcher_start_mark, launch_retries
            FROM "jobs"
            WHERE status IN (' . JobLifecycle::activeSqlList() . ')
            ORDER BY +id ASC',
            [],
            'reconcileOrphanedActiveJobs',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        // A page waits for its check, so the questions of one check that start a program share
        // one limit, and a run whose question found no time left stays for a later check. The
        // background runner's check, which passes $force, asks every question in full.
        $probeTime = $force ? null : ($this->probeTimeOf)();
        $presenceOf = $probeTime === null ? null : $probeTime->presence(...);
        $stoppedAt = $this->stopRecord->requestedAt();
        $reconciled = 0;
        $aliveWithCancelRequest = 0;
        $aliveWithoutCancel = 0;

        foreach ($fetchResult->getValue() as $row) {
            $jobId = RowCast::int($row['id'] ?? 0);
            $workerPid = RowCast::int($row['worker_pid'] ?? 0);
            $status = strtolower(RowCast::string($row['status'] ?? 'running'));
            $cancelRequested = !empty($row['cancel_requested_at']) || $status === JobLifecycle::CancelRequested->value;
            if ($jobId < 1) {
                continue;
            }

            // A run at `starting` that still names its launcher has no worker yet, because the
            // launcher clears its name in the write that records the worker. A launcher that
            // is gone stopped before it started one, so nobody will start the run, and it is
            // queued again at once rather than after the grace a starting worker gets. Each
            // run is queued again this way only up to the limit.
            $launcher = new ProcessIdentity(RowCast::int($row['launcher_pid'] ?? 0), RowCast::string($row['launcher_start_mark'] ?? ''));
            $launcherStopped = $status === JobLifecycle::Starting->value && $launcher->isSet()
                && ($force ? $launcher->presenceBySpawning() : $probeTime?->presence($launcher, false)) === ProcessPresence::Gone;
            if ($launcherStopped && !$cancelRequested && RowCast::int($row['launch_retries'] ?? 0) < SettingsRegistry::RUN_LAUNCH_RETRY_LIMIT) {
                $again = $this->taskQueueRepository->requeueAfterStoppedLauncher($jobId, $launcher);
                if ($again->isFailure()) {
                    $this->logger->warning(sprintf('Could not queue task run #%d again after the process that was starting it stopped: %s', $jobId, $again->getMessage()), LogCategory::forClass(self::class));
                } elseif ($again->getValue()) {
                    $this->logger->notice(sprintf('Queued task run #%d again, because the process that was starting it stopped before it started a worker for it.', $jobId), LogCategory::forClass(self::class));
                }
                continue;
            }

            $verdict = $launcherStopped ? RunWorkerVerdict::Gone : RunWorkerLiveness::verdict(
                new ProcessIdentity($workerPid, RowCast::string($row['worker_start_mark'] ?? '')),
                RowCast::string($row['updated_at'] ?? ''),
                time(),
                RunWorkerLiveness::startBy(JobLifecycle::tryFrom($status), $row),
                $presenceOf,
                bySpawning: $force,
            );
            if ($verdict->mayBeAlive()) {
                if ($workerPid > 0 && $cancelRequested) {
                    $aliveWithCancelRequest++;
                } elseif ($workerPid > 0) {
                    $aliveWithoutCancel++;
                }
                continue;
            }

            if ($cancelRequested) {
                // The only one of the three that is a cancellation: somebody asked, and
                // the worker went away rather than reporting back.
                $finalStatus = JobLifecycle::Canceled->value;
                $message = 'The task was canceled. Its worker stopped without reporting back.';
                $eventSentence = "Canceled '%s'.";
            } elseif ($stoppedAt !== null && self::startedBy($row, $stoppedAt)) {
                // The supervisor recorded a requested stop after this run began, so the stop
                // ended the worker. A service stop or an in-app restart is not a fault.
                $finalStatus = JobLifecycle::Canceled->value;
                $message = 'The task stopped when Tabularr was stopped. Run it again to finish it.';
                $eventSentence = "'%s' stopped when Tabularr was stopped.";
            } elseif ($verdict === RunWorkerVerdict::EndedByUpdate) {
                // The schema step of an update marked the run, because the update stopped
                // the version whose worker had it.
                $finalStatus = JobLifecycle::Canceled->value;
                $message = 'The task stopped when Tabularr was updated. Run it again to finish it.';
                $eventSentence = "'%s' stopped when Tabularr was updated.";
            } elseif ($verdict === RunWorkerVerdict::UnconfirmedAndQuiet) {
                $finalStatus = JobLifecycle::Failed->value;
                $message = sprintf(
                    'The task stopped. It wrote nothing for %s, and Tabularr could not confirm that its worker process still runs.',
                    DurationFormatter::words(SettingsRegistry::UNCONFIRMED_WORKER_QUIET_SECONDS),
                );
                $eventSentence = "'%s' stopped. Tabularr could not confirm that its worker process still runs.";
            } elseif ($launcherStopped) {
                // The run was queued again once already, and the process that claimed it this
                // time stopped before it started a worker too.
                $finalStatus = JobLifecycle::Failed->value;
                $message = 'The task did not start, because the Tabularr process that was starting it stopped before the task began, '
                    . 'and it stopped again when Tabularr tried a second time. Run the task again to start it.';
                $eventSentence = "'%s' could not be started.";
            } elseif ($status === JobLifecycle::Starting->value) {
                // Reaped at `starting` means the worker never reached markRunning(),
                // because it died in the shell or in its own bootstrap. Finalizing it as
                // `canceled` reads as a user stopping it and sends a report of this
                // failure to the wrong place. It is a failure, and the one record of why
                // is the child's pre-boot output.
                $finalStatus = JobLifecycle::Failed->value;
                $message = WorkerStartFailure::explain(WorkerBootstrapLog::lastLines($jobId));
                $eventSentence = "'%s' could not be started.";
            } else {
                $finalStatus = JobLifecycle::Failed->value;
                $message = 'The task stopped unexpectedly. Its worker process is no longer running.';
                $eventSentence = "'%s' stopped unexpectedly. Its worker process is no longer running.";
            }

            // Ending the row clears the file the run was working on, which the sweep below names.
            $fileInFlight = $this->fileInFlight($jobId);
            $markResult = $this->finishRow($jobId, $finalStatus, $message, null);
            if ($markResult->isSuccess()) {
                $reconciled++;
                // The worker died with its own lines in memory, so the live log every process
                // of the run wrote is kept as the run's log, and its live files are removed.
                // Only the write that ended the job keeps it, so a second sweep racing this one
                // does not save it twice.
                if ($markResult->getValue()) {
                    $this->stoppedRunLog->keep($jobId);
                    // The worker stored no end row, and its start row may be on the Events
                    // page already, so the run would read as still going.
                    $this->stoppedRunEvent->record($jobId, JobLifecycle::from($finalStatus), $eventSentence);
                    // An open Task Dashboard moves the card to History only on a final update,
                    // and no background runner may be watching the run, as after a restart.
                    $this->closingUpdates->publish($jobId);
                    // The worker never cleaned up after the file it was writing, so its unfinished
                    // output, as large as that file, is removed from the hidden .tmp folder.
                    $removed = $this->endedOutputs?->removeOutputsOf($workerPid);
                    if ($removed !== null && $removed->count() > 0) {
                        $this->logger->info(sprintf('Removed %s task run #%d left unfinished when its worker stopped.', $removed->phrase(), $jobId), LogCategory::forClass(self::class));
                    }
                }
                // A dead worker never reached its own terminal sweep.
                $swept = $this->finalizeUnresolvedJobFiles($jobId, $finalStatus, $fileInFlight);
                if ($swept->isFailure()) {
                    $this->logger->warning(sprintf('Could not sweep the unreached files of job %d: %s', $jobId, $swept->getMessage()), LogCategory::forClass(self::class));
                }
            }
        }

        $sweepResult = $this->sweepOrphanedPathLocks();
        if ($sweepResult->isFailure()) {
            return $sweepResult;
        }
        $sweptLocks = $sweepResult->getValue();
        if ($sweptLocks > 0) {
            $this->logger->debug(sprintf('Swept %s.', CountFormatter::withNoun($sweptLocks, 'orphaned path lock', 'orphaned path locks')), LogCategory::forClass(self::class));
        }

        // Only a sweep that CHANGED something speaks, and it speaks once. A job finalized
        // because its worker's PID is gone is what the user wants at the default `info`
        // threshold (Notice): it is the visible trace of a crashed worker, and a dashboard
        // row changing under them has no other explanation. The counts ride on that line.
        if ($reconciled > 0) {
            return Result::successWithInt($reconciled, sprintf(
                'Reconciled %s whose worker PID is gone (alive=%d aliveWithCancelRequest=%d).',
                CountFormatter::withNoun($reconciled, 'orphaned job', 'orphaned jobs'),
                $aliveWithoutCancel,
                $aliveWithCancelRequest,
            ), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // Found nothing, which is the answer nearly every time and therefore silent (an
        // empty message is intentional silence to ResultHandler). The throttle above
        // cannot be relied on to keep this rare: under every execution model that rebuilds
        // the container per request the throttle is never reached, so this ran in full on
        // all ~50 requests of a Media Table page load and wrote a line each.
        return Result::successWithInt(0, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drops every per-file lock not backed by a still-active job.
     *
     * The terminal-path release in markFinished() is the primary mechanism. This is the
     * backstop for a worker that died before writing any terminal status, so a file is never
     * wedged permanently. It reads before it writes and never waits on a busy database,
     * because it runs before authentication on every page request and a DELETE that removes
     * nothing still queues behind VACUUM and ANALYZE for the full busy timeout. A deferred
     * sweep leaves the locks for the next one.
     *
     * @return Result<int>
     */
    private function sweepOrphanedPathLocks(): Result
    {
        /* sql-identifier: the status list comes from JobLifecycle enum cases */
        $predicate = 'job_id NOT IN (SELECT id FROM "jobs" WHERE status IN (' . JobLifecycle::activeSqlList() . '))';
        /* sql-identifier: the predicate contains only JobLifecycle enum cases */
        $present = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 AS present FROM job_path_locks WHERE ' . $predicate,
            [],
            'findOrphanedPathLock',
            LogCategory::forClass(self::class),
        );
        if ($present->isFailure()) {
            return $present;
        }
        if ($present->getValue() === null) {
            return Result::successWithInt(0, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /* sql-identifier: the predicate contains only JobLifecycle enum cases */
        $stmt = $this->db->prepare('DELETE FROM job_path_locks WHERE ' . $predicate);
        if ($stmt === false) {
            return Result::databaseFailure('Could not prepare orphaned path lock cleanup: ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $timeout = $this->db->querySingle('PRAGMA busy_timeout');
        $previousExceptions = $this->db->enableExceptions(false);
        try {
            $this->db->busyTimeout(0);
            $result = $stmt->execute();
            if ($result === false) {
                if (SqliteBusyRetry::isBusyOrLockedError($this->db->lastErrorCode(), $this->db->lastErrorMsg())) {
                    $this->logger->debug('Orphaned path lock cleanup deferred while the database is busy.', LogCategory::forClass(self::class));
                    return Result::successWithInt(0, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
                return Result::databaseFailure('Could not sweep orphaned path locks: ' . $this->db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $result->finalize();
            return Result::successWithInt($this->db->changes(), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        } finally {
            $stmt->close();
            $this->db->busyTimeout(is_int($timeout) ? $timeout : SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS);
            $this->db->enableExceptions($previousExceptions);
        }
    }

    /**
     * Whether this run began at or before the requested stop, read from `started_at` or, for a
     * run that never reached it, `updated_at`.
     *
     * @param array<string, mixed> $row
     */
    private static function startedBy(array $row, int $stoppedAt): bool
    {
        $startedAt = RowCast::string($row['started_at'] ?? '');
        if ($startedAt === '') {
            $startedAt = RowCast::string($row['updated_at'] ?? '');
        }
        $startedAtTs = $startedAt !== '' ? DbClock::parse($startedAt) : null;

        return $startedAtTs !== null && $startedAtTs <= $stoppedAt;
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
}
