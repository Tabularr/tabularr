<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessIdentity;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\QueuedJobDeferral;
use App\Tasks\Jobs\QueuedWatchScanHandover;
use App\Tasks\Jobs\RunningScanIntakeReader;
use App\Tasks\Jobs\RunWorkerLiveness;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\FinishMediaServerReadsSystemTask;
use App\Tasks\System\FinishRestoresSystemTask;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FakeSameFileOnDisk;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Concurrency-core tests split out of TaskJobRepositoryTest along with the
 * queue/claim/path-lock methods they exercise. Preserves the claim-contention,
 * queue-dedup, and per-file-mutex invariants that are the product.
 */
final class TaskQueueRepositoryTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;
    private TaskQueueRepository $repo;
    /** @var \Closure(HostPlatform): TaskQueueRepository */
    private \Closure $onHost;
    private TaskJobLifecycleRepository $lifecycleRepo;

    /** Distinct versions restored to the same path retain separate completion jobs. */
    public function testRestoreCompletionsAtOnePathKeepTheirFileIdentities(): void
    {
        $taskKey = TaskKeys::of(FinishRestoresSystemTask::class);
        $definition = (new \App\Tasks\Execution\TaskRegistry())->get($taskKey);
        self::assertNotNull($definition);
        $sanitizer = new \App\Tasks\Execution\LaunchOptionSanitizer(self::createStub(LoggerInterface::class));
        $options = $sanitizer->sanitize(['restored_media_file_id' => 5], $definition);
        self::assertSame(['restored_media_file_id' => 5], $options);
        $stmt = $this->db->prepare('INSERT INTO jobs (id, task_key, status, target_paths_json, options_json) VALUES (140, :task, :status, :paths, :options)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':task', $taskKey);
        $stmt->bindValue(':status', 'queued');
        $stmt->bindValue(':paths', json_encode(['/media/Show/episode.mkv'], JSON_THROW_ON_ERROR));
        $stmt->bindValue(':options', json_encode($options, JSON_THROW_ON_ERROR));
        self::assertNotFalse($stmt->execute());
        $other = $this->repo->findQueuedDuplicateJob($taskKey, ['/media/Show/episode.mkv'], $sanitizer->sanitize(['restored_media_file_id' => 6], $definition));
        self::assertTrue($other->isSuccess());
        self::assertSame(0, $other->getValue());
        $same = $this->repo->findQueuedDuplicateJob($taskKey, ['/media/Show/episode.mkv'], $options);
        self::assertTrue($same->isSuccess());
        self::assertSame(140, $same->getValue());
    }

    /**
     * A drain reads the waiting runs a page at a time, so a run that can start is found behind
     * any number of runs that cannot, such as the imports of a whole series behind the one
     * conversion the task allows at a time.
     */
    public function testARunBehindMoreWaitingRunsThanOneReadHoldsStillStarts(): void
    {
        $held = TaskKeys::of(\App\Tasks\User\Subtitles\ConvertVttToSrt::class);
        $free = TaskKeys::of(\App\Tasks\System\BackUpDatabaseSystemTask::class);
        $this->db->exec("UPDATE jobs SET status = 'completed' WHERE id = 1");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid) VALUES (2, '" . $held . "', 'running', 0)");
        for ($id = 3; $id < 3 + 450; $id++) {
            $this->insertQueuedJob($id, $held);
        }
        $this->insertQueuedJob(900, $free);

        $registry = new TaskRegistry();
        $config = self::createStub(\App\Config\Config::class);
        $config->method('maxParallelTasks')->willReturn(4);
        $logger = self::createStub(LoggerInterface::class);
        $gate = new \App\Tasks\Execution\QueuedJobGate($this->repo, $registry, $config, new ResultHandler($logger), $logger, self::createStub(\App\Library\Libraries\LibraryRepository::class));

        $claimed = $gate->claimNextEligible(array_keys($registry->all()), 4321);

        self::assertSame(900, $claimed?->id);
        self::assertSame('starting', $this->db->querySingle('SELECT status FROM jobs WHERE id = 900'));
        self::assertSame(450, $this->db->querySingle("SELECT COUNT(*) FROM jobs WHERE status = 'queued'"));
    }

    /** A page of waiting runs starts after the id the page before it ended at. */
    public function testWaitingRunsAreListedAfterAnId(): void
    {
        $this->insertQueuedJob(40, 'paged');
        $this->insertQueuedJob(41, 'paged');
        $this->insertQueuedJob(42, 'paged');

        $page = $this->repo->listQueuedJobsByTaskKeys(['paged'], 2, 40);

        self::assertSame([41, 42], array_map(
            static fn(mixed $job): int => $job instanceof TaskJob ? $job->id : 0,
            self::assertSucceeded($page),
        ));
    }

    public function testAtomicConflictClaimWaitsForFinishAndIgnoresQueuedJobs(): void
    {
        $this->db->exec("INSERT INTO jobs (id,task_key,status) VALUES (130,'scan','queued'),(131,'optimize','queued')");
        $scan = $this->repo->claimQueuedJob(130, 4321, ['optimize']);
        self::assertTrue($scan->isSuccess());
        self::assertTrue($scan->getValue());
        $waiting = $this->repo->claimQueuedJob(131, 4322, ['scan']);
        self::assertTrue($waiting->isSuccess());
        self::assertFalse($waiting->getValue());
        $this->db->exec("UPDATE jobs SET status='completed' WHERE id=130");
        $optimize = $this->repo->claimQueuedJob(131, 4322, ['scan']);
        self::assertTrue($optimize->isSuccess());
        self::assertTrue($optimize->getValue());
    }

    /** The worker total leaves out the runs of the tasks that take no place under the cap. */
    public function testTheWorkerTotalLeavesOutTheTasksThatRunBesideEveryTask(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed' WHERE id = 1");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json) VALUES (140, 'scan', 'running', '[]'), (141, 'beside', 'running', '[]'), (142, 'beside', 'queued', '[]')");

        self::assertSame(2, $this->repo->countTotalRunningWorkers()->getValue());
        self::assertSame(1, $this->repo->countTotalRunningWorkers(['beside'])->getValue());
        self::assertSame(0, $this->repo->countTotalRunningWorkers(['beside', 'scan'])->getValue());
    }

    /** Canceling runs keep their worker slot and block conflicting claims. */
    public function testCancelingRunKeepsQueueExclusivity(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed' WHERE id = 1");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json) VALUES (130, 'scan', 'cancel_requested', '[\"/media/live.mkv\"]'), (131, 'optimize', 'queued', '[]')");
        self::assertSame(1, $this->repo->countRunningByTaskKey('scan')->getValue());
        self::assertSame(1, $this->repo->countTotalRunningWorkers()->getValue());
        self::assertSame(['scan' => 1], $this->repo->summarizeRunningByTaskKey()->getValue());
        self::assertTrue($this->repo->hasActiveJobForPath('/media/live.mkv', runningOnly: true)->getValue());
        self::assertFalse($this->repo->claimQueuedJob(131, 4322, ['scan'])->getValue());
        self::assertFalse($this->repo->claimQueuedJobWithPathLocks(131, 4322, ['/media/free.mkv'], ['scan'])->getValue());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks'));
    }

    public function testPathLockClaimAlsoChecksTaskConflictsAtomically(): void
    {
        $this->db->exec("INSERT INTO jobs (id,task_key,status) VALUES (130,'scan','running'),(131,'optimize','queued')");
        $waiting = $this->repo->claimQueuedJobWithPathLocks(131, 4322, ['/media/free.mkv'], ['scan']);
        self::assertTrue($waiting->isSuccess());
        self::assertFalse($waiting->getValue());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks'));
        $this->db->exec("UPDATE jobs SET status='completed' WHERE id=130");
        $claim = $this->repo->claimQueuedJobWithPathLocks(131, 4322, ['/media/free.mkv'], ['scan']);
        self::assertTrue($claim->isSuccess());
        self::assertTrue($claim->getValue());
    }

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('tqrepo');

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
            target_paths_json TEXT, trigger_source TEXT NOT NULL DEFAULT 'manual', origin TEXT NOT NULL DEFAULT '',
            writer_handover INTEGER NOT NULL DEFAULT 0, not_before TEXT, target_summary TEXT, reviewed_at TEXT, review_source TEXT, retry_of_job_id INTEGER, real_run_of_job_id INTEGER, current_media_file_id INTEGER,
            schedule_id INTEGER,
            latest_log_line TEXT, error_message TEXT, failure_cause TEXT,
            result_total INTEGER NOT NULL DEFAULT 0, result_processed INTEGER NOT NULL DEFAULT 0,
            result_succeeded INTEGER NOT NULL DEFAULT 0, result_failed INTEGER NOT NULL DEFAULT 0,
            result_skipped INTEGER NOT NULL DEFAULT 0, result_deferred INTEGER NOT NULL DEFAULT 0, result_completed INTEGER NOT NULL DEFAULT 0,
            result_found INTEGER NOT NULL DEFAULT 0,
            scope_file_count INTEGER NOT NULL DEFAULT 0,
            result_evaluated INTEGER NOT NULL DEFAULT 0,
            result_changed INTEGER NOT NULL DEFAULT 0,
            result_matched INTEGER NOT NULL DEFAULT 0,
            result_would_change INTEGER NOT NULL DEFAULT 0,
            deadline_clock INTEGER, deadline_reason TEXT,
            options_json TEXT NOT NULL DEFAULT '{}', options_version INTEGER NOT NULL DEFAULT 0, plan_json TEXT, result_columns_json TEXT, result_snapshot_json TEXT, worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT '',
            launcher_pid INTEGER NOT NULL DEFAULT 0, launcher_start_mark TEXT NOT NULL DEFAULT '', launch_retries INTEGER NOT NULL DEFAULT 0, report_unit TEXT NOT NULL DEFAULT 'file', unit_counts_json TEXT,
            cancel_requested_at TEXT, canceled_at TEXT,
            queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, started_at TEXT, finished_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        // Per-file mutex table (mirrors SchemaMigrator). MarkFinished/requeue
        // release locks through it, and the atomic path-lock claim reads/writes it.
        $this->db->exec("CREATE TABLE IF NOT EXISTS job_path_locks (
            path TEXT NOT NULL PRIMARY KEY, job_id INTEGER NOT NULL,
            worker_pid INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        // The presets each job was launched with, which a scan join compares.
        $this->db->exec("CREATE TABLE IF NOT EXISTS job_preset_snapshots (
            job_id INTEGER NOT NULL, position INTEGER NOT NULL, source_preset_id INTEGER,
            preset_name TEXT NOT NULL, task_key TEXT NOT NULL, options_json TEXT NOT NULL, options_version INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (job_id, position)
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
        $this->onHost = static fn(HostPlatform $platform): TaskQueueRepository
            => new TaskQueueRepository($libraryDb, $sqliteRunnerFactory, $logger, new TaskRegistry(), new \App\Core\Utils\ResultHandler($logger), new SameFileOnDisk(null, $platform));
        $this->repo = ($this->onHost)(HostPlatform::current());
        // The lifecycle repo is needed only to prove markFinished releases the queue's
        // path locks (the two halves of the claim lifecycle live in the two classes).
        $this->lifecycleRepo = new TaskJobLifecycleRepository(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, $sqliteRunnerFactory, $logger, $this->repo, new \App\Tasks\Execution\History\JobListedFileRepository($libraryDb, $sqliteRunnerFactory, $logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }


    // findQueuedJobForPath(). Webhook-storm dedup


    public function testFindQueuedJobForPathMatchesQueuedSameTask(): void
    {
        $path = '/media/Movies/Movie/Movie.mkv';
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (50, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', '" . json_encode([$path]) . "')");

        $result = $this->repo->findQueuedJobForPath($path, [TaskKeys::of(CleanSubtitleFiles::class)], [], []);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(50, $result->getValue());
    }

    public function testFindQueuedJobForPathIgnoresRunningAndOtherTasks(): void
    {
        $path = '/media/Movies/Movie/Movie.mkv';
        // Running (not queued) job on the path. Must not be treated as a duplicate.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (51, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', '" . json_encode([$path]) . "')");
        // Queued job for a *different* task on the same path. Different work.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (52, 'other-task', 'queued', '" . json_encode([$path]) . "')");

        $result = $this->repo->findQueuedJobForPath($path, [TaskKeys::of(CleanSubtitleFiles::class)], [], []);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
    }

    public function testFindQueuedJobForPathKeepsAPersonsJobApartFromATriggersFile(): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (53, '" . $taskKey . "', 'queued', '" . json_encode(['/media/Show/new.mkv']) . "', 'manual')");

        $fromTrigger = $this->repo->findQueuedJobForPath('/media/Show/new.mkv', [$taskKey], [], [], self::startedLike('sonarr'));
        $fromPerson = $this->repo->findQueuedJobForPath('/media/Show/new.mkv', [$taskKey], [], [], self::startedLike('manual'));

        $this->assertSame(0, self::assertSucceeded($fromTrigger));
        $this->assertSame(53, self::assertSucceeded($fromPerson));
    }

    /**
     * A storm folds only into a queued job with the same options. One trigger's dry run of a
     * file and another's real run of it are two pieces of work, and the real run must not be
     * answered by a run that changes nothing.
     */
    public function testFindQueuedJobForPathMatchesOnlyAJobWithTheSameOptions(): void
    {
        $path = '/media/Movies/Movie/Movie.mkv';
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (54, '" . $taskKey . "', 'queued', '" . json_encode([$path]) . "', '" . json_encode(['dry_run' => true, 'skip_processed' => false]) . "')");

        $same = $this->repo->findQueuedJobForPath($path, [$taskKey], [], ['skip_processed' => false, 'dry_run' => true]);
        $real = $this->repo->findQueuedJobForPath($path, [$taskKey], [], ['dry_run' => false, 'skip_processed' => false]);
        $none = $this->repo->findQueuedJobForPath($path, [$taskKey], [], []);

        $this->assertSame([54, 0, 0], [self::assertSucceeded($same), self::assertSucceeded($real), self::assertSucceeded($none)]);
    }

    /** @return \Closure(TaskJob): bool The test TaskHandler passes for a launch from `$triggerSource`. */
    private static function startedLike(string $triggerSource): \Closure
    {
        $byPerson = TaskExecutionContext::isPersonOrScheduleSource($triggerSource);

        return static fn(TaskJob $queued): bool => TaskExecutionContext::isPersonOrScheduleSource($queued->origin) === $byPerson;
    }

    /**
     * A storm folds only into a queued job doing the same work, and the plan is part of the
     * work. An edit-tracks storm compiles the same plan each time it fires and still finds
     * its job. A launch with a different preset compiles a different plan, and a plain
     * launch has none, so neither is folded into a job it would not repeat.
     */
    public function testFindQueuedJobForPathMatchesOnlyAJobCarryingTheSamePlan(): void
    {
        $path = '/media/Movies/Movie/Movie.mkv';
        $planA = ['version' => 2, 'entries' => [['media_file_id' => 5, 'path' => $path, 'keep' => [1, 2]]]];
        $planB = ['version' => 2, 'entries' => [['media_file_id' => 5, 'path' => $path, 'keep' => [1]]]];
        $insert = $this->db->prepare('INSERT INTO "jobs" (id, task_key, status, target_paths_json, plan_json)'
            . ' VALUES (:id, \'' . TaskKeys::of(EditTracks::class) . '\', \'queued\', :paths, :plan)');
        self::assertNotFalse($insert);
        $insert->bindValue(':id', 60, SQLITE3_INTEGER);
        $insert->bindValue(':paths', json_encode([$path]), SQLITE3_TEXT);
        $insert->bindValue(':plan', json_encode($planA), SQLITE3_TEXT);
        self::assertNotFalse($insert->execute());

        $samePlanReordered = ['entries' => [['keep' => [1, 2], 'path' => $path, 'media_file_id' => 5]], 'version' => 2];
        $this->assertSame(60, $this->repo->findQueuedJobForPath($path, [TaskKeys::of(EditTracks::class)], $samePlanReordered, [])->getValue());
        $this->assertSame(0, $this->repo->findQueuedJobForPath($path, [TaskKeys::of(EditTracks::class)], $planB, [])->getValue());
        $this->assertSame(0, $this->repo->findQueuedJobForPath($path, [TaskKeys::of(EditTracks::class)], [], [])->getValue());
    }


    // findQueuedDuplicateJob(). Exact-repeat collapse for multi-path launches

    // What this protects: the scan controls stay enabled while a scan runs, so a
    // second scan action can be queued behind the first. That only works if an
    // EXACT repeat of a launch already waiting collapses into it. Otherwise every
    // extra press stacks another identical full-library scan. "Exact" is the whole
    // safety argument, so each dimension of identity gets a test.


    public function testFindQueuedDuplicateJobMatchesTheSameLaunchRegardlessOfPathOrder(): void
    {
        $paths = ['/media/Movies', '/media/Series'];
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (60, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode($paths) . "', '{\"scan_gates\":\"scan\"}')");

        // Same set, listed the other way round and with a trailing slash. The same
        // scope by any reading, and resolveTrimmedPaths offers no ordering guarantee.
        $result = $this->repo->findQueuedDuplicateJob(
            TaskKeys::scan('scan'),
            ['/media/Series/', '/media/Movies'],
            ['scan_gates' => 'scan'],
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(60, $result->getValue());
    }

    public function testFindQueuedDuplicateJobIgnoresOptionKeyOrder(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (61, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies']) . "',
                    '{\"run_all\":true,\"scan_gates\":\"scan\"}')");

        $result = $this->repo->findQueuedDuplicateJob(
            TaskKeys::scan('scan'),
            ['/media/Movies'],
            ['scan_gates' => 'scan', 'run_all' => true],
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(61, $result->getValue(), 'Key order is an artifact of how the map was built, not a difference in the work.');
    }

    /**
     * The case the task key alone cannot answer: `scan` and `force-populate-mediainfo`
     * are both Library Scan. Collapsing them into each other would silently
     * turn a requested mediainfo rebuild into a plain discovery scan. Which is why
     * the gates are part of the identity and not just the key.
     */
    public function testFindQueuedDuplicateJobKeepsTwoPresetsOfOneTaskKeyApart(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (62, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies']) . "',
                    '{\"scan_gates\":\"scan\"}')");

        $result = $this->repo->findQueuedDuplicateJob(
            TaskKeys::scan('scan'),
            ['/media/Movies'],
            ['scan_gates' => 'force-populate-mediainfo'],
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
    }

    public function testFindQueuedDuplicateJobRequiresTheWholePathSetToMatch(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (63, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies']) . "', '{}')");

        // A superset is NOT the same work: collapsing here would drop /media/Series.
        $result = $this->repo->findQueuedDuplicateJob(
            TaskKeys::scan('scan'),
            ['/media/Movies', '/media/Series'],
            [],
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
    }

    public function testFindQueuedDuplicateJobIgnoresJobsThatAreNotStillWaiting(): void
    {
        $paths = json_encode(['/media/Movies']);
        // A scan that is already under way is not something to collapse into: the
        // press means "and then do it again", which is the queueing this enables.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (64, '" . TaskKeys::scan('scan') . "', 'running', '" . $paths . "', '{}')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (65, '" . TaskKeys::scan('scan') . "', 'completed', '" . $paths . "', '{}')");

        $result = $this->repo->findQueuedDuplicateJob(TaskKeys::scan('scan'), ['/media/Movies'], []);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
    }

    public function testFindQueuedDuplicateJobNeverCollapsesAPlanCarryingJob(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json, plan_json)
            VALUES (66, '" . TaskKeys::of(EditTracks::class) . "', 'queued', '" . json_encode(['/media/a.mkv']) . "', '{}',
                    '{\"files\":[{\"path\":\"/media/a.mkv\"}]}')");

        // Matching task, paths and options. And still not a duplicate, because the
        // per-file instruction set is where the two launches could differ.
        $result = $this->repo->findQueuedDuplicateJob(TaskKeys::of(EditTracks::class), ['/media/a.mkv'], []);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
    }

    /**
     * A trigger's launch walks the disk under File List Source's Automatic and a person's reads the
     * library, so folding one into the other would miss a file no scan has read.
     */
    public function testFindQueuedDuplicateJobKeepsAPersonsJobApartFromATriggersLaunch(): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, options_json)
            VALUES (67, '" . $taskKey . "', 'queued', '" . json_encode(['/media/Show']) . "', 'manual', '{}')");

        $fromTrigger = $this->repo->findQueuedDuplicateJob($taskKey, ['/media/Show'], [], self::startedLike('bazarr'));
        $fromPerson = $this->repo->findQueuedDuplicateJob($taskKey, ['/media/Show'], [], self::startedLike('schedule'));

        $this->assertSame(0, self::assertSucceeded($fromTrigger));
        $this->assertSame(67, self::assertSucceeded($fromPerson));
    }


    /**
     * A queued job's origin decides whether a launch joins it, never its label. An API run
     * labeled manual is joined by another API run, and a person's run is joined by neither.
     */
    public function testTheQueuedJobsOriginDecidesAJoinNotItsLabel(): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, origin, options_json)
            VALUES (68, '" . $taskKey . "', 'queued', '" . json_encode(['/media/Api']) . "', 'manual', 'external', '{}')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, origin, options_json)
            VALUES (69, '" . $taskKey . "', 'queued', '" . json_encode(['/media/Person']) . "', 'external', 'manual', '{}')");

        self::assertSame(68, self::assertSucceeded($this->repo->findQueuedDuplicateJob($taskKey, ['/media/Api'], [], self::startedLike('external'))));
        self::assertSame(0, self::assertSucceeded($this->repo->findQueuedDuplicateJob($taskKey, ['/media/Api'], [], self::startedLike('manual'))));
        self::assertSame(0, self::assertSucceeded($this->repo->findQueuedDuplicateJob($taskKey, ['/media/Person'], [], self::startedLike('external'))));
        self::assertSame(0, self::assertSucceeded($this->repo->findQueuedJobForPath('/media/Person', [$taskKey], [], [], self::startedLike('script'))));
        self::assertSame(69, self::assertSucceeded($this->repo->findQueuedJobForPath('/media/Person', [$taskKey], [], [], self::startedLike('manual'))));
    }

    // hasActiveJobForPath(). Per-file exclusivity (exact match, mutating scope)


    public function testExactMatchDoesNotTreatAFileInsideADirectoryBatchAsBusy(): void
    {
        // A mutating batch runs over a whole directory (its target_paths is the
        // directory). Per the rule, that must NOT block another task on a specific
        // file under it. Only the exact same file conflicts. exactPathMatch=true.
        $dir = '/srv/library/media/Series/DRAMA-SD';
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (80, '" . TaskKeys::of(CleanEmbeddedSubtitles::class) . "', 'running', '" . json_encode([$dir]) . "')");

        $file = $dir . '/I Cook Alone (2013) {tvdb-900704}/Season 2026/'
            . 'I Cook Alone (2013) - S2026E645 - [VIU][WEBDL-1080p][AAC 2.0][h264] - TBA -GRP.mkv';

        $result = $this->repo->hasActiveJobForPath($file, [TaskKeys::of(CleanEmbeddedSubtitles::class)], [999], true, true);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse(
            $result->getValue(),
            'A directory batch must not block other tasks on files under it.',
        );
    }

    public function testExactMatchTreatsTheSameFileAsBusy(): void
    {
        // The realistic collision: two webhook-fired mutating tasks on the exact
        // same file. The second must see the first and wait.
        $file = '/media/a.mkv';
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (81, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', '" . json_encode([$file]) . "')");

        $result = $this->repo->hasActiveJobForPath($file, [TaskKeys::of(ConvertVttToSrt::class), TaskKeys::of(RemoveNonEnglishSubtitles::class)], null, true, true);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testExclusivityIsScopedToMutatingTaskKeys(): void
    {
        // Only mutating jobs contend. A file-safe job on the same file (not in the
        // mutating id list) is invisible to the check.
        $file = '/media/a.mkv';
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (85, '" . TaskKeys::of(ExtractSubtitles::class) . "', 'running', '" . json_encode([$file]) . "')");

        // The mutating scope does not include the file-safe task to no conflict.
        $notMutating = $this->repo->hasActiveJobForPath($file, [TaskKeys::of(ConvertVttToSrt::class)], null, true, true);
        $this->assertTrue($notMutating->isSuccess());
        $this->assertFalse($notMutating->getValue());

        // Include it in scope to now it is seen.
        $inScope = $this->repo->hasActiveJobForPath($file, [TaskKeys::of(ExtractSubtitles::class)], null, true, true);
        $this->assertTrue($inScope->isSuccess());
        $this->assertTrue($inScope->getValue());
    }

    public function testExactMatchIgnoresSiblingFiles(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (82, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', '" . json_encode(['/media/show/ep1.mkv']) . "')");

        $result = $this->repo->hasActiveJobForPath('/media/show/ep2.mkv', [TaskKeys::of(CleanSubtitleFiles::class)], null, true, true);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testRunningOnlyIgnoresQueuedSiblingButCatchesRunning(): void
    {
        // Two queued jobs on the same file must not block each other (else neither
        // could ever start). Only a running/starting job holds the file.
        $file = '/media/b.mkv';
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (83, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', '" . json_encode([$file]) . "')");

        $queuedIgnored = $this->repo->hasActiveJobForPath($file, [TaskKeys::of(CleanSubtitleFiles::class)], null, true, true);
        $this->assertTrue($queuedIgnored->isSuccess());
        $this->assertFalse($queuedIgnored->getValue(), 'runningOnly=true must ignore queued jobs.');

        $this->db->exec("UPDATE jobs SET status = 'running' WHERE id = 83");
        $runningBlocks = $this->repo->hasActiveJobForPath($file, [TaskKeys::of(CleanSubtitleFiles::class)], null, true, true);
        $this->assertTrue($runningBlocks->isSuccess());
        $this->assertTrue($runningBlocks->getValue());
    }

    public function testExclusivityExcludesTheJobsOwnId(): void
    {
        $file = '/media/c.mkv';
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (84, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', '" . json_encode([$file]) . "')");

        // A job must not detect *itself* as a conflicting active job.
        $result = $this->repo->hasActiveJobForPath($file, [TaskKeys::of(CleanSubtitleFiles::class)], [84], true, true);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testOverlapModeStillMatchesContainmentForNonExactCallers(): void
    {
        // The default (exactPathMatch=false) still treats a directory and a file
        // under it as overlapping, for any caller that relies on containment.
        $dir = '/media/show/Season 01';
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (86, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', '" . json_encode([$dir]) . "')");

        $overlap = $this->repo->hasActiveJobForPath($dir . '/ep1.mkv', [TaskKeys::of(CleanSubtitleFiles::class)], null, true, false);
        $this->assertTrue($overlap->isSuccess());
        $this->assertTrue($overlap->getValue());
    }


    // requeueClaimedJob(). Roll back a claim when the worker spawn fails


    public function testRequeueClaimedJobReturnsStartingJobToQueue(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (60, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'starting', 0)");

        $result = $this->repo->requeueClaimedJob(60);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());

        $row = $this->db->querySingle("SELECT status, worker_pid FROM jobs WHERE id = 60", true);
        $this->assertIsArray($row);
        $this->assertSame('queued', $row['status']);
        $this->assertNull($row['worker_pid']);
    }

    /** A rejected requeue preserves the job state and its path locks. */
    #[DataProvider('rejectedRequeueStates')]
    public function testRejectedRequeuePreservesPathLocks(?string $status): void
    {
        if ($status !== null) {
            $stmt = $this->db->prepare('INSERT INTO jobs (id, task_key, status, worker_pid, updated_at) VALUES (62, :task, :status, 123, :updated)');
            self::assertNotFalse($stmt);
            $stmt->bindValue(':task', TaskKeys::of(CleanSubtitleFiles::class), SQLITE3_TEXT);
            $stmt->bindValue(':status', $status, SQLITE3_TEXT);
            $stmt->bindValue(':updated', '2026-01-01 00:00:00', SQLITE3_TEXT);
            $result = $stmt->execute();
            self::assertNotFalse($result);
            $result->finalize();
        }
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid) VALUES ('/media/held.mkv', 62, 123)");

        $requeued = $this->repo->requeueClaimedJob(62);

        self::assertTrue($requeued->isSuccess());
        self::assertFalse($requeued->getValue());
        self::assertSame($status, $this->db->querySingle('SELECT status FROM jobs WHERE id = 62'));
        self::assertSame($status === null ? null : 123, $this->db->querySingle('SELECT worker_pid FROM jobs WHERE id = 62'));
        self::assertSame($status === null ? null : '2026-01-01 00:00:00', $this->db->querySingle('SELECT updated_at FROM jobs WHERE id = 62'));
        self::assertSame(
            ['path' => '/media/held.mkv', 'job_id' => 62, 'worker_pid' => 123],
            $this->db->querySingle('SELECT path, job_id, worker_pid FROM job_path_locks WHERE job_id = 62', true),
        );
    }

    /** @return array<string, array{?string}> */
    public static function rejectedRequeueStates(): array
    {
        return [
            'running' => ['running'], 'completed' => ['completed'],
            'canceled' => ['canceled'], 'missing' => [null],
        ];
    }

    public function testRequeueClaimedJobLeavesRunningJobUntouched(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status)
            VALUES (61, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running')");

        $result = $this->repo->requeueClaimedJob(61);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
        $this->assertSame('running', $this->db->querySingle("SELECT status FROM jobs WHERE id = 61"));
    }


    // claimQueuedJobWithPathLocks(). Atomic claim + per-file lock at claim time


    public function testClaimWithPathLocksClaimsFreePathAndPlantsLock(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (70, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        $result = $this->repo->claimQueuedJobWithPathLocks(70, getmypid() ?: 0, ['/media/x.mkv']);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());

        $this->assertSame('starting', $this->db->querySingle("SELECT status FROM jobs WHERE id = 70"));
        $this->assertSame(70, $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/x.mkv'"));
    }

    public function testClaimWithPathLocksRefusesPathHeldByLiveJob(): void
    {
        // A mutating job running under a live worker (this test's PID) holds the file.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (71, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', " . getmypid() . ")");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid)
            VALUES ('/media/y.mkv', 71, " . getmypid() . ")");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (72, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        $result = $this->repo->claimQueuedJobWithPathLocks(72, getmypid() ?: 0, ['/media/y.mkv']);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue(), 'A file held by a live job must not be claimable.');

        // The queued job stayed queued and the lock still belongs to the live holder.
        $this->assertSame('queued', $this->db->querySingle("SELECT status FROM jobs WHERE id = 72"));
        $this->assertSame(71, $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/y.mkv'"));
    }

    public function testMarkFinishedReleasesPathLockSoFileCanBeReclaimed(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (73, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");
        $firstClaim = $this->repo->claimQueuedJobWithPathLocks(73, getmypid() ?: 0, ['/media/z.mkv']);
        $this->assertTrue($firstClaim->isSuccess());
        $this->assertTrue($firstClaim->getValue());

        // Finishing the holder frees the file (markFinished lives on the lifecycle
        // repo, which delegates lock release back to the queue repo).
        $mark = $this->lifecycleRepo->markFinished(73, 'completed');
        $this->assertTrue($mark->isSuccess());
        $this->assertNull($this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/z.mkv'"));

        // A new job can now take the same file.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (74, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");
        $reclaim = $this->repo->claimQueuedJobWithPathLocks(74, getmypid() ?: 0, ['/media/z.mkv']);
        $this->assertTrue($reclaim->isSuccess());
        $this->assertTrue($reclaim->getValue());
        $this->assertSame(74, $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/z.mkv'"));
    }

    public function testClaimWithPathLocksReclaimsDeadHoldersLock(): void
    {
        // A stale lock left by a job whose worker is long dead (implausible PID).
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (75, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', 2147480000)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid)
            VALUES ('/media/dead.mkv', 75, 2147480000)");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (76, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        $result = $this->repo->claimQueuedJobWithPathLocks(76, getmypid() ?: 0, ['/media/dead.mkv']);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue(), 'A dead holder must not block the file.');
        $this->assertSame(76, $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/dead.mkv'"));
    }


    /**
     * A lock whose job recorded a worker that started at another time than the process that
     * has its pid now is stale: the worker ended, as after a reboot or a container restart,
     * and its pid went to another program. The file is free.
     */
    public function testClaimWithPathLocksReclaimsALockWhosePidAnotherProcessHas(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid, worker_start_mark)
            VALUES (77, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', " . getmypid() . ", 'boot:1')");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid)
            VALUES ('/media/reused.mkv', 77, " . getmypid() . ")");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (78, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        $result = $this->repo->claimQueuedJobWithPathLocks(78, getmypid() ?: 0, ['/media/reused.mkv']);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue(), 'A holder whose pid another process has must not block the file.');
        $this->assertSame(78, $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/reused.mkv'"));
        $this->assertSame(ProcessIdentity::current()->startMark, $this->db->querySingle('SELECT worker_start_mark FROM jobs WHERE id = 78'), 'the claim records the start mark beside the pid');
    }

    // tryClaimFileForProcessing() / releaseFileClaim(). Per-file mutation claim

    /** A file claim held by a run whose pid another process has now does not block. */
    public function testTryClaimIgnoresAClaimWhosePidAnotherProcessHas(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid, worker_start_mark)
            VALUES (4, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', " . getmypid() . ", 'boot:1')");
        $this->listFiles([4, 410, '', 'processing']);
        $this->listFiles([1, 410, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 410, '/media/410.mkv');

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue(), 'A claim of a worker that is gone must not block.');
    }


    public function testTryClaimSucceedsAndMarksTheRowProcessing(): void
    {
        $this->listFiles([1, 200, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 200, '/media/200.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());

        $this->assertSame(
            'processing',
            $this->fileStatus(1, 200),
        );
    }

    public function testTryClaimFailsWhenAnotherLiveWorkerHoldsTheSameFile(): void
    {
        // Another job, running under a live worker (this test's own PID), already
        // holds the exact file via a 'processing' marker.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (2, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', " . getmypid() . ")");
        $this->listFiles([2, 300, '', 'processing']);
        $this->listFiles([1, 300, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 300, '/media/300.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue(), 'A file held by a live worker must not be claimable.');

        // Our own row is left untouched. We did not plant a marker.
        $this->assertSame(
            'queued',
            $this->fileStatus(1, 300),
        );
    }

    public function testTryClaimIgnoresAStaleClaimHeldByADeadWorker(): void
    {
        // A crashed worker left a 'processing' marker on a still-'running' job row.
        // Its PID is dead, so the claim must be treated as free (self-healing).
        // the property flock gave us via kernel auto-release.
        $deadPid = 2000000000; // far beyond any real pid to not alive
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (3, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', {$deadPid})");
        $this->listFiles([3, 400, '', 'processing']);
        $this->listFiles([1, 400, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 400, '/media/400.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue(), 'A stale claim from a dead worker must not block.');
        $this->assertSame(
            'processing',
            $this->fileStatus(1, 400),
        );
    }

    public function testTryClaimIgnoresProcessingMarkerOnANonRunningJob(): void
    {
        // Only 'starting'/'running' jobs can hold a live claim. A leftover marker
        // on a finished job is not a conflict.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (4, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'completed', " . getmypid() . ")");
        $this->listFiles([4, 450, '', 'processing']);
        $this->listFiles([1, 450, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 450, '/media/450.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testTryClaimDoesNotConflictWithADifferentFile(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (5, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', " . getmypid() . ")");
        $this->listFiles([5, 500, '', 'processing']);
        $this->listFiles([1, 501, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 501, '/media/501.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue(), 'Independent files must not contend.');
    }

    public function testTryClaimByPathForUnresolvedFiles(): void
    {
        // media_file_id = 0 (not yet in the library). Claims key on file_path.
        $path = '/media/unresolved/live.mkv';
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (6, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', " . getmypid() . ")");
        $this->listFiles([6, 0, "{$path}", 'processing']);
        $this->listFiles([1, 0, "{$path}", 'queued']);

        $conflict = $this->repo->tryClaimFileForProcessing(1, 0, $path);
        $this->assertTrue($conflict->isSuccess());
        $this->assertFalse($conflict->getValue(), 'Same unresolved path held by a live worker must contend.');

        $free = $this->repo->tryClaimFileForProcessing(1, 0, '/media/unresolved/other.mkv');
        $this->assertTrue($free->isSuccess());
        $this->assertTrue($free->getValue());
    }

    public function testTryClaimSkipsWhenNoJobId(): void
    {
        // No job context to nothing to serialize on; treated as claimed (no-op).
        $result = $this->repo->tryClaimFileForProcessing(0, 100, '/media/x.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    // claim-guard edges found unheld by mutation testing

    /**
     * A holder whose worker_pid has not been recorded yet (0) is a REAL conflict, not a
     * stale marker. The liveness check is `pid > 0 && !isAlive(pid)`; read it as `>= 0`
     * and a job that has claimed a file but not yet written its pid. The window right
     * after a worker starts. Stops blocking, and two workers mutate one file.
     */
    public function testTryClaimTreatsAHolderWithNoRecordedPidAsALiveConflict(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (7, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', 0)");
        $this->listFiles([7, 700, '', 'processing']);
        $this->listFiles([1, 700, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 700, '/media/700.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue(), 'A holder that has not recorded its pid still holds the file.');
    }

    /**
     * With several markers on one file, a dead holder must be skipped and the scan must
     * carry on to find the live one. Stop at the first row and a stale marker in front
     * of a live one hands out a claim that is already held.
     */
    public function testTryClaimKeepsScanningPastADeadHolderToFindALiveOne(): void
    {
        $deadPid = 2000000000;
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (8, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', {$deadPid})");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (9, '" . TaskKeys::of(ConvertToMkv::class) . "', 'running', " . getmypid() . ")");
        $this->listFiles([8, 800, '', 'processing']);
        $this->listFiles([9, 800, '', 'processing']);
        $this->listFiles([1, 800, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 800, '/media/800.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue(), 'The live holder behind the stale one still blocks.');
        $this->assertSame(
            'queued',
            $this->fileStatus(1, 800),
        );
    }

    /** Job id 1 is a real job: the "no job context" skip is `< 1`, not `< 2`. */
    public function testTryClaimDoesNotSkipJobNumberOne(): void
    {
        $this->listFiles([1, 900, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 900, '/media/900.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
        $this->assertSame(
            'processing',
            $this->fileStatus(1, 900),
            'job 1 must really claim, not take the no-identity shortcut',
        );
    }

    /**
     * No media_file_id AND no path is the one case with nothing to serialize on, and it
     * is skipped rather than refused. With an id OR a path there is an identity, and the
     * claim must actually run.
     */
    public function testTryClaimSkipsOnlyWhenThereIsNoIdentityAtAll(): void
    {
        $skipped = $this->repo->tryClaimFileForProcessing(1, 0, '');
        $this->assertTrue($skipped->isSuccess());
        $this->assertTrue($skipped->getValue());
        $this->assertSame(
            0,
            $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE state = 1'),
            'a skipped claim plants nothing',
        );

        // A whitespace-only path is no path: it is trimmed before the identity test.
        $blank = $this->repo->tryClaimFileForProcessing(1, 0, '   ');
        $this->assertTrue($blank->isSuccess());
        $this->assertTrue($blank->getValue());
        $this->assertSame(
            0,
            $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE state = 1'),
        );
    }

    /**
     * A path is the file's name exactly, so a name that ends in a space claims its own row
     * and leaves the row of the name without it alone. Trimming made the two one file.
     */
    public function testTryClaimMatchesThePathExactlyIncludingATrailingSpace(): void
    {
        $spaced = '/media/unresolved/padded.mkv ';
        $plain = '/media/unresolved/padded.mkv';
        $this->listFiles([1, 0, "{$spaced}", 'queued'], [1, 0, "{$plain}", 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 0, $spaced);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
        $this->assertSame(
            [$spaced => 'processing', $plain => 'queued'],
            [
                $spaced => $this->fileStatus(1, 0, "{$spaced}"),
                $plain => $this->fileStatus(1, 0, "{$plain}"),
            ],
        );
    }

    /**
     * A file the job never listed has no row to mark. The claim still succeeds. There
     * is nothing to contend with. But it must not invent a row.
     */
    public function testTryClaimWithNoMatchingRowStillSucceedsWithoutCreatingOne(): void
    {
        $result = $this->repo->tryClaimFileForProcessing(1, 999, '/media/999.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
        $this->assertSame(
            0,
            $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE media_file_id = 999'),
        );
    }

    /**
     * A job with no row for the file, as an upload replacing a library file has, still waits
     * for a live worker that holds it. The claim is keyed on the file, not on the row.
     */
    public function testTryClaimWithNoRowOfItsOwnStillWaitsForALiveHolder(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (2, '" . TaskKeys::of(ConvertToMkv::class) . "', 'running', " . getmypid() . ")");
        $this->listFiles([2, 960, '', 'processing']);

        $held = $this->repo->tryClaimFileForProcessing(1, 960, '/media/960.mkv');
        $this->assertTrue($held->isSuccess());
        $this->assertFalse($held->getValue(), 'A file a live conversion holds must not be claimable.');

        $released = $this->repo->releaseFileClaim(2, 960, '/media/960.mkv');
        $this->assertTrue($released->isSuccess());

        $freed = $this->repo->tryClaimFileForProcessing(1, 960, '/media/960.mkv');
        $this->assertTrue($freed->isSuccess());
        $this->assertTrue($freed->getValue());
    }

    /** A terminal row is never resurrected to 'processing' by a re-run's claim. */
    public function testTryClaimLeavesAnAlreadyFinishedRowTerminal(): void
    {
        $this->listFiles([1, 950, '', 'success']);

        $result = $this->repo->tryClaimFileForProcessing(1, 950, '/media/950.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
        $this->assertSame(
            'success',
            $this->fileStatus(1, 950),
            'a finished file must not be dragged back into processing',
        );
    }

    /** A run at work on its video holds the subtitle the move takes along, listed in the run only while it holds it. */
    public function testAClaimListsTheFilesThatMoveAlongOnlyWhileItHoldsThem(): void
    {
        $this->insertLiveJob(1);
        $this->listFiles([1, 200, '', 'queued']);

        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(1, 200, '/media/v.mkv', ['/media/v.en.srt', '/media/v.en.srt', '/media/v.mkv'])));
        self::assertSame('processing', $this->fileStatus(1, 200));
        self::assertSame('processing', $this->fileStatus(1, 0, '/media/v.en.srt'));

        self::assertSucceeded($this->repo->releaseFileClaim(1, 200, '/media/v.mkv', ['/media/v.en.srt']));
        self::assertSame('queued', $this->fileStatus(1, 200));
        self::assertNull($this->fileStatus(1, 0, '/media/v.en.srt'), 'the run lists the file only while it holds it');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE job_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_files" WHERE job_id = 1'));
    }

    /** Another run can claim neither by its path nor by its library id a file a run holds along with its own. */
    public function testAFileHeldAlongIsClaimedByNoOtherRun(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename) VALUES (901, '/media/v.en.srt', 'v.en.srt')");
        $this->insertLiveJob(1);
        $this->insertLiveJob(2);
        $this->insertLiveJob(3);
        $this->listFiles([1, 200, '', 'queued'], [2, 0, '/media/v.en.srt', 'queued'], [3, 901, '', 'queued']);

        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(1, 200, '/media/v.mkv', ['/media/v.en.srt'])));

        self::assertFalse(self::assertSucceeded($this->repo->tryClaimFileForProcessing(2, 0, '/media/v.en.srt')), 'by its path');
        self::assertFalse(self::assertSucceeded($this->repo->tryClaimFileForProcessing(3, 901, '/media/v.en.srt')), 'by its library id');

        self::assertSucceeded($this->repo->releaseFileClaim(1, 200, '/media/v.mkv', ['/media/v.en.srt']));
        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(3, 901, '/media/v.en.srt')));
    }

    /** A folder's claim names files alone, and another run can claim none of them until it ends. */
    public function testAClaimOfFilesAloneHoldsThem(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename) VALUES (901, '/media/Show/a.mkv', 'a.mkv'), (902, '/media/Show/b.mkv', 'b.mkv')");
        $this->insertLiveJob(1);
        $this->insertLiveJob(2);
        $this->listFiles([1, 901, '', 'queued'], [2, 902, '', 'processing'], [2, 901, '', 'queued']);

        self::assertFalse(self::assertSucceeded($this->repo->tryClaimFileForProcessing(1, 0, null, ['/media/Show/a.mkv', '/media/Show/b.mkv'])), 'One file is in work.');
        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(1, 0, null, ['/media/Show', '/media/Show/a.mkv'])));
        self::assertFalse(self::assertSucceeded($this->repo->tryClaimFileForProcessing(2, 901, '/media/Show/a.mkv')));

        self::assertSucceeded($this->repo->releaseFolderClaim(1, ['/media/Show', '/media/Show/a.mkv']));
        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(2, 901, '/media/Show/a.mkv')));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE job_id = 1'));
    }

    /**
     * The rows of a title's files move with its folder, so the release finds each file the run lists
     * by its mark. A file left marked would keep every other run waiting until this run reached it.
     */
    public function testAFolderThatMovedLeavesNoFileOfTheRunMarked(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename) VALUES (901, '/media/Show/a.mkv', 'a.mkv'), (902, '/media/Show/b.mkv', 'b.mkv')");
        $this->insertLiveJob(1);
        $this->insertLiveJob(2);
        $this->listFiles([1, 901, '', 'queued'], [1, 902, '', 'queued'], [2, 902, '', 'queued']);
        $held = ['/media/Show', '/media/Show/a.mkv', '/media/Show/b.mkv', '/media/Show/poster.jpg'];
        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(1, 0, null, $held)));

        $this->db->exec("UPDATE media_files SET file_path = replace(file_path, '/media/Show/', '/media/Show (2020)/')");
        self::assertSucceeded($this->repo->releaseFolderClaim(1, $held));

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE job_id = 1 AND state = 1'));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE job_id = 1'));
        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(2, 902, '/media/Show (2020)/b.mkv')));
    }

    /** A move waits while another run changes a file it would take along, and holds nothing meanwhile. */
    public function testAClaimWaitsForAFileItMovesAlongAndHoldsNothingMeanwhile(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename) VALUES (901, '/media/v.en.srt', 'v.en.srt')");
        $this->insertLiveJob(1);
        $this->insertLiveJob(2);
        $this->listFiles([1, 200, '', 'queued'], [2, 901, '', 'processing']);

        self::assertFalse(self::assertSucceeded($this->repo->tryClaimFileForProcessing(1, 200, '/media/v.mkv', ['/media/v.en.srt'])));
        self::assertSame('queued', $this->fileStatus(1, 200));
        self::assertNull($this->fileStatus(1, 0, '/media/v.en.srt'));
    }

    /** A file the run lists itself takes the mark on its own row and goes back to queued, so the run still reaches it. */
    public function testAFileTheRunListsItselfGoesBackToQueued(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename) VALUES (901, '/media/v.en.srt', 'v.en.srt')");
        $this->insertLiveJob(1);
        $this->listFiles([1, 200, '', 'queued'], [1, 901, '', 'queued'], [1, 0, '/media/part2.mkv', 'queued']);

        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(1, 200, '/media/v.mkv', ['/media/v.en.srt', '/media/part2.mkv'])));
        self::assertSame('processing', $this->fileStatus(1, 901));
        self::assertSame('processing', $this->fileStatus(1, 0, '/media/part2.mkv'));
        self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE job_id = 1'));

        self::assertSucceeded($this->repo->releaseFileClaim(1, 200, '/media/v.mkv', ['/media/v.en.srt', '/media/part2.mkv']));
        self::assertSame('queued', $this->fileStatus(1, 901));
        self::assertSame('queued', $this->fileStatus(1, 0, '/media/part2.mkv'));
        self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE job_id = 1'));
    }

    /** A file the run has finished keeps its result through the claim and the release. */
    public function testAFileTheRunHasFinishedKeepsItsResult(): void
    {
        $this->insertLiveJob(1);
        $this->listFiles([1, 200, '', 'queued'], [1, 0, '/media/v.en.srt', 'evaluated']);

        self::assertTrue(self::assertSucceeded($this->repo->tryClaimFileForProcessing(1, 200, '/media/v.mkv', ['/media/v.en.srt'])));
        self::assertSucceeded($this->repo->releaseFileClaim(1, 200, '/media/v.mkv', ['/media/v.en.srt']));

        self::assertSame('evaluated', $this->fileStatus(1, 0, '/media/v.en.srt'));
    }

    private function insertLiveJob(int $id): void
    {
        $this->db->exec("INSERT OR REPLACE INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES ({$id}, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', " . getmypid() . ')');
    }

    public function testReleaseFileClaimRevertsProcessingToQueued(): void
    {
        $this->listFiles([1, 600, '', 'processing']);

        $result = $this->repo->releaseFileClaim(1, 600, '/media/600.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            'queued',
            $this->fileStatus(1, 600),
        );
    }

    public function testReleaseFileClaimLeavesTerminalStatusUntouched(): void
    {
        // If the finalizer already wrote a terminal status, release must not
        // clobber it back to 'queued' (status guard).
        $this->listFiles([1, 601, '', 'success']);

        self::assertSucceeded($this->repo->releaseFileClaim(1, 601, '/media/601.mkv'));
        $this->assertSame(
            'success',
            $this->fileStatus(1, 601),
        );
    }


    // absorbPathsIntoQueuedWatchScan(). Fold watch folders into one queued job


    public function testAbsorbAddsNewFoldersToTheQueuedWatchScan(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (90, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch')");

        $result = $this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/Two']);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(90, $result->getValue());

        $this->assertSame(['/media/Movies/One', '/media/Series/Two'], $this->jobTargetPaths(90));
    }

    /**
     * The files a watcher's events named join the queued scan with their folders, each once, so
     * the scan reads the edge hash of every one, and a scan that names none keeps its own.
     */
    public function testAbsorbAddsTheFilesTheEventsNamedToTheQueuedWatchScan(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, options_json)
            VALUES (90, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch', '{\"scan_gates\":\"scan\"}')");

        self::assertSame(90, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies/One'], watchedFiles: ['/media/Movies/One/a.mkv'])));
        self::assertSame(90, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/Two'], watchedFiles: ['/media/Movies/One/a.mkv', '/media/Series/Two/b.mkv'])));
        self::assertSame(90, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/Two'])));

        $optionsJson = $this->db->querySingle('SELECT options_json FROM jobs WHERE id = 90');
        self::assertIsString($optionsJson);
        $options = Json::decodeArrayOrEmpty($optionsJson);
        self::assertSame(['/media/Movies/One/a.mkv', '/media/Series/Two/b.mkv'], $options[TaskJob::WATCHED_FILES_OPTION] ?? null);
        self::assertSame('scan', $options['scan_gates'] ?? null);
        self::assertSame(['/media/Movies/One', '/media/Series/Two'], $this->jobTargetPaths(90));
        $this->db->exec("UPDATE jobs SET updated_at = '2026-01-01 00:00:00' WHERE id = 90");
        self::assertSame(
            ['paths' => ['/media/Movies/One'], 'files' => ['/media/Movies/One/a.mkv']],
            array_intersect_key(self::assertSucceeded($this->repo->findQueuedWatchScanPaths(['/media/Movies'])), ['paths' => true, 'files' => true]),
            'A running scan reads the files inside its roots with the folders.',
        );
    }

    /**
     * A queued watch scan that waits behind a long scan gathers the files of every folder change,
     * and on 2026-11-27 one held 73,717 of them, 14 MB of JSON. The background runner joined each
     * new change to it, decoded and encoded the whole list, and ran out of its 128 MB 23 times. A
     * join now leaves the held list in the database, so its cost to PHP stays the same however
     * long the list grows, and the list keeps every file once, in the order the changes came.
     */
    public function testAJoinNeverLoadsTheFilesTheQueuedScanHolds(): void
    {
        $held = [];
        for ($i = 0; $i < 100_000; $i++) {
            $held[] = sprintf('/media/Series/Show %05d/Season 01/Show %05d - S01E01 - A Rather Long Episode Title.mkv', $i, $i);
        }
        $options = Json::encodeStored(['scan_gates' => 'scan', TaskJob::WATCHED_FILES_OPTION => $held]);
        self::assertIsString($options);
        $stmt = $this->db->prepare("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, options_json) VALUES (90, :key, 'queued', :paths, 'watch', :options)");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':key', TaskKeys::scan('scan'));
        $stmt->bindValue(':paths', Json::encodeStored(['/media/Series']));
        $stmt->bindValue(':options', $options);
        $stmt->execute();
        unset($held, $options);

        $before = memory_get_usage();
        memory_reset_peak_usage();
        self::assertSame(90, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series'], watchedFiles: ['/media/Series/New/new.mkv', '/media/Series/Show 00007/Season 01/Show 00007 - S01E01 - A Rather Long Episode Title.mkv'])));
        $grew = memory_get_peak_usage() - $before;

        self::assertLessThan(4 * 1024 * 1024, $grew, 'The join decoded the held list.');
        self::assertSame(100_001, $this->db->querySingle("SELECT json_array_length(options_json, '$." . TaskJob::WATCHED_FILES_OPTION . "') FROM jobs WHERE id = 90"));
        self::assertSame('/media/Series/New/new.mkv', $this->db->querySingle("SELECT json_extract(options_json, '$." . TaskJob::WATCHED_FILES_OPTION . "[#-1]') FROM jobs WHERE id = 90"));
        self::assertSame('scan', $this->db->querySingle("SELECT json_extract(options_json, '$.scan_gates') FROM jobs WHERE id = 90"));
    }

    /**
     * A job read for the task list, the queue or the background runner carries no watched files,
     * because those reads never need them and the list can be many megabytes. The worker that
     * runs the scan reads them on their own.
     */
    public function testAJobReadLeavesTheWatchedFilesToTheirOwnRead(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, options_json)
            VALUES (90, '" . TaskKeys::scan('scan') . "', 'queued', '[\"/media/Movies/One\"]', 'watch', '{\"scan_gates\":\"scan\",\"watched_files\":[\"/media/Movies/One/a.mkv\",\"/media/Movies/One/b.mkv\"]}')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES (91, 'test-task', 'queued', 'not json')");
        $jobs = $this->jobRepository();

        $job = self::assertSucceeded($jobs->getById(90));
        self::assertSame(['scan_gates' => 'scan'], $job->options);
        self::assertSame(['/media/Movies/One/a.mkv', '/media/Movies/One/b.mkv'], self::assertSucceeded($jobs->watchedFiles(90)));
        self::assertSame([], self::assertSucceeded($jobs->watchedFiles(91)), 'A row whose options cannot be read names no files.');
        self::assertSame(91, self::assertSucceeded($jobs->getById(91))->id, 'A row whose options cannot be read is still read.');
    }

    private function jobRepository(): TaskJobRepository
    {
        // A single read also names the presets the run was launched with.
        $this->db->exec('CREATE TABLE IF NOT EXISTS task_presets (id INTEGER PRIMARY KEY, uid TEXT)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS job_preset_snapshots (job_id INTEGER, position INTEGER, preset_name TEXT, source_preset_id INTEGER)');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger), new TaskRegistry());
    }

    /**
     * A folder that arrives under a running scan's folders after its walk passed it is queued once
     * whether the folder watcher is on or off: the scan's change feed joins it to the scan the
     * watcher queued, the watcher joins it to the scan the feed queued, and with the watcher off the
     * feed's scan is the one waiting job.
     */
    public function testALateFolderTheFeedAndTheWatcherBothNameWaitsInOneScan(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (92, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/Late (2024)']) . "', 'watch')");
        self::assertSame(92, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies/Late (2024)'], TaskQueueRepository::RECENT_CHANGES_TRIGGER)), 'The feed joins the watcher\'s scan.');

        $this->db->exec('DELETE FROM jobs');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (93, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/Late (2024)']) . "', '" . TaskQueueRepository::RECENT_CHANGES_TRIGGER . "')");
        self::assertSame(93, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies/Late (2024)'])), 'The watcher joins the feed\'s scan.');

        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM jobs WHERE status = 'queued'"));
        self::assertSame(['/media/Movies/Late (2024)'], $this->jobTargetPaths(93));
    }

    public function testAbsorbIsANoOpWhenTheFolderIsAlreadyOnTheQueuedJob(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (91, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch')");

        $result = $this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies/One']);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(91, $result->getValue());
        $this->assertSame(
            json_encode(['/media/Movies/One']),
            $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 91'),
        );
    }

    /** A folder that differs only in case is another folder on Linux, so its change joins the queued scan. */
    public function testAbsorbAddsAFolderThatDiffersOnlyInCaseWhereTheHostTellsThemApart(): void
    {
        if (HostPlatform::current()->hasCaseInsensitiveNames()) {
            self::markTestSkipped('This host finds both names as one folder.');
        }
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (91, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch')");

        self::assertSame(91, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies/ONE'])));
        self::assertSame(['/media/Movies/One', '/media/Movies/ONE'], $this->jobTargetPaths(91));
    }

    /** A scan Get Recent Changes from Managers and Servers queued takes in the watcher's folders, as a queued watch scan does. */
    public function testAbsorbAddsFoldersToAQueuedRecentChangesScan(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (95, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'recent-changes')");

        self::assertSame(95, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/Two'])));
        $this->assertSame(['/media/Movies/One', '/media/Series/Two'], $this->jobTargetPaths(95));
    }

    /**
     * The ids each media server's change gave a folder join the queued scan with the folder, the
     * ids of a title it holds already added to that title's, so the scan fetches every title by
     * them. A join that brings none keeps the ids, and the watched files of a join beside them.
     */
    public function testAbsorbAddsTheIdsTheChangesGaveToTheQueuedScan(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, options_json)
            VALUES (95, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'recent-changes', '{\"scan_gates\":\"scan\"}')");

        self::assertSame(95, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies/One'], 'recent-changes', [], ['jellyfin_main' => ['/media/Movies/One' => ['a1']]])));
        self::assertSame(95, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/Two'], 'recent-changes', [], [
            'jellyfin_main' => ['/media/Movies/One' => ['a2', 'a1']],
            'emby_main'     => ['/media/Series/Two' => ['77']],
        ])));
        self::assertSame(95, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/Two'], watchedFiles: ['/media/Series/Two/b.mkv'])));

        $options = Json::decodeArrayOrEmpty(\App\Core\Utils\Cast::toString($this->db->querySingle('SELECT options_json FROM jobs WHERE id = 95')));
        self::assertSame([
            'jellyfin_main' => ['/media/Movies/One' => ['a1', 'a2']],
            'emby_main'     => ['/media/Series/Two' => ['77']],
        ], TaskJob::feedItemIdsOf($options));
        self::assertSame(['/media/Series/Two/b.mkv'], $options[TaskJob::WATCHED_FILES_OPTION] ?? null);
        self::assertSame('scan', $options['scan_gates'] ?? null);
        self::assertSame(['/media/Movies/One', '/media/Series/Two'], $this->jobTargetPaths(95));
    }

    /**
     * A running scan has read its media servers' change feeds before it reaches a queued scan's
     * folders, so it does not take in a scan that carries the ids a change gave its folders,
     * which then runs on its own and fetches the titles by them.
     */
    public function testARunningScanLeavesAQueuedScanThatCarriesFeedIds(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, origin, options_json, updated_at) VALUES
            (96, '" . $scan . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'recent-changes', 'recent-changes', '{\"scan_gates\":\"scan\",\"feed_item_ids\":[[\"jellyfin_main\",\"/media/Movies/One\",[\"a1\"]]]}', '2026-01-01 00:00:00'),
            (97, '" . $scan . "', 'queued', '" . json_encode(['/media/Movies/Two']) . "', 'recent-changes', 'recent-changes', '{\"scan_gates\":\"scan\"}', '2026-01-01 00:00:00')");

        $read = self::assertSucceeded($this->repo->findQueuedWatchScanPaths(['/media/Movies']));

        self::assertSame(['/media/Movies/Two'], $read['paths']);
    }

    public function testAbsorbIgnoresARunningWatchScan(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (92, '" . TaskKeys::scan('scan') . "', 'running', '" . json_encode(['/media/Movies/One']) . "', 'watch')");

        $result = $this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/Two']);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
        $this->assertSame(
            json_encode(['/media/Movies/One']),
            $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 92'),
        );
    }

    public function testAbsorbIgnoresAManualQueuedScan(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (93, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies']) . "', 'manual')");

        $result = $this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/Two']);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
    }

    public function testAbsorbParentPathDropsAChildAlreadyQueued(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (94, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch')");

        $result = $this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies']);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(94, $result->getValue());

        $this->assertSame(['/media/Movies'], $this->jobTargetPaths(94));
    }

    public function testAbsorbChildPathIsDroppedWhenTheParentIsAlreadyQueued(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (95, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies']) . "', 'watch')");

        $result = $this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies/One']);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(95, $result->getValue());
        $this->assertSame(
            json_encode(['/media/Movies']),
            $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 95'),
        );
    }

    public function testAbsorbPicksTheOldestQueuedWatchScan(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (96, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/A']) . "', 'watch')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (97, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/B']) . "', 'watch')");

        $result = $this->repo->absorbPathsIntoQueuedWatchScan(['/media/C']);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(96, $result->getValue());

        $this->assertSame(['/media/A', '/media/C'], $this->jobTargetPaths(96));
        $this->assertSame(['/media/B'], $this->jobTargetPaths(97));
    }

    /** The watcher's folders join a plain scan an import hook queued, as they join a watch scan. */
    public function testAbsorbAddsTheWatchersFoldersToAScanAnImportQueued(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, origin, writer_handover, options_json)
            VALUES (60, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Series/A/E01.mkv']) . "', 'sonarr', 'sonarr', 1, '{\"scan_gates\":\"scan\"}')");

        self::assertSame(60, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/B'])));

        $this->assertSame(['/media/Series/A/E01.mkv', '/media/Series/B'], $this->jobTargetPaths(60));
        $this->assertSame(0, $this->db->querySingle('SELECT writer_handover FROM jobs WHERE id = 60'), 'the watcher vouches for no file');
        $this->assertSame(1, $this->db->querySingle("SELECT launches FROM runtime.scan_joins WHERE job_id = 60 AND source = 'watch'"));
    }

    /** A Re-read MediaInfo shares the plain scan's task key and does other work, so the watcher's folders never join it. */
    public function testAbsorbLeavesAScanOfAnotherKindAlone(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, options_json)
            VALUES (61, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Series/A']) . "', 'auto', '{\"scan_gates\":\"force-mediainfo\"}')");

        self::assertSame(0, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/B'])));
        $this->assertSame(['/media/Series/A'], $this->jobTargetPaths(61));
    }

    /**
     * A running scan takes in a plain scan an import hook, the API, or a restore queued, as it
     * takes in a watch scan. A person's, a schedule's, another kind, and one whose delayed start
     * has not come run as themselves.
     */
    public function testARunningScanTakesInEveryAutomaticPlainScan(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, origin, schedule_id, options_json, not_before, updated_at) VALUES
            (70, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/A/E01.mkv']) . "', 'sonarr', 'sonarr', NULL, '{\"scan_gates\":\"scan\"}', NULL, '2026-01-01 00:00:00'),
            (71, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/B']) . "', 'external', 'external', NULL, '{}', NULL, '2026-01-01 00:00:00'),
            (72, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/C']) . "', 'auto', 'auto', NULL, '{\"scan_gates\":\"scan\"}', NULL, '2026-01-01 00:00:00'),
            (73, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/D']) . "', 'search-bar', 'search-bar', NULL, '{}', NULL, '2026-01-01 00:00:00'),
            (74, '" . $scan . "', 'queued', '" . json_encode(['/media/Series']) . "', 'schedule', 'schedule', 3, '{}', NULL, '2026-01-01 00:00:00'),
            (75, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/E']) . "', 'auto', 'auto', NULL, '{\"scan_gates\":\"force-mediainfo\"}', NULL, '2026-01-01 00:00:00'),
            (76, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/F']) . "', 'bazarr', 'bazarr', NULL, '{}', '2099-01-01 00:00:00', '2026-01-01 00:00:00')");

        $read = self::assertSucceeded($this->repo->findQueuedWatchScanPaths(['/media/Series']));
        $this->assertSame(['/media/Series/A/E01.mkv', '/media/Series/B', '/media/Series/C'], $read['paths']);

        $taken = self::assertSucceeded($this->repo->takeQueuedWatchScanPaths($read['paths'], $read['readAt'], 9));

        $this->assertSame([70, 71, 72], $taken['ended']);
        foreach ([73, 74, 75, 76] as $own) {
            $this->assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = ' . $own));
        }
    }

    // findQueuedWatchScanPaths() and takeQueuedWatchScanPaths(). A running scan reads the
    // queued watch folders in its scope, walks them, and only then takes the ones it walked

    /**
     * A watch scan whose folders all sit inside what the running scan walked ends completed,
     * its line naming the running job, and one with a folder outside keeps only that folder.
     */
    public function testARunningScanTakesTheQueuedWatchFoldersItWalked(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, updated_at) VALUES
            (80, '" . $scan . "', 'queued', '" . json_encode(['/media/Movies/One', '/media/Movies/Two']) . "', 'watch', '2026-01-01 00:00:00'),
            (81, '" . $scan . "', 'queued', '" . json_encode(['/media/Movies/Three', '/media/Music/Four']) . "', 'watch', '2026-01-01 00:00:00'),
            (82, '" . $scan . "', 'queued', '" . json_encode(['/media/Movies/Five']) . "', 'manual', '2026-01-01 00:00:00'),
            (83, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/Six']) . "', 'watch', '2026-01-01 00:00:00')");

        $read = $this->repo->findQueuedWatchScanPaths(['/media/Movies']);
        $this->assertTrue($read->isSuccess());
        $this->assertSame(['/media/Movies/One', '/media/Movies/Two', '/media/Movies/Three'], $read->getValue()['paths']);
        $this->assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 80'), 'the read changes no job');

        $result = $this->repo->takeQueuedWatchScanPaths($read->getValue()['paths'], $read->getValue()['readAt'], 7);

        $this->assertTrue($result->isSuccess());
        $taken = $result->getValue();
        $this->assertSame(['/media/Movies/One', '/media/Movies/Two', '/media/Movies/Three'], $taken['paths']);
        $this->assertSame([80], $taken['ended']);
        $this->assertSame([], $taken['changed']);
        $this->assertSame($scan, $taken['taskKey']);

        $this->assertSame('completed', $this->db->querySingle('SELECT status FROM jobs WHERE id = 80'));
        $this->assertSame(100, $this->db->querySingle('SELECT percent FROM jobs WHERE id = 80'));
        $this->assertSame(
            'Scanned by the library scan that was already running, #7.',
            $this->db->querySingle('SELECT latest_log_line FROM jobs WHERE id = 80'),
        );
        $this->assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 81'));
        $this->assertSame(['/media/Music/Four'], $this->jobTargetPaths(81));
        // A manual scan is what the user asked for, and a folder outside the scope is not taken.
        $this->assertSame(['/media/Movies/Five'], $this->jobTargetPaths(82));
        $this->assertSame(['/media/Series/Six'], $this->jobTargetPaths(83));
    }

    /** A scan of every library reads every folder, and a watch scan of every library stays. */
    public function testAScanOfEveryLibraryReadsEveryFolderButNotAWholeLibraryWatchScan(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, updated_at) VALUES
            (84, '" . $scan . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch', '2026-01-01 00:00:00'),
            (85, '" . $scan . "', 'queued', '[]', 'watch', '2026-01-01 00:00:00'),
            (86, '" . $scan . "', 'running', '" . json_encode(['/media/Series/Two']) . "', 'watch', '2026-01-01 00:00:00')");

        $read = self::assertSucceeded($this->repo->findQueuedWatchScanPaths([]));
        $this->assertSame(['/media/Movies/One'], $read['paths']);
        $result = $this->repo->takeQueuedWatchScanPaths(['/media/Movies/One'], $read['readAt'], 0);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([84], $result->getValue()['ended']);
        $this->assertSame(
            'Scanned by the library scan that was already running.',
            $this->db->querySingle('SELECT latest_log_line FROM jobs WHERE id = 84'),
        );
        $this->assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 85'));
        $this->assertSame('running', $this->db->querySingle('SELECT status FROM jobs WHERE id = 86'));
    }

    /**
     * A folder the running scan read and did not walk stays in its watch scan, which stays
     * queued to walk it. The take ended the job before the walk, so a share that did not
     * answer lost the change while the log said it waited.
     */
    public function testAFolderTheScanDidNotWalkStaysQueued(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, updated_at) VALUES
            (87, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/X', '/media/Series/Y']) . "', 'watch', '2026-01-01 00:00:00')");

        $read = self::assertSucceeded($this->repo->findQueuedWatchScanPaths([]));
        $taken = self::assertSucceeded($this->repo->takeQueuedWatchScanPaths(['/media/Series/Y'], $read['readAt'], 7));

        $this->assertSame(['/media/Series/Y'], $taken['paths']);
        $this->assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 87'));
        $this->assertSame(['/media/Series/X'], $this->jobTargetPaths(87));
    }

    /**
     * A watch scan queued while the running scan walks the folders it read shows once, as a
     * Library Scan of its own, because the take leaves it whole. The one read before the walk
     * shows as a line on the running scan until the take ends it.
     */
    public function testAWatchScanQueuedDuringTheWalkShowsOnlyAsItsOwnScan(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, updated_at) VALUES
            (7, '" . $scan . "', 'running', '" . json_encode(['/media/Movies']) . "', 'manual', '2026-01-01 00:00:00'),
            (90, '" . $scan . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch', '2026-01-01 00:00:00')");
        $logger = self::createStub(LoggerInterface::class);
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishJobQueued')->willReturn(Result::success());
        $handover = new QueuedWatchScanHandover($this->repo, $mercure, $logger, new ResultHandler($logger));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('progressStages')->willReturn(Result::successWithObject(new StageSnapshot([
            new Stage('mediainfo', 'MediaInfo', StageState::Active),
        ])));
        $reader = new RunningScanIntakeReader(new TaskRegistry(), $jobs, self::createStub(LibraryRepository::class), new ResultHandler($logger), $this->repo);

        $read = self::assertSucceeded($handover->foldersWithin(['/media/Movies'], 7));
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source) VALUES
            (91, '" . $scan . "', 'queued', '" . json_encode(['/media/Movies/Two']) . "', 'watch')");

        $during = $reader->read($this->activeJobs());
        self::assertTrue($during->takesIn(90), 'The watch scan read before the walk is taken in.');
        self::assertFalse($during->takesIn(91), 'The watch scan queued during the walk shows as its own scan.');
        self::assertSame('1 folder changed during the running scan', $during->lineForRunningJob(7));

        self::assertSame(1, self::assertSucceeded($handover->takeWalked($read, ['/media/Movies/One', '/media/Movies/Two'], 7)));
        $after = $reader->read($this->activeJobs());
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 91'));
        self::assertFalse($after->takesIn(91), 'The watch scan the take left stays its own scan.');
        self::assertSame('', $after->lineForRunningJob(7));
    }

    /** A recorded read is forgotten once its scan has finished. */
    public function testARecordedReadIsForgottenOnceItsScanFinishes(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (7, 'scan', 'running'), (8, 'scan', 'running')");

        self::assertTrue(self::assertSucceeded($this->repo->recordWatchIntakeRead(7, '2026-11-22 10:00:00')));
        self::assertSame('2026-11-22 10:00:00', self::assertSucceeded($this->repo->watchIntakeReadAt(7)));
        self::assertSame('', self::assertSucceeded($this->repo->watchIntakeReadAt(8)));
        self::assertFalse(self::assertSucceeded($this->repo->recordWatchIntakeRead(8, '')), 'A read without a time is not recorded.');

        $this->db->exec("UPDATE jobs SET status = 'completed', finished_at = '2026-11-22 11:00:00' WHERE id = 7");
        self::assertSucceeded($this->repo->recordWatchIntakeRead(8, '2026-11-22 12:00:00'));

        self::assertSame('', self::assertSucceeded($this->repo->watchIntakeReadAt(7)));
        self::assertSame('2026-11-22 12:00:00', self::assertSucceeded($this->repo->watchIntakeReadAt(8)));
    }

    /** @return list<TaskJob> */
    private function activeJobs(): array
    {
        $jobs = [];
        $rows = $this->db->query('SELECT ' . TaskJobRepository::JOB_COLUMNS . " FROM jobs WHERE status IN ('queued', 'running') ORDER BY id");
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $jobs[] = self::assertSucceeded(TaskJob::fromRow($row));
        }
        $rows->finalize();

        return $jobs;
    }

    /**
     * The watcher reporting a walked folder again after the read leaves the job whole. Its
     * second change may come after the walk passed the folder, and the job already named it,
     * so the merge used to write nothing and the take then removed the folder.
     */
    public function testAJobTheWatcherTouchedAfterTheReadKeepsEveryFolder(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, updated_at) VALUES
            (88, '" . $scan . "', 'queued', '" . json_encode(['/media/Series/X']) . "', 'watch', '2026-01-01 00:00:00')");

        $read = self::assertSucceeded($this->repo->findQueuedWatchScanPaths([]));
        $this->assertSame(88, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(['/media/Series/X'])));
        $taken = self::assertSucceeded($this->repo->takeQueuedWatchScanPaths(['/media/Series/X'], $read['readAt'], 7));

        $this->assertSame([], $taken['paths']);
        $this->assertSame([88], $taken['changed']);
        $this->assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 88'));
        $this->assertSame(['/media/Series/X'], $this->jobTargetPaths(88));
    }

    // round 2: claim / normalization edges still unheld after the first pass

    // Everything below was written against a specific surviving mutant. The theme is
    // the same one the first pass found: the happy path was asserted and the refusal
    // was not, so the WHERE clauses and guards that make this a per-file MUTEX could
    // each be edited away with the whole suite green.

    /**
     * The identity guard is `no job OR (no file id AND no path)`. Each half was unheld:
     * read the id boundary as `<= 1` and file id 1 stops being claimable; read it as
     * `>= 1` and every id-only claim takes the shortcut; read the OR as an AND (or drop
     * the early return) and a job-less claim runs the transaction anyway. All three
     * wave a file past the mutex.
     */
    public function testTryClaimHoldsBothHalvesOfTheIdentityGuard(): void
    {
        // media_file_id 1 is a real file id, and a path is not required beside one.
        $this->listFiles([1, 1, '', 'queued']);
        $lowestId = $this->repo->tryClaimFileForProcessing(1, 1, '');
        $this->assertTrue($lowestId->isSuccess());
        $this->assertTrue($lowestId->getValue());
        $this->assertSame(
            'processing',
            $this->fileStatus(1, 1),
            'file id 1 must claim — the guard is `< 1`, not `<= 1`',
        );

        // An id alone is identity enough; a null path is not a missing identity.
        $this->listFiles([1, 5, '', 'queued']);
        $noPath = $this->repo->tryClaimFileForProcessing(1, 5, null);
        $this->assertTrue($noPath->isSuccess());
        $this->assertSame(
            'processing',
            $this->fileStatus(1, 5),
            'an id-only claim must run, not take the no-identity shortcut',
        );

        // No job context skips outright even when the file identity is perfectly good.
        // Job 1 now holds file 5, so anything that lets this reach the conflict scan
        // comes back refused instead of skipped.
        $noJob = $this->repo->tryClaimFileForProcessing(0, 5, '/media/5.mkv');
        $this->assertTrue($noJob->isSuccess());
        $this->assertTrue($noJob->getValue());
        $this->assertSame('File claim skipped (no job/identity).', $noJob->getMessage());
    }

    /**
     * The sibling of the recorded-pid-0 case: `worker_pid` is NULL until the worker
     * writes it, and only the `?? 0` coalesce turns that into the "live" answer. Read
     * the null as any other pid and it is asked for liveness, comes back dead, and the
     * file is handed to a second worker mid-spawn.
     */
    public function testTryClaimTreatsAHolderWhoseWorkerPidIsNullAsALiveConflict(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (100, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', NULL)");
        $this->listFiles([100, 1000, '', 'processing']);
        $this->listFiles([1, 1000, '', 'queued']);

        $result = $this->repo->tryClaimFileForProcessing(1, 1000, '/media/1000.mkv');
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue(), 'a holder with no pid written yet still holds the file');
        $this->assertSame(
            'queued',
            $this->fileStatus(1, 1000),
        );
    }

    /**
     * An unresolved file (media_file_id 0) is released by PATH. The branch is chosen on
     * `$mediaFileId > 0`; as `>= 0` every path-only release runs the id query instead,
     * whose own `media_file_id > 0` literal then matches nothing. The claim is never
     * given back and the file stays reserved for the rest of the job.
     */
    public function testReleaseFileClaimRevertsAPathOnlyRow(): void
    {
        $path = '/media/unresolved/release.mkv';
        $this->listFiles([1, 0, "{$path}", 'processing']);

        $result = $this->repo->releaseFileClaim(1, 0, $path);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $result->getValue(), 'the path branch must be the one that runs');
        $this->assertSame(
            'queued',
            $this->fileStatus(1, 0, "{$path}"),
        );
    }

    /**
     * Both booleans default to false and every caller that relies on the defaults asks
     * the broad question: is anything queued OR running anywhere at or under this path.
     * Flip either default and the gate quietly stops seeing whole classes of conflict.
     */
    public function testActivePathCheckDefaultsToQueuedJobsAndContainment(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (101, '" . TaskKeys::of(ConvertToMkv::class) . "', 'queued', '" . json_encode(['/media/dir']) . "')");

        // runningOnly defaults to false. A job still waiting in the queue is active.
        $queued = $this->repo->hasActiveJobForPath('/media/dir');
        $this->assertTrue($queued->isSuccess());
        $this->assertTrue($queued->getValue());

        // exactPathMatch defaults to false. A file inside that directory conflicts.
        $contained = $this->repo->hasActiveJobForPath('/media/dir/inside.mkv');
        $this->assertTrue($contained->isSuccess());
        $this->assertTrue($contained->getValue());
    }

    /** A padded task id resolves to the same task. The filter is trimmed before binding. */
    public function testActivePathCheckTrimsTheTaskKeyFilter(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (102, '" . TaskKeys::of(ConvertToMkv::class) . "', 'running', '" . json_encode(['/media/trimmed.mkv']) . "')");

        $result = $this->repo->hasActiveJobForPath('/media/trimmed.mkv', ['  ' . TaskKeys::of(ConvertToMkv::class) . '  ']);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    /**
     * Every excluded id needs its own placeholder. Collapse the generated names to one
     * and only the last id is really bound, so a caller excluding itself and a sibling
     * silently stops excluding itself. The case the parameter exists for.
     */
    public function testActivePathCheckExcludesEveryJobIdItWasGiven(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (103, '" . TaskKeys::of(ConvertToMkv::class) . "', 'running', '" . json_encode(['/media/two.mkv']) . "')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (104, '" . TaskKeys::of(ConvertToMkv::class) . "', 'running', '" . json_encode(['/media/two.mkv']) . "')");

        $both = $this->repo->hasActiveJobForPath('/media/two.mkv', null, [103, 104]);
        $this->assertTrue($both->isSuccess());
        $this->assertFalse($both->getValue(), 'excluding both holders leaves the file free');

        $one = $this->repo->hasActiveJobForPath('/media/two.mkv', null, [103]);
        $this->assertTrue($one->isSuccess());
        $this->assertTrue($one->getValue(), 'excluding one holder must not hide the other');
    }

    /**
     * The stored candidate path is normalized on its own side of the comparison, not
     * just the needle: target paths are typed by users, posted by the API and read back
     * from rows, so padding and a trailing slash both reach here. Drop either `trim()`
     * or either `rtrim()` and two spellings of one directory stop conflicting.
     */
    public function testActivePathCheckNormalizesTheStoredTargetPath(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (105, '" . TaskKeys::of(ConvertToMkv::class) . "', 'running', '" . json_encode(['  /media/dir/  ']) . "')");

        $exact = $this->repo->hasActiveJobForPath('/media/dir/', [TaskKeys::of(ConvertToMkv::class)], null, false, true);
        $this->assertTrue($exact->isSuccess());
        $this->assertTrue($exact->getValue(), 'exact match normalizes both sides');

        // Overlap mode: the stored directory still contains a file below it.
        $contained = $this->repo->hasActiveJobForPath('/media/dir/file.mkv', [TaskKeys::of(ConvertToMkv::class)]);
        $this->assertTrue($contained->isSuccess());
        $this->assertTrue($contained->getValue());

        // ...and a needle carrying a trailing slash still contains what is under it.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (106, '" . TaskKeys::of(ConvertToMp4::class) . "', 'running', '" . json_encode(['/media/other/sub']) . "')");
        $trailing = $this->repo->hasActiveJobForPath('/media/other/', [TaskKeys::of(ConvertToMp4::class)]);
        $this->assertTrue($trailing->isSuccess());
        $this->assertTrue($trailing->getValue());
    }

    /**
     * An empty needle overlaps nothing. The guard is `needle === '' || candidate === ''`;
     * as an AND, an empty path falls through to the prefix test, where `'/'` is a prefix
     * of every candidate. So a blank path would report every running job as a conflict
     * and block the whole queue.
     */
    public function testActivePathCheckTreatsAnEmptyNeedleAsNoMatch(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (107, '" . TaskKeys::of(ConvertToMkv::class) . "', 'running', '" . json_encode(['/media/anything.mkv']) . "')");

        $result = $this->repo->hasActiveJobForPath('   ');
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    /**
     * Same shared-placeholder bug on the webhook-storm dedup: the queued job matches the
     * first key of the list, which only survives if each key is bound under its own name.
     */
    public function testFindQueuedJobForPathBindsEveryTaskKeySeparately(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (108, '" . TaskKeys::of(ConvertToMkv::class) . "', 'queued', '" . json_encode(['/media/first.mkv']) . "')");

        $result = $this->repo->findQueuedJobForPath('/media/first.mkv', ['  ' . TaskKeys::of(ConvertToMkv::class) . '  ', TaskKeys::of(ConvertToMp4::class)], [], []);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(108, $result->getValue());
    }

    /**
     * The duplicate scan rejects a candidate for three separate reasons and must carry
     * on to the next one each time. Turn any of those `continue`s into a `break` and the
     * first decoy ends the scan, so pressing "Scan Libraries" behind a plan-carrying job
     * stacks a second identical scan. The pile-up this check exists to stop.
     */
    public function testFindQueuedDuplicateJobKeepsLookingPastEveryKindOfNonMatch(): void
    {
        $paths = json_encode(['/media/Movies']);
        $options = json_encode(['force_mediainfo' => true]);

        // Three decoys, one per rejection reason, all ordered ahead of the real one.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json, plan_json)
            VALUES (109, '" . TaskKeys::scan('scan') . "', 'queued', '{$paths}', '{$options}', '{\"files\":[]}')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (110, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Other']) . "', '{$options}')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (111, '" . TaskKeys::scan('scan') . "', 'queued', '{$paths}', '" . json_encode(['force_mediainfo' => false]) . "')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (112, '" . TaskKeys::scan('scan') . "', 'queued', '{$paths}', '{$options}')");

        // The task key is trimmed before it is bound, too.
        $result = $this->repo->findQueuedDuplicateJob('  ' . TaskKeys::scan('scan') . '  ', ['/media/Movies'], ['force_mediainfo' => true]);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(112, $result->getValue(), 'the scan must not stop at the first candidate it rejects');
    }

    /**
     * Dropping a child path leaves a hole in the kept list. Without the re-index the
     * column stores a JSON *object* (`{"1":"…"}`) instead of a list, and every reader
     * that decodes it as a list of paths gets a map instead.
     */
    public function testAbsorbLeavesTheTargetPathListAJsonArray(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (113, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch')");

        $result = $this->repo->absorbPathsIntoQueuedWatchScan(['/media/Movies']);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(113, $result->getValue());
        $this->assertSame(
            '["/media/Movies"]',
            $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 113'),
        );
    }

    /** Two ways of writing one path are one lock, without a question to the disk. */
    public function testClaimWithPathLocksNormalizesEverySpellingOntoOneLockRow(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (114, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");
        $first = $this->repo->claimQueuedJobWithPathLocks(114, getmypid() ?: 0, ['C:\media\N.mkv']);
        $this->assertTrue($first->isSuccess());
        $this->assertTrue($first->getValue());
        $this->assertSame(
            114,
            $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = 'C:/media/N.mkv'"),
            'the lock is planted under the normalized spelling',
        );

        // The same file spelled the other way is refused, not locked a second time.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (115, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");
        $second = $this->repo->claimQueuedJobWithPathLocks(115, getmypid() ?: 0, ['C:/media/N.mkv/']);
        $this->assertTrue($second->isSuccess());
        $this->assertFalse($second->getValue(), 'a second spelling of one file must not win a second lock');
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks'));
    }

    /** A blank entry in the target list is not a lockable file and gets no lock row. */
    public function testClaimWithPathLocksIgnoresBlankLockPaths(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (116, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        $result = $this->repo->claimQueuedJobWithPathLocks(116, getmypid() ?: 0, ['', '   ', '/media/real.mkv']);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks WHERE job_id = 116'));
        $this->assertSame('/media/real.mkv', $this->db->querySingle('SELECT path FROM job_path_locks WHERE job_id = 116'));
    }

    /**
     * The holder scan `continue`s past a free path to check the next one. As a `break`
     * it stops at the first free path, and a job whose SECOND target is held by a live
     * worker is claimed anyway. Two workers on one file.
     */
    public function testClaimWithPathLocksChecksEveryPathNotJustTheFirst(): void
    {
        $pid = getmypid() ?: 0;
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (117, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', {$pid})");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid)
            VALUES ('/media/held.mkv', 117, {$pid})");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (118, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        $result = $this->repo->claimQueuedJobWithPathLocks(118, $pid, ['/media/free.mkv', '/media/held.mkv']);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
        $this->assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 118'));
        $this->assertNull(
            $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/free.mkv'"),
            'a refused claim plants no partial lock',
        );
    }

    /**
     * Path-lock twin of the file-claim case above: a running holder whose `worker_pid`
     * is still NULL is live, not stale. The `$holderPid === 0` arm is the only thing
     * saying so, and it was unheld here even after the file-claim side got its test.
     */
    public function testClaimWithPathLocksTreatsAHolderWithNoRecordedPidAsLive(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (119, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', NULL)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid)
            VALUES ('/media/spawning.mkv', 119, 0)");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (120, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        $result = $this->repo->claimQueuedJobWithPathLocks(120, getmypid() ?: 0, ['/media/spawning.mkv']);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue(), 'a holder mid-spawn still holds the file');
        $this->assertSame(
            119,
            $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/spawning.mkv'"),
        );
    }

    /**
     * The pid written on the job row is what every later liveness check reads, and the
     * one on the lock row is what a human reads out of a wedged queue. Both binds could
     * be deleted with the suite green, and the `max(0, …)` floor that keeps a nonsense
     * pid out of the liveness check was equally unheld.
     */
    public function testClaimWithPathLocksRecordsTheWorkerPidOnBothRows(): void
    {
        $pid = getmypid() ?: 0;
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (121, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        $result = $this->repo->claimQueuedJobWithPathLocks(121, $pid, ['/media/pid.mkv']);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
        $this->assertSame($pid, $this->db->querySingle('SELECT worker_pid FROM jobs WHERE id = 121'));
        $this->assertSame($pid, $this->db->querySingle("SELECT worker_pid FROM job_path_locks WHERE path = '/media/pid.mkv'"));

        // A nonsense pid floors at 0. "not recorded". Rather than being stored as-is.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (122, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");
        $floored = $this->repo->claimQueuedJobWithPathLocks(122, -5, ['/media/floor.mkv']);
        $this->assertTrue($floored->isSuccess());
        $this->assertTrue($floored->getValue());
        $this->assertSame(0, $this->db->querySingle('SELECT worker_pid FROM jobs WHERE id = 122'));
    }

    /**
     * Both claims record the process that claims the run to start its worker, and a claim
     * returned to the queue forgets it, because the sweep of orphaned runs asks about the
     * launcher only while it still owes the run a worker.
     */
    public function testBothClaimsRecordTheLauncherAndARequeueForgetsIt(): void
    {
        $launcher = new ProcessIdentity(4242, 'mark-4242');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid) VALUES
            (123, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0),
            (124, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        self::assertTrue(self::assertSucceeded($this->repo->claimQueuedJobWithPathLocks(123, 0, ['/media/launch.mkv'], [], $launcher)));
        self::assertTrue(self::assertSucceeded($this->repo->claimQueuedJob(124, 0, [], $launcher)));

        foreach ([123, 124] as $id) {
            self::assertSame(4242, $this->db->querySingle('SELECT launcher_pid FROM jobs WHERE id = ' . $id));
            self::assertSame('mark-4242', $this->db->querySingle('SELECT launcher_start_mark FROM jobs WHERE id = ' . $id));
        }
        self::assertTrue(self::assertSucceeded($this->repo->requeueClaimedJob(123)));
        self::assertSame(0, $this->db->querySingle('SELECT launcher_pid FROM jobs WHERE id = 123'));
        self::assertSame('', $this->db->querySingle('SELECT launcher_start_mark FROM jobs WHERE id = 123'));
    }

    /**
     * A run goes back to the queue after its launcher stopped only while it still names that
     * launcher, so a run another launcher claimed since, or one whose worker started, stays.
     */
    public function testARunGoesBackToTheQueueOnlyForTheLauncherThatClaimedIt(): void
    {
        $stopped = new ProcessIdentity(4243, 'mark-4243');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid, launcher_pid, launcher_start_mark, deadline_clock) VALUES
            (125, 'x', 'starting', 0, 4243, 'mark-4243', 99),
            (126, 'x', 'starting', 0, 4243, 'another-mark', 99),
            (127, 'x', 'running', 0, 4243, 'mark-4243', 99)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/125.mkv', 125), ('/media/126.mkv', 126)");

        self::assertTrue(self::assertSucceeded($this->repo->requeueAfterStoppedLauncher(125, $stopped)));
        self::assertFalse(self::assertSucceeded($this->repo->requeueAfterStoppedLauncher(126, $stopped)));
        self::assertFalse(self::assertSucceeded($this->repo->requeueAfterStoppedLauncher(127, $stopped)));
        self::assertFalse(self::assertSucceeded($this->repo->requeueAfterStoppedLauncher(125, $stopped)));

        self::assertSame(['queued', 1, 0, null], $this->launchState(125));
        self::assertSame(['starting', 0, 4243, 99], $this->launchState(126));
        self::assertSame(['running', 0, 4243, 99], $this->launchState(127));
        self::assertNull($this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/125.mkv'"));
        self::assertSame(126, $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/126.mkv'"));
    }

    /** @return list<mixed> The run's status, retries, launcher pid, and stored clock. */
    private function launchState(int $id): array
    {
        $row = $this->db->querySingle('SELECT status, launch_retries, launcher_pid, deadline_clock FROM jobs WHERE id = ' . $id, true);
        self::assertIsArray($row);

        return array_values($row);
    }

    /**
     * Losing the row claim to another worker must plant nothing. The check is
     * `changes() === 0`; edit it and the loser plants locks for a job it does not own,
     * which the winner then cannot release. The file is wedged until a restart.
     */
    public function testClaimWithPathLocksPlantsNoLockWhenTheRowClaimIsLost(): void
    {
        $pid = getmypid() ?: 0;
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (123, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'starting', {$pid})");

        $result = $this->repo->claimQueuedJobWithPathLocks(123, $pid, ['/media/lost.mkv']);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
        $this->assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM job_path_locks WHERE path = '/media/lost.mkv'"));

        // A stale lock the claim would have reclaimed is left exactly as it was: the
        // whole transaction rolls back, reclaim delete included. Commit it instead and
        // the loser has quietly freed a path it never took responsibility for.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (125, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'completed', 2147480000)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid)
            VALUES ('/media/stale.mkv', 125, 2147480000)");

        $withStale = $this->repo->claimQueuedJobWithPathLocks(123, $pid, ['/media/stale.mkv']);
        $this->assertTrue($withStale->isSuccess());
        $this->assertFalse($withStale->getValue());
        $this->assertSame(
            125,
            $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/stale.mkv'"),
            'a rolled-back claim leaves the stale lock where it found it',
        );
    }

    /** @return iterable<string, array{HostPlatform, bool}> */
    public static function hostsAndWhetherTheyFold(): iterable
    {
        yield 'Windows' => [HostPlatform::Windows, true];
        yield 'macOS' => [HostPlatform::MacOs, true];
        yield 'Linux' => [HostPlatform::Linux, false];
    }

    /** A launch folds into a queued job only when both name the same file on the host. */
    #[DataProvider('hostsAndWhetherTheyFold')]
    public function testALaunchFoldsByCaseOnlyWhereTheHostDoes(HostPlatform $platform, bool $folds): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (126, '" . $taskKey . "', 'queued', '" . json_encode(['/media/Movies/AAB.srt']) . "', '{}')");
        $repo = ($this->onHost)($platform);

        $otherCase = $folds ? 126 : 0;
        self::assertSame($otherCase, self::assertSucceeded($repo->findQueuedDuplicateJob($taskKey, ['/media/Movies/AaB.srt'], [])));
        self::assertSame($otherCase, self::assertSucceeded($repo->findQueuedJobForPath('/media/Movies/AaB.srt', [$taskKey], [], [])));
        self::assertSame(126, self::assertSucceeded($repo->findQueuedDuplicateJob($taskKey, ['/media/Movies/AAB.srt'], [])));
        self::assertSame(126, self::assertSucceeded($repo->findQueuedJobForPath('/media/Movies/AAB.srt', [$taskKey], [], [])));
    }

    /**
     * One run listed a file by its path before a scan registered it, and another lists it by
     * the library's id. They are one file on every host, so neither claims it while the other works on it.
     *
     * @return iterable<string, array{HostPlatform, bool}>
     */
    public static function hostsAndWhichRunHoldsThePath(): iterable
    {
        foreach (['Windows' => HostPlatform::Windows, 'macOS' => HostPlatform::MacOs, 'Linux' => HostPlatform::Linux] as $name => $platform) {
            yield $name . ', the path held' => [$platform, true];
            yield $name . ', the id held' => [$platform, false];
        }
    }

    #[DataProvider('hostsAndWhichRunHoldsThePath')]
    public function testARunHoldingAFileByItsPathAndOneByItsIdAreOneFile(HostPlatform $platform, bool $pathHeld): void
    {
        $path = '/media/Movies/Arrived.mkv';
        $this->db->exec("INSERT INTO media_files (id, file_path, filename) VALUES (700, '" . $path . "', 'Arrived.mkv')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (2, '" . TaskKeys::of(ConvertVttToSrt::class) . "', 'running', " . getmypid() . ')');
        $repo = ($this->onHost)($platform);
        if ($pathHeld) {
            $this->listFiles([2, 0, $path, 'processing'], [1, 700, '', 'queued']);
            $claim = $repo->tryClaimFileForProcessing(1, 700, $path);
        } else {
            $this->listFiles([2, 700, '', 'processing'], [1, 0, $path, 'queued']);
            $claim = $repo->tryClaimFileForProcessing(1, 0, $path);
        }

        self::assertFalse(self::assertSucceeded($claim), 'two runs must not change one file at once');
    }

    /**
     * A burst of triggers can queue thousands of jobs, and a repeat of one file must still find
     * that file's job and the job running on it, wherever they sit in the queue.
     *
     * @return iterable<string, array{HostPlatform, string, string}>
     */
    public static function hostsAndASpellingOfTheBuriedFile(): iterable
    {
        yield 'Linux, the same name' => [HostPlatform::Linux, '/media/Show/Buried.srt', '/media/Show/Buried.srt'];
        yield 'Windows, another case' => [HostPlatform::Windows, 'C:/media/Show/Buried.srt', 'c:/MEDIA/show/buried.SRT'];
        yield 'Windows, a backslash stored' => [HostPlatform::Windows, 'C:\\media\\Show\\Buried.srt', 'C:/media/Show/Buried.srt'];
        yield 'macOS, another Unicode form' => [HostPlatform::MacOs, "/media/Pok\u{e9}mon/Buried.srt", "/media/Poke\u{301}mon/Buried.srt"];
        yield 'Linux, a closing slash stored' => [HostPlatform::Linux, '/media/Show/Buried/', '/media/Show/Buried'];
    }

    #[DataProvider('hostsAndASpellingOfTheBuriedFile')]
    public function testARepeatFindsItsFilesJobBehindAThousandOthers(HostPlatform $platform, string $stored, string $launched): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $insert = $this->db->prepare("INSERT INTO \"jobs\" (task_key, status, target_paths_json, options_json) VALUES (:task_key, :status, :paths, '{}')");
        self::assertNotFalse($insert);
        $this->db->exec('BEGIN');
        foreach (['queued' => 1_000, 'running' => 600] as $status => $count) {
            for ($i = 0; $i < $count; $i++) {
                $insert->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
                $insert->bindValue(':status', $status, SQLITE3_TEXT);
                $insert->bindValue(':paths', json_encode(['/media/Other/' . $status . $i . '.srt']), SQLITE3_TEXT);
                self::assertNotFalse($insert->execute());
            }
        }
        $this->db->exec('COMMIT');
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (5000, '" . $taskKey . "', 'queued', '" . json_encode([$stored]) . "', '{}')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (6000, '" . $taskKey . "', 'running', '" . json_encode([$stored]) . "', '{}')");
        $this->db->exec("UPDATE jobs SET id = id + 7000 WHERE status = 'running' AND id < 5000");
        $repo = ($this->onHost)($platform);

        self::assertSame(5000, self::assertSucceeded($repo->findQueuedJobForPath($launched, [$taskKey], [], [])));
        self::assertSame(5000, self::assertSucceeded($repo->findQueuedDuplicateJob($taskKey, [$launched], [])));
        self::assertTrue(self::assertSucceeded($repo->hasActiveJobForPath($launched, [$taskKey], [5000], true, true, true)));
        self::assertTrue(self::assertSucceeded($repo->hasActiveJobForPath($launched, [$taskKey], [5000], true, true)));
    }

    /**
     * The narrowed reads answer as the plain comparison of every queued job does, for odd
     * spellings of a few names on each host. The plain answer is the first job, in queue order,
     * one of whose paths the host's comparison calls the same file.
     */
    #[DataProvider('hostsAndWhetherTheyFold')]
    public function testTheNarrowedReadsAnswerAsComparingEveryJob(HostPlatform $platform, bool $folds): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $bases = ['/media/Show/a', '/media/Show/A', 'C:\\media\\Show\\a', '/media/Show/a/', '/media/Show/a ', ' /media/Show/a',
            "/media/Show/\u{e9}", "/media/Show/\u{c9}", "/media/Show/e\u{301}", "/media/Show/\u{212a}", '/media/Show/k', '/media/Show/K',
            "/media/Show/stra\u{df}e", '/media/Show/STRASSE', "/media/Show/a\t", '/media/Show/b'];
        mt_srand(20261125);
        $insert = $this->db->prepare("INSERT INTO \"jobs\" (task_key, status, target_paths_json, options_json) VALUES (:task_key, :status, :paths, '{}')");
        self::assertNotFalse($insert);
        $jobs = [];
        for ($i = 0; $i < 120; $i++) {
            $paths = [];
            foreach ((array) array_rand($bases, mt_rand(1, 2)) as $pick) {
                $paths[] = $bases[(int) $pick];
            }
            $status = mt_rand(0, 3) === 0 ? 'running' : 'queued';
            $insert->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
            $insert->bindValue(':status', $status, SQLITE3_TEXT);
            $insert->bindValue(':paths', json_encode($paths), SQLITE3_TEXT);
            self::assertNotFalse($insert->execute());
            $jobs[] = ['id' => $this->db->lastInsertRowID(), 'status' => $status, 'paths' => $paths];
        }
        $sameFile = new SameFileOnDisk(null, $platform);
        $repo = ($this->onHost)($platform);
        $waitKey = new \ReflectionMethod(\App\Tasks\Jobs\PathHolds::class, 'waitKey');

        foreach ($bases as $wanted) {
            $plainForPath = 0;
            $plainActive = false;
            $plainWaits = false;
            foreach ($jobs as $job) {
                foreach ($job['paths'] as $held) {
                    $one = $sameFile->isOne($wanted, $held);
                    if ($one && $job['status'] === 'queued' && $plainForPath === 0) {
                        $plainForPath = $job['id'];
                    }
                    $plainActive = $plainActive || $one;
                    $plainWaits = $plainWaits || $waitKey->invoke(null, $wanted) === $waitKey->invoke(null, $held);
                }
            }
            if (trim($wanted) === '') {
                continue;
            }

            self::assertSame($plainForPath, self::assertSucceeded($repo->findQueuedJobForPath($wanted, [$taskKey], [], [])), $wanted);
            self::assertSame($plainActive, self::assertSucceeded($repo->hasActiveJobForPath($wanted, [$taskKey], null, false, true, true)), $wanted);
            self::assertSame($plainWaits, self::assertSucceeded($repo->hasActiveJobForPath($wanted, [$taskKey], null, false, true)), $wanted);
        }
        self::assertTrue($folds || $platform === HostPlatform::Linux);
    }

    /** A name may end with a space, so a path that differs by one names another file. */
    public function testALaunchForANameEndingWithASpaceIsItsOwn(): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (127, '" . $taskKey . "', 'queued', '" . json_encode(['/media/Movies/A.srt']) . "', '{}')");

        self::assertSame(0, self::assertSucceeded($this->repo->findQueuedDuplicateJob($taskKey, ['/media/Movies/A.srt '], [])));
        self::assertSame(0, self::assertSucceeded($this->repo->findQueuedJobForPath('/media/Movies/A.srt ', [$taskKey], [], [])));
    }

    /** @return iterable<string, array{string, string}> */
    public static function foldersAndTheirFiles(): iterable
    {
        yield 'a launch for the file beside a queued folder' => ['/media/Show', '/media/Show/new.mkv'];
        yield 'a launch for the folder beside a queued file' => ['/media/Show/new.mkv', '/media/Show'];
    }

    /** A job on a folder may leave a file out and a job on a file leaves the rest, so neither answers the other. */
    #[DataProvider('foldersAndTheirFiles')]
    public function testAFolderAndAFileInItAreNeverOneLaunch(string $queued, string $launched): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json)
            VALUES (128, '" . $taskKey . "', 'queued', '" . json_encode([$queued]) . "', '{}')");

        self::assertSame(0, self::assertSucceeded($this->repo->findQueuedJobForPath($launched, [$taskKey], [], [])));
    }

    /** A caller that waits is answered without case on every host, and one that gives the file up as the host compares. */
    #[DataProvider('hostsAndWhetherTheyFold')]
    public function testTheActivePathCheckFoldsOnEveryHostUnlessAskedForTheFileOnDisk(HostPlatform $platform, bool $folds): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json)
            VALUES (129, '" . $taskKey . "', 'running', '" . json_encode(['/media/Movies/AAB.srt']) . "')");
        $repo = ($this->onHost)($platform);

        self::assertTrue(self::assertSucceeded($repo->hasActiveJobForPath('/media/Movies/AaB.srt', [$taskKey], null, true, true)));
        self::assertTrue(self::assertSucceeded($repo->hasActiveJobForPath('/media/Movies/AaB.srt', [$taskKey], null, true)));
        self::assertSame($folds, self::assertSucceeded($repo->hasActiveJobForPath('/media/Movies/AaB.srt', [$taskKey], null, true, true, true)));
        self::assertSame($folds, self::assertSucceeded($repo->hasActiveJobForPath('/media/Movies/AaB.srt', [$taskKey], null, true, onDisk: true)));
        self::assertTrue(self::assertSucceeded($repo->hasActiveJobForPath('/media/Movies/AAB.srt', [$taskKey], null, true, onDisk: true)));
        self::assertTrue(self::assertSucceeded($repo->hasActiveJobForPath('/media/Movies', [$taskKey], null, true, onDisk: true)));
        self::assertFalse(self::assertSucceeded($repo->hasActiveJobForPath('/media/Movies', [$taskKey], null, true, true, true)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function spellingsOfOneFile(): iterable
    {
        yield 'a letter outside ASCII in another case' => ['/media/Séries/É.mkv', '/media/séries/é.mkv'];
        yield 'a letter of two characters' => ["/media/Pok\u{e9}mon.mkv", "/media/Poke\u{301}mon.mkv"];
        yield 'another separator' => ['C:/media/Show/a.mkv', 'C:\\media\\Show\\a.mkv'];
        yield 'a closing slash' => ['/media/Show', '/media/Show/'];
    }

    /** A launch waits for a running job on the same file however either of them spells it. */
    #[DataProvider('spellingsOfOneFile')]
    public function testALaunchWaitsForTheSameFileUnderAnotherSpelling(string $running, string $launched): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->insertRunningJobOn(130, $running);

        self::assertTrue(self::assertSucceeded($this->repo->hasActiveJobForPath($launched, [$taskKey], null, true, true)));
        self::assertTrue(self::assertSucceeded($this->repo->hasActiveJobForPath($launched . '/inside', [$taskKey], null, true)));
        self::assertFalse(self::assertSucceeded($this->repo->hasActiveJobForPath($launched . '/inside', [$taskKey], null, true, true)));
        self::assertFalse(self::assertSucceeded($this->repo->hasActiveJobForPath('/media/Other', [$taskKey], null, true)));
    }

    /** A file whose name ends in a space is the running job's own file, and one without the space is not. */
    public function testTheFileOnDiskKeepsTheSpaceItsNameEndsIn(): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->insertRunningJobOn(131, '/media/Movies/Show ');

        self::assertTrue(self::assertSucceeded($this->repo->hasActiveJobForPath('/media/Movies/Show ', [$taskKey], null, true, onDisk: true)));
        self::assertFalse(self::assertSucceeded($this->repo->hasActiveJobForPath('/media/Movies/Show', [$taskKey], null, true, onDisk: true)));
    }

    private function insertRunningJobOn(int $id, string $path): void
    {
        $statement = $this->db->prepare("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json) VALUES (:id, :task_key, 'running', :paths)");
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':task_key', TaskKeys::of(CleanSubtitleFiles::class), SQLITE3_TEXT);
        $statement->bindValue(':paths', json_encode([$path]), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    /** @return iterable<string, array{HostPlatform, string, string, bool}> */
    public static function spellingsAndTheHostsThatReadThemAsOneFile(): iterable
    {
        yield 'case on Windows' => [HostPlatform::Windows, 'C:/media/Série.mkv', 'C:/Media/SÉRIE.mkv', true];
        yield 'case on Linux' => [HostPlatform::Linux, '/media/Série.mkv', '/media/SÉRIE.mkv', false];
        yield 'the Unicode form on macOS' => [HostPlatform::MacOs, "/media/Pok\u{e9}mon.mkv", "/media/Poke\u{301}mon.mkv", true];
        yield 'the Unicode form on Linux' => [HostPlatform::Linux, "/media/Pok\u{e9}mon.mkv", "/media/Poke\u{301}mon.mkv", false];
    }

    /** Two jobs on one file never both start, however each spells it, and two files are two locks. */
    #[DataProvider('spellingsAndTheHostsThatReadThemAsOneFile')]
    public function testOneFileIsOneLockUnderEverySpelling(HostPlatform $platform, string $first, string $second, bool $isOneFile): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (132, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0), (133, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");
        $repo = ($this->onHost)($platform);

        self::assertTrue(self::assertSucceeded($repo->claimQueuedJobWithPathLocks(132, getmypid() ?: 0, [$first])));
        self::assertSame(!$isOneFile, self::assertSucceeded($repo->claimQueuedJobWithPathLocks(133, getmypid() ?: 0, [$second])));
    }

    /**
     * A job put back in the queue must not keep its files reserved: the spawn failed,
     * nothing is going to release them, and the next drain finds the path held by a job
     * that is only queued. The release call could be deleted with the suite green.
     */
    public function testRequeueClaimedJobReleasesItsPathLocks(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid)
            VALUES (124, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");
        $claim = $this->repo->claimQueuedJobWithPathLocks(124, getmypid() ?: 0, ['/media/requeue.mkv']);
        $this->assertTrue($claim->isSuccess());
        $this->assertTrue($claim->getValue());

        $requeued = $this->repo->requeueClaimedJob(124);
        $this->assertTrue($requeued->isSuccess());
        $this->assertTrue($requeued->getValue(), 'the reported outcome is the requeue, not the lock delete');
        $this->assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 124'));
        $this->assertNull(
            $this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/requeue.mkv'"),
            'a job back in the queue must not keep the file reserved',
        );
    }


    // Helpers


    /**
     * Lists files the way a run does, from `[job, media_file_id, path, status word]` rows. A
     * file with no media_files id, or with a result, keeps a job_files row holding the path
     * and the word.
     *
     * @param array{int, int, string, string} ...$files
     */
    private function listFiles(array ...$files): void
    {
        foreach ($files as [$jobId, $mediaFileId, $path, $status]) {
            $state = JobFileState::fromResult($status, null, null);
            $jobFileId = null;
            if ($mediaFileId === 0 || $state->isResolved()) {
                $detail = $this->db->prepare('INSERT INTO "runtime"."job_files" (job_id, media_file_id, file_path, status) VALUES (:job, :media, :path, :status)');
                self::assertNotFalse($detail);
                $detail->bindValue(':job', $jobId, SQLITE3_INTEGER);
                $detail->bindValue(':media', $mediaFileId, SQLITE3_INTEGER);
                $detail->bindValue(':path', $path === '' ? null : $path, $path === '' ? SQLITE3_NULL : SQLITE3_TEXT);
                $detail->bindValue(':status', $status, SQLITE3_TEXT);
                self::assertNotFalse($detail->execute());
                $jobFileId = $this->db->lastInsertRowID();
            }
            $listed = $this->db->prepare('INSERT INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, state, job_file_id)
                VALUES (:job, (SELECT COALESCE(MAX(seq), 0) + 1 FROM "runtime"."job_listed_files" WHERE job_id = :job), :media, :state, :detail)');
            self::assertNotFalse($listed);
            $listed->bindValue(':job', $jobId, SQLITE3_INTEGER);
            $listed->bindValue(':media', $mediaFileId, SQLITE3_INTEGER);
            $listed->bindValue(':state', $state->value, SQLITE3_INTEGER);
            $listed->bindValue(':detail', $jobFileId, $jobFileId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            self::assertNotFalse($listed->execute());
        }
    }

    /** A listed file's status word: queued or processing from the list, and its result word once it has one. */
    private function fileStatus(int $jobId, int $mediaFileId, string $path = ''): ?string
    {
        $stmt = $this->db->prepare($mediaFileId > 0
            ? 'SELECT l.state, jf.status FROM "runtime"."job_listed_files" l LEFT JOIN "runtime"."job_files" jf ON jf.id = l.job_file_id
               WHERE l.job_id = :job AND l.media_file_id = :media'
            : 'SELECT l.state, jf.status FROM "runtime"."job_files" jf JOIN "runtime"."job_listed_files" l ON l.job_file_id = jf.id
               WHERE jf.job_id = :job AND jf.file_path = :path', );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':job', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':media', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        if ($row === false) {
            return null;
        }

        return match ($row['state']) {
            0 => 'queued',
            1 => 'processing',
            default => is_string($row['status']) ? $row['status'] : null,
        };
    }

    /** @return list<string> */
    private function jobTargetPaths(int $id): array
    {
        $raw = $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = ' . $id);
        $this->assertIsString($raw);
        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded);
        $paths = [];
        foreach ($decoded as $path) {
            $this->assertIsString($path);
            $paths[] = $path;
        }

        return $paths;
    }

    // not_before(). The wait a directory webhook puts on its job.

    /** Insert a queued job, optionally holding it back until an offset from now. */
    private function insertQueuedJob(int $id, string $taskKey, ?int $notBeforeOffsetSeconds = null, string $queuedAtSql = 'CURRENT_TIMESTAMP'): void
    {
        $notBefore = $notBeforeOffsetSeconds === null
            ? 'NULL'
            : "datetime('now', '" . ($notBeforeOffsetSeconds >= 0 ? '+' : '') . $notBeforeOffsetSeconds . " seconds')";
        $this->db->exec(sprintf(
            "INSERT INTO \"jobs\" (id, task_key, status, not_before, queued_at) VALUES (%d, '%s', 'queued', %s, %s)",
            $id,
            $taskKey,
            $notBefore,
            $queuedAtSql,
        ));
    }

    /** @return list<int> the ids the drain would see */
    private function drainableIds(string $taskKey): array
    {
        $result = $this->repo->listQueuedJobsByTaskKeys([$taskKey]);
        $this->assertTrue($result->isSuccess());

        $ids = [];
        foreach ($result->getValue() as $job) {
            $this->assertInstanceOf(TaskJob::class, $job);
            $ids[] = $job->id;
        }

        return $ids;
    }

    private function storedNotBefore(int $jobId): ?string
    {
        $value = $this->db->querySingle('SELECT not_before FROM "jobs" WHERE id = ' . $jobId);

        return is_string($value) ? $value : null;
    }

    /** An instant this SQLite computes, so the test and the UPDATE read one clock. */
    private function inSeconds(int $seconds): string
    {
        $value = $this->db->querySingle("SELECT datetime('now', '" . ($seconds >= 0 ? '+' : '') . $seconds . " seconds')");
        $this->assertIsString($value);

        return $value;
    }

    public function testAJobWaitingForItsFilesToSettleIsInvisibleToTheDrain(): void
    {
        $this->insertQueuedJob(60, TaskKeys::of(CleanSubtitleFiles::class), 300);

        $this->assertSame([], $this->drainableIds(TaskKeys::of(CleanSubtitleFiles::class)));
    }

    public function testTheSameJobIsDrainableOnceItsInstantHasPassed(): void
    {
        $this->insertQueuedJob(61, TaskKeys::of(CleanSubtitleFiles::class), -1);

        $this->assertSame([61], $this->drainableIds(TaskKeys::of(CleanSubtitleFiles::class)));
    }

    /**
     * A wait set while the clock ran a year ahead lies farther away than any launch waits, so
     * a clock set right starts the job rather than holding it for a year.
     */
    public function testAWaitFartherAwayThanAnyLaunchWaitsIsOver(): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->insertQueuedJob(68, $taskKey, 365 * 86_400);
        $this->insertQueuedJob(69, $taskKey, \App\Config\SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS - 60);
        $this->db->exec("UPDATE \"jobs\" SET target_paths_json = '" . json_encode(['/media/Movies/Ahead']) . "' WHERE id = 68");

        $this->assertSame([68], $this->drainableIds($taskKey));
        $this->assertTrue(self::assertSucceeded($this->repo->claimQueuedJobWithPathLocks(68, 4323, ['/media/Movies/Ahead'])));
        $this->assertFalse(self::assertSucceeded($this->repo->claimQueuedJob(69, 4324)));
    }

    public function testAnOrdinaryQueuedJobIsUnaffected(): void
    {
        $this->insertQueuedJob(62, TaskKeys::of(CleanSubtitleFiles::class));

        $this->assertSame([62], $this->drainableIds(TaskKeys::of(CleanSubtitleFiles::class)));
    }

    /**
     * The listing and the claim are two statements, and a repeated notification may
     * defer the job between them, so the claim carries the same predicate.
     */
    public function testAWaitingJobCannotBeClaimedEvenWhenItIsNamedDirectly(): void
    {
        $this->insertQueuedJob(63, TaskKeys::of(CleanSubtitleFiles::class), 300);

        $claim = $this->repo->claimQueuedJob(63, 4321);
        $this->assertTrue($claim->isSuccess());
        $this->assertFalse($claim->getValue());
        $this->assertSame('queued', $this->db->querySingle('SELECT status FROM "jobs" WHERE id = 63'));
    }

    public function testAWaitingJobCannotBeClaimedWithPathLocksEither(): void
    {
        $this->insertQueuedJob(64, TaskKeys::of(CleanSubtitleFiles::class), 300);
        $this->db->exec("UPDATE \"jobs\" SET target_paths_json = '" . json_encode(['/media/Movies/Mother']) . "' WHERE id = 64");

        $claim = $this->repo->claimQueuedJobWithPathLocks(64, 4322, ['/media/Movies/Mother']);
        $this->assertTrue($claim->isSuccess());
        $this->assertFalse($claim->getValue());
        $this->assertNull($this->db->querySingle("SELECT job_id FROM job_path_locks WHERE path = '/media/Movies/Mother'"));
    }

    public function testARepeatedNotificationPushesTheWaitOut(): void
    {
        $this->insertQueuedJob(65, TaskKeys::of(CleanSubtitleFiles::class), 60);
        $before = $this->storedNotBefore(65);

        $extended = $this->repo->deferQueuedJob(65, $this->inSeconds(135), 540);

        $this->assertTrue($extended->isSuccess());
        $this->assertSame(QueuedJobDeferral::Moved, $extended->getValue());
        $this->assertNotNull($before);
        $this->assertGreaterThan($before, (string) $this->storedNotBefore(65));
    }

    /**
     * 519 19: a run that waits in the queue to look again is woken sooner when work falls due
     * before its wait ends, and its row says the new time. A run that would look sooner anyway,
     * one of another task, one that never asked to wait, and one a person stopped stay as they are.
     */
    public function testAWaitingRunIsWokenSoonerOnlyWhereItWouldLookLater(): void
    {
        $key = TaskKeys::of(FinishMediaServerReadsSystemTask::class);
        $this->insertQueuedJob(70, $key, 600);
        $this->insertQueuedJob(71, $key, 30);
        $this->insertQueuedJob(72, TaskKeys::of(CleanSubtitleFiles::class), 600);
        $this->insertQueuedJob(73, $key);
        $this->insertQueuedJob(74, $key, 600);
        $this->db->exec("UPDATE \"jobs\" SET cancel_requested_at = CURRENT_TIMESTAMP WHERE id = 74");
        $before = array_map($this->storedNotBefore(...), [71, 72, 73, 74]);

        $woken = $this->repo->wakeWaitingRuns($key, $this->inSeconds(60), 'This run looks again at 12:35 AM.');

        $this->assertTrue($woken->isSuccess());
        $this->assertSame([70], $woken->getValue(), 'The run it woke is named, so its caller announces it.');
        $this->assertSame($this->inSeconds(60), $this->storedNotBefore(70));
        $this->assertSame('This run looks again at 12:35 AM.', $this->db->querySingle('SELECT latest_log_line FROM "jobs" WHERE id = 70'));
        $this->assertSame($before, array_map($this->storedNotBefore(...), [71, 72, 73, 74]));
    }

    /** The wait only ever moves forward, so a late repeat cannot pull a job earlier. */
    public function testAnEarlierInstantLeavesTheWaitWhereItIs(): void
    {
        $this->insertQueuedJob(66, TaskKeys::of(CleanSubtitleFiles::class), 300);
        $before = $this->storedNotBefore(66);

        $this->assertSame(QueuedJobDeferral::Kept, $this->repo->deferQueuedJob(66, $this->inSeconds(10), 540)->getValue());

        $this->assertSame($before, $this->storedNotBefore(66));
    }

    /** A steady stream of notifications must not postpone the run for ever. */
    public function testTheWaitNeverReachesPastTheCapFromWhenTheJobWasQueued(): void
    {
        // The queued time is whichever second the insert fell in.
        $earliest = $this->inSeconds(30);
        $this->insertQueuedJob(67, TaskKeys::of(CleanSubtitleFiles::class), 60);
        $latest = $this->inSeconds(30);

        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($this->repo->deferQueuedJob(67, $this->inSeconds(135), 30)->getValue()->joins());
        }

        $stored = $this->storedNotBefore(67);
        $this->assertIsString($stored);
        $this->assertGreaterThanOrEqual($earliest, $stored);
        $this->assertLessThanOrEqual($latest, $stored);
    }

    /**
     * A queued job nobody delayed belongs to another caller, so it is left alone and the
     * delayed launch queues its own job instead of collapsing into one that starts now.
     */
    public function testAJobWithNoWaitIsNotGivenOne(): void
    {
        $this->insertQueuedJob(68, TaskKeys::of(CleanSubtitleFiles::class));

        $extended = $this->repo->deferQueuedJob(68, $this->inSeconds(135), 540);

        $this->assertTrue($extended->isSuccess());
        $this->assertSame(QueuedJobDeferral::NotWaiting, $extended->getValue());
        $this->assertNull($this->storedNotBefore(68));
    }

    public function testAJobThatAlreadyStartedIsNotDeferred(): void
    {
        $this->insertQueuedJob(69, TaskKeys::of(CleanSubtitleFiles::class), 60);
        $this->db->exec("UPDATE \"jobs\" SET status = 'running' WHERE id = 69");

        $this->assertSame(QueuedJobDeferral::NotWaiting, $this->repo->deferQueuedJob(69, $this->inSeconds(135), 540)->getValue());
    }

    /** Two connections sharing a listed job preserve the first claim. */
    #[\PHPUnit\Framework\Attributes\DataProvider('queueClaimModes')]
    public function testTwoConnectionsClaimTheSameListedJobOnlyOnce(bool $withLocks): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (200, 'race', 'queued')");
        $otherDb = new SqliteConnection($this->tempDir . '/library.db');
        try {
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($otherDb);
            $other = new TaskQueueRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), sameFile: new \App\Core\Files\SameFileOnDisk(null));
            $firstList = $this->repo->listQueuedJobsByTaskKeys(['race']);
            $secondList = $other->listQueuedJobsByTaskKeys(['race']);
            $first = $withLocks
                ? $this->repo->claimQueuedJobWithPathLocks(200, 101, ['/media/race.mkv'])
                : $this->repo->claimQueuedJob(200, 101);
            $second = $withLocks
                ? $other->claimQueuedJobWithPathLocks(200, 202, ['/media/race.mkv'])
                : $other->claimQueuedJob(200, 202);
            self::assertSame([200, 200, true, false, ['status' => 'starting', 'worker_pid' => 101], $withLocks ? 101 : 0], [
                ($firstList->isSuccess() && ($firstJob = $firstList->getValue()[0]) instanceof TaskJob) ? $firstJob->id : null,
                ($secondList->isSuccess() && ($secondJob = $secondList->getValue()[0]) instanceof TaskJob) ? $secondJob->id : null,
                $first->isSuccess() ? $first->getValue() : null,
                $second->isSuccess() ? $second->getValue() : null,
                $this->db->querySingle('SELECT status, worker_pid FROM jobs WHERE id=200', true),
                $this->db->querySingle('SELECT COALESCE(MAX(worker_pid),0) FROM job_path_locks WHERE job_id=200'),
            ]);
        } finally {
            $otherDb->close();
        }
    }

    /** @return array<string, array{bool}> */
    public static function queueClaimModes(): array
    {
        return ['row claim' => [false], 'path-lock claim' => [true]];
    }

    /** Cancellation after listing prevents claims and rolls back stale-lock reclamation. */
    public function testCancellationAfterListingCannotBeClaimedOrLoseItsOldLock(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (201, 'cancel-race', 'queued')");
        self::assertSucceeded($this->repo->listQueuedJobsByTaskKeys(['cancel-race']));
        $this->db->exec("UPDATE jobs SET status='canceled', canceled_at=CURRENT_TIMESTAMP WHERE id=201");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid) VALUES ('/media/canceled.mkv',201,77)");
        $plain = $this->repo->claimQueuedJob(201, 88);
        $locked = $this->repo->claimQueuedJobWithPathLocks(201, 88, ['/media/canceled.mkv']);
        self::assertSame([false, false, 'canceled', 77], [
            $plain->isSuccess() ? $plain->getValue() : null,
            $locked->isSuccess() ? $locked->getValue() : null,
            $this->db->querySingle('SELECT status FROM jobs WHERE id=201'),
            $this->db->querySingle('SELECT worker_pid FROM job_path_locks WHERE job_id=201'),
        ]);
    }

    /** Abandonment releases only the selected processing marker. */
    public function testAbandoningAFileClaimPreservesTerminalAndOtherJobsRows(): void
    {
        $this->listFiles([1, 0, "/media/a.mkv", 'processing'], [1, 0, "/media/b.mkv", 'success'], [2, 0, "/media/a.mkv", 'processing']);
        $released = $this->repo->releaseFileClaim(1, 0, '/media/a.mkv');
        $noJob = $this->repo->releaseFileClaim(0, 0, '/media/a.mkv');
        $noIdentity = $this->repo->releaseFileClaim(1, 0, null);
        $terminal = $this->repo->releaseFileClaim(1, 0, '/media/b.mkv');
        self::assertSame([1, 0, 0, 0, 'queued,success,processing'], [
            $released->isSuccess() ? $released->getValue() : null,
            $noJob->isSuccess() ? $noJob->getValue() : null,
            $noIdentity->isSuccess() ? $noIdentity->getValue() : null,
            $terminal->isSuccess() ? $terminal->getValue() : null,
            implode(',', [$this->fileStatus(1, 0, '/media/a.mkv'), $this->fileStatus(1, 0, '/media/b.mkv'), $this->fileStatus(2, 0, '/media/a.mkv')]),
        ]);
    }

    /** Queue counts include only the states and trigger they name. */
    public function testQueueCountsSeparateWaitingTerminalAndActiveJobs(): void
    {
        $this->db->exec("INSERT INTO jobs (id,task_key,status,trigger_source) VALUES
            (202,'other','starting','schedule'),(203,'other','running','manual'),
            (204,'other','queued','schedule'),(205,'other','queued','manual'),
            (206,'other','canceled','schedule'),(207,'other','completed','manual')");
        $running = $this->repo->countRunningByTaskKey('other');
        $total = $this->repo->countTotalRunningWorkers();
        $summary = $this->repo->summarizeRunningByTaskKey();
        self::assertSame([2, 3, ['other' => 2, 'test-task' => 1]], [
            $running->isSuccess() ? $running->getValue() : null,
            $total->isSuccess() ? $total->getValue() : null,
            $summary->isSuccess() ? $summary->getValue() : null,
        ]);
    }

    /** The queued and running jobs of the task and trigger name their folders once, and a finished job none. */
    public function testUnfinishedTargetPathsReadsQueuedAndRunningJobsOfTheTrigger(): void
    {
        $this->db->exec("INSERT INTO jobs (id,task_key,status,trigger_source,target_paths_json) VALUES
            (230,'scan','queued','auto-missing','[\"/media/A\",\"/media/B\"]'),
            (231,'scan','running','auto-missing','[\"/media/B\",\"/media/C\"]'),
            (232,'scan','completed','auto-missing','[\"/media/D\"]'),
            (233,'scan','queued','manual','[\"/media/E\"]'),
            (234,'other','queued','auto-missing','[\"/media/F\"]'),
            (235,'scan','starting','auto-missing','not json')");

        $paths = self::assertSucceeded($this->repo->unfinishedTargetPaths('scan', 'auto-missing'));
        sort($paths);

        self::assertSame(['/media/A', '/media/B', '/media/C'], $paths);
        self::assertSame([], self::assertSucceeded($this->repo->unfinishedTargetPaths('scan', 'schedule')));
    }

    /** Each folder reads the start of the newest ended job that targeted it, whatever way it ended. */
    public function testEndedTargetStartsReadsTheNewestEndedJobOfEachFolder(): void
    {
        $this->db->exec("INSERT INTO jobs (id,task_key,status,trigger_source,target_paths_json,queued_at,started_at,finished_at) VALUES
            (220,'scan','completed','auto-missing','[\"/media/A\",\"/media/B\"]',datetime('now','-90 minutes'),datetime('now','-80 minutes'),datetime('now','-70 minutes')),
            (221,'scan','failed','auto-missing','[\"/media/B\",\"/media/C\"]',datetime('now','-30 minutes'),datetime('now','-20 minutes'),datetime('now','-10 minutes')),
            (222,'scan','canceled','auto-missing','[\"/media/D\"]',datetime('now','-9 minutes'),NULL,datetime('now','-8 minutes')),
            (223,'scan','completed_with_errors','auto-missing','[\"/media/E\"]',datetime('now','-9 minutes'),datetime('now','-7 minutes'),datetime('now','-6 minutes')),
            (224,'scan','completed','manual','[\"/media/F\"]',datetime('now','-5 minutes'),datetime('now','-4 minutes'),datetime('now')),
            (225,'other','completed','auto-missing','[\"/media/G\"]',datetime('now','-5 minutes'),datetime('now','-4 minutes'),datetime('now')),
            (226,'scan','running','auto-missing','[\"/media/H\"]',datetime('now','-5 minutes'),datetime('now','-4 minutes'),NULL),
            (227,'scan','completed','auto-missing','not json',datetime('now','-5 minutes'),datetime('now','-4 minutes'),datetime('now')),
            (228,'scan','completed','auto-missing','[\"/media/I\"]',datetime('now','-3 days'),datetime('now','-2 days'),datetime('now','-25 hours'))");
        $minutesAgo = static fn(int $start): int => (int) round((time() - $start) / 60);

        $starts = self::assertSucceeded($this->repo->endedTargetStarts('scan', 'auto-missing', 86400, 3600));
        ksort($starts);

        self::assertSame(
            ['/media/A' => 80, '/media/B' => 20, '/media/C' => 20, '/media/D' => 9, '/media/E' => 7],
            array_map($minutesAgo, $starts),
        );
        self::assertSame([], self::assertSucceeded($this->repo->endedTargetStarts('scan', 'schedule', 86400, 3600)));
    }

    /** A failure past its own shorter window frees its folders, from an older job of theirs too. */
    public function testEndedTargetStartsFreesAFolderWhoseFailureIsPastItsWindow(): void
    {
        $this->db->exec("INSERT INTO jobs (id,task_key,status,trigger_source,target_paths_json,queued_at,started_at,finished_at) VALUES
            (220,'scan','completed','auto-missing','[\"/media/A\",\"/media/B\"]',datetime('now','-90 minutes'),datetime('now','-80 minutes'),datetime('now','-70 minutes')),
            (221,'scan','failed','auto-missing','[\"/media/B\"]',datetime('now','-30 minutes'),datetime('now','-20 minutes'),datetime('now','-10 minutes'))");

        self::assertSame(['/media/A', '/media/B'], self::sortedKeys(self::assertSucceeded($this->repo->endedTargetStarts('scan', 'auto-missing', 86400, 900))));
        self::assertSame(['/media/A'], self::sortedKeys(self::assertSucceeded($this->repo->endedTargetStarts('scan', 'auto-missing', 86400, 300))));
        self::assertSame([], self::assertSucceeded($this->repo->endedTargetStarts('scan', 'auto-missing', 60, 60)), 'older than the window');
    }

    /**
     * @param array<string, int> $starts
     * @return list<string>
     */
    private static function sortedKeys(array $starts): array
    {
        $keys = array_keys($starts);
        sort($keys);

        return $keys;
    }

    /** A switched-off script fails what still waits, so a run a worker holds and another task's queue stay out. */
    public function testQueuedJobIdsNamesOnlyThatTasksWaitingJobs(): void
    {
        $this->db->exec("INSERT INTO jobs (id,task_key,status) VALUES (210,'script','queued'),(211,'script','running'),(212,'other','queued'),(213,'script','queued')");

        self::assertSame([210, 213], self::assertSucceeded($this->repo->queuedJobIds('script')));
    }

    /** A failed lock insert rolls back the row claim and stale-lock deletion. */
    public function testFailedLockInsertRollsBackTheClaimAndReclaimedLock(): void
    {
        $this->db->exec("INSERT INTO jobs (id,task_key,status) VALUES (208,'rollback','queued'),(209,'old','completed')");
        $this->db->exec("INSERT INTO job_path_locks (path,job_id,worker_pid) VALUES ('/media/rollback.mkv',209,99)");
        $this->db->exec("CREATE TRIGGER reject_new_lock BEFORE INSERT ON job_path_locks
            BEGIN SELECT RAISE(ABORT, 'Lock insert rejected'); END");
        $this->db->enableExceptions(false);
        try {
            $result = $this->repo->claimQueuedJobWithPathLocks(208, 88, ['/media/rollback.mkv']);
        } finally {
            $this->db->enableExceptions(true);
        }
        self::assertSame([true, 'queued', 209], [
            $result->isDatabaseFailure(), $this->db->querySingle('SELECT status FROM jobs WHERE id=208'),
            $this->db->querySingle('SELECT job_id FROM job_path_locks'),
        ]);
    }


    /** The repository on a case-insensitive host whose disk answers as `$disk` does. */
    private function onDisk(HostPlatform $platform, SameFileOnDisk $disk): TaskQueueRepository
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new TaskQueueRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), new TaskRegistry(), new ResultHandler(self::createStub(LoggerInterface::class)), $disk);
    }

    /** @return iterable<string, array{HostPlatform, string, string}> */
    public static function spellings(): iterable
    {
        yield 'case on Windows' => [HostPlatform::Windows, 'C:/Media/Show.mkv', 'C:/Media/show.mkv'];
        yield 'case on macOS' => [HostPlatform::MacOs, '/Volumes/Media/Show.mkv', '/Volumes/Media/show.mkv'];
        yield 'the Unicode form on macOS' => [HostPlatform::MacOs, "/Volumes/Media/Pok\u{e9}mon.mkv", "/Volumes/Media/Poke\u{301}mon.mkv"];
    }

    /** Two names that share a key are two launches and two locks where the disk holds two files. */
    #[DataProvider('spellings')]
    public function testTwoFilesWhoseNamesDifferOnlyInSpellingAreTwoLaunchesAndTwoLocks(HostPlatform $platform, string $first, string $second): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $repo = $this->onDisk($platform, new FakeSameFileOnDisk($platform, [$first => '1:10', $second => '1:11']));
        $this->insertQueuedJobOn(140, $first);
        $this->insertQueuedJobOn(141, $second);

        self::assertSame(140, self::assertSucceeded($repo->findQueuedDuplicateJob($taskKey, [$first], [])));
        self::assertSame(141, self::assertSucceeded($repo->findQueuedDuplicateJob($taskKey, [$second], [])));
        self::assertSame(141, self::assertSucceeded($repo->findQueuedJobForPath($second, [$taskKey], [], [])));
        self::assertSame(0, self::assertSucceeded($repo->findQueuedDuplicateJob($taskKey, [$first, $second], [])));
        self::assertTrue(self::assertSucceeded($repo->claimQueuedJobWithPathLocks(140, getmypid() ?: 0, [$first])));
        self::assertTrue(self::assertSucceeded($repo->claimQueuedJobWithPathLocks(141, getmypid() ?: 0, [$second])));
        self::assertFalse(self::assertSucceeded($repo->hasActiveJobForPath($second, [$taskKey], [141], true, true, true)));
        self::assertTrue(self::assertSucceeded($repo->hasActiveJobForPath($second, [$taskKey], [140], true, true, true)));
    }

    /** One file is one launch and one lock under both names, and so is a name the disk says nothing about. */
    #[DataProvider('spellings')]
    public function testOneFileUnderTwoSpellingsIsOneLaunchAndOneLock(HostPlatform $platform, string $first, string $second): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        foreach ([['1:10', '1:10'], [null, null], ['', ''], [false, false]] as $number => $identities) {
            $repo = $this->onDisk($platform, new FakeSameFileOnDisk($platform, [$first => $identities[0], $second => $identities[1]]));
            $id = 150 + 2 * $number;
            $this->insertQueuedJobOn($id, $first);
            $this->insertQueuedJobOn($id + 1, '/elsewhere');

            self::assertSame($id, self::assertSucceeded($repo->findQueuedDuplicateJob($taskKey, [$second], [])));
            self::assertSame($id, self::assertSucceeded($repo->findQueuedJobForPath($second, [$taskKey], [], [])));
            self::assertTrue(self::assertSucceeded($repo->claimQueuedJobWithPathLocks($id, getmypid() ?: 0, [$first])));
            self::assertFalse(self::assertSucceeded($repo->claimQueuedJobWithPathLocks($id + 1, getmypid() ?: 0, [$second])));
            self::assertTrue($this->db->exec('DELETE FROM job_path_locks; DELETE FROM jobs'));
        }
    }

    /** A name spelled the same costs no read of the disk, whatever the host. */
    public function testANameSpelledTheSameIsNeverAskedAbout(): void
    {
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $disk = new FakeSameFileOnDisk(HostPlatform::Windows, []);
        $repo = $this->onDisk(HostPlatform::Windows, $disk);
        $this->insertQueuedJobOn(160, 'C:/Media/Show.mkv');
        $this->insertQueuedJobOn(161, 'C:/Media/Other.mkv');

        self::assertSame(160, self::assertSucceeded($repo->findQueuedDuplicateJob($taskKey, ['C:\\Media\\Show.mkv'], [])));
        self::assertSame(160, self::assertSucceeded($repo->findQueuedJobForPath('C:/Media/Show.mkv', [$taskKey], [], [])));
        self::assertTrue(self::assertSucceeded($repo->claimQueuedJobWithPathLocks(160, getmypid() ?: 0, ['C:/Media/Show.mkv'])));
        self::assertTrue(self::assertSucceeded($repo->claimQueuedJobWithPathLocks(161, getmypid() ?: 0, ['C:/Media/Other.mkv'])));
        self::assertSame(0, $disk->questions);
    }

    /** A lock another worker plants while the disk is asked is asked about before the claim is decided. */
    public function testALockPlantedWhileTheDiskIsAskedIsNotMissed(): void
    {
        $plant = function (): void {
            $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid) VALUES ('C:/Media/SHOW.mkv', 170, 0)");
        };
        $disk = new FakeSameFileOnDisk(HostPlatform::Windows, ['C:/Media/Show.mkv' => '1:10', 'C:/Media/show.mkv' => '1:11', 'C:/Media/SHOW.mkv' => '1:10'], $plant);
        $repo = $this->onDisk(HostPlatform::Windows, $disk);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid) VALUES (170, 'x', 'starting', 0), (171, 'x', 'starting', 0), (172, 'x', 'queued', 0)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id, worker_pid) VALUES ('C:/Media/show.mkv', 171, 0)");

        self::assertFalse(self::assertSucceeded($repo->claimQueuedJobWithPathLocks(172, getmypid() ?: 0, ['C:/Media/Show.mkv'])));
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 172'));
    }

    /** A folder another folder only resembles is scanned on its own, and one file system's two spellings once. */
    public function testAQueuedWatchScanTakesInAFolderUnderAnotherSpellingOnlyWhereItIsOne(): void
    {
        $one = ['C:/TV/Show' => '1:10', 'C:/TV/show' => '1:10'];
        $two = ['C:/TV/Show' => '1:10', 'C:/TV/show' => '1:11'];
        foreach ([[$one, '["C:/TV/Show"]'], [$two, '["C:/TV/Show","C:/TV/show"]']] as [$identities, $paths]) {
            $repo = $this->onDisk(HostPlatform::Windows, new FakeSameFileOnDisk(HostPlatform::Windows, $identities));
            $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source, updated_at)
                VALUES (180, '" . TaskKeys::scan('scan') . "', 'queued', '[\"C:/TV/Show\"]', 'watch', '2026-01-01 00:00:00')");

            self::assertSame(180, self::assertSucceeded($repo->absorbPathsIntoQueuedWatchScan(['C:/TV/show'])));
            self::assertSame($paths, $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 180'));
            $taken = self::assertSucceeded($repo->takeQueuedWatchScanPaths(['C:/TV/show'], '2099-01-01 00:00:00', 9));
            self::assertSame($identities === $one ? ['C:/TV/Show'] : ['C:/TV/show'], $taken['paths']);
            self::assertTrue($this->db->exec('DELETE FROM jobs'));
        }
    }

    private function insertQueuedJobOn(int $id, string $path): void
    {
        $statement = $this->db->prepare("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, options_json) VALUES (:id, :task_key, 'queued', :paths, '{}')");
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':task_key', TaskKeys::of(CleanSubtitleFiles::class), SQLITE3_TEXT);
        $statement->bindValue(':paths', json_encode([$path]), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    /** A file another run changes under another name waits, and a file beside it does not. */
    public function testAFileIsClaimedUnderOneSpellingAtATime(): void
    {
        $pid = getmypid() ?: 0;
        foreach ([['7:1', '7:1', false], ['7:1', '7:2', true], [null, null, false]] as [$held, $wanted, $claims]) {
            $repo = $this->onDisk(HostPlatform::Windows, new FakeSameFileOnDisk(HostPlatform::Windows, ['C:/Out/Show.mkv' => $held, 'C:/Out/show.mkv' => $wanted]));
            $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid) VALUES (190, 'x', 'running', {$pid}), (191, 'x', 'running', {$pid})");
            $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, file_path, status) VALUES (900, 190, 0, 'C:/Out/Show.mkv', 'queued'), (901, 191, 0, 'C:/Out/show.mkv', 'queued')");
            $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state, job_file_id) VALUES (190, 1, 0, 0, 900), (191, 1, 0, 0, 901)');

            self::assertTrue(self::assertSucceeded($repo->tryClaimFileForProcessing(190, 0, 'C:/Out/Show.mkv')));
            self::assertSame($claims, self::assertSucceeded($repo->tryClaimFileForProcessing(191, 0, 'C:/Out/show.mkv')));
            self::assertSucceeded($repo->releaseFileClaim(190, 0, 'C:/Out/Show.mkv'));
            self::assertTrue(self::assertSucceeded($repo->tryClaimFileForProcessing(191, 0, 'C:/Out/show.mkv')));
            $this->db->exec('DELETE FROM runtime.job_listed_files; DELETE FROM runtime.job_files; DELETE FROM jobs');
        }
    }

    /** A claim stores when its worker has to have started, and a requeue takes that back. */
    public function testAClaimSaysWhenItsWorkerHasToHaveStarted(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (195, 'x', 'queued'), (196, 'x', 'queued')");
        $before = RunWorkerLiveness::startByFromNow();

        self::assertTrue(self::assertSucceeded($this->repo->claimQueuedJob(195, 0)));
        self::assertTrue(self::assertSucceeded($this->repo->claimQueuedJobWithPathLocks(196, 0, ['/media/a.mkv'])));

        foreach ([195, 196] as $id) {
            $startBy = $this->db->querySingle('SELECT deadline_clock FROM jobs WHERE id = ' . $id);
            self::assertIsInt($startBy);
            self::assertEqualsWithDelta($before, $startBy, 30);
            self::assertTrue(self::assertSucceeded($this->repo->requeueClaimedJob($id)));
            self::assertNull($this->db->querySingle('SELECT deadline_clock FROM jobs WHERE id = ' . $id));
        }
    }

    /** The library holds a file once per spelling it was given, so two ids can be one file. */
    public function testTwoIdsOfOneFileAreClaimedOneAtATime(): void
    {
        $pid = getmypid() ?: 0;
        $this->db->exec('DROP TABLE IF EXISTS media_files');
        $this->db->exec("CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT); INSERT INTO media_files VALUES (51, 'C:/Media/Show.mkv'), (52, 'C:/Media/show.mkv')");
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, worker_pid) VALUES (197, 'x', 'running', {$pid}), (198, 'x', 'running', {$pid})");
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state) VALUES (197, 1, 51, 0), (198, 1, 52, 0)');
        $one = $this->onDisk(HostPlatform::Windows, new FakeSameFileOnDisk(HostPlatform::Windows, ['C:/Media/Show.mkv' => '7:1', 'C:/Media/show.mkv' => '7:1']));
        $two = $this->onDisk(HostPlatform::Windows, new FakeSameFileOnDisk(HostPlatform::Windows, ['C:/Media/Show.mkv' => '7:1', 'C:/Media/show.mkv' => '7:2']));

        self::assertTrue(self::assertSucceeded($one->tryClaimFileForProcessing(197, 51, 'C:/Media/Show.mkv')));
        self::assertFalse(self::assertSucceeded($one->tryClaimFileForProcessing(198, 52, 'C:/Media/show.mkv')));
        self::assertTrue(self::assertSucceeded($two->tryClaimFileForProcessing(198, 52, 'C:/Media/show.mkv')));
    }

    /** One folder whose name is not UTF-8 costs a watch scan no folder, its own included. */
    public function testAbsorbAddsAFolderThatIsNotUtf8(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, target_paths_json, trigger_source)
            VALUES (95, '" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode(['/media/Movies/One']) . "', 'watch')");

        self::assertSame(95, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(["/media/Movies/W\xE9"])));
        self::assertSame(95, self::assertSucceeded($this->repo->absorbPathsIntoQueuedWatchScan(["/media/Movies/W\xE8"])));

        self::assertSame(
            ['/media/Movies/One', "/media/Movies/W\xE9", "/media/Movies/W\xE8"],
            \App\Core\Utils\Json::decodeStored(\App\Core\Utils\RowCast::string($this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 95')), $error),
        );
    }
}
