<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventBuffer;
use App\Core\Events\EventEntry;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventRepository;
use App\Core\Events\EventType;
use App\Core\Lifecycle\StopRecord;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\AddressRedactor;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessProbeTime;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Support\ClosingRunUpdate;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\WorkerBootstrapLog;
use App\Tasks\Jobs\RunWorkerLiveness;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Tasks\RecordingTaskLogRepository;
use Tests\Support\Tasks\StoppedRunLogs;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The sweep that ends a run nobody is running.
 *
 * A worker that dies before it can write a status. No interpreter on PATH, a fatal at
 * include time, an OOM kill, a reboot. Leaves its job row `starting` or `running` with
 * a dead PID, and nothing else in the app touches that row. Measured on the Debian VM
 * 2026-08-17: `sh: 1: php: not found` in the worker bootstrap log, and a library scan
 * sitting at `starting` on the dashboard indefinitely with no error anywhere.
 *
 * Two things had to be true for that to last forever, and both are asserted here: the
 * sweep must be able to run more than once per process, and a job it reaps at `starting`
 * must say it failed, and why.
 */
final class TaskJobOrphanReconcileTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    /** A PID that is certainly not alive. */
    private const int DEAD_PID = NoSuchProcess::PID;

    private string $tempDir;
    private string $previousDataRoot = '';
    private SqliteConnection $db;
    private TaskJobLifecycleRepository $repo;
    private MainDatabase $libraryDb;
    private EventBuffer $eventBuffer;
    private SpyLogger $spy;
    private string $liveDir;
    private RecordingTaskLogRepository $kept;
    /** @var list<array{int, mixed, mixed}> the progress updates published, as run, status, and message */
    private array $updates = [];

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('orphan') . '/orphan';
        mkdir($this->tempDir . '/runtime', 0777, true);

        $this->previousDataRoot = (string) getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempDir);
        AppDataRoot::resetForTests();

        $dbPath = $this->tempDir . '/library.db';
        $this->db = new SqliteConnection($dbPath);
        $this->db->enableExceptions(true);
        $this->db->exec("CREATE TABLE IF NOT EXISTS jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'queued', percent INTEGER NOT NULL DEFAULT 0,
            target_count INTEGER NOT NULL DEFAULT 0, trigger_source TEXT NOT NULL DEFAULT 'manual', origin TEXT NOT NULL DEFAULT '',
            writer_handover INTEGER NOT NULL DEFAULT 0, not_before TEXT, target_summary TEXT, reviewed_at TEXT, review_source TEXT, retry_of_job_id INTEGER, real_run_of_job_id INTEGER, current_media_file_id INTEGER,
            schedule_id INTEGER, latest_log_line TEXT, error_message TEXT, failure_cause TEXT,
            result_total INTEGER NOT NULL DEFAULT 0, result_processed INTEGER NOT NULL DEFAULT 0,
            result_succeeded INTEGER NOT NULL DEFAULT 0, result_failed INTEGER NOT NULL DEFAULT 0,
            result_skipped INTEGER NOT NULL DEFAULT 0, result_deferred INTEGER NOT NULL DEFAULT 0, result_completed INTEGER NOT NULL DEFAULT 0,
            result_found INTEGER NOT NULL DEFAULT 0,
            options_json TEXT NOT NULL DEFAULT '{}', has_plan INTEGER NOT NULL DEFAULT 0, result_columns_json TEXT, result_snapshot_json TEXT,
            worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT '', cancel_requested_at TEXT, canceled_at TEXT,
            launcher_pid INTEGER NOT NULL DEFAULT 0, launcher_start_mark TEXT NOT NULL DEFAULT '', launch_retries INTEGER NOT NULL DEFAULT 0, report_unit TEXT NOT NULL DEFAULT 'file', unit_counts_json TEXT, message_is_failure_count INTEGER NOT NULL DEFAULT 0, progress_stages_json TEXT,
            queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, started_at TEXT, finished_at TEXT, deadline_clock INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        StoredRuns::open($this->db);
        $this->db->exec("CREATE TABLE IF NOT EXISTS job_path_locks (
            path TEXT NOT NULL PRIMARY KEY, job_id INTEGER NOT NULL,
            worker_pid INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        // A spy rather than a stub: what the sweep WRITES is part of its contract now
        // (see the logging tests below), not just what it does to the rows.
        $logger = $this->spy = new SpyLogger();

        $taskDb = new RuntimeDatabase($logger, $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($this->db));

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $libraryDb->method('getDatabasePath')->willReturn($dbPath);

        $this->libraryDb = $libraryDb;
        $this->liveDir = $this->tempDir . '/live';
        $this->kept = new RecordingTaskLogRepository();
        $this->repo = $this->repository();
    }

    /** @param ?\Closure(): ProcessProbeTime $probeTimeOf */
    private function repository(?\Closure $probeTimeOf = null, ?\App\Core\Files\EndedOutputTemps $endedOutputs = null): TaskJobLifecycleRepository
    {
        $factory = new SqliteRunnerFactory();
        $logger = $this->spy;

        return new TaskJobLifecycleRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->libraryDb,
            $factory,
            $logger,
            new TaskQueueRepository($this->libraryDb, $factory, $logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($logger), sameFile: new \App\Core\Files\SameFileOnDisk(null)),
            new \App\Tasks\Execution\History\JobListedFileRepository($this->libraryDb, $factory, $logger),
            self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class),
            StoppedRunLogs::inDirectory($this->liveDir, $this->kept),
            $this->stoppedRunEvent($logger),
            $this->closingRunUpdate($logger),
            self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class),
            probeTimeOf: $probeTimeOf,
            endedOutputs: $endedOutputs,
        );
    }

    /**
     * The real closing update, over this test's jobs table and a hub that records each progress
     * update as its run, status, and message.
     */
    private function closingRunUpdate(SpyLogger $logger): ClosingRunUpdate
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturnCallback(fn(int $jobId): Result => Result::successWithObject($this->jobRow($jobId)));
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, MercureEvent $event): Result {
            $payload = $event->toArray();
            $this->updates[] = [$jobId, $payload['status'] ?? null, $payload['message'] ?? null];

            return Result::success();
        });

        return new ClosingRunUpdate($jobs, $publisher, new ResultHandler($logger));
    }

    /**
     * The real end-row recorder, over this test's jobs table and an event buffer the tests
     * drain. No end row is stored for any run.
     */
    private function stoppedRunEvent(SpyLogger $logger): StoppedRunEvent
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturnCallback(fn(int $jobId): Result => Result::successWithObject($this->jobRow($jobId)));
        $events = self::createStub(EventRepository::class);
        $events->method('hasJobEvent')->willReturn(Result::successWithBool(false));
        $config = self::createStub(Config::class);
        $config->method('getScriptName')->willReturn('index');
        $this->eventBuffer = new EventBuffer();

        return new StoppedRunEvent(
            $jobs,
            new TaskRegistry(),
            new TaskRunEventRecorder(
                new EventRecorder($this->eventBuffer, $config, new AddressRedactor()),
                self::createStub(TaskEndNotifier::class),
                self::createStub(\App\Library\Paths\TitlePathResolver::class),
            ),
            $events,
            new ResultHandler($logger),
        );
    }

    /** The job row as {@see TaskJobRepository::getById()} returns it, with the columns the recorder and the closing update read. */
    private function jobRow(int $jobId): TaskJob
    {
        /** @var array<string, mixed> $row */
        $row = $this->db->querySingle('SELECT * FROM "jobs" WHERE id = ' . $jobId, true);

        return new TaskJob(
            id: $jobId,
            taskKey: Cast::toString($row['task_key'] ?? ''),
            status: Cast::toString($row['status'] ?? ''),
            percent: 0,
            targetPaths: [],
            triggerSource: Cast::toString($row['trigger_source'] ?? ''),
            latestLogLine: null,
            errorMessage: isset($row['error_message']) ? Cast::toString($row['error_message']) : null,
            resultTotal: 0,
            resultEvaluated: 0,
            resultFailed: 0,
            resultSkipped: 0,
            resultChanged: 0,
            options: [],
            plan: [],
            workerPid: null,
            cancelRequestedAt: null,
            canceledAt: null,
            queuedAt: '2026-11-17 00:00:00',
            startedAt: isset($row['started_at']) ? Cast::toString($row['started_at']) : null,
            finishedAt: null,
            createdAt: '2026-11-17 00:00:00',
            updatedAt: '2026-11-17 00:00:00',
        );
    }

    /** @return list<array{0: string, 1: string, 2: int|null}> Each drained event as its kind, message and run. */
    private function drainedEvents(): array
    {
        return array_map(
            static fn(EventEntry $entry): array => [$entry->type, $entry->message, $entry->jobId],
            $this->eventBuffer->drain(),
        );
    }

    /**
     * A reaped run's end reaches the Events page. Its start row may be there already, since a
     * run lands its events as it runs, and a run with a start and no end reads as still going.
     */
    public function testAReapedRunRecordsHowItEnded(): void
    {
        $this->insertJob(2, 'running', self::DEAD_PID);

        $this->sweep();

        $label = (new TaskRegistry())->get(TaskKeys::scan('scan'))?->getLabel();
        self::assertSame(
            [[EventType::TaskFailed->value, sprintf("'%s' stopped unexpectedly. Its worker process is no longer running.", $label), 2]],
            $this->drainedEvents(),
        );
    }

    /** A run the app's stop ended records a stop row, and a worker that never started records a failure. */
    public function testAStoppedRunAndANeverStartedRunRecordHowTheyEnded(): void
    {
        $this->insertJob(5, 'running', self::DEAD_PID);
        $this->db->exec("UPDATE \"jobs\" SET started_at = '" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id = 5");
        file_put_contents($this->tempDir . '/runtime/' . StopRecord::FILE_NAME, gmdate('Y-m-d\TH:i:s\Z', time() - 60) . "\n");
        $this->insertJob(6, 'starting', self::DEAD_PID);

        $this->sweep();

        $label = (new TaskRegistry())->get(TaskKeys::scan('scan'))?->getLabel();
        self::assertSame([
            [EventType::TaskCanceled->value, sprintf("'%s' stopped when Tabularr was stopped.", $label), 5],
            [EventType::TaskFailed->value, sprintf("'%s' could not be started.", $label), 6],
        ], $this->drainedEvents());
    }

    /**
     * A run the reaper ends publishes its final update itself, so its card leaves Active Now on an
     * open Task Dashboard although no background runner was watching it, as after a restart. On
     * guest 565 on 2026-11-28 such a card stayed in Active Now until the page was loaded again.
     * A live worker's run gets nothing, and a second sweep publishes nothing again.
     */
    public function testARunTheReaperEndsPublishesItsFinalUpdateOnce(): void
    {
        $this->insertJob(6, 'running', (int) getmypid());
        $this->insertJob(7, 'running', self::DEAD_PID);

        $this->sweep();
        $this->sweep(true);

        self::assertSame([[7, 'failed', 'The task stopped unexpectedly. Its worker process is no longer running.']], $this->updates);
    }

    /** A live worker records its own end, and a run already reaped records nothing again. */
    public function testOnlyTheSweepThatEndsARunRecordsItsEnd(): void
    {
        $this->insertJob(4, 'running', (int) getmypid());
        $this->insertJob(5, 'running', self::DEAD_PID);
        $this->sweep();
        self::assertCount(1, $this->drainedEvents());

        $this->sweep(true);

        self::assertSame([], $this->drainedEvents());
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        putenv($this->previousDataRoot === ''
            ? AppDataRoot::ENV_VAR
            : AppDataRoot::ENV_VAR . '=' . $this->previousDataRoot);
        AppDataRoot::resetForTests();
    }

    /**
     * A job reaped at `starting` FAILED. It did not get canceled.
     *
     * The distinction is the whole report: `canceled` reads as "you stopped it", and
     * every account of this bug started by looking for who pressed cancel. Nobody did;
     * the worker never ran.
     */
    public function testAJobWhoseWorkerNeverStartedFailsRatherThanLookingCanceled(): void
    {
        $this->insertJob(1, 'starting', self::DEAD_PID);

        self::assertSame(1, $this->sweep(), 'the one orphan is reaped');
        self::assertSame('failed', $this->statusOf(1));
        self::assertStringContainsString('could not start', $this->errorOf(1));
    }

    /**
     * ...and the reason is the child's pre-boot output, said in the app's own words.
     *
     * That output is the only record there is. A worker that never booted never had a
     * logger, so the app's log has nothing. But it is a shell's diagnostic, and pasting
     * it into a status cell asks the person running a library scan to interpret it; when the
     * failure is recognizable, {@see \App\Tasks\Execution\WorkerStartFailure} says what
     * it means instead. This is the wiring, not the vocabulary. The sentences and the
     * raw-line fallback are covered in that class's own test.
     */
    public function testTheReasonExplainsTheWorkerBootstrapLogTail(): void
    {
        $bootstrapLog = WorkerBootstrapLog::path(1);
        // Per-job under its own directory on Windows, one shared file on POSIX. Whichever
        // this host is, what the launcher writes is where the reaper looks.
        @mkdir(dirname($bootstrapLog), 0777, true);
        file_put_contents($bootstrapLog, "sh: 1: php: not found\n");
        $this->insertJob(1, 'starting', self::DEAD_PID);

        $this->sweep();

        $message = $this->errorOf(1);
        self::assertStringContainsString('PHP runtime', $message, 'the shell diagnostic is translated, not pasted');
        self::assertStringNotContainsString('sh: 1', $message);
    }

    /** A job that got as far as `running` is a crash, and says so without the bootstrap log. */
    public function testAJobReapedWhileRunningReportsTheDeadWorker(): void
    {
        $this->insertJob(2, 'running', self::DEAD_PID);

        $this->sweep();

        self::assertSame('failed', $this->statusOf(2));
        self::assertStringContainsString('no longer running', $this->errorOf(2));
    }

    /**
     * A worker that a signal or a crash ended never removed the output it was writing, as large
     * as the file it was to replace, so the sweep that ends its run removes the outputs it was
     * handed, once, and a second sweep that ends nothing removes nothing.
     */
    public function testAReapedRunsUnfinishedOutputsAreRemovedOnce(): void
    {
        $this->insertJob(2, 'running', self::DEAD_PID);
        $outputs = $this->createMock(\App\Core\Files\EndedOutputTemps::class);
        $outputs->expects($this->once())->method('removeOutputsOf')->with(self::DEAD_PID)->willReturn(new \App\Core\Files\RemovedOutputs(files: 1));
        $this->repo = $this->repository(endedOutputs: $outputs);

        self::assertSame(1, $this->sweep());
        self::assertSame(0, $this->sweep(force: true));
    }

    /**
     * A run whose worker died keeps the live log its processes wrote as its saved log, once,
     * and its live files are removed. A second sweep finds nothing to end and keeps nothing.
     */
    public function testAReapedRunKeepsItsLiveLogOnce(): void
    {
        $this->insertJob(2, 'running', self::DEAD_PID);
        mkdir($this->liveDir, 0777, true);
        file_put_contents($this->liveDir . '/job-2.log', "[INFO] 2026-11-12 05:44:22.100 +00:00: Checked 8,343 of 137,093 files.\n");
        file_put_contents($this->liveDir . '/job-2.children.log', '');

        self::assertSame(1, $this->sweep());
        self::assertSame(0, $this->sweep(force: true));

        self::assertSame([[2, '[INFO] 2026-11-12 05:44:22.100 +00:00: Checked 8,343 of 137,093 files.']], $this->kept->appended);
        self::assertSame([], glob($this->liveDir . '/job-2*') ?: [], 'the live log and the children file are removed');
    }

    /** A cancel that was actually requested still reads as a cancellation. */
    public function testACancelRequestStillFinalizesAsCanceled(): void
    {
        $this->insertJob(3, 'starting', self::DEAD_PID);
        $this->db->exec('UPDATE "jobs" SET cancel_requested_at = CURRENT_TIMESTAMP WHERE id = 3');

        $this->sweep();

        self::assertSame('canceled', $this->statusOf(3));
    }

    /** A canceling run whose worker died is closed as canceled rather than left for an override. */
    public function testACancelingRunWhoseWorkerDiedIsClosedAsCanceled(): void
    {
        $this->insertJob(7, 'cancel_requested', self::DEAD_PID);
        $this->db->exec('UPDATE "jobs" SET cancel_requested_at = CURRENT_TIMESTAMP WHERE id = 7');
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/canceling.mkv', 7)");

        self::assertSame(1, $this->sweep());

        self::assertSame('canceled', $this->statusOf(7));
        self::assertSame('The task was canceled. Its worker stopped without reporting back.', $this->errorOf(7));
        self::assertNull($this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/canceling.mkv'"));
    }

    /** A canceling run whose worker is still winding down keeps its status and its lock. */
    public function testACancelingRunWithALiveWorkerIsLeftWithItsLock(): void
    {
        $this->insertJob(8, 'cancel_requested', (int) getmypid());
        $this->db->exec('UPDATE "jobs" SET cancel_requested_at = CURRENT_TIMESTAMP WHERE id = 8');
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/winding-down.mkv', 8)");

        self::assertSame(0, $this->sweep());

        self::assertSame('cancel_requested', $this->statusOf(8));
        self::assertSame(8, $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/winding-down.mkv'"));
    }

    /** A canceling run that never recorded a worker is closed once the grace has passed, and not before. */
    public function testAPidlessCancelingRunWaitsOutTheGraceAndIsThenCanceled(): void
    {
        $this->insertJob(9, 'cancel_requested', 0);
        $this->sweep();
        self::assertSame('cancel_requested', $this->statusOf(9), 'inside the grace a worker may still record itself');

        $this->ageJob(9, SettingsRegistry::ORPHANED_JOB_NO_PID_GRACE_SECONDS + 5);
        $this->sweep(true);

        self::assertSame('canceled', $this->statusOf(9));
    }

    /** A run the supervisor's recorded stop ended is stopped, not failed, and says how to finish it. */
    public function testARunEndedByARequestedStopIsCanceledRatherThanFailed(): void
    {
        $this->insertJob(5, 'running', self::DEAD_PID);
        $this->db->exec("UPDATE \"jobs\" SET started_at = '" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id = 5");
        file_put_contents($this->tempDir . '/runtime/' . StopRecord::FILE_NAME, gmdate('Y-m-d\TH:i:s\Z', time() - 60) . "\n");

        $this->sweep();

        self::assertSame('canceled', $this->statusOf(5));
        self::assertSame('The task stopped when Tabularr was stopped. Run it again to finish it.', $this->errorOf(5));
    }

    /** A run that began after the last requested stop and lost its worker is still a failure. */
    public function testARunStartedAfterTheLastRequestedStopStillFails(): void
    {
        $this->insertJob(6, 'running', self::DEAD_PID);
        $this->db->exec("UPDATE \"jobs\" SET started_at = '" . gmdate('Y-m-d H:i:s', time() - 30) . "' WHERE id = 6");
        file_put_contents($this->tempDir . '/runtime/' . StopRecord::FILE_NAME, gmdate('Y-m-d\TH:i:s\Z', time() - 600) . "\n");

        $this->sweep();

        self::assertSame('failed', $this->statusOf(6));
        self::assertStringContainsString('no longer running', $this->errorOf(6));
    }

    /** A live worker is left alone, whatever its status. */
    public function testALiveWorkerIsNotReaped(): void
    {
        $own = ProcessIdentity::current();
        $this->insertJob(4, 'running', $own->pid, $own->startMark);

        $this->sweep();

        self::assertSame('running', $this->statusOf(4));
    }

    /**
     * A pid that another process has since, as after a reboot, a container restart or a
     * restore on another machine, is a worker that is gone. The run ends at once, and the
     * process that has the pid now is left alone.
     */
    public function testARunWhosePidAnotherProcessHasEndsAtOnce(): void
    {
        $own = ProcessIdentity::current();
        self::assertNotSame('', $own->startMark, 'this host reads start marks');
        $this->insertJob(5, 'running', $own->pid, 'boot:1');
        $this->insertJob(6, 'cancel_requested', $own->pid, 'boot:1');

        self::assertSame(2, $this->sweep());

        self::assertSame('failed', $this->statusOf(5));
        self::assertStringContainsString('no longer running', $this->errorOf(5));
        self::assertSame('canceled', $this->statusOf(6));
    }

    /** A run the schema step marked as the earlier version's says the update stopped it. */
    public function testARunOfTheEarlierVersionEndsAsStoppedByTheUpdate(): void
    {
        $this->insertJob(7, 'running', (int) getmypid(), ProcessIdentity::EARLIER_VERSION_MARK);

        $this->sweep();

        self::assertSame('canceled', $this->statusOf(7));
        self::assertSame('The task stopped when Tabularr was updated. Run it again to finish it.', $this->errorOf(7));
        self::assertSame([[EventType::TaskCanceled->value, "'Library Scan' stopped when Tabularr was updated.", 7]], $this->drainedEvents());
    }

    /**
     * A worker whose start was never recorded cannot be confirmed. Its run stays while it
     * writes to its row, and ends once it has been quiet for the bound, so a pid another
     * program has never holds a run for ever.
     */
    public function testAnUnconfirmedWorkerHoldsItsRunOnlyWhileItWrites(): void
    {
        $this->insertJob(8, 'running', (int) getmypid());
        $this->insertJob(9, 'running', (int) getmypid());
        $this->db->exec(sprintf("UPDATE jobs SET updated_at = '%s' WHERE id = 9", DbClock::fromTimestamp(time() - SettingsRegistry::UNCONFIRMED_WORKER_QUIET_SECONDS - 1)));

        $this->sweep();

        self::assertSame('running', $this->statusOf(8));
        self::assertSame('failed', $this->statusOf(9));
        self::assertSame('The task stopped. It wrote nothing for 1 hour, and Tabularr could not confirm that its worker process still runs.', $this->errorOf(9));
    }

    /**
     * Where PHP has no FFI, a page's check asks `tasklist` and PowerShell about each quiet run,
     * and on a loaded machine `tasklist` took 2.8 seconds and PowerShell gave up after 5, so a
     * page waited 22.6 seconds for two runs. The questions of one check now share 5 seconds,
     * and a run whose question found no time left, or was cut short, stays for a later check.
     */
    public function testAPagesCheckWaitsFiveSecondsAtMostForTheQuestionsItStartsProgramsFor(): void
    {
        $this->insertJob(20, 'running', 4242, 'windows:1');
        $this->insertJob(21, 'running', 4343, 'windows:2');
        $this->ageJob(20, SettingsRegistry::UNCONFIRMED_WORKER_QUIET_SECONDS + 3600);
        $this->ageJob(21, SettingsRegistry::UNCONFIRMED_WORKER_QUIET_SECONDS + 3600);
        $now = 0.0;
        $asked = [];
        $probeTimeOf = static function () use (&$now, &$asked): ProcessProbeTime {
            return new ProcessProbeTime(
                SettingsRegistry::PROCESS_START_READ_LIMIT_SECONDS,
                static fn(int $pid): ?bool => null,
                static function (int $pid, float $limit) use (&$now, &$asked): bool {
                    $asked[] = 'tasklist ' . $pid;
                    $now += min(2.8, $limit);

                    return true;
                },
                static fn(int $pid): ?string => null,
                static function (int $pid, float $limit) use (&$now, &$asked): ?string {
                    $asked[] = 'powershell ' . $pid;
                    $now += min(5.2, $limit);

                    return null;
                },
                static function () use (&$now): float {
                    return $now;
                },
            );
        };
        $this->repo = $this->repository($probeTimeOf);

        $this->sweep();

        self::assertLessThanOrEqual(SettingsRegistry::PROCESS_START_READ_LIMIT_SECONDS, $now, implode(', ', $asked));
        self::assertSame(['tasklist 4242', 'powershell 4242'], $asked, 'tasklist is asked once for a pid, and nothing is asked once no time is left.');
        self::assertSame('running', $this->statusOf(20), 'PowerShell was cut short, so the run waits for a later check.');
        self::assertSame('running', $this->statusOf(21), 'No time was left to ask about this run.');
    }

    /**
     * The sweep must work more than once per process.
     *
     * It used to be guarded by a `reconcileRanThisRequest` boolean on a repository that
     * is a SINGLETON under FrankenPHP worker mode: the flag latched on the first request
     * a web worker served and never cleared, so the sweep ran exactly once per *process*
     * and could only ever clean up after a previous one. A job orphaned a second later
     * was never reaped at all. This is that bug, and nothing but a second call detects it.
     */
    public function testTheSweepRunsAgainForAJobOrphanedAfterTheFirstOne(): void
    {
        $this->insertJob(5, 'running', self::DEAD_PID);
        $this->sweep();
        self::assertSame('failed', $this->statusOf(5), 'precondition: the first sweep works');

        // Now something breaks *after* that sweep, which is every real case.
        $this->insertJob(6, 'running', self::DEAD_PID);
        $this->sweep(true);

        self::assertSame('failed', $this->statusOf(6));
    }

    /**
     * The throttle is a spacing, not a latch: an unforced sweep inside the window is
     * skipped, and the window is short enough that a user watching the dashboard sees
     * the job resolve rather than waiting out the install.
     */
    public function testUnforcedSweepsAreThrottledButBriefly(): void
    {
        $this->sweep();
        $this->insertJob(7, 'running', self::DEAD_PID);
        $this->sweep();

        self::assertSame('running', $this->statusOf(7), 'the second sweep is inside the throttle window');
        self::assertLessThanOrEqual(
            30,
            SettingsRegistry::ORPHANED_JOB_RECONCILE_INTERVAL_SECONDS,
            'this window is how long a stranded job looks like a hang',
        );
    }

    // What the sweep says

    // This runs on EVERY web request, and a Media Table page load makes ~50 of them
    // (one per cover image). It used to write three debug lines per sweep and one more
    // per throttled call, which at debug level buried everything else in the log. What
    // it writes is therefore part of its contract: silent when nothing happened, one
    // line when something did.

    /**
     * The throttled call. By far the most common one. Writes nothing at all.
     */
    public function testAThrottledSweepIsSilent(): void
    {
        $this->sweep();
        $this->spy->entries = [];

        $result = $this->repo->reconcileOrphanedActiveJobs();
        $result->log(new ResultHandler($this->spy), __METHOD__);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue(), 'still a Result<int> carrying 0, not a null-valued NoOp');
        self::assertSame([], $this->spy->entries, 'a throttled sweep writes no log line at any level');
    }

    /**
     * A sweep that ran and found nothing is one line, not the preamble + counts +
     * "complete" trio it used to be. And it still carries the counts, so the line
     * that survives is the one worth reading.
     */
    public function testASweepThatRunsButFindsNothingIsSilent(): void
    {
        $this->spy->entries = [];

        $result = $this->repo->reconcileOrphanedActiveJobs();
        $result->log(new ResultHandler($this->spy), __METHOD__);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertSame(
            [],
            $this->spy->entries,
            'a sweep that changed nothing writes no line — the throttle cannot be relied on '
            . 'to keep this rare, because a per-request container never reaches it',
        );
    }

    /**
     * The paired half. A job finalized because its worker's PID is gone is the
     * visible trace of a crashed worker, and the dashboard row changing under the
     * user has no other explanation. So it is reported at NOTICE, which the default
     * `info` threshold admits. Silence that also swallowed this would not be a fix.
     */
    public function testASweepThatReconcilesAJobReportsItAboveDebug(): void
    {
        $this->insertJob(9, 'running', self::DEAD_PID);
        $this->spy->entries = [];

        $result = $this->repo->reconcileOrphanedActiveJobs();
        $result->log(new ResultHandler($this->spy), __METHOD__);

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        $notices = $this->spy->messagesAt(LogLevel::Notice);
        self::assertCount(1, $notices, 'the repair is announced exactly once');
        self::assertStringContainsString('Reconciled 1 orphaned job', $notices[0]);
        self::assertSame(
            [],
            $this->spy->messagesAt(LogLevel::Debug),
            'the counts ride along on the Notice rather than adding a second line',
        );
    }

    /**
     * A job with no PID yet is protected: the gap between claiming a job and recording
     * the worker's PID is real, and Windows cannot report one from the spawn at all.
     */
    public function testAFreshJobWithNoPidIsLeftAloneDuringItsGraceWindow(): void
    {
        $this->insertJob(8, 'starting', 0);

        $this->sweep();

        self::assertSame('starting', $this->statusOf(8));
    }

    /**
     * The grace window is a delay, not an exemption. Only the "left alone" half was
     * asserted, so the timestamp guard could be read the other way round. Every
     * pid-less job protected forever. With the suite green, and a job whose spawn
     * failed on Windows (where the PID is never reported) would sit at `starting`
     * permanently. Which is the bug this whole sweep exists for.
     */
    public function testAPidlessJobIsReapedOnceItsGraceWindowHasPassed(): void
    {
        $this->insertJob(20, 'starting', 0);
        $this->ageJob(20, SettingsRegistry::ORPHANED_JOB_NO_PID_GRACE_SECONDS + 60);

        self::assertSame(1, $this->sweep());
        self::assertSame('failed', $this->statusOf(20));
    }

    /**
     * The lock sweep is the backstop for a worker that died before writing any terminal
     * status: `markFinished()` releases locks on the normal path, and nothing else does.
     * With it gone a crashed job's file is reserved until someone restarts the app.
     * exactly the permanent wedge the per-path mutex is designed never to cause.
     */
    public function testTheSweepDropsPathLocksStrandedByADeadJobAndKeepsLiveOnes(): void
    {
        // A lock left by a job that is already finished, and one held by a live worker.
        $this->insertJob(21, 'running', self::DEAD_PID);
        $this->insertJob(22, 'running', (int) getmypid());
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/stranded.mkv', 21)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/live.mkv', 22)");
        // A lock whose job row is gone entirely. Nothing will ever release this one.
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/ghost.mkv', 999)");

        $this->sweep();

        self::assertNull(
            $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/stranded.mkv'"),
            'the reaped job must not keep its file reserved',
        );
        self::assertNull($this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/ghost.mkv'"));
        self::assertSame(
            22,
            $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/live.mkv'"),
            'a live worker keeps its lock',
        );
    }

    /**
     * A run whose launcher stopped after it claimed the run and before it started a worker
     * has nobody to start it. The sweep queues it again at its first look, rather than after
     * the grace a starting worker gets, and frees its files for the next claim. When that
     * happens a second time the run fails with a sentence that says what happened. Each
     * launcher is a process this test starts and stops, so the presence the sweep reads is
     * the real one.
     */
    public function testARunWhoseLauncherStoppedFirstIsQueuedAgainOnceAndThenFails(): void
    {
        $this->insertClaimedBy(30, $this->stoppedProcess());
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/claimed.mkv', 30)");

        $this->sweep(true);

        self::assertSame('queued', $this->statusOf(30));
        self::assertSame(1, $this->db->querySingle('SELECT launch_retries FROM jobs WHERE id = 30'));
        self::assertSame(0, $this->db->querySingle('SELECT launcher_pid FROM jobs WHERE id = 30'));
        self::assertNull($this->db->querySingle('SELECT deadline_clock FROM jobs WHERE id = 30'));
        self::assertNull($this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/claimed.mkv'"));
        self::assertContains(
            'Queued task run #30 again, because the process that was starting it stopped before it started a worker for it.',
            $this->spy->messagesAt(LogLevel::Notice),
        );

        $this->db->exec("UPDATE jobs SET status = 'starting', deadline_clock = " . RunWorkerLiveness::startByFromNow() . ' WHERE id = 30');
        $this->claimBy(30, $this->stoppedProcess());

        $this->sweep(true);

        self::assertSame('failed', $this->statusOf(30));
        self::assertSame(
            'The task did not start, because the Tabularr process that was starting it stopped before the task began, '
            . 'and it stopped again when Tabularr tried a second time. Run the task again to start it.',
            $this->errorOf(30),
        );
    }

    /** A launcher that still runs keeps its claim for the grace a starting worker gets. */
    public function testARunWhoseLauncherStillRunsIsLeftAlone(): void
    {
        $this->insertClaimedBy(31, ProcessIdentity::current());

        $this->sweep(true);

        self::assertSame('starting', $this->statusOf(31));
        self::assertSame(0, $this->db->querySingle('SELECT launch_retries FROM jobs WHERE id = 31'));
    }

    /** A process this test started and stopped, as the sweep would have read it while it ran. */
    private function stoppedProcess(): ProcessIdentity
    {
        $child = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        $pid = proc_get_status($child)['pid'];
        $process = ProcessIdentity::none();
        for ($attempt = 0; $attempt < 50 && $process->startMark === ''; $attempt++) {
            usleep(100_000);
            $process = ProcessIdentity::of($pid);
        }
        self::assertNotSame('', $process->startMark);
        proc_terminate($child);
        array_map(fclose(...), $pipes);
        proc_close($child);
        for ($attempt = 0; $attempt < 50 && $process->presenceBySpawning() !== \App\Core\Process\ProcessPresence::Gone; $attempt++) {
            usleep(100_000);
        }
        self::assertSame(\App\Core\Process\ProcessPresence::Gone, $process->presenceBySpawning());

        return $process;
    }

    /** A run a launcher claimed to start a worker for, with no worker yet. */
    private function insertClaimedBy(int $id, ProcessIdentity $launcher): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO jobs (id, task_key, status, worker_pid, deadline_clock) VALUES (%d, '%s', 'starting', 0, %d)",
            $id,
            TaskKeys::scan('scan'),
            RunWorkerLiveness::startByFromNow(),
        ));
        $this->claimBy($id, $launcher);
    }

    private function claimBy(int $id, ProcessIdentity $launcher): void
    {
        $this->db->exec(sprintf(
            "UPDATE jobs SET launcher_pid = %d, launcher_start_mark = '%s' WHERE id = %d",
            $launcher->pid,
            \SQLite3::escapeString($launcher->startMark),
            $id,
        ));
    }

    /** Backdate a job's `updated_at` by $seconds so an age-based guard can be reached. */
    private function ageJob(int $jobId, int $seconds): void
    {
        $this->db->exec(sprintf(
            'UPDATE "jobs" SET updated_at = \'%s\' WHERE id = %d',
            gmdate('Y-m-d H:i:s', time() - $seconds),
            $jobId,
        ));
    }

    /**
     * Run the sweep and return how many jobs it reaped, asserting it did not fail.
     * every test here is about what it DID, so a broken sweep must not read as "nothing
     * to reap".
     */
    private function sweep(bool $force = false): int
    {
        $result = $this->repo->reconcileOrphanedActiveJobs($force);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function insertJob(int $id, string $status, int $workerPid, string $startMark = ''): void
    {
        $this->db->exec(sprintf(
            'INSERT INTO "jobs" (id, task_key, status, worker_pid, worker_start_mark) VALUES (%d, \'' . TaskKeys::scan('scan') . '\', \'%s\', %d, \'%s\')',
            $id,
            $status,
            $workerPid,
            \SQLite3::escapeString($startMark),
        ));
    }

    private function statusOf(int $jobId): string
    {
        return Cast::toString($this->db->querySingle('SELECT status FROM "jobs" WHERE id = ' . $jobId));
    }

    private function errorOf(int $jobId): string
    {
        return Cast::toString($this->db->querySingle('SELECT error_message FROM "jobs" WHERE id = ' . $jobId));
    }

    /** A clock set forward while a worker starts reaps nothing, and a worker that comes late to an ended run leaves it ended. */
    public function testAStartingRunOutlivesAClockSetForward(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid, updated_at, deadline_clock) VALUES
            (701, 'x', 'starting', 0, '2000-01-01 00:00:00', " . RunWorkerLiveness::startByFromNow() . "),
            (702, 'x', 'starting', 0, '2000-01-01 00:00:00', 1)");

        self::assertSame(1, self::assertSucceeded($this->repo->reconcileOrphanedActiveJobs(true)));

        self::assertSame('starting', $this->db->querySingle('SELECT status FROM jobs WHERE id = 701'));
        self::assertSame('failed', $this->db->querySingle('SELECT status FROM jobs WHERE id = 702'));
        self::assertSame(1, self::assertSucceeded($this->repo->markRunning(701)));
        self::assertNull($this->db->querySingle('SELECT deadline_clock FROM jobs WHERE id = 701'));
        self::assertSame(0, self::assertSucceeded($this->repo->markRunning(702)));
        self::assertSame('failed', $this->db->querySingle('SELECT status FROM jobs WHERE id = 702'));
    }
}
