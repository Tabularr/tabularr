<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Process\ProcessIdentity;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Lifecycle-write tests split out of TaskJobRepositoryTest along with the
 * job-creation, discovery-insert, status-transition, and result-persistence
 * methods they exercise. Round-trips read back through a TaskJobRepository (the
 * read surface) sharing the same connection.
 */
final class TaskJobLifecycleRepositoryTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;
    private TaskJobLifecycleRepository $repo;
    private TaskJobRepository $readRepo;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('tjlrepo');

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
            latest_log_line TEXT, progress_stages_json TEXT, error_message TEXT, failure_cause TEXT,
            scope_file_count INTEGER NOT NULL DEFAULT 0,
            result_total INTEGER NOT NULL DEFAULT 0, result_evaluated INTEGER NOT NULL DEFAULT 0,
            result_failed INTEGER NOT NULL DEFAULT 0,
            result_skipped INTEGER NOT NULL DEFAULT 0, result_deferred INTEGER NOT NULL DEFAULT 0, result_changed INTEGER NOT NULL DEFAULT 0,
            result_matched INTEGER NOT NULL DEFAULT 0, result_would_change INTEGER NOT NULL DEFAULT 0,
            deadline_clock INTEGER, deadline_reason TEXT, options_json TEXT NOT NULL DEFAULT '{}', options_version INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0, result_columns_json TEXT, result_snapshot_json TEXT, worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT '',
            launcher_pid INTEGER NOT NULL DEFAULT 0, launcher_start_mark TEXT NOT NULL DEFAULT '', launch_retries INTEGER NOT NULL DEFAULT 0, report_unit TEXT NOT NULL DEFAULT 'file', unit_counts_json TEXT, message_is_failure_count INTEGER NOT NULL DEFAULT 0,
            cancel_requested_at TEXT, canceled_at TEXT,
            queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, started_at TEXT, finished_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        StoredRuns::open($this->db);
        // The folders waiting scans owe, which every read of a job's target paths names.
        foreach (\App\Core\Database\Schema\CurrentSchema::owedWorkStatements() as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS job_preset_snapshots (
            job_id INTEGER NOT NULL,
            position INTEGER NOT NULL,
            source_preset_id INTEGER,
            preset_name TEXT NOT NULL,
            PRIMARY KEY (job_id, position)
        )");
        $this->db->exec('CREATE TABLE IF NOT EXISTS task_presets (id INTEGER PRIMARY KEY, uid TEXT)');

        // Per-file mutex table (mirrors SchemaMigrator). MarkFinished releases
        // locks through it via the injected TaskQueueRepository.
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
        $this->repo = $this->lifecycleRepositoryOn($libraryDb, $logger);
        $this->readRepo = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, $sqliteRunnerFactory, $logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($logger), );
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    private function lifecycleRepositoryOn(MainDatabase $libraryDb, LoggerInterface $logger): TaskJobLifecycleRepository
    {
        $sqliteRunnerFactory = new SqliteRunnerFactory();

        return new TaskJobLifecycleRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $libraryDb,
            $sqliteRunnerFactory,
            $logger,
            new TaskQueueRepository($libraryDb, $sqliteRunnerFactory, $logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($logger), sameFile: new \App\Core\Files\SameFileOnDisk(null)),
            new \App\Tasks\Execution\History\JobListedFileRepository($libraryDb, $sqliteRunnerFactory, $logger),
            self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class),
            \Tests\Support\Tasks\StoppedRunLogs::inDirectory(),
            self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class),
            self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class),
            self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class),
        );
    }


    /**
     * A worker marks running only a run at `starting`, so a run that the sweep queued again
     * after its launcher stopped, or one that ended, is not run, and of two workers started
     * for one claim only the first runs it. The write also forgets the launcher.
     */
    public function testOnlyAClaimedRunIsMarkedRunningByItsWorker(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, launcher_pid, launcher_start_mark, deadline_clock) VALUES
            (40, 'x', 'starting', 4242, 'mark', 99), (41, 'x', 'queued', 0, '', NULL), (42, 'x', 'canceled', 0, '', NULL)");

        self::assertSame(1, self::assertSucceeded($this->repo->markClaimedRunning(40)));
        self::assertSame(0, self::assertSucceeded($this->repo->markClaimedRunning(40)));
        self::assertSame(0, self::assertSucceeded($this->repo->markClaimedRunning(41)));
        self::assertSame(0, self::assertSucceeded($this->repo->markClaimedRunning(42)));

        self::assertSame(['running', 0, '', null], array_values((array) $this->db->querySingle('SELECT status, launcher_pid, launcher_start_mark, deadline_clock FROM jobs WHERE id = 40', true)));
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 41'));
        self::assertSame('canceled', $this->db->querySingle('SELECT status FROM jobs WHERE id = 42'));
    }

    /**
     * The launcher records the worker it started and forgets itself in one write. A spawn that
     * reports no pid records no worker, so a worker that claimed the run and handed it over is
     * not taken for its worker. A run whose worker has already marked it running keeps the
     * worker that recorded itself.
     */
    public function testTheLauncherRecordsTheWorkerItStartedAndForgetsItself(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid, worker_start_mark, launcher_pid, launcher_start_mark) VALUES
            (43, 'x', 'starting', 0, '', 4242, 'mark'), (44, 'x', 'starting', 4242, 'mark', 4242, 'mark'), (45, 'x', 'running', 5151, 'own', 4242, 'mark')");

        self::assertSame(1, self::assertSucceeded($this->repo->recordStartedWorker(43, new ProcessIdentity(5150, 'new'))));
        self::assertSame(1, self::assertSucceeded($this->repo->recordStartedWorker(44, ProcessIdentity::none())));
        self::assertSame(0, self::assertSucceeded($this->repo->recordStartedWorker(45, new ProcessIdentity(5152, 'late'))));

        $state = fn(int $id): array => array_values((array) $this->db->querySingle('SELECT worker_pid, worker_start_mark, launcher_pid FROM jobs WHERE id = ' . $id, true));
        self::assertSame([5150, 'new', 0], $state(43));
        self::assertSame([0, '', 0], $state(44));
        self::assertSame([5151, 'own', 4242], $state(45));
    }

    /**
     * A running run that waits goes back to the queue as the same run, with the time it looks
     * again and its line, no worker, and no path lock. A run whose stop was asked, or one that is
     * not running, stays as it is.
     */
    public function testARunThatWaitsGoesBackToTheQueueAsTheSameRun(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, percent, worker_pid, worker_start_mark, deadline_clock, started_at, cancel_requested_at) VALUES
            (50, 'x', 'running', 40, 4242, 'mark', 99, '2026-12-08 10:00:00', NULL),
            (51, 'x', 'running', 40, 4242, 'mark', 99, '2026-12-08 10:00:00', '2026-12-08 10:05:00'),
            (52, 'x', 'completed', 100, NULL, '', NULL, '2026-12-08 10:00:00', NULL)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/tv/Show', 50)");

        self::assertTrue(self::assertSucceeded($this->repo->returnToQueue(50, '2026-12-08 10:12:00', 'The Show waits for S01E02.')));
        self::assertFalse(self::assertSucceeded($this->repo->returnToQueue(51, '2026-12-08 10:12:00', 'x')));
        self::assertFalse(self::assertSucceeded($this->repo->returnToQueue(52, '2026-12-08 10:12:00', 'x')));

        self::assertSame(
            ['queued', '2026-12-08 10:12:00', 'The Show waits for S01E02.', 0, null, '2026-12-08 10:00:00'],
            array_values((array) $this->db->querySingle('SELECT status, not_before, latest_log_line, percent, worker_pid, started_at FROM jobs WHERE id = 50', true)),
        );
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks WHERE job_id = 50'));
        self::assertSame('running', $this->db->querySingle('SELECT status FROM jobs WHERE id = 51'));
    }

    /**
     * A run that goes back to the queue shows every stage it has not finished as waiting, so
     * its Stages list agrees with the Queued its header and footer say, and a finished or
     * skipped stage stays as it was. A run with no checklist keeps none.
     */
    public function testARunBackInTheQueueShowsItsUnfinishedStagesAsWaiting(): void
    {
        $stages = new StageSnapshot([
            new Stage('read', 'Read files', StageState::Done, 30, 30, elapsedMs: 4_000),
            new Stage('match', 'Match titles', StageState::Skipped),
            new Stage('process', 'Process files', StageState::Active, 1, 30, 'The Show S01E02.mkv', 2_000, '1 file'),
            new Stage('report', 'Report', StageState::Pending),
        ], 'Merging the results', [['label' => 'Changed', 'value' => 1]]);
        $json = (string) json_encode($stages->toArray());
        $statement = $this->db->prepare("INSERT INTO jobs (id, task_key, status, started_at, progress_stages_json) VALUES (55, 'x', 'running', '2026-12-08 10:00:00', :stages), (56, 'x', 'running', '2026-12-08 10:00:00', NULL)");
        self::assertNotFalse($statement);
        $statement->bindValue(':stages', $json, SQLITE3_TEXT);
        $statement->execute();

        self::assertTrue(self::assertSucceeded($this->repo->returnToQueue(55, '2026-12-08 10:12:00', 'The Show waits for S01E02.')));
        self::assertTrue(self::assertSucceeded($this->repo->returnToQueue(56, '2026-12-08 10:12:00', 'The Show waits for S01E02.')));

        $json = $this->db->querySingle('SELECT progress_stages_json FROM jobs WHERE id = 55');
        self::assertIsString($json);
        $stored = StageSnapshot::fromJson($json, $problem);
        self::assertNull($problem);
        self::assertEquals(new StageSnapshot([
            new Stage('read', 'Read files', StageState::Done, 30, 30, elapsedMs: 4_000),
            new Stage('match', 'Match titles', StageState::Skipped),
            new Stage('process', 'Process files', StageState::Pending),
            new Stage('report', 'Report', StageState::Pending),
        ], '', [['label' => 'Changed', 'value' => 1]]), $stored);
        self::assertNull($this->db->querySingle('SELECT progress_stages_json FROM jobs WHERE id = 56'));
    }

    /** A run that waited and is claimed again keeps the time it first started. */
    public function testARunClaimedAgainKeepsItsFirstStart(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, started_at) VALUES (53, 'x', 'starting', '2026-12-08 10:00:00'), (54, 'x', 'starting', NULL)");

        self::assertSame(1, self::assertSucceeded($this->repo->markClaimedRunning(53)));
        self::assertSame(1, self::assertSucceeded($this->repo->markClaimedRunning(54)));

        self::assertSame('2026-12-08 10:00:00', $this->db->querySingle('SELECT started_at FROM jobs WHERE id = 53'));
        self::assertNotNull($this->db->querySingle('SELECT started_at FROM jobs WHERE id = 54'));
    }

    /** The retries a run counts are read back, and a run with none reads zero. */
    public function testTheLaunchRetriesOfARunAreReadBack(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, launch_retries) VALUES (46, 'x', 'running', 1)");

        self::assertSame(1, self::assertSucceeded($this->repo->launchRetriesOf(46)));
        self::assertSame(0, self::assertSucceeded($this->repo->launchRetriesOf(1)));
        self::assertSame(0, self::assertSucceeded($this->repo->launchRetriesOf(999)));
    }

    public function testAcceptedOutputsAreLinkedToTheirInput(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 100, 'path' => '']]));
        self::assertSucceeded($this->repo->updateJobFileStatus(1, 100, 'evaluated'));

        $single = $this->repo->updateJobFileOutputs(1, 100, [201]);
        self::assertTrue($single->isSuccess());
        self::assertSame(
            ['new_media_file_id' => 201, 'output_media_file_ids_json' => '[201]'],
            $this->db->querySingle('SELECT new_media_file_id, output_media_file_ids_json FROM "runtime"."job_files" WHERE media_file_id = 100', true),
        );

        $split = $this->repo->updateJobFileOutputs(1, 100, [201, 202]);
        self::assertTrue($split->isSuccess());
        self::assertSame(
            ['new_media_file_id' => null, 'output_media_file_ids_json' => '[201,202]'],
            $this->db->querySingle('SELECT new_media_file_id, output_media_file_ids_json FROM "runtime"."job_files" WHERE media_file_id = 100', true),
        );
    }

    public function testTargetSummarySurvivesCreationAndOnlyQueuedUpdates(): void
    {
        $created = $this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'follow-up', 'target_summary' => 'First summary', 'not_before' => '2026-10-16 22:04:00']);
        self::assertTrue($created->isSuccess());
        $id = $created->getValue();
        self::assertSucceeded($this->repo->updateTargetSummary($id, 'Updated summary'));
        $read = $this->readRepo->getById($id);
        self::assertTrue($read->isSuccess());
        self::assertSame('Updated summary', $read->getValue()->targetSummary);
        self::assertSame('2026-10-16 22:04:00', $read->getValue()->notBefore);
        $this->db->exec("UPDATE jobs SET status = 'running' WHERE id = " . $id);
        self::assertSucceeded($this->repo->updateTargetSummary($id, 'Too late'));
        $read = $this->readRepo->getById($id);
        self::assertTrue($read->isSuccess());
        self::assertSame('Updated summary', $read->getValue()->targetSummary);
    }

    public function testTheFileInFlightIsWrittenKeptAndClearedOnEveryTerminalStatus(): void
    {
        $finished = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));
        self::assertSucceeded($this->repo->updateProgress($finished, 'running', 10, 'File 1', currentMediaFileId: 41));
        self::assertSame(41, self::assertSucceeded($this->readRepo->getById($finished))->currentMediaFileId);
        self::assertSucceeded($this->repo->updateProgress($finished, 'running', 20, 'File 1'));
        self::assertSame(41, self::assertSucceeded($this->readRepo->getById($finished))->currentMediaFileId, 'a write without a file keeps the stored one');
        self::assertSucceeded($this->repo->markFinished($finished, 'completed'));
        self::assertNull(self::assertSucceeded($this->readRepo->getById($finished))->currentMediaFileId);
        self::assertSucceeded($this->repo->updateProgress($finished, 'completed', 100, 'Done', currentMediaFileId: 41));
        self::assertNull(self::assertSucceeded($this->readRepo->getById($finished))->currentMediaFileId, 'the closing emit after markFinished() names no file');

        $canceled = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));
        self::assertSucceeded($this->repo->updateProgress($canceled, 'running', 10, 'File 1', currentMediaFileId: 42));
        self::assertSucceeded($this->repo->forceCancelFinalize($canceled));
        self::assertNull(self::assertSucceeded($this->readRepo->getById($canceled))->currentMediaFileId);
    }

    /**
     * A cancel of a worker that is gone clears the file in flight as it ends the job, so it reads
     * that file first, and the sweep says of it that the run was canceled while it worked on it,
     * and of the file after it that the run never reached it.
     */
    public function testAForcedCancelSaysWhichFileTheRunWasWorkingOn(): void
    {
        $id = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));
        $this->db->exec("UPDATE jobs SET status = 'running' WHERE id = " . $id);
        self::assertSucceeded($this->repo->seedJobFiles($id, [['mediaFileId' => 41, 'path' => ''], ['mediaFileId' => 42, 'path' => '']]));
        self::assertSucceeded($this->repo->updateProgress($id, 'running', 10, 'File 1', currentMediaFileId: 41));

        self::assertSucceeded($this->repo->forceCancelFinalize($id));

        self::assertSame(
            \App\Tasks\Execution\History\JobListedFileRepository::CANCELED_WHILE_WORKING_REASON . ' | ' . \App\Tasks\Execution\History\JobListedFileRepository::CANCELED_REASON,
            $this->db->querySingle("SELECT group_concat(r.summary, ' | ') FROM (SELECT reason_id FROM runtime.job_listed_files WHERE job_id = " . $id . ' ORDER BY media_file_id) l JOIN runtime.job_file_reasons r ON r.job_id = ' . $id . ' AND r.reason_id = l.reason_id'),
            'file 41, in flight, was being worked on, and file 42 was never reached',
        );
    }

    /** The file a long read works on is on the row before any progress write, so a Cancel then names it, and a finished run takes none. */
    public function testTheFileOfAReadThatStartsIsTheOneACancelNames(): void
    {
        $id = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Inspection), 'task_key' => 'test-task']));
        $this->db->exec("UPDATE jobs SET status = 'running' WHERE id = " . $id);
        self::assertSucceeded($this->repo->updateProgress($id, 'running', 10, 'File 1', currentMediaFileId: 41));

        self::assertSame(1, self::assertSucceeded($this->repo->writeFileInWork($id, 42)));

        self::assertSame(42, $this->repo->fileInFlight($id));
        self::assertSucceeded($this->repo->forceCancelFinalize($id));
        self::assertSame(0, self::assertSucceeded($this->repo->writeFileInWork($id, 43)));
        self::assertSame(0, $this->repo->fileInFlight($id));
    }

    public function testARunningJobTakesItsTallyAndAFinishedJobKeepsItsSummary(): void
    {
        $id = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));
        $tally = static fn(int $evaluated): TaskRunSummary => new TaskRunSummary(
            total: 20,
            evaluated: $evaluated,
            failed: 1,
            skipped: 2,
            changed: 3,
            matched: 4,
            wouldChange: 5,
        );
        $counts = function () use ($id): array {
            $job = self::assertSucceeded($this->readRepo->getById($id));
            return [$job->resultEvaluated, $job->resultFailed, $job->resultSkipped, $job->resultChanged, $job->resultMatched, $job->resultWouldChange];
        };

        self::assertSucceeded($this->repo->updateProgress($id, 'running', 10, 'File 6', resultCounts: $tally(6)));
        self::assertSame([6, 1, 2, 3, 4, 5], $counts());
        self::assertSucceeded($this->repo->updateProgress($id, 'running', 20, 'File 7'));
        self::assertSame([6, 1, 2, 3, 4, 5], $counts(), 'a write without a tally keeps the stored one');

        self::assertSucceeded($this->repo->updateResultCounts($id, ['total' => 20, 'evaluated' => 17, 'failed' => 1, 'skipped' => 2]));
        self::assertSucceeded($this->repo->updateProgress($id, 'completed', 100, 'Done', resultCounts: $tally(7)));
        self::assertSame([17, 1, 2, 0, 0, 0], $counts(), 'the closing emit carries an older tally than the summary');

        self::assertSucceeded($this->repo->markFinished($id, 'completed'));
        self::assertSucceeded($this->repo->updateProgress($id, 'running', 30, 'Late', resultCounts: $tally(8)));
        self::assertSame([17, 1, 2, 0, 0, 0], $counts(), 'a finished run keeps its summary');
    }

    /**
     * The row keeps whether its message is the failure count sentence, as the run's verdict says,
     * so the Task Dashboard reads that and never the words.
     */
    public function testTheRowKeepsWhetherItsMessageIsTheFailureCountSentence(): void
    {
        $counted = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));
        $plain = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));

        self::assertSucceeded($this->repo->markFinished($counted, 'completed_with_errors', '1 of 1 file failed.', null, messageIsFailureCount: true));
        self::assertSucceeded($this->repo->markFinished($plain, 'failed', 'ffmpeg exited with code 1'));

        self::assertSame(1, $this->db->querySingle('SELECT message_is_failure_count FROM jobs WHERE id = ' . $counted));
        self::assertSame(0, $this->db->querySingle('SELECT message_is_failure_count FROM jobs WHERE id = ' . $plain));
        self::assertTrue(self::assertSucceeded($this->readRepo->getById($counted))->messageIsFailureCount);
    }

    /**
     * The run's sentence names files and folders, and the Task Dashboard, Run Info, a toast, and a
     * notification read it from the row, so a direction override in a name is stored as its
     * escape and a line break stays.
     */
    public function testARunsSentenceIsStoredWithItsDirectionOverridesEscaped(): void
    {
        $id = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));

        self::assertSucceeded($this->repo->markFinished($id, 'completed_with_errors', "The folder \"\u{202e}RTL (2022)\" does not fit.\nRun Info lists it."));

        self::assertSame(
            'The folder "\u{202e}RTL (2022)" does not fit.' . "\nRun Info lists it.",
            $this->db->querySingle('SELECT error_message FROM jobs WHERE id = ' . $id),
        );
    }

    public function testARetryStoresTheRunItRetriesAndOtherLaunchesStoreNone(): void
    {
        $retry = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'retry_of_job_id' => 1]));
        $plain = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));

        self::assertSame(1, self::assertSucceeded($this->readRepo->getById($retry))->retryOfJobId);
        self::assertNull(self::assertSucceeded($this->readRepo->getById($plain))->retryOfJobId);
    }

    /** A real run stores the dry run it carries out in its own column, apart from its options. */
    public function testARealRunStoresItsDryRunAndOtherLaunchesStoreNone(): void
    {
        $dryRun = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'options' => ['dry_run' => true]]));
        $real = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'real_run_of_job_id' => $dryRun, 'options' => ['dry_run' => false]]));

        $job = self::assertSucceeded($this->readRepo->getById($real));
        self::assertSame([$dryRun, ['dry_run' => false]], [$job->realRunOfJobId, $job->options]);
        self::assertNull(self::assertSucceeded($this->readRepo->getById($dryRun))->realRunOfJobId);
    }

    /**
     * A dry run is run for real once. The insert reads the dry run's real run inside its own
     * write transaction, so a second Run for Real, from a second tab or a second press, makes
     * no second job, and its answer names the real run that already carries the dry run out.
     */
    public function testASecondRealRunOfOneDryRunMakesNoJob(): void
    {
        $snapshot = TaskResultSnapshot::forProfile(TaskResultProfile::Mutation);
        $dryRun = self::assertSucceeded($this->repo->createJob(['result_snapshot' => $snapshot, 'task_key' => 'test-task', 'options' => ['dry_run' => true]]));
        $first = self::assertSucceeded($this->repo->createJob(['result_snapshot' => $snapshot, 'task_key' => 'test-task', 'real_run_of_job_id' => $dryRun, 'options' => ['dry_run' => false]]));
        $jobsBefore = (int) $this->db->querySingle('SELECT COUNT(*) FROM jobs');

        $second = $this->repo->createJob(['result_snapshot' => $snapshot, 'task_key' => 'test-task', 'real_run_of_job_id' => $dryRun, 'options' => ['dry_run' => false]]);

        self::assertTrue($second->isNoOp(), 'A second real run of one dry run is refused, not created.');
        self::assertSame('Task #' . $first . ' already runs dry run #' . $dryRun . ' for real.', $second->getMessage());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM jobs WHERE real_run_of_job_id = ' . $dryRun));
        self::assertSame($jobsBefore, (int) $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
    }

    /** A run stores the origin its route named apart from its label, and a launch naming none takes its label. */
    public function testARunStoresItsOriginApartFromItsLabel(): void
    {
        $fromApi = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'trigger_source' => 'manual', 'origin' => 'external']));
        $fromApp = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'trigger_source' => 'watch']));

        $api = self::assertSucceeded($this->readRepo->getById($fromApi));
        $app = self::assertSucceeded($this->readRepo->getById($fromApp));
        self::assertSame([['manual', 'external'], ['watch', 'watch']], [[$api->triggerSource, $api->origin], [$app->triggerSource, $app->origin]]);
    }

    /** A person's scan takes over a queued scheduled one, and neither a watch scan nor a running one. */
    public function testOnlyAQueuedScanNoFoldersCanJoinIsTakenOver(): void
    {
        $create = fn(string $trigger): int => self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'trigger_source' => $trigger]));
        $taken = [];
        foreach (['schedule', 'watch', 'recent-changes', 'auto-missing'] as $trigger) {
            $jobId = $create($trigger);
            $taken[$trigger] = [self::assertSucceeded($this->repo->takeOverQueuedJob($jobId, 'manual')), self::assertSucceeded($this->readRepo->getById($jobId))->origin];
        }
        $running = $create('schedule');
        $this->db->exec("UPDATE jobs SET status = 'running' WHERE id = " . $running);

        self::assertSame([
            'schedule' => [1, 'manual'],
            'watch' => [0, 'watch'],
            'recent-changes' => [0, 'recent-changes'],
            'auto-missing' => [1, 'manual'],
        ], $taken);
        self::assertSame(0, self::assertSucceeded($this->repo->takeOverQueuedJob($running, 'manual')));
    }

    public function testAFoldedRetryNamesItsOriginOnceAndNeverItself(): void
    {
        $queued = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));

        self::assertSame(0, self::assertSucceeded($this->repo->recordRetryOrigin($queued, $queued)));
        self::assertSame(1, self::assertSucceeded($this->repo->recordRetryOrigin($queued, 1)));
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (7, 'test-task', 'failed')");
        self::assertSame(0, self::assertSucceeded($this->repo->recordRetryOrigin($queued, 7)));
        self::assertSame(1, self::assertSucceeded($this->readRepo->getById($queued))->retryOfJobId);
    }

    /** A Run for Real folded into a queued job names its dry run there once, and never the job itself. */
    public function testAFoldedRealRunNamesItsDryRunOnceAndNeverItself(): void
    {
        $queued = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));

        self::assertSame(0, self::assertSucceeded($this->repo->recordRealRunOrigin($queued, $queued)));
        self::assertSame(1, self::assertSucceeded($this->repo->recordRealRunOrigin($queued, 1)));
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (7, 'test-task', 'completed')");
        self::assertSame(0, self::assertSucceeded($this->repo->recordRealRunOrigin($queued, 7)));
        $job = self::assertSucceeded($this->readRepo->getById($queued));
        self::assertSame([1, null], [$job->realRunOfJobId, $job->retryOfJobId]);
    }

    // updateJobFileStatus()


    public function testUpdateJobFileStatusResolved(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 100, 'path' => '']]));

        $result = $this->repo->updateJobFileStatus(1, 100, 'evaluated', null, JobFileEffect::Changed);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(2, $this->db->querySingle('SELECT state FROM "runtime"."job_listed_files" WHERE job_id = 1 AND media_file_id = 100'));
        $this->assertSame('evaluated', $this->db->querySingle('SELECT status FROM "runtime"."job_files" WHERE id = ' . $result->getValue()));
    }

    /**
     * The status backstop records what the run accomplished, which is how a dry run's
     * "would change" reaches the monitor's tabs, and a later write with none clears it.
     */
    public function testUpdateJobFileStatusRecordsAndClearsTheEffect(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 100, 'path' => '']]));

        $this->assertTrue($this->repo->updateJobFileStatus(1, 100, 'evaluated', null, JobFileEffect::WouldChange)->isSuccess());
        $this->assertSame('would_change', $this->db->querySingle('SELECT effect FROM "runtime"."job_files" WHERE media_file_id = 100'));
        $this->assertSame(2, $this->db->querySingle('SELECT state FROM "runtime"."job_listed_files" WHERE media_file_id = 100'));

        $this->assertTrue($this->repo->updateJobFileStatus(1, 100, 'evaluated')->isSuccess());
        $this->assertNull($this->db->querySingle('SELECT effect FROM "runtime"."job_files" WHERE media_file_id = 100'));
        $this->assertSame(3, $this->db->querySingle('SELECT state FROM "runtime"."job_listed_files" WHERE media_file_id = 100'));
    }

    /** The status backstop stores the file's report, which is how a dry run's words arrive. */
    public function testUpdateJobFileStatusStoresTheReport(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 100, 'path' => '']]));

        $this->assertTrue($this->repo->updateJobFileStatus(1, 100, 'failed', null, null, '{"v":1,"summary":"Remuxing failed","details":[]}')->isSuccess());

        $this->assertSame(
            '{"v":1,"summary":"Remuxing failed","details":[]}',
            $this->db->querySingle('SELECT report_json FROM "runtime"."job_files" WHERE media_file_id = 100'),
        );
        $this->assertNotNull($this->db->querySingle('SELECT resolved_at FROM "runtime"."job_files" WHERE media_file_id = 100'));
    }

    /** A no-op of one sentence keeps a reason on the list and no job_files row. */
    public function testANoOpKeepsItsReasonAndNoDetailRow(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 100, 'path' => '']]));

        $this->assertSame(0, self::assertSucceeded($this->repo->updateJobFileStatus(1, 100, 'skipped', null, null, '{"v":1,"summary":"Already processed by this task","details":[]}')));

        $this->assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_files"'));
        $this->assertSame(
            'Already processed by this task',
            $this->db->querySingle('SELECT r.summary FROM "runtime"."job_listed_files" l JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id'),
        );
    }

    public function testUpdateJobFileStatusSkipsWhenMediaFileIdZero(): void
    {
        $result = $this->repo->updateJobFileStatus(1, 0, 'success');
        $this->assertTrue($result->isSuccess());
    }


    // updateJobFileStatusByPath()


    public function testUpdateJobFileStatusByPath(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 0, 'path' => '/some/unresolved/path.mkv']]));

        $result = $this->repo->updateJobFileStatusByPath(1, '/some/unresolved/path.mkv', 'skipped');

        $this->assertTrue($result->isSuccess());
        $this->assertSame('skipped', $this->db->querySingle("SELECT status FROM \"runtime\".\"job_files\" WHERE job_id = 1 AND file_path = '/some/unresolved/path.mkv'"));
        $this->assertSame(4, $this->db->querySingle('SELECT state FROM "runtime"."job_listed_files" WHERE job_id = 1'));
    }

    /** A path-keyed file carries the skip's reason, so the task monitor says why. */
    public function testUpdateJobFileStatusByPathStoresTheReport(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 0, 'path' => '/elsewhere/a.srt']]));

        $report = '{"v":1,"summary":"Outside every library","details":[]}';
        $result = $this->repo->updateJobFileStatusByPath(1, '/elsewhere/a.srt', 'skipped', $report);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            ['status' => 'skipped', 'report_json' => null],
            $this->db->querySingle("SELECT status, report_json FROM \"runtime\".\"job_files\" WHERE job_id = 1 AND file_path = '/elsewhere/a.srt'", true),
        );
        $this->assertSame(
            'Outside every library',
            $this->db->querySingle('SELECT r.summary FROM "runtime"."job_listed_files" l JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id'),
        );
    }


    // seedJobFiles()


    public function testSeedJobFilesListsIdsAndPathsInTheOrderGiven(): void
    {
        $result = $this->repo->seedJobFiles(1, [
            ['mediaFileId' => 0, 'path' => '/path/a.mkv'],
            ['mediaFileId' => 20, 'path' => '/path/b.mkv'],
            ['mediaFileId' => 0, 'path' => '/path/c.mkv'],
        ]);

        $this->assertSame(3, self::assertSucceeded($result));
        $rows = [];
        $r = $this->db->query('SELECT l.seq, l.media_file_id, l.state, jf.file_path, jf.status
            FROM "runtime"."job_listed_files" l LEFT JOIN "runtime"."job_files" jf ON jf.id = l.job_file_id
            WHERE l.job_id = 1 ORDER BY l.seq');
        self::assertNotFalse($r);
        while ($row = $r->fetchArray(SQLITE3_NUM)) {
            $rows[] = $row;
        }
        $this->assertSame([
            [1, 0, 0, '/path/a.mkv', 'queued'],
            [2, 20, 0, null, null],
            [3, 0, 0, '/path/c.mkv', 'queued'],
        ], $rows);
    }

    public function testSeedJobFilesIgnoresDuplicates(): void
    {
        $files = [['mediaFileId' => 0, 'path' => '/path/a.mkv'], ['mediaFileId' => 20, 'path' => '/path/b.mkv']];

        self::assertSucceeded($this->repo->seedJobFiles(1, $files));
        $result = $this->repo->seedJobFiles(1, $files);

        $this->assertSame(0, self::assertSucceeded($result));
        $this->assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files"'));
    }

    public function testSeedJobFilesKeepsATrailingSpaceAndDropsABlankPath(): void
    {
        $spaced = '/media/Season 01/S01E19 - Trailing Space.mkv ';

        $result = $this->repo->seedJobFiles(1, [['mediaFileId' => 0, 'path' => $spaced], ['mediaFileId' => 0, 'path' => '   ']]);

        self::assertSame(1, self::assertSucceeded($result));
        self::assertSame($spaced, $this->db->querySingle('SELECT file_path FROM "runtime"."job_files" WHERE job_id = 1 AND media_file_id = 0'));
    }

    public function testSeedJobFilesEmptyArray(): void
    {
        $this->assertSame(0, self::assertSucceeded($this->repo->seedJobFiles(1, [])));
    }


    // rebindJobFileByPath()


    /**
     * A file listed by path before it was registered takes the new id, so the status write
     * that keys on the id lands on it instead of the terminal sweep marking it skipped.
     */
    public function testARowSeededByPathTakesTheRegisteredIdAndItsStatusLands(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 0, 'path' => '/work/a.srt'], ['mediaFileId' => 0, 'path' => '/work/b.srt']]));

        $rebound = $this->repo->rebindJobFileByPath(1, '/work/a.srt', 55);
        $this->assertTrue($rebound->isSuccess());
        $this->assertSame(1, $rebound->getValue());

        $detailId = self::assertSucceeded($this->repo->updateJobFileStatus(1, 55, 'evaluated'));
        $this->assertSame($detailId, $this->db->querySingle('SELECT id FROM "runtime"."job_files" WHERE job_id = 1 AND file_path = \'/work/a.srt\''));
        $this->assertSame('evaluated', $this->db->querySingle('SELECT status FROM "runtime"."job_files" WHERE job_id = 1 AND file_path = \'/work/a.srt\''));
        $this->assertSame([55, 0], [
            $this->db->querySingle('SELECT media_file_id FROM "runtime"."job_listed_files" WHERE job_id = 1 AND seq = 1'),
            $this->db->querySingle('SELECT media_file_id FROM "runtime"."job_listed_files" WHERE job_id = 1 AND seq = 2'),
        ]);
    }

    /** A file the run already lists by id is not duplicated, and another job's file is untouched. */
    public function testARebindNeverDuplicatesAnIdOrCrossesJobs(): void
    {
        self::assertSucceeded($this->repo->seedJobFiles(1, [['mediaFileId' => 55, 'path' => ''], ['mediaFileId' => 0, 'path' => '/work/a.srt']]));
        self::assertSucceeded($this->repo->seedJobFiles(2, [['mediaFileId' => 0, 'path' => '/work/a.srt']]));

        $result = $this->repo->rebindJobFileByPath(1, '/work/a.srt', 55);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."job_listed_files" WHERE job_id = 1 AND media_file_id = 55'));
        $this->assertSame(0, $this->db->querySingle('SELECT media_file_id FROM "runtime"."job_listed_files" WHERE job_id = 2'));
    }


    // updateResultCounts(). Round-trip incl. completed, read back via getById()


    public function testResultCountsRoundTrip(): void
    {
        $update = $this->repo->updateResultCounts(1, [
            'scope_file_count' => 9,
            'total'        => 6,
            'evaluated'    => 3,
            'failed'       => 1,
            'skipped'      => 2,
            'changed'      => 3,
            'matched'      => 5,
            'would_change' => 4,
        ]);
        $this->assertTrue($update->isSuccess());

        $job = $this->readRepo->getById(1);
        $this->assertTrue($job->isSuccess());
        $loaded = $job->getValue();
        $this->assertSame(9, $loaded->scopeFileCount);
        $this->assertSame(6, $loaded->resultTotal);
        $this->assertSame(3, $loaded->resultEvaluated);
        $this->assertSame(1, $loaded->resultFailed);
        $this->assertSame(2, $loaded->resultSkipped);
        $this->assertSame(3, $loaded->resultChanged);
        $this->assertSame(5, $loaded->resultMatched);
        $this->assertSame(4, $loaded->resultWouldChange);
    }

    public function testDiscoveryCountsAreAvailableBeforeCompletion(): void
    {
        $update = $this->repo->updateDiscoveryCounts(1, 12, 5);
        $this->assertTrue($update->isSuccess());

        $job = $this->readRepo->getById(1);
        $this->assertTrue($job->isSuccess());
        $loaded = $job->getValue();
        $this->assertSame(12, $loaded->scopeFileCount);
        $this->assertSame(5, $loaded->resultTotal);
    }


    // updateResultColumns(). Result_columns_json snapshot round-trip


    public function testUpdateResultColumnsRoundTrips(): void
    {
        $columns = [
            ['key' => 'quality', 'label' => 'Quality', 'type' => 'text', 'scope' => 'file'],
            ['key' => 'avg', 'label' => 'Avg', 'type' => 'bitrate', 'scope' => 'group'],
        ];
        $update = $this->repo->updateResultColumns(1, $columns);
        $this->assertTrue($update->isSuccess());

        $job = $this->readRepo->getById(1);
        $this->assertTrue($job->isSuccess());
        $this->assertSame($columns, $job->getValue()->resultColumns);
    }


    public function testCreateJobStoresTheTasksResultSnapshotAndColumns(): void
    {
        $snapshot = new TaskResultSnapshot(
            TaskResultProfile::Finder,
            TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Untracked']),
            [['result' => 'tracked_file']],
        );
        $columns = [['key' => 'tracked_file', 'label' => 'Tracked File', 'type' => 'text', 'scope' => 'file']];
        $withSnapshot = self::assertSucceeded($this->repo->createJob(['task_key' => 'finder', 'result_snapshot' => $snapshot, 'result_columns' => $columns]));

        $stored = self::assertSucceeded($this->readRepo->getById($withSnapshot));
        $this->assertEquals($snapshot, $stored->resultSnapshot);
        $this->assertSame($columns, $stored->resultColumns);
    }

    public function testCreateJobRefusesARunWithoutAResultSnapshot(): void
    {
        $before = $this->db->querySingle('SELECT COUNT(*) FROM jobs');

        $refused = $this->repo->createJob(['task_key' => 'finder']);

        $this->assertTrue($refused->isFailure());
        $this->assertSame($before, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
    }

    public function testARunFromBeforeSnapshotsReadsNoSnapshot(): void
    {
        $this->db->exec("UPDATE jobs SET result_snapshot_json = NULL WHERE id = 1");

        $bare = self::assertSucceeded($this->readRepo->getById(1));

        $this->assertNull($bare->resultSnapshot);
    }

    // createJob(). Per-run options_json / plan_json round-trip


    public function testCreateJobStoresAndReadsBackOptions(): void
    {
        $createResult = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key'        => TaskKeys::of(RemoveNonEnglishSubtitles::class),
            'trigger_source' => 'servarr',
            'target_paths'   => ['/media/x.mkv'],
            'options'        => ['update_version_tag' => false],
        ]);
        $this->assertTrue($createResult->isSuccess());
        $jobId = $createResult->getValue();

        $jobResult = $this->readRepo->getById($jobId);
        $this->assertTrue($jobResult->isSuccess());
        $this->assertSame(['update_version_tag' => false], $jobResult->getValue()->options);
    }

    /**
     * A stored target path reads back byte for byte, a trailing space included, because the
     * plan keeps the name whole and the job's items are keyed on the path.
     */
    public function testCreateJobStoresATargetPathAsGiven(): void
    {
        $spaced = '/media/Series/Show/Season 01/S01E19 - Trailing Space.mkv ';
        $created = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key'        => TaskKeys::of(MoveFiles::class),
            'trigger_source' => 'manual',
            'target_paths'   => [$spaced, ' leading.mkv', '   '],
        ]);
        self::assertTrue($created->isSuccess());

        $loaded = $this->readRepo->getById($created->getValue());
        self::assertTrue($loaded->isSuccess());
        self::assertSame([$spaced, ' leading.mkv'], $loaded->getValue()?->targetPaths);
    }

    public function testCreateJobStoresTheQueueMessageWithoutColor(): void
    {
        $created = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key' => TaskKeys::scan('scan'),
            'queue_message' => "\033[31mWaiting for a conflicting task to finish.\033[0m",
        ]);
        self::assertTrue($created->isSuccess());
        $loaded = $this->readRepo->getById($created->getValue());
        self::assertTrue($loaded->isSuccess());
        self::assertSame('Waiting for a conflicting task to finish.', $loaded->getValue()?->latestLogLine);
    }

    public function testCreateJobDefaultsToEmptyOptions(): void
    {
        $createResult = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key'        => TaskKeys::of(RemoveNonEnglishSubtitles::class),
            'trigger_source' => 'manual',
            'target_paths'   => ['/media/y.mkv'],
        ]);
        $this->assertTrue($createResult->isSuccess());

        $jobResult = $this->readRepo->getById($createResult->getValue());
        $this->assertTrue($jobResult->isSuccess());
        $this->assertSame([], $jobResult->getValue()->options);
    }

    public function testCreateJobStoresAndReadsBackPlan(): void
    {
        $plan = [
            'version' => 1,
            'entries' => [['media_file_id' => 7, 'path' => '/media/z.mkv']],
        ];
        $createResult = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key'        => TaskKeys::of(MoveFiles::class),
            'trigger_source' => 'manual',
            'target_paths'   => ['/media/z.mkv'],
            'plan'           => $plan,
        ]);
        $this->assertTrue($createResult->isSuccess());

        $jobResult = $this->readRepo->getById($createResult->getValue());
        $this->assertTrue($jobResult->isSuccess());
        $this->assertSame($plan, $jobResult->getValue()->plan());
    }

    public function testCreateJobDefaultsToEmptyPlan(): void
    {
        $createResult = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key'        => TaskKeys::of(RemoveNonEnglishSubtitles::class),
            'trigger_source' => 'manual',
            'target_paths'   => ['/media/w.mkv'],
        ]);
        $this->assertTrue($createResult->isSuccess());

        $jobResult = $this->readRepo->getById($createResult->getValue());
        $this->assertTrue($jobResult->isSuccess());
        $this->assertSame([], $jobResult->getValue()->plan());
    }


    // createJob(). The writer-handover declaration


    /**
     * The declaration survives the round trip the worker actually makes: it is
     * written at launch and read back off the row by a different process minutes
     * later, which is the whole reason it lives on the row rather than in a payload.
     */
    public function testCreateJobStoresAndReadsBackTheWriterHandover(): void
    {
        $createResult = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key'         => TaskKeys::of(CleanSubtitleFiles::class),
            'trigger_source'  => 'bazarr',
            'target_paths'    => ['/media/Show/S01E01.en.srt'],
            'writer_handover' => true,
        ]);
        $this->assertTrue($createResult->isSuccess());

        $jobResult = $this->readRepo->getById($createResult->getValue());
        $this->assertTrue($jobResult->isSuccess());
        $this->assertTrue($jobResult->getValue()->writerHandover);
    }

    /**
     * The direction of failure. A caller that says nothing declares nothing.
     * so every internal launch keeps deferring hot files without having to opt out,
     * and no future call site can exempt a file by forgetting a key.
     */
    public function testCreateJobDefaultsToNoWriterHandover(): void
    {
        $createResult = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key'        => TaskKeys::of(CleanSubtitleFiles::class),
            'trigger_source' => 'manual',
            'target_paths'   => ['/media/Show/S01E02.en.srt'],
        ]);
        $this->assertTrue($createResult->isSuccess());

        $jobResult = $this->readRepo->getById($createResult->getValue());
        $this->assertTrue($jobResult->isSuccess());
        $this->assertFalse($jobResult->getValue()->writerHandover);
    }

    /**
     * The label is not the declaration. A job filed under a Servarr trigger source
     * that did not declare a handover must read back as no handover. That
     * separation is the entire point of moving the fact onto the row.
     */
    public function testAServarrLabelWithoutADeclarationReadsBackAsNoHandover(): void
    {
        $createResult = $this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key'        => TaskKeys::of(CleanSubtitleFiles::class),
            'trigger_source' => 'sonarr',
            'target_paths'   => ['/media/Show/S01E03.mkv'],
        ]);
        $this->assertTrue($createResult->isSuccess());

        $jobResult = $this->readRepo->getById($createResult->getValue());
        $this->assertTrue($jobResult->isSuccess());
        $this->assertFalse($jobResult->getValue()->writerHandover);
    }


    // updateProgress(). The other half of first-terminal-write-wins


    /**
     * A task's own closing `completed` emit must NOT move the row into a terminal
     * state: markFinished() would then refuse the row it is supposed to finalize and
     * `finished_at` would stay NULL, which the dashboard renders as a still-running
     * job. The "37h duration" on every Update Library Statistics row.
     */
    public function testUpdateProgressDoesNotWriteATerminalStatus(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, percent) VALUES (80, '" . TaskKeys::of(UpdateLibraryStatisticsSystemTask::class) . "', 'running', 10)");

        $result = $this->repo->updateProgress(80, 'completed', 100, 'Library statistics computed.');
        $this->assertTrue($result->isSuccess());

        $row = $this->db->querySingle('SELECT status, percent, latest_log_line, finished_at FROM jobs WHERE id = 80', true);
        $this->assertIsArray($row);
        // Progress landed…
        $this->assertSame(100, $row['percent']);
        $this->assertSame('Library statistics computed.', $row['latest_log_line']);
        // …but the lifecycle column did not move, so markFinished still owns it.
        $this->assertSame('running', $row['status']);
        $this->assertNull($row['finished_at']);
    }

    /**
     * The point of the guard: after a terminal progress emit, the worker's
     * markFinished() still lands and stamps finished_at.
     */
    public function testMarkFinishedStillStampsFinishedAtAfterATerminalProgressEmit(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (81, '" . TaskKeys::of(UpdateLibraryStatisticsSystemTask::class) . "', 'running')");

        self::assertSucceeded($this->repo->updateProgress(81, 'completed', 100, 'Library statistics computed.'));
        self::assertSucceeded($this->repo->markFinished(81, 'completed', null));

        $row = $this->db->querySingle('SELECT status, finished_at FROM jobs WHERE id = 81', true);
        $this->assertIsArray($row);
        $this->assertSame('completed', $row['status']);
        $this->assertNotNull($row['finished_at']);
    }

    /**
     * The terminal guard reads the status through `JobLifecycle::tryFrom()`, and `tryFrom`
     * is exact: `'COMPLETED'` and `' completed '` are not cases of the enum. Without the
     * fold, a worker that emits either spelling walks straight past the guard and writes a
     * terminal status into the row markFinished() is supposed to close. The same
     * "37h duration" the guard exists to prevent, reappearing for one capitalization.
     */
    public function testTheTerminalGuardFoldsCaseAndWhitespaceBeforeAskingTheEnum(): void
    {
        foreach (['COMPLETED', ' completed ', 'Failed', 'CANCELED'] as $index => $spelling) {
            $jobId = 90 + $index;
            $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, percent) VALUES ({$jobId}, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running', 10)");

            self::assertSucceeded($this->repo->updateProgress($jobId, $spelling, 100, 'done'));

            $row = $this->db->querySingle("SELECT status, percent FROM jobs WHERE id = {$jobId}", true);
            $this->assertIsArray($row);
            $this->assertSame('running', $row['status'], "a terminal status spelled '{$spelling}' must not be written");
            $this->assertSame(str_contains(strtolower($spelling), 'completed') ? 100 : 10, $row['percent'], 'a completed closing write lands its percent, and a failed or canceled one keeps the percent reached');
        }
    }

    /**
     * The other side of the same expression: a status the enum does not know is NOT
     * terminal, so it is written. `?? false` is what says so. Flip it and a worker's
     * ordinary status emit stops moving the row at all.
     */
    public function testAStatusTheLifecycleEnumDoesNotKnowIsStillWritten(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, percent) VALUES (95, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        self::assertSucceeded($this->repo->updateProgress(95, 'warming_up', 5, 'Booting…'));

        $row = $this->db->querySingle('SELECT status, percent FROM jobs WHERE id = 95', true);
        $this->assertIsArray($row);
        $this->assertSame('warming_up', $row['status']);
        $this->assertSame(5, $row['percent']);
    }

    public function testUpdateProgressStillWritesNonTerminalStatuses(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, percent) VALUES (82, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued', 0)");

        self::assertSucceeded($this->repo->updateProgress(82, 'running', 40, 'Working…'));

        $row = $this->db->querySingle('SELECT status, percent FROM jobs WHERE id = 82', true);
        $this->assertIsArray($row);
        $this->assertSame('running', $row['status']);
        $this->assertSame(40, $row['percent']);
    }


    // markFinished(). Terminal-state guard (first terminal write wins)


    public function testMarkFinishedTransitionsNonTerminalJob(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (70, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running')");

        $result = $this->repo->markFinished(70, 'completed', null);
        $this->assertTrue($result->isSuccess());

        $row = $this->db->querySingle("SELECT status, percent FROM jobs WHERE id = 70", true);
        $this->assertIsArray($row);
        $this->assertSame('completed', $row['status']);
        $this->assertSame(100, $row['percent']);
    }

    public function testMarkFinishedRefusesToOverwriteTerminalJob(): void
    {
        // A job already 'canceled' by the cancel flow must not be clobbered by a
        // late 'completed' from the worker. First terminal write wins.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, error_message) VALUES (71, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'canceled', 'Canceled by user.')");

        $result = $this->repo->markFinished(71, 'completed', null);
        // The call still succeeds (no DB error) but changes nothing.
        $this->assertTrue($result->isSuccess());

        $row = $this->db->querySingle("SELECT status, error_message FROM jobs WHERE id = 71", true);
        $this->assertIsArray($row);
        $this->assertSame('canceled', $row['status']);
        $this->assertSame('Canceled by user.', $row['error_message']);
    }

    /**
     * A stop and the run itself both record a cancel, and a warning would be a row of the Events page
     * about nothing. A run that ended otherwise, or that is gone, keeps the warning.
     */
    public function testAnEndThatFindsItsOwnAnswerWritesNoWarning(): void
    {
        $logger = new SpyLogger();
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $repo = $this->lifecycleRepositoryOn($libraryDb, $logger);
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (73, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'canceled')");

        self::assertSucceeded($repo->markFinished(73, 'canceled', null));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertCount(1, array_filter($logger->messagesAt(LogLevel::Debug), static fn(string $line): bool => str_starts_with($line, 'markFinished(job=73')));

        self::assertSucceeded($repo->markFinished(73, 'completed', null));
        self::assertSucceeded($repo->markFinished(9973, 'canceled', null));
        self::assertCount(2, $logger->messagesAt(LogLevel::Warning));
    }

    public function testMarkFinishedRefusesToOverwriteFailedWithCompleted(): void
    {
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status) VALUES (72, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'failed')");

        self::assertSucceeded($this->repo->markFinished(72, 'completed', null));

        $this->assertSame('failed', $this->db->querySingle("SELECT status FROM jobs WHERE id = 72"));
    }


    // reconcileOrphanedActiveJobs()

    /** A read request leaves cleanup for a later sweep while maintenance owns a database. */
    public function testReconcileDoesNotWaitForMaintenance(): void
    {
        $this->db->exec('PRAGMA main.journal_mode=WAL');
        $this->db->exec("UPDATE jobs SET status = 'completed'");
        $this->db->busyTimeout(350);

        foreach (['library.db', 'runtime.db'] as $filename) {
            $writer = new SqliteConnection($this->tempDir . '/' . $filename);
            $this->assertTrue($writer->exec('BEGIN IMMEDIATE'));
            try {
                $started = hrtime(true);
                self::assertSucceeded($this->repo->reconcileOrphanedActiveJobs(true));
                $this->assertLessThan(200, (hrtime(true) - $started) / 1_000_000);
                $this->assertSame(350, $this->db->querySingle('PRAGMA busy_timeout'));
            } finally {
                $writer->exec('ROLLBACK');
                $writer->close();
            }
        }
    }

    /** Busy cleanup preserves locks until a later sweep can remove only the orphan. */
    public function testBusyOrphanedPathLockCleanupRetriesOnTheNextSweep(): void
    {
        $this->db->exec('PRAGMA main.journal_mode=WAL');
        $this->db->exec("UPDATE jobs SET status = 'completed'");
        $pid = getmypid();
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid) VALUES (90, 'test-task', 'running', $pid)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('orphan', 999), ('active', 90)");
        $this->db->busyTimeout(350);
        $writer = new SqliteConnection($this->tempDir . '/library.db');
        $this->assertTrue($writer->exec('BEGIN IMMEDIATE'));
        try {
            $started = hrtime(true);
            self::assertSucceeded($this->repo->reconcileOrphanedActiveJobs(true));
            $this->assertLessThan(200, (hrtime(true) - $started) / 1_000_000);
            $this->assertSame(350, $this->db->querySingle('PRAGMA busy_timeout'));
            $this->assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks'));
            $this->assertTrue($this->db->enableExceptions(false));
            $this->db->enableExceptions(true);
        } finally {
            $writer->exec('ROLLBACK');
            $writer->close();
        }

        self::assertSucceeded($this->repo->reconcileOrphanedActiveJobs(true));
        $this->assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM job_path_locks WHERE path = 'orphan'"));
        $this->assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM job_path_locks WHERE path = 'active'"));
    }

    /** A cleanup error remains a failure and restores the connection policy. */
    public function testOrphanedPathLockCleanupReportsNonBusyFailure(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed'");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('orphan', 999)");
        $this->db->exec("CREATE TRIGGER refuse_cleanup BEFORE DELETE ON job_path_locks
            BEGIN SELECT RAISE(ABORT, 'cleanup refused'); END");
        $this->db->busyTimeout(350);

        $result = $this->repo->reconcileOrphanedActiveJobs(true);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('cleanup refused', $result->getMessage());
        $this->assertSame(350, $this->db->querySingle('PRAGMA busy_timeout'));
        $this->assertTrue($this->db->enableExceptions(false));
        $this->db->enableExceptions(true);
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks'));
    }


    /**
     * A reboot leaves jobs stuck in 'running' with a worker PID that no longer
     * refers to a live process. Reconcile must flip them terminal so they stop
     * showing as running forever.
     */
    public function testReconcileMarksDeadWorkerRunningJobFailed(): void
    {
        // A PID that cannot be alive. Reboots leave exactly this: a 'running' row
        // pointing at a worker that died with the previous boot.
        $deadPid = 2147483647;
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, percent, worker_pid)
            VALUES (80, 'test-task', 'running', 10, $deadPid)");

        $result = $this->repo->reconcileOrphanedActiveJobs();
        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $result->getValue(), 'the dead-worker job is reconciled');

        $this->assertSame('failed', $this->db->querySingle("SELECT status FROM jobs WHERE id = 80"));
    }

    /**
     * The sweep runs on every request, so its plan matters on the SQLite the app ships. The
     * statistics are the live table's own, 47,872 runs over five statuses. Before 3.46, an
     * `ORDER BY id` the rowid order answers makes the planner scan every run instead of
     * seeking the two active statuses.
     */
    public function testTheOrphanSweepSeeksTheStatusIndexWithTheLiveTablesStatistics(): void
    {
        $dbPath = $this->tempDir . '/library.db';
        $this->db->exec('CREATE INDEX idx_jobs_status ON jobs(status, queued_at)');
        $this->db->exec('ANALYZE');
        $this->db->exec("DELETE FROM sqlite_stat1 WHERE tbl = 'jobs'");
        $this->db->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES ('jobs', 'idx_jobs_status', '47872 9575 2')");

        // SQLite reads sqlite_stat1 when a connection opens, so the sweep gets a fresh one.
        $logger = self::createStub(LoggerInterface::class);
        $sweepDb = new RecordsPreparedSqliteConnection($dbPath);
        self::assertSucceeded((new RuntimeDatabase($logger, $this->tempDir))->ensureAttached($sweepDb));
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($sweepDb);
        $libraryDb->method('getDatabasePath')->willReturn($dbPath);
        try {
            self::assertSucceeded($this->lifecycleRepositoryOn($libraryDb, $logger)->reconcileOrphanedActiveJobs(true));

            $sweeps = array_values(array_filter(
                $sweepDb->prepared,
                static fn(string $sql): bool => str_contains($sql, 'cancel_requested_at') && str_contains($sql, 'ORDER BY'),
            ));
            self::assertCount(1, $sweeps, 'the sweep prepares its select once');

            $plan = $sweepDb->query('EXPLAIN QUERY PLAN ' . $sweeps[0]);
            self::assertNotFalse($plan);
            $details = [];
            while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
                $details[] = \App\Core\Utils\Cast::toString($row['detail'] ?? '');
            }
            $plan->finalize();
            self::assertStringContainsString(
                'idx_jobs_status',
                implode(' / ', $details),
                'SQLite ' . \App\Core\Utils\Cast::toString(\SQLite3::version()['versionString']),
            );
        } finally {
            $sweepDb->close();
        }
    }

    /**
     * The once-per-request guard blocks a second unforced call, but a forced call
     * (the scheduler tick) bypasses it. That per-tick self-heal is what clears a
     * reboot ghost with no web request.
     */
    public function testReconcileGuardBlocksSecondCallUnlessForced(): void
    {
        $deadPid = 2147483647;
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, percent, worker_pid)
            VALUES (81, 'test-task', 'running', 10, $deadPid)");

        // First call consumes the guard and reconciles job 81.
        $this->assertSame(1, $this->repo->reconcileOrphanedActiveJobs()->getValue());

        // A new orphan appears within the same request.
        $this->db->exec("INSERT INTO \"jobs\" (id, task_key, status, percent, worker_pid)
            VALUES (82, 'test-task', 'running', 10, $deadPid)");

        // Unforced second call is a guarded no-op. Job 82 is left running.
        $this->assertSame(0, $this->repo->reconcileOrphanedActiveJobs()->getValue());
        $this->assertSame('running', $this->db->querySingle("SELECT status FROM jobs WHERE id = 82"));

        // Forced call bypasses the guard and reconciles job 82.
        $this->assertSame(1, $this->repo->reconcileOrphanedActiveJobs(true)->getValue());
        $this->assertSame('failed', $this->db->querySingle("SELECT status FROM jobs WHERE id = 82"));
    }

    /** @param array<string, mixed> $value */
    #[\PHPUnit\Framework\Attributes\DataProviderExternal(\Tests\Support\Json\UnencodableValues::class, 'unstorable')]
    public function testUnencodableJobOptionsAndPlanWriteNothing(array $value): void
    {
        foreach (['options' => 'jobs.options_json', 'plan' => 'job_inputs.plan_json'] as $column => $named) {
            $result = $this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', $column => $value]);
            self::assertTrue($result->isFailure());
            self::assertTrue($result->isInvalidJsonFailure());
            self::assertStringContainsString($named, $result->getMessage());
            self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
        }
    }

    /** A run works on the file its launch named, so a name that is not UTF-8 reaches it byte for byte. */
    public function testATargetThatIsNotUtf8ReachesTheRunByteForByte(): void
    {
        $paths = ["/media/Film \xE9.mkv", "/media/Film \xE8.mkv", '/media/Amélie.mkv'];
        $plan = ['version' => 1, 'entries' => [['media_file_id' => 5, 'path' => $paths[0], 'new_name' => 'x.mkv']]];
        $id = self::assertSucceeded($this->repo->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key' => 'test-task',
            'target_paths' => $paths,
            'options' => ['folder' => "/media/\xFF"],
            'plan' => $plan,
        ]));

        $job = self::assertSucceeded($this->readRepo->getById($id));
        self::assertSame($paths, $job->targetPaths);
        self::assertSame(['folder' => "/media/\xFF"], $job->options);
        self::assertSame($plan, $job->plan());
        self::assertSame($paths[0], $this->db->querySingle('SELECT value FROM job_inputs, json_each(target_paths_json) WHERE job_id = ' . $id . ' LIMIT 1'), 'SQL reads the same bytes.');
    }

    // Helpers

    public function testDeferredCountSurvivesRunningAndTerminalWrites(): void
    {
        $id = self::assertSucceeded($this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task']));
        $tally = new TaskRunSummary(3, 0, 0, 3, 0, deferred: 3);
        self::assertSucceeded($this->repo->updateProgress($id, 'running', 80, 'Busy', resultCounts: $tally));
        self::assertSame(3, self::assertSucceeded($this->readRepo->getById($id))->resultDeferred);
        self::assertSucceeded($this->repo->updateResultCounts($id, ['total' => 3, 'skipped' => 3, 'deferred' => 3]));
        self::assertSucceeded($this->repo->markFinished($id, 'completed'));
        $job = self::assertSucceeded($this->readRepo->getById($id));
        self::assertSame(3, $job->resultDeferred);
        self::assertTrue($job->accomplishedNothingBecauseFilesWereBusy());
    }


    /**
     * A run that cannot be created because the database's disk is full says that, so the person
     * reading the failure learns to free some space. On the lab guest with a full disk the reason
     * was "cannot rollback - no transaction is active", the answer to a rollback that ran after the
     * failed write, which named nothing the person could act on.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testARunThatCannotBeCreatedOnAFullDiskSaysTheDiskIsFull(bool $exceptions): void
    {
        $this->db->enableExceptions($exceptions);
        $pages = (int) $this->db->querySingle('PRAGMA page_count');
        $this->db->exec('PRAGMA max_page_count = ' . $pages);

        $created = $this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'target_summary' => str_repeat('a long summary ', 4000)]);

        self::assertTrue($created->isFailure());
        self::assertStringContainsString('full', $created->getMessage());
        self::assertStringNotContainsString('cannot rollback', $created->getMessage());
    }

}

/** A connection that records the SQL of every prepare() that reaches it. */
final class RecordsPreparedSqliteConnection extends SqliteConnection
{
    /** @var list<string> */
    public array $prepared = [];

    public function prepare(string $query): \App\Core\Database\SqliteStatement|false
    {
        $this->prepared[] = $query;

        return parent::prepare($query);
    }

}
