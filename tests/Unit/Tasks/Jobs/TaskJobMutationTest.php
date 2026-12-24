<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Lifecycle\StopRecord;
use App\Core\Models\FailureCause;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Job queries and writes preserve limits, filters, lock conflicts, and stored metadata. */
final class TaskJobMutationTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private TaskJobRepository $jobs;
    private TaskQueueRepository $queue;
    private TaskJobLifecycleRepository $lifecycle;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $this->logger = new SpyLogger();
        (new CurrentSchema($library, new SchemaDdlOperations($library, $this->logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $factory = new SqliteRunnerFactory();
        $this->jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $library, $factory, $this->logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), );
        $this->queue = new TaskQueueRepository($library, $factory, $this->logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), sameFile: new \App\Core\Files\SameFileOnDisk(null));
        $this->lifecycle = new TaskJobLifecycleRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $library,
            $factory,
            $this->logger,
            $this->queue,
            new \App\Tasks\Execution\History\JobListedFileRepository($library, $factory, $this->logger),
            self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class),
            \Tests\Support\Tasks\StoppedRunLogs::inDirectory(),
            self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class),
            self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class),
            self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class),
            new StopRecord($this->createTemporaryDirectory('job-stop') . '/absent'),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testDefaultAndMinimumListLimitsRetainTheirOrdering(): void
    {
        for ($id = 1; $id <= 202; $id++) {
            $this->db->exec("INSERT INTO jobs (id, task_key, status, result_total) VALUES ({$id}, 'scan', 'running', 1)");
        }
        $all = $this->jobs->listJobs();
        $active = $this->jobs->listActiveJobs();
        $minimum = $this->jobs->listJobs(limit: 0, offset: -5);
        $oneActive = $this->jobs->listActiveJobs(0);
        self::assertTrue($all->isSuccess());
        self::assertTrue($active->isSuccess());
        self::assertTrue($minimum->isSuccess());
        self::assertTrue($oneActive->isSuccess());
        self::assertCount(50, $all->getValue());
        self::assertCount(200, $active->getValue());
        self::assertSame([202], self::ids($minimum->getValue()));
        self::assertSame([202], self::ids($oneActive->getValue()));
        $this->db->exec("UPDATE jobs SET status = 'completed', finished_at = datetime('2026-01-01', '+' || id || ' seconds')");
        $this->db->exec('INSERT INTO runtime.job_files (job_id, media_file_id, matched) SELECT id, id, 1 FROM jobs');
        $recent = $this->jobs->listRecentCompletedWithResults();
        $capped = $this->jobs->listRecentCompletedWithResults(500);
        $least = $this->jobs->listRecentCompletedWithResults(0);
        self::assertTrue($recent->isSuccess());
        self::assertTrue($capped->isSuccess());
        self::assertTrue($least->isSuccess());
        self::assertCount(25, $recent->getValue());
        self::assertCount(100, $capped->getValue());
        self::assertSame([202], array_column($least->getValue(), 'id'));
    }

    public function testSearchTrimsTheNeedleAndMatchesInsidePathsAndTaskLabels(): void
    {
        StoredRuns::open($this->db);
        $this->db->exec("INSERT INTO stored_runs (id, task_key, target_paths_json) VALUES
            (1, 'scan', '[\"/films/prefixNeedlesuffix.mkv\"]'),
            (2, 'named-task', '[\"/other.mkv\"]'), (3, 'other', '[\"/unrelated.mkv\"]')");
        $matches = $this->jobs->listJobs(search: ' Needle ', matchingTaskKeys: ['named-task']);
        $count = $this->jobs->countJobs(search: ' Needle ', matchingTaskKeys: ['named-task']);
        $unfiltered = $this->jobs->countJobs(search: '   ');
        self::assertTrue($matches->isSuccess());
        self::assertTrue($count->isSuccess());
        self::assertTrue($unfiltered->isSuccess());
        self::assertSame([2, 1], self::ids($matches->getValue()));
        self::assertSame(2, $count->getValue());
        self::assertSame(3, $unfiltered->getValue());
    }

    public function testQuietWorkersRespectTheCutoffAndQueuedWorkCountsAsUnfinished(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid, updated_at) VALUES
            (1, 'scan', 'running', 123, '2026-01-01 00:00:00'),
            (2, 'scan', 'running', 124, '2026-01-03 00:00:00'),
            (3, 'scan', 'queued', NULL, '2026-01-01 00:00:00')");
        $quiet = $this->jobs->quietRunningJobs('2026-01-02 00:00:00');
        $unfinished = $this->jobs->countActiveByTaskKey('scan');
        self::assertTrue($quiet->isSuccess());
        self::assertTrue($unfinished->isSuccess());
        self::assertSame([1], self::ids($quiet->getValue()));
        self::assertSame(3, $unfinished->getValue());
    }

    public function testScheduleRunsClampTheLimitAndKeepFileAccounting(): void
    {
        $this->db->exec("INSERT INTO schedules (id, task_key, schedule_name, next_due_at) VALUES (1, 'scan', 'Nightly', '2026-01-01')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, schedule_id, started_at, finished_at, result_total, result_changed) VALUES
            (1, 'scan', 'completed', 1, '2026-01-01 01:00:00', '2026-01-01 01:00:10', 12, 3),
            (2, 'scan', 'completed_with_errors', 1, '2026-01-02 01:00:00', '2026-01-02 01:00:20', 24, 5)");
        $runs = $this->jobs->scheduleRuns(1, 0);
        self::assertTrue($runs->isSuccess());
        self::assertCount(1, $runs->getValue());
        self::assertSame(['2026-01-02 01:00:00', '2026-01-02 01:00:20', 24, 5], [
            $runs->getValue()[0]->startedAt, $runs->getValue()[0]->finishedAt,
            $runs->getValue()[0]->fileCount, $runs->getValue()[0]->changed,
        ]);
    }

    public function testPathQueriesPreserveBindingsAndSkipDifferentPlans(): void
    {
        StoredRuns::open($this->db);
        $this->db->exec("INSERT INTO stored_runs (id, task_key, status, target_paths_json, plan_json) VALUES
            (1, 'scan', 'running', '[\"/media/show\"]', '{}'),
            (2, 'scan', 'queued', '[\"/media/show\"]', '{\"mode\":1}'),
            (3, 'scan', 'queued', '[\"/media/show\"]', '{\"mode\":2}')");
        $active = $this->queue->hasActiveJobForPath(' /media/show/episode.mkv ', [' scan '], [1]);
        $excluded = $this->queue->hasActiveJobForPath('/media/show', ['scan'], [1, 2, 3]);
        $sibling = $this->queue->hasActiveJobForPath('/media/show-other', ['scan']);
        $equal = $this->queue->hasActiveJobForPath('/media/show', ['scan']);
        $queued = $this->queue->findQueuedJobForPath('/media/show/', [' scan '], ['mode' => 2], []);
        $listed = $this->queue->listQueuedJobsByTaskKeys(['', ' scan '], 0);
        self::assertTrue($active->isSuccess());
        self::assertTrue($excluded->isSuccess());
        self::assertTrue($sibling->isSuccess());
        self::assertTrue($equal->isSuccess());
        self::assertTrue($queued->isSuccess());
        self::assertTrue($listed->isSuccess());
        self::assertTrue($active->getValue());
        self::assertFalse($excluded->getValue());
        self::assertFalse($sibling->getValue());
        self::assertTrue($equal->getValue());
        self::assertSame(3, $queued->getValue());
        self::assertCount(1, $listed->getValue());
        $listedJob = $listed->getValue()[0];
        self::assertInstanceOf(TaskJob::class, $listedJob);
        self::assertSame(2, $listedJob->id);
    }

    public function testStaleAndOwnLocksAreReclaimedButLiveConflictsRollBack(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid) VALUES
            (1, 'first', 'queued', NULL), (2, 'second', 'queued', NULL),
            (3, 'old', 'completed', 0), (4, 'live', 'running', 0)");
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/one', 1), ('/two', 3), ('/live', 4)");
        $claimed = $this->queue->claimQueuedJobWithPathLocks(1, NoSuchProcess::PID, ['/one', '/two']);
        self::assertTrue($claimed->isSuccess());
        self::assertTrue($claimed->getValue());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks WHERE job_id = 1'));
        $blocked = $this->queue->claimQueuedJobWithPathLocks(2, NoSuchProcess::OTHER_PID, ['/two', '/live']);
        self::assertTrue($blocked->isSuccess());
        self::assertFalse($blocked->getValue());
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 2'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM job_path_locks WHERE job_id = 2'));
        $this->queue->releasePathLocks(1);
        self::assertSame('/live', $this->db->querySingle('SELECT path FROM job_path_locks'));
    }

    public function testCreationDefaultsAndSparseSnapshotsPersistWithoutBorrowedState(): void
    {
        $created = $this->lifecycle->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key' => 'scan', 'schedule_id' => 0,
            'preset_snapshots' => [4 => ['preset_name' => 'First', 'task_key' => 'scan'], 8 => ['preset_name' => 'Second', 'task_key' => 'other']],
        ]);
        self::assertTrue($created->isSuccess());
        self::assertSame(['scan', 0, 0, null], array_values((array) $this->db->querySingle(
            'SELECT task_key, percent, writer_handover, schedule_id FROM jobs',
            true,
        )));
        self::assertSame('0:scan,1:other', $this->db->querySingle("SELECT group_concat(position || ':' || task_key) FROM job_preset_snapshots"));
    }

    public function testSnapshotFailureRollsBackTheJobAndEarlierSnapshots(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_snapshot BEFORE INSERT ON job_preset_snapshots
            WHEN NEW.position = 1 BEGIN SELECT RAISE(ABORT, 'snapshot refused'); END");
        $created = $this->lifecycle->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key' => 'scan', 'preset_snapshots' => [['preset_name' => 'First'], ['preset_name' => 'Second']],
        ]);
        self::assertTrue($created->isDatabaseFailure());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM job_preset_snapshots'));
    }

    public function testFailureCauseAndDeadlineValuesReachOnlyTheirSelectedJob(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (1, 'scan', 'running'), (2, 'other', 'completed')");
        self::assertSucceeded($this->lifecycle->updateDeadline(1, 900, 'limit'));
        self::assertSame([900, 'limit'], array_values((array) $this->db->querySingle('SELECT deadline_clock, deadline_reason FROM jobs WHERE id = 1', true)));
        self::assertSucceeded($this->lifecycle->markFinished(1, 'failed', 'offline', FailureCause::Internet));
        self::assertSame('internet', $this->db->querySingle('SELECT failure_cause FROM jobs WHERE id = 1'));
        self::assertSucceeded($this->lifecycle->updateDeadline(2, 900, 'ignored'));
        self::assertNull($this->db->querySingle('SELECT deadline_clock FROM jobs WHERE id = 2'));
        self::assertSucceeded($this->lifecycle->updateDeadline(1, null, null));
        self::assertSame([null, null], array_values((array) $this->db->querySingle('SELECT deadline_clock, deadline_reason FROM jobs WHERE id = 1', true)));
    }

    public function testOutputLinksAndPathRebindingAcceptTheFirstPositiveIdentity(): void
    {
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, file_path) VALUES (1, 1, '/first'), (1, 0, '/unresolved')");
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, job_file_id) VALUES (1, 1, 1, 1), (1, 2, 0, 2)');
        $linked = $this->lifecycle->updateJobFileOutputs(1, 1, [11, 12]);
        $rebound = $this->lifecycle->rebindJobFileByPath(1, '/unresolved', 2);
        self::assertTrue($linked->isSuccess());
        self::assertTrue($rebound->isSuccess());
        self::assertSame(1, $linked->getValue());
        self::assertSame(1, $rebound->getValue());
        self::assertSame('[11,12]', $this->db->querySingle('SELECT output_media_file_ids_json FROM runtime.job_files WHERE media_file_id = 1'));
        self::assertSame(2, $this->db->querySingle("SELECT media_file_id FROM runtime.job_files WHERE file_path = '/unresolved'"));
        self::assertSame(2, $this->db->querySingle('SELECT media_file_id FROM runtime.job_listed_files WHERE job_id = 1 AND seq = 2'));
        foreach ([$this->lifecycle->updateJobFileOutputs(0, 1, [11]), $this->lifecycle->updateJobFileOutputs(1, 0, [11]),
            $this->lifecycle->rebindJobFileByPath(0, '/first', 1), $this->lifecycle->rebindJobFileByPath(1, '/first', 0)] as $result) {
            self::assertTrue($result->isSuccess());
            self::assertSame(0, $result->getValue());
        }
    }

    /**
     * @param list<TaskJob> $jobs
     * @return list<int>
     */
    private static function ids(array $jobs): array
    {
        return array_map(static fn(TaskJob $job): int => $job->id, $jobs);
    }
}
