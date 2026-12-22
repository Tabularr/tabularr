<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\FailureCause;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TaskJobRepositoryTest extends TestCase
{
    use ListsSeededJobFiles;
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;
    private TaskJobRepository $repo;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('tjrepo');

        // Create a library database in the temp dir.
        $dbPath = $this->tempDir . '/library.db';
        $this->db = new SqliteConnection($dbPath);
        $this->db->enableExceptions(true);

        // Create minimal media_files table (needed by LEFT JOIN queries).
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                file_path TEXT,
                filename TEXT,
                file_extension TEXT,
                deleted_at TEXT
            )',
        );

        // Main-DB jobs table (normally created by SchemaMigrator).
        $this->db->exec("CREATE TABLE IF NOT EXISTS jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'queued', percent INTEGER NOT NULL DEFAULT 0,
            target_count INTEGER NOT NULL DEFAULT 0, trigger_source TEXT NOT NULL DEFAULT 'manual', origin TEXT NOT NULL DEFAULT '',
            writer_handover INTEGER NOT NULL DEFAULT 0, not_before TEXT, target_summary TEXT, reviewed_at TEXT, review_source TEXT, retry_of_job_id INTEGER, real_run_of_job_id INTEGER, current_media_file_id INTEGER,
            schedule_id INTEGER,
            latest_log_line TEXT, error_message TEXT,
            scope_file_count INTEGER NOT NULL DEFAULT 0,
            result_total INTEGER NOT NULL DEFAULT 0, result_evaluated INTEGER NOT NULL DEFAULT 0,
            result_changed INTEGER NOT NULL DEFAULT 0, result_failed INTEGER NOT NULL DEFAULT 0,
            result_skipped INTEGER NOT NULL DEFAULT 0, result_deferred INTEGER NOT NULL DEFAULT 0, result_matched INTEGER NOT NULL DEFAULT 0,
            result_would_change INTEGER NOT NULL DEFAULT 0,
            deadline_clock INTEGER, deadline_reason TEXT, failure_cause TEXT, options_json TEXT NOT NULL DEFAULT '{}', options_version INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0, result_columns_json TEXT, result_snapshot_json TEXT, worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT '', report_unit TEXT NOT NULL DEFAULT 'file', unit_counts_json TEXT, message_is_failure_count INTEGER NOT NULL DEFAULT 0,
            cancel_requested_at TEXT, canceled_at TEXT,
            queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, started_at TEXT, finished_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        StoredRuns::open($this->db);
        // The folders waiting scans owe, which every read of a job's target paths names.
        foreach (\App\Core\Database\Schema\CurrentSchema::owedWorkStatements() as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_status ON jobs(status, queued_at)');
        $this->db->exec('CREATE TABLE schedules (id INTEGER PRIMARY KEY, schedule_name TEXT NOT NULL)');

        $this->db->exec("CREATE TABLE IF NOT EXISTS job_preset_snapshots (
            job_id INTEGER NOT NULL, position INTEGER NOT NULL,
            source_preset_id INTEGER, preset_name TEXT NOT NULL,
            task_key TEXT NOT NULL, options_json TEXT NOT NULL, options_version INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (job_id, position)
        )");
        $this->db->exec('CREATE TABLE IF NOT EXISTS task_presets (id INTEGER PRIMARY KEY, uid TEXT)');

        // Per-file mutex table (mirrors SchemaMigrator). MarkFinished/requeue
        // release locks through it, and the atomic path-lock claim reads/writes it.
        $this->db->exec("CREATE TABLE IF NOT EXISTS job_path_locks (
            path TEXT NOT NULL PRIMARY KEY, job_id INTEGER NOT NULL,
            worker_pid INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        // Attach task schema.
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($this->db));

        // Insert a test job.
        $this->db->exec(
            "INSERT INTO \"jobs\" (id, task_key, status, percent)
             VALUES (1, 'test-task', 'running', 0)",
        );

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(function (string $msg): void {
            // swallow
        });
        $logger->method('warning')->willReturnCallback(function (string $msg): void {
            // swallow
        });
        $logger->method('verbose')->willReturnCallback(function (string $msg): void {
            // swallow
        });
        $logger->method('error')->willReturnCallback(function (string $msg): void {
            // swallow
        });

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $libraryDb->method('getDatabasePath')->willReturn($dbPath);

        $sqliteRunnerFactory = new SqliteRunnerFactory();
        $this->repo = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, $sqliteRunnerFactory, $logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($logger), );
    }

    /**
     * A page of runs shows what a plan says of its whole run, and a plan names every file. One run
     * read by its id has them all, and a plan that is no JSON stays the problem the read names.
     */
    public function testAListedRunLeavesTheEntriesOfItsPlanBehind(): void
    {
        $plan = ['mode' => 'move', 'entries' => [['media_file_id' => 3, 'path' => '/media/a.mkv']], 'renumbers' => true];
        $this->db->exec("INSERT INTO stored_runs (id, task_key, status, plan_json) VALUES (2, 'move', 'completed', '" . json_encode($plan, JSON_THROW_ON_ERROR) . "'), (3, 'move', 'completed', '{\"entries\": ['), (4, 'move', 'completed', NULL)");

        $listed = array_column(array_map(static fn(TaskJob $job): array => [$job->id, $job->planChoices()], self::assertSucceeded($this->repo->listJobs())), 1, 0);

        self::assertSame(['mode' => 'move', 'renumbers' => true], $listed[2]);
        self::assertSame([], $listed[3]);
        self::assertSame([], $listed[4]);
        // The entries are rows of their own, so the plan read whole holds them after its other keys.
        self::assertEquals($plan, self::assertSucceeded($this->repo->getById(2))->plan());
    }

    /**
     * A reader that asks only whether a run goes on, as the background runner does under its 128 MB,
     * reads neither the text of the plan nor its entries, which take several times as much.
     */
    public function testARunReadByItsIdReadsItsPlanWhenItIsAskedForIt(): void
    {
        $entries = [];
        for ($i = 0; $i < 4000; $i++) {
            $entries[] = ['media_file_id' => $i, 'path' => '/media/Series/Show/Season 01/Episode ' . $i . '.mkv', 'new_path' => '/media/Anime/Show/Season 01/Episode ' . $i . '.mkv'];
        }
        $plan = ['version' => 1, 'entries' => $entries];
        $this->db->exec("INSERT INTO stored_runs (id, task_key, status, plan_json) VALUES (5, 'move', 'running', '" . json_encode($plan, JSON_THROW_ON_ERROR) . "')");
        self::assertSucceeded($this->repo->getById(1));

        $before = memory_get_usage();
        $job = self::assertSucceeded($this->repo->getById(5));

        self::assertLessThan(50_000, memory_get_usage() - $before, 'the text of this plan takes 580,000 bytes');
        self::assertSame($plan, $job->plan());
    }


    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        putenv('TASK_JOB_ID');
    }

    /**
     * The memory panel's worker rows: a worker names the run it holds by its task's name, a run of
     * a key no task ever had by its number alone, and a worker whose runs have all ended says it is
     * between runs. A finished run's row keeps its worker's process ID, which the system may have
     * given to a new worker since, so only a run that has not ended names its worker.
     */
    public function testEachTaskWorkerIsNamedByTheRunItHolds(): void
    {
        $registry = new TaskRegistry();
        $scanKey = TaskKeys::scan('scan');
        $this->db->exec('DELETE FROM jobs');
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid) VALUES
            (45934, '" . $scanKey . "', 'running', 501),
            (45935, 'no-such-task', 'starting', 502),
            (45900, '" . $scanKey . "', 'completed', 503),
            (45901, '" . $scanKey . "', 'cancel_requested', 504)");

        $names = new \App\Tasks\Jobs\TaskWorkerRunNames($this->repo, $registry, new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame([
            501 => "Library Scan (run\u{00A0}#45934)",
            502 => "run\u{00A0}#45935",
            503 => 'between runs',
            504 => "Library Scan (run\u{00A0}#45901)",
        ], $names->describe([501 => 0, 502 => 0, 503 => 0, 504 => 0]));
        self::assertSame([], $names->describe([]));
    }

    /**
     * The memory panel's narrow row wraps a long task name, and "run #6098" stays on one line, so
     * the row never reads "(run" at the end of one line and "#6098)" at the start of the next.
     */
    public function testTheRunNumberNeverBreaksFromRun(): void
    {
        $this->db->exec('DELETE FROM jobs');
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid) VALUES
            (48001, '" . TaskKeys::scan('scan') . "', 'running', 901),
            (48002, 'e5f6a7b8', 'running', 902)");

        $names = new \App\Tasks\Jobs\TaskWorkerRunNames($this->repo, new TaskRegistry(), new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)));
        $described = $names->describe([901 => 0, 902 => 0]);

        self::assertSame("Library Scan (run\u{00A0}#48001)", $described[901]);
        self::assertSame("run\u{00A0}#48002", $described[902]);
    }

    /**
     * A run of a person's script task that was switched off or removed while it runs keeps the
     * script's name, as the task history names it, and only a key that neither a task nor a
     * script ever had leaves the run's number alone.
     */
    public function testARunOfAScriptSwitchedOffKeepsTheScriptsName(): void
    {
        $script = TaskRegistry::fromAttribute('Tabularr\\ScriptTasks\\FindBig', new \App\Tasks\Contracts\Task(key: 'a1b2c3d4', label: 'Find Big Files', writesFiles: false, category: 'find', mutatesFiles: false), 'find-big.php');
        // The registry of a process whose script tasks hold the script as declared and not switched on.
        $registry = new class ($script) extends TaskRegistry {
            public function __construct(private readonly \App\Tasks\Execution\Models\TaskDefinition $script)
            {
                parent::__construct();
            }

            #[\Override]
            public function declaredScripts(): array
            {
                return [$this->script];
            }
        };
        $this->db->exec('DELETE FROM jobs');
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid) VALUES
            (47001, 'a1b2c3d4', 'running', 801),
            (47002, 'e5f6a7b8', 'running', 802)");

        $names = new \App\Tasks\Jobs\TaskWorkerRunNames($this->repo, $registry, new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame([
            801 => "Find Big Files (run\u{00A0}#47001)",
            802 => "run\u{00A0}#47002",
        ], $names->describe([801 => 47001, 802 => 47002]));
    }

    /**
     * On Windows the start of a worker reports no process ID, so a run's row names its worker only
     * once the worker has started and recorded itself. Until then the worker is named by the run its
     * command line names, while that run has not ended and no other worker holds it, rather than
     * said to be between runs while it starts its first run.
     */
    public function testAStartingWorkerIsNamedByTheRunItsCommandLineNames(): void
    {
        $registry = new TaskRegistry();
        $scanKey = TaskKeys::scan('scan');
        $this->db->exec('DELETE FROM jobs');
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid) VALUES
            (46001, '" . $scanKey . "', 'starting', NULL),
            (46002, '" . $scanKey . "', 'starting', 0),
            (46003, '" . $scanKey . "', 'completed', NULL),
            (46004, '" . $scanKey . "', 'running', 705),
            (46005, '" . $scanKey . "', 'running', 706)");

        $names = new \App\Tasks\Jobs\TaskWorkerRunNames($this->repo, $registry, new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame([
            701 => "Library Scan (run\u{00A0}#46001)",
            702 => "Library Scan (run\u{00A0}#46002)",
            703 => 'between runs',
            704 => 'between runs',
            706 => "Library Scan (run\u{00A0}#46005)",
        ], $names->describe([701 => 46001, 702 => 46002, 703 => 46003, 704 => 46004, 706 => 46001]));
    }

    public function testNewerCompletedRunSharesTheTaskAndUnorderedScope(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 1, 'task_key' => 'test-task', 'target_paths_json' => '["/tv/","C:\\\\Shows"]',
        ]));
        StoredRuns::open($this->db);
        $this->db->exec(<<<'SQL'
            INSERT INTO stored_runs (id, task_key, status, target_paths_json) VALUES
            (2, 'test-task', 'completed', '["C:/Shows","/tv"]'),
            (3, 'test-task', 'completed_with_errors', '["/tv","C:/Shows","/tv"]'),
            (4, 'another-task', 'completed', '["/tv","C:/Shows"]'),
            (5, 'test-task', 'running', '["/tv","C:/Shows"]'),
            (6, 'test-task', 'failed', '["/tv","C:/Shows"]'),
            (7, 'test-task', 'completed', '["/tv/other","C:/Shows"]'),
            (8, 'test-task', 'completed', '["/tv/other2","C:/Shows"]')
            SQL);
        self::assertSame(3, self::assertSucceeded($this->repo->newerCompletedForScope($job)));
    }

    public function testNewerRunSearchContinuesPastItsFirstPage(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 1, 'task_key' => 'test-task', 'target_paths_json' => '["/tv"]',
        ]));
        StoredRuns::open($this->db);
        $this->db->exec(<<<'SQL'
            WITH RECURSIVE ids(id) AS (SELECT 2 UNION ALL SELECT id + 1 FROM ids WHERE id < 103)
            INSERT INTO stored_runs (id, task_key, status, target_paths_json)
            SELECT id, 'test-task', 'completed', CASE WHEN id = 2 THEN '["/tv"]' ELSE '["/movies"]' END FROM ids
            SQL);
        self::assertSame(2, self::assertSucceeded($this->repo->newerCompletedForScope($job)));
    }

    public function testNewerRunSearchReturnsNullWhenTheScopeHasNoLaterRun(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'test-task']));
        self::assertNull(self::assertSucceeded($this->repo->newerCompletedForScope($job)));
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (2, 'test-task', 'completed')");
        self::assertNull(self::assertSucceeded($this->repo->newerCompletedForScope($job)));
    }

    public function testNewerRunSearchPropagatesAReadFailure(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'test-task', 'target_paths_json' => '["/tv"]']));
        $this->db->exec('DROP TABLE jobs');
        $this->db->enableExceptions(false);
        self::assertTrue($this->repo->newerCompletedForScope($job)->isDatabaseFailure());
    }

    /**
     * The read that leaves out the jobs of named trigger sources has no limit, so it finds a
     * person's job behind any number of runs the watcher queued, and it decodes none of those runs.
     */
    public function testAnActiveJobReadLeavesOutTheJobsOfTheNamedTriggerSources(): void
    {
        $this->db->exec('DELETE FROM jobs');
        $this->db->exec("INSERT INTO jobs (id, task_key, status, trigger_source) VALUES (1, 'scan', 'queued', 'manual')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, trigger_source) VALUES (2, 'scan', 'queued', 'api')");
        for ($id = 3; $id <= 260; $id++) {
            $this->db->exec("INSERT INTO jobs (id, task_key, status, trigger_source) VALUES ($id, 'scan', 'queued', '" . ($id % 2 === 0 ? 'watch' : 'sonarr') . "')");
        }
        $this->db->exec("INSERT INTO jobs (id, task_key, status, trigger_source) VALUES (261, 'scan', 'completed', 'manual')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, trigger_source) VALUES (262, 'scan', 'running', 'setup')");

        $limited = $this->repo->listActiveJobs();
        $others = $this->repo->listActiveJobsNotTriggeredBy(['watch', 'sonarr']);
        $every = $this->repo->listActiveJobsNotTriggeredBy([]);

        self::assertTrue($limited->isSuccess() && $others->isSuccess() && $every->isSuccess());
        self::assertCount(200, $limited->getValue());
        self::assertSame([262, 2, 1], array_map(static fn(TaskJob $job): int => $job->id, $others->getValue()));
        self::assertCount(261, $every->getValue());
    }

    /** The runs that ended since a time, newest first, which Active Now keeps a card for; a run still active is not one. */
    public function testTheRunsThatEndedSinceATimeAreReadNewestFirst(): void
    {
        $this->db->exec('DELETE FROM jobs');
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES
            (1, 'scan', 'completed', '2026-12-04 10:00:00'),
            (2, 'scan', 'failed', '2026-12-04 10:00:20'),
            (3, 'scan', 'canceled', '2026-12-04 10:00:30'),
            (4, 'scan', 'running', NULL),
            (5, 'scan', 'running', '2026-12-04 10:00:40')");

        $ended = $this->repo->listJobsEndedSince('2026-12-04 10:00:10');

        self::assertTrue($ended->isSuccess());
        self::assertSame([3, 2], array_map(static fn(TaskJob $job): int => $job->id, $ended->getValue()));
    }

    /** Whether a task's newest ended run failed, which a run still at work and other tasks' runs leave as it is. */
    public function testTheNewestEndedRunOfATaskSaysWhetherItFailed(): void
    {
        $this->db->exec('DELETE FROM jobs');
        self::assertFalse($this->repo->lastEndedRunFailed('logs')->getValue(), 'A task with no ended run has not failed.');

        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES
            (1, 'logs', 'completed', '2026-12-04 10:00:00'),
            (2, 'logs', 'failed', '2026-12-04 10:00:20'),
            (3, 'logs', 'running', NULL),
            (4, 'other', 'completed', '2026-12-04 10:00:40')");
        self::assertTrue($this->repo->lastEndedRunFailed('logs')->getValue());

        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (5, 'logs', 'completed', '2026-12-04 10:01:00')");
        self::assertFalse($this->repo->lastEndedRunFailed('logs')->getValue());
    }

    public function testEveryJobReadRetainsStoredDeadlines(): void
    {
        $this->db->exec("UPDATE jobs SET deadline_clock = 900,
            deadline_reason = 'time cap', worker_pid = 123 WHERE id = 1");

        $single = $this->repo->getById(1);
        self::assertTrue($single->isSuccess());
        self::assertSame(900, $single->getValue()->deadlineClock);
        self::assertSame('time cap', $single->getValue()->deadlineReason);

        foreach ([
            $this->repo->listJobs(),
            $this->repo->listActiveJobs(),
            $this->repo->pastDeadlines(1000.0),
            $this->repo->quietRunningJobs('2099-01-01 00:00:00'),
        ] as $listed) {
            self::assertTrue($listed->isSuccess());
            self::assertCount(1, $listed->getValue());
            self::assertSame(900, $listed->getValue()[0]->deadlineClock);
            self::assertSame('time cap', $listed->getValue()[0]->deadlineReason);
        }
    }

    public function testScheduleHistoryIncludesOnlyFinishedSuccessfulRunsInNewestOrder(): void
    {
        $this->db->exec('DELETE FROM jobs');
        $this->db->exec("INSERT INTO jobs (id, task_key, schedule_id, status, started_at, finished_at, result_total, result_changed) VALUES
            (1, 'scan', 4, 'completed', '2026-09-01 01:00:00', '2026-09-01 02:00:00', 100, 30),
            (2, 'scan', 4, 'completed_with_errors', '2026-09-02 01:00:00', '2026-09-02 03:00:00', 100, 0),
            (3, 'scan', 4, 'failed', '2026-09-03 01:00:00', '2026-09-03 02:00:00', 100, 0),
            (4, 'scan', 4, 'canceled', '2026-09-04 01:00:00', '2026-09-04 02:00:00', 100, 0),
            (5, 'scan', 4, 'completed', NULL, '2026-09-05 02:00:00', 100, 0),
            (6, 'scan', 4, 'completed', '2026-09-06 01:00:00', NULL, 100, 0),
            (7, 'scan', 8, 'completed', '2026-09-07 01:00:00', '2026-09-07 02:00:00', 100, 0)");
        $history = $this->repo->scheduleRuns(4, 10);
        self::assertTrue($history->isSuccess());
        self::assertCount(2, $history->getValue());
        self::assertSame('2026-09-02 01:00:00', $history->getValue()[0]->startedAt);
        self::assertSame(100, $history->getValue()[1]->fileCount);
        self::assertSame(30, $history->getValue()[1]->changed);
        $limited = $this->repo->scheduleRuns(4, 1);
        self::assertTrue($limited->isSuccess());
        self::assertCount(1, $limited->getValue());
    }

    /**
     * The rule: the top bar's count leaves out a queued run that waits for
     * its start time and names when the first one starts, and counts a run that waits behind
     * another run, one whose start has come, and one whose start the clock left farther ahead
     * than any launch waits. What the duties read to avoid queueing a second run is unchanged:
     * listActiveJobs() and countActiveJobs() still see the run that waits.
     */
    public function testTheRunsDueNowLeaveOutARunThatWaitsForItsStartTimeAndTheActiveListKeepsIt(): void
    {
        $now = time();
        $soon = DbClock::fromTimestamp($now + 600);
        $later = DbClock::fromTimestamp($now + 3600);
        $past = DbClock::fromTimestamp($now - 60);
        $farAhead = DbClock::fromTimestamp($now + SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS + 3600);
        $this->db->exec("DELETE FROM jobs");
        $this->db->exec(
            "INSERT INTO jobs (id, task_key, status, not_before) VALUES
                (9001, 'waits-for-midnight', 'queued', '{$soon}'),
                (9002, 'waits-later', 'queued', '{$later}'),
                (9003, 'waits-behind-another', 'queued', NULL),
                (9004, 'start-has-come', 'queued', '{$past}'),
                (9005, 'clock-ran-ahead', 'queued', '{$farAhead}'),
                (9006, 'running-task', 'running', NULL),
                (9007, 'finished-task', 'completed', '{$soon}')",
        );

        $due = self::assertSucceeded($this->repo->countRunsDueNow());

        self::assertSame(4, $due->count);
        self::assertSame(DbClock::parse($soon), $due->nextStartAt);
        self::assertContains(9001, array_map(static fn(TaskJob $job): int => $job->id, self::assertSucceeded($this->repo->listActiveJobs())), 'The duties still see the run that waits.');
        self::assertSame(6, self::assertSucceeded($this->repo->countActiveJobs()));
    }

    /**
     * The API's system summary answers `tasks.queued` from this count, and a dashboard tile that
     * shows it must never say a task waits all day for a schedule queued for midnight, so a queued
     * run that waits for its start time is left out, as the top bar's count leaves it out. A run
     * that waits behind another run, one whose start has come, and one the clock left too far
     * ahead are queued and counted.
     */
    public function testTheUnfinishedCountLeavesOutAQueuedRunThatWaitsForItsStartTime(): void
    {
        $now = time();
        $soon = DbClock::fromTimestamp($now + 600);
        $past = DbClock::fromTimestamp($now - 60);
        $farAhead = DbClock::fromTimestamp($now + SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS + 3600);
        $this->db->exec("DELETE FROM jobs");
        $this->db->exec(
            "INSERT INTO jobs (id, task_key, status, not_before) VALUES
                (9101, 'waits-for-midnight', 'queued', '{$soon}'),
                (9102, 'waits-behind-another', 'queued', NULL),
                (9103, 'start-has-come', 'queued', '{$past}'),
                (9104, 'clock-ran-ahead', 'queued', '{$farAhead}'),
                (9105, 'running-task', 'running', NULL),
                (9106, 'starting-task', 'starting', '{$soon}')",
        );

        self::assertSame(['queued' => 3, 'running' => 2], self::assertSucceeded($this->repo->countUnfinished()));
    }

    /**
     * Many runs that wait for later start times, such as a webhook's runs for a large import, must
     * never push a run that works now out of the list the pages read, because the pages leave the
     * waiting runs out after the read and would then show nothing at work. The runs due now come
     * first in their own read, and the waiting runs, soonest start first, in another.
     */
    public function testRunsDueNowAreListedApartFromAnyNumberOfRunsThatWaitForTheirStartTime(): void
    {
        $now = time();
        $this->db->exec("DELETE FROM jobs");
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (1, 'long-conversion', 'running'), (2, 'behind-the-conversion', 'queued')");
        for ($id = 100; $id < 400; $id++) {
            $startsAt = DbClock::fromTimestamp($now + 600 + (400 - $id));
            $this->db->exec("INSERT INTO jobs (id, task_key, status, not_before) VALUES ({$id}, 'webhook-run', 'queued', '{$startsAt}')");
        }

        $due = self::assertSucceeded($this->repo->listRunsDueNow());
        $waits = self::assertSucceeded($this->repo->listStartTimeWaits(5));

        self::assertSame([2, 1], array_map(static fn(TaskJob $job): int => $job->id, $due));
        self::assertSame([399, 398, 397, 396, 395], array_map(static fn(TaskJob $job): int => $job->id, $waits), 'The soonest start comes first.');
        self::assertNotContains(1, array_map(static fn(TaskJob $job): int => $job->id, self::assertSucceeded($this->repo->listActiveJobs())), 'The single read of every unfinished run loses the running run under 300 waiting runs.');
    }

    /**
     * The top bar reads the count on every page load and every refresh, and the pages read the
     * list, so both seek the status index rather than read every run in the history, which the
     * planner chose for both on a copy of a real history with statistics, and which a long
     * history makes slower with every run kept.
     */
    public function testTheRunsDueNowSeekTheStatusIndexOnAHistoryWithStatistics(): void
    {
        $this->db->exec("DELETE FROM jobs");
        $this->db->exec('BEGIN');
        for ($id = 1; $id <= 3000; $id++) {
            $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES ({$id}, 'history', 'completed', CURRENT_TIMESTAMP)");
        }
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (3001, 'at-work', 'running')");
        for ($id = 3002; $id < 3302; $id++) {
            $this->db->exec("INSERT INTO jobs (id, task_key, status, not_before) VALUES ({$id}, 'later', 'queued', datetime('now', '+1 hour'))");
        }
        $this->db->exec('COMMIT');
        $this->db->exec('ANALYZE');

        foreach (['runsDueNowCountSql', 'runsDueNowListSql'] as $builder) {
            $built = new \ReflectionMethod(TaskJobRepository::class, $builder)->invoke(null);
            self::assertIsString($built);
            $sql = str_replace(':limit', '200', $built);
            $plan = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
            self::assertNotFalse($plan);
            $details = [];
            while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
                $details[] = RowCast::string($row['detail'] ?? null);
            }
            self::assertContains('SEARCH jobs USING INDEX idx_jobs_status (status=?)', $details, $builder . ': ' . implode(' / ', $details));
        }
        self::assertSame(1, self::assertSucceeded($this->repo->countRunsDueNow())->count);
        self::assertSame([3001], array_map(static fn(TaskJob $job): int => $job->id, self::assertSucceeded($this->repo->listRunsDueNow())));
    }

    public function testNoRunsDueNowCountsZeroWithNoStart(): void
    {
        $this->db->exec("DELETE FROM jobs");

        $due = self::assertSucceeded($this->repo->countRunsDueNow());

        self::assertSame(0, $due->count);
        self::assertNull($due->nextStartAt);
        self::assertSame(0, $due->msUntilNextStart(time()));
    }

    public function testActiveCountUsesTheStatusIndexAndIncludesEveryNonTerminalState(): void
    {
        $this->db->exec(
            "INSERT INTO jobs (task_key, status) VALUES
                ('queued-task', 'queued'),
                ('starting-task', 'starting'),
                ('canceling-task', 'cancel_requested'),
                ('finished-task', 'completed')",
        );

        $count = $this->repo->countActiveJobs();

        self::assertTrue($count->isSuccess());
        self::assertSame(4, $count->getValue());

        $plan = $this->db->querySingle(
            "EXPLAIN QUERY PLAN SELECT COUNT(1) FROM jobs WHERE status IN ('queued', 'starting', 'running')",
            true,
        );
        self::assertIsArray($plan);
        $detail = $plan['detail'] ?? null;
        self::assertIsString($detail);
        self::assertStringContainsString('idx_jobs_status', $detail);
    }

    /**
     * Above TASK_PATH_RESOLVE_RANGE_MIN_PATHS the resolver switches to a
     * common-prefix range scan. The result must be indistinguishable from the
     * IN-list: only requested paths, keyed by path, soft-deleted rows included,
     * unknown paths absent, and rows under the same directory that were NOT
     * requested must not leak in.
     */
    public function testLargePathSetResolvesViaRangeScanWithInListSemantics(): void
    {
        $requested = [];
        $insert = $this->db->prepare(
            'INSERT INTO media_files (file_path, filename, file_extension, deleted_at) VALUES (:p, :f, :e, :d)',
        );
        $this->assertNotFalse($insert);
        $seed = function (string $path, ?string $deletedAt = null) use ($insert): void {
            $insert->reset();
            $insert->bindValue(':p', $path, SQLITE3_TEXT);
            $insert->bindValue(':f', basename($path), SQLITE3_TEXT);
            $insert->bindValue(':e', 'mkv', SQLITE3_TEXT);
            $insert->bindValue(':d', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->execute();
        };

        for ($i = 0; $i < 520; $i++) {
            $path = sprintf('/lib/Series/Show %03d/Season 01/ep%03d.mkv', $i % 40, $i);
            $seed($path);
            $requested[] = $path;
        }
        $softDeleted = '/lib/Series/Show 000/Season 01/deleted.mkv';
        $seed($softDeleted, '2026-01-01 00:00:00');
        $requested[] = $softDeleted;
        $seed('/lib/Series/Show 000/Season 01/not-requested.mkv');
        $seed('/lib0-sibling-prefix/ep.mkv'); // sorts inside a naive LIKE, outside the half-open range
        $requested[] = '/lib/Series/Show 999/Season 01/never-existed.mkv';

        $result = $this->repo->getMediaFileRowsByPaths($requested);
        $this->assertTrue($result->isSuccess());
        $map = $result->getValue();

        $this->assertCount(521, $map, '520 live + 1 soft-deleted resolve; the unknown path resolves nothing');
        $this->assertArrayHasKey($softDeleted, $map, 'soft-deleted rows keep IN-list parity (callers filter)');
        $this->assertArrayNotHasKey('/lib/Series/Show 000/Season 01/not-requested.mkv', $map);
        $this->assertArrayNotHasKey('/lib/Series/Show 999/Season 01/never-existed.mkv', $map);
        $firstRow = $map[$requested[0]];
        $this->assertSame($requested[0], $firstRow['file_path']);
        $this->assertSame('ep000.mkv', $firstRow['filename']);
    }

    /**
     * A path a file left and came back to, as a title folder renamed and renamed back, holds a
     * soft-deleted row and a live one, and resolves to the live one in either order and through
     * either lookup, so a run lists the file it works on rather than the row it left.
     */
    public function testAPathWithASoftDeletedAndALiveRowResolvesToTheLiveRow(): void
    {
        $insert = $this->db->prepare('INSERT INTO media_files (id, file_path, filename, file_extension, deleted_at) VALUES (:id, :p, :f, :e, :d)');
        $this->assertNotFalse($insert);
        $add = static function (int $id, string $path, ?string $deletedAt) use ($insert): void {
            $insert->reset();
            $insert->bindValue(':id', $id, SQLITE3_INTEGER);
            $insert->bindValue(':p', $path, SQLITE3_TEXT);
            $insert->bindValue(':f', basename($path), SQLITE3_TEXT);
            $insert->bindValue(':e', 'mkv', SQLITE3_TEXT);
            $insert->bindValue(':d', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->execute();
        };
        $deletedFirst = '/lib/Back/Season 01/deleted-first.mkv';
        $liveFirst = '/lib/Back/Season 01/live-first.mkv';
        $add(9001, $deletedFirst, '2026-12-13 21:50:24');
        $add(9002, $liveFirst, null);
        $add(9003, $deletedFirst, null);
        $add(9004, $liveFirst, '2026-12-13 21:50:24');
        $ids = static function (mixed $map) use ($deletedFirst, $liveFirst): array {
            $map = is_array($map) ? $map : [];
            $first = is_array($map[$deletedFirst] ?? null) ? $map[$deletedFirst] : [];
            $second = is_array($map[$liveFirst] ?? null) ? $map[$liveFirst] : [];

            return [RowCast::int($first['id'] ?? 0), RowCast::int($second['id'] ?? 0)];
        };

        $this->assertSame([9003, 9002], $ids(self::assertSucceeded($this->repo->getMediaFileRowsByPaths([$deletedFirst, $liveFirst]))), 'the IN-list');

        $many = [$deletedFirst, $liveFirst];
        for ($i = 0; $i < SettingsRegistry::TASK_PATH_RESOLVE_RANGE_MIN_PATHS; $i++) {
            $path = sprintf('/lib/Back/Season 01/ep%03d.mkv', $i);
            $add(10000 + $i, $path, null);
            $many[] = $path;
        }
        $this->assertSame([9003, 9002], $ids(self::assertSucceeded($this->repo->getMediaFileRowsByPaths($many))), 'the range scan');
    }

    public function testAPathEndingInASpaceResolvesToItsOwnRow(): void
    {
        $spaced = '/media/Season 01/S01E19 - Trailing Space.mkv ';
        $insert = $this->db->prepare(
            "INSERT INTO media_files (file_path, filename, file_extension) VALUES (:p, 'S01E19 - Trailing Space.mkv ', 'mkv')",
        );
        $this->assertNotFalse($insert);
        $insert->bindValue(':p', $spaced, SQLITE3_TEXT);
        $insert->execute();

        $result = $this->repo->getMediaFileRowsByPaths([$spaced, '  ']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([$spaced], array_keys($result->getValue()));
    }

    public function testLargePathSetWithNoCommonDirectoryStillResolvesViaInList(): void
    {
        $insert = $this->db->prepare(
            'INSERT INTO media_files (file_path, filename, file_extension, deleted_at) VALUES (:p, :f, :e, NULL)',
        );
        $this->assertNotFalse($insert);

        $requested = [];
        for ($i = 0; $i < 510; $i++) {
            // Alternate top-level roots so the common prefix collapses to "/".
            $path = sprintf('/%s/Show/ep%03d.mkv', $i % 2 === 0 ? 'alpha' : 'zeta', $i);
            $insert->reset();
            $insert->bindValue(':p', $path, SQLITE3_TEXT);
            $insert->bindValue(':f', basename($path), SQLITE3_TEXT);
            $insert->bindValue(':e', 'mkv', SQLITE3_TEXT);
            $insert->execute();
            $requested[] = $path;
        }

        $result = $this->repo->getMediaFileRowsByPaths($requested);
        $this->assertTrue($result->isSuccess());
        $this->assertCount(510, $result->getValue(), 'a degenerate common prefix must fall back to the IN-list, never return partial data');
    }

    /** A job reads the uid of each preset it ran with through its snapshot, and none for one deleted since. */
    public function testAJobReadsItsPresetUidsThroughItsSnapshots(): void
    {
        $this->db->exec("INSERT INTO task_presets (id, uid) VALUES (7, 'uid-seven')");
        $this->db->exec("INSERT INTO job_preset_snapshots (job_id, position, source_preset_id, preset_name, task_key, options_json) VALUES (1, 0, 7, 'Seven', 'k', '{}'), (1, 1, NULL, 'Deleted', 'k', '{}')");

        $job = self::assertSucceeded($this->repo->getById(1));

        self::assertSame([['Seven', 'Deleted'], ['uid-seven', null]], [$job->presetNames, $job->presetUids]);
    }

    public function testResultCountsDefaultToZeroWhenNeverWritten(): void
    {
        // A job whose counts were never written reads zero, not a stray value.
        $job = $this->repo->getById(1);
        $this->assertTrue($job->isSuccess());
        $this->assertSame(0, $job->getValue()->resultEvaluated);
        $this->assertSame(0, $job->getValue()->resultChanged);
        $this->assertSame(0, $job->getValue()->resultMatched);
    }

    public function testSearchMatchesHashPrefixedIdsAndLatestLogLines(): void
    {
        $this->db->exec("UPDATE \"jobs\" SET latest_log_line = 'server-side search marker' WHERE id = 1");

        $idResult = $this->repo->listJobs(null, 25, null, 0, '#1');
        $this->assertTrue($idResult->isSuccess());
        $this->assertCount(1, $idResult->getValue());
        $this->assertSame(1, $idResult->getValue()[0]->id);

        $logResult = $this->repo->listJobs(null, 25, null, 0, 'server-side search marker');
        $this->assertTrue($logResult->isSuccess());
        $this->assertCount(1, $logResult->getValue());
        $this->assertSame(1, $logResult->getValue()[0]->id);

        $countResult = $this->repo->countJobs(null, null, '#1');
        $this->assertTrue($countResult->isSuccess());
        $this->assertSame(1, $countResult->getValue());
    }

    /**
     * An error run matches on its failed files' text, where the reason its row shows comes
     * from. A file that did not fail, or a run that did not end in error, does not match.
     */
    public function testSearchMatchesTheFailureTextOfAnErrorRunsFailedFiles(): void
    {
        $this->db->exec("UPDATE \"jobs\" SET status = 'completed_with_errors', error_message = '21 files failed (Remove Subtitles in Other Languages).' WHERE id = 1");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (2, 'remux', 'failed'), (3, 'remux', 'completed'), (4, 'remux', 'failed')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, raw_output) VALUES
            (1, 500, 'failed', '[ERROR] 2026-10-16 19:40:50 [MediaInfo] Command timed out after 10s: mediainfo'),
            (3, 501, 'failed', 'Command timed out after 10s'),
            (4, 502, 'evaluated', 'Command timed out after 10s')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, report_json) VALUES
            (2, 503, 'failed', '{\"summary\":\"Command timed out after 30s\"}')");
        $this->listSeededJobFiles($this->db);

        $filter = new TaskHistoryFilter(search: 'Command timed out', showReviewed: true);
        $ids = $this->repo->historyJobIds($filter);
        self::assertTrue($ids->isSuccess(), $ids->getMessage());
        $found = $ids->getValue();
        sort($found);
        self::assertSame([1, 2], $found);

        $count = $this->repo->countHistory($filter);
        self::assertTrue($count->isSuccess());
        self::assertSame(2, $count->getValue());
    }

    public function testSearchMatchesTaskLabelWhileKeepingTaskKeySearch(): void
    {
        $this->db->exec("UPDATE jobs SET task_key = '" . TaskKeys::of(MoveFiles::class) . "' WHERE id = 1");

        $labelMatches = $this->repo->listJobs(null, 25, null, 0, 'move files', null, TaskDashboardKind::All, [TaskKeys::of(MoveFiles::class)]);
        self::assertTrue($labelMatches->isSuccess());
        self::assertCount(1, $labelMatches->getValue());
        self::assertSame(1, $this->repo->countJobs(null, null, 'move files', null, TaskDashboardKind::All, [TaskKeys::of(MoveFiles::class)])->getValue());

        self::assertCount(1, $this->repo->listJobs(null, 25, null, 0, TaskKeys::of(MoveFiles::class))->getValue());
        self::assertSame(1, $this->repo->countJobs(null, null, TaskKeys::of(MoveFiles::class))->getValue());
    }

    /**
     * The status filter is normalized before it reaches SQL, and the comparison in SQL is
     * exact. So a status arriving with different case or stray whitespace (a bookmarked
     * `?status=Completed`, a hand-built API call) has to be folded here or the list comes
     * back EMPTY and the count comes back 0. Empty is exactly what "no jobs are completed"
     * looks like, which is why nothing noticed.
     *
     * The list and the count normalize separately, so both are asked.
     */
    public function testTheStatusFilterFoldsCaseAndWhitespaceBeforeItReachesSql(): void
    {
        $this->db->exec("UPDATE \"jobs\" SET status = 'completed' WHERE id = 1");

        foreach (['completed', 'Completed', 'COMPLETED', '  completed  '] as $spelling) {
            $listed = $this->repo->listJobs($spelling);
            $this->assertTrue($listed->isSuccess(), $spelling);
            $this->assertCount(1, $listed->getValue(), "listJobs({$spelling})");

            $counted = $this->repo->countJobs($spelling);
            $this->assertTrue($counted->isSuccess(), $spelling);
            $this->assertSame(1, $counted->getValue(), "countJobs({$spelling})");
        }

        // …and a status nothing carries still filters everything out.
        $this->assertCount(0, $this->repo->listJobs('failed')->getValue());
        $this->assertSame(0, $this->repo->countJobs('failed')->getValue());
    }

    public function testTheErrorsFilterIncludesFailedAndCompletedWithErrorsJobs(): void
    {
        $this->db->exec("UPDATE \"jobs\" SET status = 'failed' WHERE id = 1");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (2, 'partial-task', 'completed_with_errors')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (3, 'good-task', 'completed')");

        $listed = $this->repo->listJobs('errors');

        self::assertTrue($listed->isSuccess());
        self::assertSame([2, 1], array_map(
            static fn(\App\Tasks\Jobs\TaskJob $job): int => $job->id,
            $listed->getValue(),
        ));
        self::assertSame(2, $this->repo->countJobs('errors')->getValue());
    }

    /**
     * A whitespace-only filter is no filter at all. Passing it through as a value would
     * match no row, and both the list and its count would report an empty history for a
     * filter the user never set.
     */
    public function testABlankFilterIsTreatedAsNoFilterRatherThanAsAValue(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, trigger_source) VALUES (2, 'other-task', 'queued', 'webhook')");

        foreach (['', '   '] as $blank) {
            $this->assertCount(2, $this->repo->listJobs($blank)->getValue(), 'blank status');
            $this->assertSame(2, $this->repo->countJobs($blank)->getValue(), 'blank status');
            $this->assertCount(2, $this->repo->listJobs(null, 50, $blank)->getValue(), 'blank trigger source');
            $this->assertSame(2, $this->repo->countJobs(null, $blank)->getValue(), 'blank trigger source');
        }
    }

    /**
     * The kind filter splits the history on the system id prefix, and the list, its count
     * and the status pills all see the same split.
     */
    public function testTheKindFilterSplitsSystemTasksFromUserTasks(): void
    {
        $this->db->exec(
            "INSERT INTO \"jobs\" (id, task_key, status) VALUES
                (2, '" . TaskKeys::scan('scan') . "', 'completed'),
                (3, '" . TaskKeys::of(PruneHistoryAndLogsSystemTask::class) . "', 'failed'),
                (4, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'completed')",
        );

        $system = TaskDashboardKind::System;
        self::assertSame([3, 2], $this->listedIds($system));
        self::assertSame(2, $this->repo->countJobs(null, null, null, null, $system)->getValue());
        self::assertSame(['completed' => 1, 'failed' => 1], $this->statusSummary($system));

        $user = TaskDashboardKind::User;
        self::assertSame([4, 1], $this->listedIds($user));
        self::assertSame(2, $this->repo->countJobs(null, null, null, null, $user)->getValue());
        self::assertSame(['completed' => 1, 'running' => 1], $this->statusSummary($user));

        self::assertSame(4, $this->repo->countJobs()->getValue());
        self::assertSame(1, $this->repo->countJobs('failed', null, null, null, $system)->getValue());
        self::assertSame(0, $this->repo->countJobs('failed', null, null, null, $user)->getValue());
    }

    /** @return list<int> */
    private function listedIds(TaskDashboardKind $kind): array
    {
        $listed = $this->repo->listJobs(null, 50, null, 0, null, null, $kind);
        self::assertTrue($listed->isSuccess());

        return array_map(static fn(TaskJob $job): int => $job->id, $listed->getValue());
    }

    /** @return array<array-key, mixed> */
    private function statusSummary(TaskDashboardKind $kind): array
    {
        $summary = $this->repo->summarizeByStatus(null, null, $kind);
        self::assertTrue($summary->isSuccess());
        $counts = $summary->getValue();
        self::assertIsArray($counts);
        ksort($counts);

        return $counts;
    }

    /** The trigger-source filter is trimmed too, and it is exact once trimmed. */
    public function testTheTriggerSourceFilterIsTrimmedAndThenMatchedExactly(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, trigger_source) VALUES (2, 'other-task', 'queued', 'webhook')");

        foreach (['webhook', '  webhook  '] as $spelling) {
            $this->assertCount(1, $this->repo->listJobs(null, 50, $spelling)->getValue(), $spelling);
            $this->assertSame(1, $this->repo->countJobs(null, $spelling)->getValue(), $spelling);
        }

        // Trimming is not folding: the source is compared as written.
        $this->assertCount(0, $this->repo->listJobs(null, 50, 'WEBHOOK')->getValue());
    }

    public function testHistoryRangeFiltersTerminalJobsButKeepsOldActiveJobsVisible(): void
    {
        $this->db->exec(
            "UPDATE \"jobs\" SET created_at = '2025-01-01 00:00:00', updated_at = '2025-01-01 00:00:00' WHERE id = 1",
        );
        $this->db->exec(
            "INSERT INTO \"jobs\" (id, task_key, status, finished_at, created_at, updated_at)
             VALUES (2, 'recent-task', 'completed', '2026-07-10 12:00:00', '2026-07-10 11:00:00', '2026-07-10 12:00:00')",
        );
        $this->db->exec(
            "INSERT INTO \"jobs\" (id, task_key, status, finished_at, created_at, updated_at)
             VALUES (3, 'old-task', 'failed', '2026-06-01 12:00:00', '2026-06-01 11:00:00', '2026-06-01 12:00:00')",
        );

        $listResult = $this->repo->listJobs(null, 25, null, 0, null, '2026-07-01 00:00:00');
        $this->assertTrue($listResult->isSuccess());
        $this->assertSame([2, 1], array_map(
            static fn(\App\Tasks\Jobs\TaskJob $job): int => $job->id,
            $listResult->getValue(),
        ));

        $countResult = $this->repo->countJobs(null, null, null, '2026-07-01 00:00:00');
        $this->assertTrue($countResult->isSuccess());
        $this->assertSame(2, $countResult->getValue());

        $summaryResult = $this->repo->summarizeByStatus(null, '2026-07-01 00:00:00');
        $this->assertTrue($summaryResult->isSuccess());
        $this->assertSame(['completed' => 1, 'running' => 1], $summaryResult->getValue());
    }


    // listRecentCompletedWithResults(). Only finished jobs with result rows


    public function testListRecentCompletedWithResultsOnlyReturnsResultBearingJobs(): void
    {
        // Job 1 (seeded in setUp) to completed, with one matched job_files row.
        $this->db->exec("UPDATE \"jobs\" SET status = 'completed', finished_at = '2026-07-10 10:00:00' WHERE id = 1");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, matched) VALUES (1, 500, 'evaluated', 1)");

        // Job 2 to completed but no result-bearing rows (only a skipped file).
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, finished_at) VALUES (2, 'find', 'completed', '2026-07-10 11:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status) VALUES (2, 600, 'skipped')");

        // Job 3 to still running with a matched row (must be excluded. Not completed).
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (3, 'find', 'running')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, matched) VALUES (3, 700, 'evaluated', 1)");

        // Job 4 completed with errors, with a matched row (included. It finished).
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, finished_at) VALUES (4, 'find', 'completed_with_errors', '2026-07-10 12:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, matched) VALUES (4, 800, 'evaluated', 1)");

        // Job 5 failed, with a matched row (excluded. It did not finish its work).
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, finished_at) VALUES (5, 'find', 'failed', '2026-07-10 13:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, matched) VALUES (5, 900, 'evaluated', 1)");

        $result = $this->repo->listRecentCompletedWithResults(25);
        $this->assertTrue($result->isSuccess());

        /** @var list<TaskJob> $rows */
        $rows = $result->getValue();
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = $row->id;
        }
        $this->assertSame([4, 1], $ids);
    }

    public function testResultMenuIncludesEmptyFindersAndKeepsEveryTaskWithinItsOwnLimit(): void
    {
        $finder = TaskKeys::of(\App\Tasks\User\Find\FindUntrackedEpisodeFiles::class);
        StoredRuns::open($this->db);
        $this->db->exec("INSERT INTO stored_runs (id, task_key, status, finished_at, target_paths_json) VALUES
            (10, '{$finder}', 'completed', '2026-10-01 10:00:00', '[\"/tv\"]'),
            (11, '{$finder}', 'completed_with_errors', '2026-10-01 11:00:00', '[\"/anime\"]'),
            (12, '{$finder}', 'completed', '2026-10-01 11:00:00', '[\"/tv\"]'),
            (13, '{$finder}', 'running', NULL, NULL),
            (14, '{$finder}', 'failed', '2026-10-01 12:00:00', NULL),
            (15, '{$finder}', 'canceled', '2026-10-01 12:00:00', NULL),
            (20, 'other-task', 'completed', '2026-09-01 10:00:00', NULL),
            (21, 'no-results', 'completed', '2026-10-01 13:00:00', NULL)");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status, data_json)
            VALUES (20, 500, 'evaluated', '{}')");
        $jobs = self::assertSucceeded($this->repo->listRecentCompletedWithResults(2));
        self::assertSame([12, 11, 20], array_map(static fn(TaskJob $job): int => $job->id, $jobs));
        self::assertSame(['/tv'], $jobs[0]->targetPaths);
        self::assertSame(0, $jobs[0]->resultMatched);
    }

    public function testAlertableFailureSnapshotCountsOnlyFailedAndWithErrorsNewerThanCursor(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message, result_failed, result_total)
            VALUES (10, 'old', 'failed', 'already seen', 1, 1)");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message, result_failed, result_total)
            VALUES (20, 'ok', 'completed', NULL, 0, 0)");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message, result_failed, result_total)
            VALUES (30, 'nope', 'canceled', 'stopped', 0, 0)");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message, result_failed, result_total)
            VALUES (40, 'new-fail', 'failed', 'boom', 2, 5)");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message, result_failed, result_total)
            VALUES (50, 'new-err', 'completed_with_errors', NULL, 1, 4)");

        $result = $this->repo->alertableFailureSnapshot(10);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $snap = $result->getValue();

        self::assertSame(2, $snap['count']);
        self::assertSame(50, $snap['max_id']);
        self::assertSame(1, $snap['failed']);
        self::assertSame(1, $snap['completed_with_errors']);
        self::assertNotNull($snap['latest']);
        self::assertSame(50, $snap['latest']['id']);
        self::assertSame('new-err', $snap['latest']['task_key']);
        self::assertSame('completed_with_errors', $snap['latest']['status']);
        self::assertNull($snap['latest']['error_message']);
        self::assertSame(1, $snap['latest']['result_failed']);
        self::assertSame(4, $snap['latest']['result_total']);
    }

    /** A run the internet failed is counted by the internet snapshot alone, and never with the local failures. */
    public function testAlertableFailureSnapshotSeparatesInternetFailuresFromLocalOnes(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message, failure_cause)
            VALUES (60, '" . TaskKeys::of(InstallExternalToolsSystemTask::class) . "', 'failed', 'FFmpeg cannot be installed because the download server cannot be reached.', 'internet')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message) VALUES (70, 'local', 'failed', 'disk full')");

        $local = $this->repo->alertableFailureSnapshot(0)->getValue();
        $internet = $this->repo->alertableFailureSnapshot(0, FailureCause::Internet)->getValue();

        self::assertSame([1, 70], [$local['count'], $local['max_id']]);
        self::assertSame([1, 60, TaskKeys::of(InstallExternalToolsSystemTask::class)], [$internet['count'], $internet['max_id'], $internet['latest']['task_key'] ?? null]);
    }

    /**
     * Settings → Status names an unavailable connection in its own row, so a run whose only problem
     * was that connection is in neither snapshot, while the connection is down or after it answers.
     */
    public function testAlertableFailureSnapshotLeavesOutARunOnlyAnUnavailableConnectionHeldUp(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message, failure_cause) VALUES
            (60, 'sync', 'completed_with_errors', 'Lab Sonarr was left out.', 'unavailable_connection'),
            (61, 'sync', 'failed', 'Lab Sonarr was left out.', 'unavailable_connection')");

        self::assertSame(0, $this->repo->alertableFailureSnapshot(0)->getValue()['count']);
        self::assertSame(0, $this->repo->alertableFailureSnapshot(0, FailureCause::Internet)->getValue()['count']);

        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message) VALUES (62, 'sync', 'completed_with_errors', '1 file failed.')");
        self::assertSame([1, 62], [$this->repo->alertableFailureSnapshot(0)->getValue()['count'], $this->repo->alertableFailureSnapshot(0)->getValue()['max_id']]);
    }

    /** A reviewed run is off the user's list, so the Health count and its latest run skip it. */
    public function testAlertableFailureSnapshotLeavesReviewedRunsOut(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message) VALUES (40, 'kept', 'failed', 'boom')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, error_message, reviewed_at, review_source)
            VALUES (50, 'seen', 'completed_with_errors', 'seen it', '2026-10-17 10:00:00', 'manual')");

        $snap = $this->repo->alertableFailureSnapshot(0)->getValue();

        self::assertSame([1, 40, 1, 0], [$snap['count'], $snap['max_id'], $snap['failed'], $snap['completed_with_errors']]);
        self::assertSame('kept', $snap['latest']['task_key'] ?? null);
    }

    /** The ids are the unreviewed error runs of one cause above the cursor and at or below the bound. */
    public function testAlertedFailureIdsListsTheUnreviewedErrorRunsOfOneCauseInTheRange(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (10, 'before-cursor', 'failed')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (20, 'counted', 'failed')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (25, 'clean', 'completed')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (30, 'counted', 'completed_with_errors')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, failure_cause) VALUES (35, 'offline', 'failed', 'internet')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, reviewed_at, review_source) VALUES (40, 'seen', 'failed', '2026-10-17 10:00:00', 'manual')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (50, 'counted', 'failed')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (60, 'after-render', 'failed')");

        self::assertSame([20, 30, 50], $this->repo->alertedFailureIds(10, 50)->getValue());
        self::assertSame([35], $this->repo->alertedFailureIds(10, 50, FailureCause::Internet)->getValue());
        self::assertSame([], $this->repo->alertedFailureIds(50, 50)->getValue());
        self::assertSame([], $this->repo->alertedFailureIds(60, 20)->getValue());
    }

    public function testAlertableFailureSnapshotIsEmptyWhenNothingIsNewerThanTheCursor(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (10, 'old', 'failed')");

        $result = $this->repo->alertableFailureSnapshot(10);
        self::assertTrue($result->isSuccess());
        $snap = $result->getValue();
        self::assertSame(0, $snap['count']);
        self::assertSame(0, $snap['max_id']);
        self::assertNull($snap['latest']);
    }


    // Helpers
}
