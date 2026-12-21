<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\DbClock;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Pins lifecycle writes, orphan reconciliation and database failures on migrated schemas. */
final class TaskJobLifecycleRepositoryCoverageTest extends TestCase
{
    use AssertsResults;
    use CreatesMigratedJobDatabase;

    private TaskJobLifecycleRepository $repo;
    private SettableMonotonicClock $monotonicClock;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $factory = new SqliteRunnerFactory();
        $this->monotonicClock = new SettableMonotonicClock();
        $this->repo = new TaskJobLifecycleRepository(
            $this->monotonicClock,
            $this->library,
            $factory,
            $this->logger,
            new TaskQueueRepository($this->library, $factory, $this->logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), sameFile: new \App\Core\Files\SameFileOnDisk(null)),
            new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $factory, $this->logger),
            self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class),
            \Tests\Support\Tasks\StoppedRunLogs::inDirectory(),
            self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class),
            self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class),
            self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class),
        );
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /**
     * A line written inside a caller's transaction commits or rolls back with it, so a purge's line
     * counts exactly the batches that committed, and a finished run keeps the line it ended with.
     */
    public function testACommittedLineGoesWithTheTransactionAndLeavesAFinishedRunAlone(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, percent, latest_log_line, finished_at, created_at, updated_at) VALUES (7, 'purge', 'running', 40, 'Removed 2,000 of 6,000 files.', NULL, '2026-12-07 00:00:00', '2026-12-07 00:00:00'), (8, 'purge', 'canceled', 40, 'Removed 2,000 of 6,000 files.', '2026-12-07 00:01:00', '2026-12-07 00:00:00', '2026-12-07 00:00:00')");

        $this->db->exec('BEGIN IMMEDIATE');
        self::assertSame(1, self::assertSucceeded($this->repo->writeCommittedLine(7, 60, 'Removed 4,000 of 6,000 files.')));
        $this->db->exec('ROLLBACK');
        self::assertSame('Removed 2,000 of 6,000 files.', $this->db->querySingle('SELECT latest_log_line FROM jobs WHERE id = 7'));

        $this->db->exec('BEGIN IMMEDIATE');
        self::assertSame(1, self::assertSucceeded($this->repo->writeCommittedLine(7, 60, 'Removed 4,000 of 6,000 files.')));
        $this->db->exec('COMMIT');
        self::assertSame(['latest_log_line' => 'Removed 4,000 of 6,000 files.', 'percent' => 60], $this->db->querySingle('SELECT latest_log_line, percent FROM jobs WHERE id = 7', true));

        self::assertSame(0, self::assertSucceeded($this->repo->writeCommittedLine(8, 60, 'Removed 4,000 of 6,000 files.')));
        self::assertSame('Removed 2,000 of 6,000 files.', $this->db->querySingle('SELECT latest_log_line FROM jobs WHERE id = 8'));
    }

    /** Creation normalizes snapshot positions, string keys and nullable source IDs. */
    public function testCreationPersistsNormalizedSnapshotsAndLaunchMetadata(): void
    {
        $this->db->exec("INSERT INTO schedules (id, task_key, schedule_name, next_due_at) VALUES (4, 'scan', 'Nightly', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO task_presets (id, preset_name, task_key) VALUES (5, 'First', 'scan')");
        $result = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key' => 'scan', 'target_paths' => [' /media/a.mkv ', '', ' /media/b.mkv '],
            'status' => 'starting', 'percent' => 9, 'trigger_source' => 'schedule', 'schedule_id' => 4,
            'not_before' => ' 2026-01-01 00:00:00 ',
            'preset_snapshots' => [
                'ignored',
                ['source_preset_id' => 5, 'preset_name' => 'First', 'task_key' => 'scan', 'options' => ['update_version_tag' => false, 0 => 'ignored'], 0 => 'ignored'],
                ['source_preset_id' => -1, 'preset_name' => 'Second', 'task_key' => 'scan', 'options' => 'invalid'],
            ],
        ]);
        $id = $result->isSuccess() ? $result->getValue() : 0;
        self::assertSame(['success', [
            'status' => 'starting', 'percent' => 9, 'trigger_source' => 'schedule', 'schedule_id' => 4,
            'not_before' => '2026-01-01 00:00:00', 'target_paths_json' => '[" /media/a.mkv "," /media/b.mkv "]',
        ], [[0, 5, 'First', '{"update_version_tag":false}'], [1, null, 'Second', '[]']]], [
            $result->getStatus()->value,
            $this->db->querySingle('SELECT status, percent, trigger_source, schedule_id, not_before, target_paths_json FROM jobs JOIN job_inputs ON job_id = id WHERE id = ' . $id, true),
            [
                array_values((array) $this->db->querySingle('SELECT position, source_preset_id, preset_name, options_json FROM job_preset_snapshots WHERE job_id = ' . $id . ' AND position = 0', true)),
                array_values((array) $this->db->querySingle('SELECT position, source_preset_id, preset_name, options_json FROM job_preset_snapshots WHERE job_id = ' . $id . ' AND position = 1', true)),
            ],
        ]);
    }

    /** Seeding drops invalid ids and leaves a file the run already listed where it stands. */
    public function testResolvedDiscoveryFiltersIdsAndPreservesExistingRows(): void
    {
        $seed = static fn(int ...$ids): array => array_map(static fn(int $id): array => ['mediaFileId' => $id, 'path' => ''], array_values($ids));
        $this->repo->seedJobFiles(1, $seed(10))->getValue();
        $this->repo->updateJobFileStatus(1, 10, 'evaluated', null, JobFileEffect::Changed)->getValue();
        $result = $this->repo->seedJobFiles(1, $seed(0, -1, 10, 11));
        self::assertSame([['success', 1], '10:2,11:0', ['success', 0]], [
            $this->outcome($result),
            $this->db->querySingle("SELECT group_concat(media_file_id || ':' || state) FROM (SELECT media_file_id, state FROM runtime.job_listed_files WHERE job_id = 1 ORDER BY media_file_id)"),
            $this->outcome($this->repo->seedJobFiles(1, $seed(0, -1))),
        ]);
    }

    /**
     * Finalization sweeps only the queued and processing files of the selected job, and a
     * canceled run gives a queued file the reason it was not reached and a processing file the
     * reason that the run was canceled while it worked on it.
     */
    #[DataProvider('terminalStatuses')]
    public function testUnresolvedFilesFinalizeWithoutOverwritingResults(string $terminal, ?string $reason): void
    {
        $this->repo->seedJobFiles(1, array_map(static fn(int $id): array => ['mediaFileId' => $id, 'path' => ''], range(10, 16)))->getValue();
        $this->repo->seedJobFiles(2, [['mediaFileId' => 10, 'path' => '']])->getValue();
        $this->db->exec('UPDATE runtime.job_listed_files SET state = CASE media_file_id
            WHEN 11 THEN 1 WHEN 12 THEN 1 WHEN 13 THEN 1 WHEN 14 THEN 2 WHEN 15 THEN 5 WHEN 16 THEN 4 ELSE 0 END WHERE job_id = 1');
        $result = $this->repo->finalizeUnresolvedJobFiles(1, $terminal);
        self::assertSame([['success', 4], '4,4,4,4,2,5,4', 0, $reason === null ? 0 : 4, $reason, ['success', 0]], [
            $this->outcome($result),
            $this->db->querySingle('SELECT group_concat(state) FROM (SELECT state FROM runtime.job_listed_files WHERE job_id = 1 ORDER BY media_file_id)'),
            $this->db->querySingle('SELECT state FROM runtime.job_listed_files WHERE job_id = 2'),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files WHERE job_id = 1 AND reason_id IS NOT NULL'),
            $this->db->querySingle('SELECT group_concat(r.summary, \' | \') FROM (SELECT reason_id FROM runtime.job_listed_files WHERE job_id = 1 AND reason_id IS NOT NULL ORDER BY media_file_id) l JOIN runtime.job_file_reasons r ON r.job_id = 1 AND r.reason_id = l.reason_id'),
            $this->outcome($this->repo->finalizeUnresolvedJobFiles(1, $terminal)),
        ]);
    }

    /** @return array<string, array{string, ?string}> */
    public static function terminalStatuses(): array
    {
        return [
            'completed' => ['completed', null],
            'failed' => ['failed', null],
            // The queued file was never reached, and the three a claim marked processing were in work.
            'canceled' => ['canceled', implode(' | ', [JobListedFileRepository::CANCELED_REASON, ...array_fill(0, 3, JobListedFileRepository::CANCELED_WHILE_WORKING_REASON)])],
        ];
    }

    /** Cancellation finalizes queued work and flags live work without ending it. */
    #[DataProvider('cancelStatuses')]
    public function testCancellationTransitions(string $status, string $expected, int $changed): void
    {
        $this->db->exec("UPDATE jobs SET status = '" . $status . "', percent = 37 WHERE id = 1");
        $result = $this->repo->requestCancel(1);
        $check = $this->repo->isCancelRequested(1);
        $queued = $status === 'queued';
        self::assertSame([['success', $changed], [
            'status' => $expected, 'percent' => 37,
            'requested' => $changed, 'canceled' => $queued ? 1 : 0, 'finished' => $queued ? 1 : 0,
        ], ['success', $changed === 1]], [
            $this->outcome($result),
            $this->db->querySingle('SELECT status, percent, cancel_requested_at IS NOT NULL AS requested,
                canceled_at IS NOT NULL AS canceled, finished_at IS NOT NULL AS finished FROM jobs WHERE id = 1', true),
            $this->outcome($check),
        ]);
    }

    /** @return array<string, array{string, string, int}> */
    public static function cancelStatuses(): array
    {
        return [
            'queued' => ['queued', 'canceled', 1], 'starting' => ['starting', 'starting', 1],
            'running' => ['running', 'running', 1], 'completed' => ['completed', 'completed', 0],
            'failed' => ['failed', 'failed', 0], 'canceled' => ['canceled', 'canceled', 0],
        ];
    }

    /**
     * Forced cancellation preserves existing timestamps and messages unless a replacement is
     * supplied, and the percent the run reached.
     */
    #[DataProvider('cancelMessages')]
    public function testForcedCancellationPreservesExistingMetadata(?string $message, string $expected): void
    {
        $this->db->exec("UPDATE jobs SET percent = 42, error_message = 'Original', cancel_requested_at = '2026-01-01 00:00:00',
            canceled_at = '2026-01-02 00:00:00', finished_at = '2026-01-03 00:00:00' WHERE id = 1");
        $result = $this->repo->forceCancelFinalize(1, $message);
        self::assertSame([['success', 1], [
            'status' => 'canceled', 'percent' => 42, 'error_message' => $expected,
            'cancel_requested_at' => '2026-01-01 00:00:00', 'canceled_at' => '2026-01-02 00:00:00', 'finished_at' => '2026-01-03 00:00:00',
        ], ['success', 0]], [
            $this->outcome($result),
            $this->db->querySingle('SELECT status, percent, error_message, cancel_requested_at, canceled_at, finished_at FROM jobs WHERE id = 1', true),
            $this->outcome($this->repo->forceCancelFinalize(1, 'Late')),
        ]);
    }

    /** @return array<string, array{?string, string}> */
    public static function cancelMessages(): array
    {
        return ['null' => [null, 'Original'], 'blank' => ['  ', 'Original'], 'replacement' => ['Stopped', 'Stopped']];
    }

    /** Forced cancellation fills missing dates while refusing terminal jobs. */
    public function testForcedCancellationFillsDatesAndLeavesTerminalJobsAlone(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed' WHERE id = 2");
        self::assertSame([['success', 1], 1, ['success', 0], 'completed'], [
            $this->outcome($this->repo->forceCancelFinalize(1)),
            $this->db->querySingle('SELECT cancel_requested_at IS NOT NULL AND canceled_at IS NOT NULL AND finished_at IS NOT NULL FROM jobs WHERE id = 1'),
            $this->outcome($this->repo->forceCancelFinalize(2, 'Late')),
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 2'),
        ]);
    }

    /** Running writes store the worker identity and start time for only the selected job. */
    public function testWorkerAndRunningTransitions(): void
    {
        self::assertSame([['success', 1], ['success', 1], ['running', 123, 1], 'queued'], [
            $this->outcome($this->repo->updateWorkerPid(1, new ProcessIdentity(123, ''))),
            $this->outcome($this->repo->markRunning(1)),
            array_values((array) $this->db->querySingle('SELECT status, worker_pid, started_at IS NOT NULL FROM jobs WHERE id = 1', true)),
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 2'),
        ]);
    }

    /** Result counts clamp negative values and reset omitted counts to zero. */
    public function testResultCountsClampAndResetEveryCounter(): void
    {
        $keys = ['total', 'scope_file_count', 'evaluated', 'failed', 'skipped', 'changed', 'matched', 'would_change'];
        $negative = array_fill_keys($keys, -1);
        $this->repo->updateResultCounts(1, array_combine($keys, range(1, 8)))->log(new \App\Core\Utils\ResultHandler($this->logger));
        $positive = $this->countRow();
        $clamped = $this->repo->updateResultCounts(1, $negative);
        $zero = $this->countRow();
        $reset = $this->repo->updateResultCounts(1, ['total' => 9]);
        self::assertSame([range(1, 8), ['success', 1], array_fill(0, 8, 0), ['success', 1], [9, 0, 0, 0, 0, 0, 0, 0]], [
            $positive, $this->outcome($clamped), $zero, $this->outcome($reset), $this->countRow(),
        ]);
    }

    /** @return list<mixed> Counts in the public payload order. */
    private function countRow(): array
    {
        return array_values((array) $this->db->querySingle('SELECT result_total, scope_file_count, result_evaluated,
            result_failed, result_skipped, result_changed, result_matched, result_would_change FROM jobs WHERE id = 1', true));
    }

    /** Discovery counts clamp negative scope and eligible values independently. */
    public function testDiscoveryCountsClampWithoutChangingResults(): void
    {
        $this->db->exec('UPDATE jobs SET result_changed = 7 WHERE id = 1');
        self::assertSame([['success', 1], [0, 0, 7]], [
            $this->outcome($this->repo->updateDiscoveryCounts(1, -10, -20)),
            array_values((array) $this->db->querySingle('SELECT scope_file_count, result_total, result_changed FROM jobs WHERE id = 1', true)),
        ]);
    }

    /** A throttled sweep resumes after its interval without sleeping or replacing the repository. */
    public function testOrphanThrottleExpiresAndForcedSweepsDoNotExtendIt(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'queued' WHERE id = 1");
        $first = $this->outcome($this->repo->reconcileOrphanedActiveJobs());
        $this->db->exec("UPDATE jobs SET status = 'running', updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        $throttled = $this->outcome($this->repo->reconcileOrphanedActiveJobs());
        $during = $this->db->querySingle('SELECT status FROM jobs WHERE id = 1');
        $clock = new \ReflectionProperty(TaskJobLifecycleRepository::class, 'lastReconcileAt');
        $beforeForced = $clock->getValue($this->repo);
        $forced = $this->outcome($this->repo->reconcileOrphanedActiveJobs(true));
        $afterForced = $clock->getValue($this->repo);
        $this->db->exec("UPDATE jobs SET status = 'running', worker_pid = NULL, updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        $this->monotonicClock->advance(SettingsRegistry::ORPHANED_JOB_RECONCILE_INTERVAL_SECONDS + 1);
        self::assertSame([['success', 0], ['success', 0], 'running', ['success', 1], true, ['success', 1], 'failed'], [
            $first, $throttled, $during, $forced, $beforeForced === $afterForced,
            $this->outcome($this->repo->reconcileOrphanedActiveJobs()),
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'),
        ]);
    }

    /** PID-less jobs respect valid grace timestamps and live workers remain active after cancellation requests. */
    public function testOrphanGraceAndLiveWorkerAccounting(): void
    {
        $now = DbClock::now();
        $pid = (int) getmypid();
        // The live worker is this process, recorded with its start mark as a worker records itself.
        $mark = \SQLite3::escapeString(ProcessIdentity::current()->startMark);
        $this->db->exec("UPDATE jobs SET worker_pid = " . $pid . ", worker_start_mark = '" . $mark . "' WHERE id = 1");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid, worker_start_mark, updated_at, cancel_requested_at) VALUES
            (3, 'scan', 'running', " . $pid . ", '" . $mark . "', '2000-01-01 00:00:00', CURRENT_TIMESTAMP),
            (4, 'scan', 'starting', NULL, '', '" . $now . "', NULL),
            (5, 'scan', 'starting', NULL, '', 'invalid', NULL),
            (6, 'scan', 'running', NULL, '', '2000-01-01 00:00:00', CURRENT_TIMESTAMP)");
        $result = $this->repo->reconcileOrphanedActiveJobs(true);
        self::assertSame([['success', 1],
            'Reconciled 1 orphaned job(s) whose worker PID is gone (alive=1 aliveWithCancelRequest=1).',
            'running,queued,running,starting,starting,canceled'], [
                $this->outcome($result), $result->getMessage(),
                $this->db->querySingle('SELECT group_concat(status) FROM (SELECT status FROM jobs ORDER BY id)'),
            ]);
    }

    /** Missing cancellation rows remain a file-not-found failure. */
    public function testMissingCancellationCheckFails(): void
    {
        self::assertSame(['failure', 'file_not_found_failure'], $this->outcome($this->repo->isCancelRequested(999)));
    }

    /** Snapshot insertion failures propagate from creation without becoming successful job IDs. */
    #[DataProvider('snapshotFailures')]
    public function testSnapshotFailuresPropagate(string $failure): void
    {
        $this->db->enableExceptions(false);
        if ($failure === 'prepare') {
            $this->db->setAuthorizer(static fn(int $action, ?string $table): int
                => $action === 18 && $table === 'job_preset_snapshots' ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } else {
            $this->db->exec("CREATE TRIGGER reject_snapshot BEFORE INSERT ON job_preset_snapshots BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        }
        self::assertSame(['failure', 'database_failure'], $this->outcome($this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key' => 'scan', 'preset_snapshots' => [['preset_name' => 'First', 'task_key' => 'scan']],
        ])));
    }

    /** @return array<string, array{string}> */
    public static function snapshotFailures(): array
    {
        return ['prepare' => ['prepare'], 'execute' => ['execute']];
    }

    /**
     * Every terminal write stores its dates and error and releases only its own path locks. A
     * completed run reads 100 percent, and a failed or canceled one keeps the 42 it reached.
     */
    #[DataProvider('finishedStatuses')]
    public function testTerminalWritesReleaseLocksAndRejectLaterOutcomes(string $status, int $percent): void
    {
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/a.mkv', 1), ('/media/b.mkv', 2)");
        $this->db->exec('UPDATE jobs SET percent = 42 WHERE id = 1');
        $result = $this->repo->markFinished(1, $status, 'Outcome');
        $late = $this->repo->markFinished(1, 'completed', 'Late');
        self::assertSame([['success', null], ['success', null], [
            'status' => $status, 'percent' => $percent, 'error_message' => 'Outcome',
            'finished' => 1, 'canceled' => $status === 'canceled' ? 1 : 0,
        ], 2], [
            $this->outcome($result), $this->outcome($late),
            $this->db->querySingle('SELECT status, percent, error_message, finished_at IS NOT NULL AS finished,
                canceled_at IS NOT NULL AS canceled FROM jobs WHERE id = 1', true),
            $this->db->querySingle('SELECT job_id FROM job_path_locks'),
        ]);
    }

    /** @return array<string, array{string, int}> */
    public static function finishedStatuses(): array
    {
        return ['completed' => ['completed', 100], 'errors' => ['completed_with_errors', 100], 'failed' => ['failed', 42], 'canceled' => ['canceled', 42]];
    }

    /** Empty paths and invalid identities leave runtime rows untouched. */
    public function testInvalidFileIdentitiesAreNoOps(): void
    {
        self::assertSame(array_fill(0, 5, ['success', 0]), [
            $this->outcome($this->repo->updateJobFileStatusByPath(1, '  ', 'failed')),
            $this->outcome($this->repo->rebindJobFileByPath(0, '/media/a.mkv', 10)),
            $this->outcome($this->repo->rebindJobFileByPath(1, '', 10)),
            $this->outcome($this->repo->rebindJobFileByPath(1, '/media/a.mkv', 0)),
            $this->outcome($this->repo->updateJobFileOutputs(1, 10, [])),
        ]);
    }

    /** Preparation and execution errors retain the database-failure subtype at public boundaries. */
    #[DataProvider('databaseFailures')]
    public function testDatabaseFailures(string $operation, string $failure): void
    {
        $this->db->enableExceptions(false);
        $fileOperation = in_array($operation, ['insert ids', 'insert paths', 'file status', 'outputs', 'path status', 'rebind', 'finalize'], true);
        // Seeding an id and resolving a file write the list. Every other file write fails on
        // the file's job_files row.
        $table = match (true) {
            in_array($operation, ['insert ids', 'file status'], true) => 'job_listed_files',
            $fileOperation => 'job_files',
            default => 'jobs',
        };
        $schema = $fileOperation ? 'runtime' : 'main';
        $insert = in_array($operation, ['create', 'insert ids', 'insert paths'], true);
        $read = in_array($operation, ['cancel check', 'reconcile'], true);
        // Seeded in SQL, so no statement under test is prepared before the authorizer is set.
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, file_path) VALUES (1, 1, 0, '/media/a.mkv')");
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, job_file_id) VALUES (1, 1, 10, NULL), (1, 2, 0, 1)');
        if ($failure === 'prepare') {
            $action = $read ? 20 : ($insert ? 18 : 23);
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === $action && $name === $table ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } elseif ($failure === 'begin' || $failure === 'commit') {
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === 22 && $name === strtoupper($failure) ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } elseif ($failure === 'readonly') {
            $this->db->exec('PRAGMA query_only = ON');
        } else {
            $this->db->exec('CREATE TRIGGER ' . $schema . '.reject_write BEFORE ' . ($insert ? 'INSERT' : 'UPDATE')
                . ' ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        }
        self::assertSame(['failure', 'database_failure'], $this->outcome($this->writeOperation($operation)));
    }

    /** @return array<string, array{string, string}> */
    public static function databaseFailures(): array
    {
        $cases = [];
        foreach (['create', 'insert ids', 'insert paths', 'file status', 'outputs', 'path status', 'rebind', 'pid', 'running', 'finished', 'finalize', 'progress', 'counts', 'discovery', 'columns', 'cancel', 'force cancel', 'cancel check', 'reconcile', 'deadline'] as $operation) {
            $cases[$operation . ' prepare'] = [$operation, 'prepare'];
            if (!in_array($operation, ['insert ids', 'insert paths', 'finalize', 'cancel check', 'reconcile'], true)) {
                $cases[$operation . ' execute'] = [$operation, 'execute'];
            }
        }
        foreach (['create', 'insert ids', 'insert paths'] as $operation) {
            foreach (['begin', 'commit'] as $failure) {
                $cases[$operation . ' ' . $failure] = [$operation, $failure];
            }
        }
        foreach (['create', 'finished'] as $operation) {
            $cases[$operation . ' readonly'] = [$operation, 'readonly'];
        }
        return $cases;
    }

    /** @return Result<mixed> The operation uses real SQLite error injection. */
    private function writeOperation(string $operation): Result
    {
        return match ($operation) {
            'create' => $this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'scan']),
            'insert ids' => $this->repo->seedJobFiles(1, [['mediaFileId' => 11, 'path' => '']]),
            'insert paths' => $this->repo->seedJobFiles(1, [['mediaFileId' => 0, 'path' => '/media/b.mkv']]),
            'file status' => $this->repo->updateJobFileStatus(1, 10, 'failed'),
            'outputs' => $this->repo->updateJobFileOutputs(1, 10, [11]),
            'path status' => $this->repo->updateJobFileStatusByPath(1, '/media/a.mkv', 'failed'),
            'rebind' => $this->repo->rebindJobFileByPath(1, '/media/a.mkv', 11),
            'pid' => $this->repo->updateWorkerPid(1, new ProcessIdentity(123, '')),
            'running' => $this->repo->markRunning(1),
            'finished' => $this->repo->markFinished(1, 'failed'),
            'finalize' => $this->repo->finalizeUnresolvedJobFiles(1, 'canceled'),
            'progress' => $this->repo->updateProgress(1, 'running', 50, null),
            'counts' => $this->repo->updateResultCounts(1, ['total' => 10]),
            'discovery' => $this->repo->updateDiscoveryCounts(1, 10, 5),
            'columns' => $this->repo->updateResultColumns(1, []),
            'cancel' => $this->repo->requestCancel(1),
            'force cancel' => $this->repo->forceCancelFinalize(1),
            'cancel check' => $this->repo->isCancelRequested(1),
            'reconcile' => $this->repo->reconcileOrphanedActiveJobs(true),
            default => $this->repo->updateDeadline(1, null, null),
        };
    }
}
