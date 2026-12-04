<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\JobDeadlineDuty;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/** Exercises deadline persistence, selection and terminal file cleanup on real SQLite. */
final class JobDeadlineDutyTest extends TestCase
{
    use AssertsResults;

    public function testFractionalTickWaitRoundsUpUntilTheBoundary(): void
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('pastDeadlines')->willReturn(Result::successWithArray([]));
        $duty = new JobDeadlineDuty($jobs, $this->lifecycle, self::createStub(TaskLifecycleService::class), self::createStub(MercurePublisher::class), $this->clock, $this->handler);
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
        $this->clock->advance(0.25);
        self::assertSame(60, $duty->secondsUntilNextTick());
        $this->clock->advance(59.5);
        self::assertSame(1, $duty->secondsUntilNextTick());
        $this->clock->advance(0.25);
        self::assertSame(0, $duty->secondsUntilNextTick());
    }

    private SqliteConnection $db;
    private TaskJobRepository $jobs;
    private TaskJobLifecycleRepository $lifecycle;
    private ResultHandler $handler;
    private SettableMonotonicClock $clock;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = $this->logger = new SpyLogger();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $factory = new SqliteRunnerFactory();
        $this->jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $factory, $logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($logger), );
        $this->lifecycle = new TaskJobLifecycleRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $factory, $logger, new TaskQueueRepository($main, $factory, $logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($logger), sameFile: new \App\Core\Files\SameFileOnDisk(null)), new \App\Tasks\Execution\History\JobListedFileRepository($main, $factory, $logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        $this->handler = new ResultHandler($logger);
        $this->clock = new SettableMonotonicClock();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function seed(?int $overdueSeconds = null, ?int $pid = null): int
    {
        $created = $this->lifecycle->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'system-test']);
        self::assertTrue($created->isSuccess());
        $id = $created->getValue();
        self::assertTrue($this->lifecycle->markRunning($id)->isSuccess());
        $worker = $pid ?? getmypid();
        self::assertIsInt($worker);
        self::assertTrue($this->lifecycle->updateWorkerPid($id, ProcessIdentity::of($worker))->isSuccess());
        if ($overdueSeconds !== null) {
            self::assertTrue($this->lifecycle->updateDeadline($id, (int) $this->clock->now() - $overdueSeconds, 'Stopped after 5 seconds, the time limit per run.')->isSuccess());
        }
        return $id;
    }

    public function testIdleAndWaitingTicksProduceNoLogEntries(): void
    {
        $dead = $this->seed(400, 2_147_483_647);
        $tasks = self::createMock(TaskLifecycleService::class);
        $tasks->expects(self::never())->method('terminateProcess');
        $publisher = self::createMock(MercurePublisher::class);
        $publisher->expects(self::never())->method('publishJobQueued');
        $duty = new JobDeadlineDuty($this->jobs, $this->lifecycle, $tasks, $publisher, $this->clock, $this->handler);
        $this->logger->entries = [];

        for ($second = 0; $second < 180; $second++) {
            $result = $duty->tick()->log($this->handler, __METHOD__);
            self::assertFalse($result->isFailure());
            $this->clock->advance(1);
        }

        self::assertSame([], $this->logger->entries);
        self::assertSame('running', $this->jobs->getById($dead)->getValue()->status);
    }

    public function testDeadlinePersistenceProducesNoLogEntries(): void
    {
        $id = $this->seed();
        $deadline = new TaskDeadline($this->clock);
        $deadline->bindJob($id, $this->lifecycle, $this->handler);
        $this->logger->entries = [];

        $deadline->beginBatchRun(1000, 5);
        $deadline->beginFile();
        self::assertNotNull($this->jobs->getById($id)->getValue()->deadlineClock);
        $deadline->endFile();
        $deadline->releaseJob();
        self::assertNull($this->jobs->getById($id)->getValue()->deadlineClock);

        self::assertSame([], $this->logger->entries);
    }

    public function testDeadlinePersistenceFailureStillLogs(): void
    {
        $id = $this->seed();
        self::assertTrue($this->db->exec('PRAGMA query_only = ON'));
        $deadline = new TaskDeadline($this->clock);
        $deadline->bindJob($id, $this->lifecycle, $this->handler);
        $this->logger->entries = [];

        $deadline->beginBatchRun(1000, 5);

        self::assertNotEmpty($this->logger->messagesAt(LogLevel::Warning));
        self::assertNull($this->jobs->getById($id)->getValue()->deadlineClock);
    }

    public function testDeadlineQueryFailureStillLogs(): void
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('pastDeadlines')->willReturn(Result::databaseFailure('Deadline query failed.'));
        $tasks = self::createMock(TaskLifecycleService::class);
        $tasks->expects(self::never())->method('terminateProcess');
        $publisher = self::createMock(MercurePublisher::class);
        $publisher->expects(self::never())->method('publishJobQueued');
        $duty = new JobDeadlineDuty($jobs, $this->lifecycle, $tasks, $publisher, $this->clock, $this->handler);
        $this->logger->entries = [];

        self::assertTrue($duty->tick()->log($this->handler, __METHOD__)->isFailure());
        self::assertSame(['Deadline query failed.'], $this->logger->messagesAt(LogLevel::Error));
    }

    public function testBackstopKillsOnlyAliveWorkersBeyondGraceAndSkipsUnresolvedFiles(): void
    {
        $overdue = $this->seed(SettingsRegistry::TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS + 10);
        $inside = $this->seed(SettingsRegistry::TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS - 10);
        $unlimited = $this->seed();
        $dead = $this->seed(SettingsRegistry::TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS + 10, 2_147_483_647);
        self::assertSame(1, self::assertSucceeded($this->lifecycle->seedJobFiles($overdue, [['mediaFileId' => 0, 'path' => '/test']])));
        $tasks = $this->createMock(TaskLifecycleService::class);
        $tasks->expects(self::once())->method('terminateProcess')->with(self::callback(static fn(ProcessIdentity $worker): bool => $worker->pid === getmypid() && $worker->startMark !== ''))->willReturn(true);
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())->method('publishJobQueued')->with($overdue, 'system-test', 'failed')->willReturn(Result::success());
        $duty = new JobDeadlineDuty($this->jobs, $this->lifecycle, $tasks, $publisher, $this->clock, $this->handler);
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->log($this->handler, __METHOD__)->isSuccess());
        self::assertContains('Stopped overdue task worker #' . $overdue . '.', $this->logger->messagesAt(LogLevel::Info));
        $finished = $this->jobs->getById($overdue)->getValue();
        self::assertSame('failed', $finished->status);
        self::assertSame('Stopped after 5 seconds, the time limit per run. The task did not stop on its own.', $finished->errorMessage);
        self::assertNull($finished->deadlineClock);
        self::assertNotNull($finished->finishedAt);
        self::assertSame('skipped', $this->db->querySingle('SELECT status FROM runtime.job_files'));
        self::assertSame(4, $this->db->querySingle('SELECT state FROM runtime.job_listed_files'));
        foreach ([$inside, $unlimited, $dead] as $id) {
            self::assertSame('running', $this->jobs->getById($id)->getValue()->status);
        }
        self::assertSame(60, $duty->secondsUntilNextTick());
        $this->clock->advance(30);
        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame(30, $duty->secondsUntilNextTick());
        $duty->shutdown();
    }

    /**
     * A worker's stored limit is a reading of the steady clock, so a duty that starts on a machine
     * whose time of day has moved by a year since reads the same time left.
     */
    public function testAClockSetForwardStopsNoRun(): void
    {
        $this->clock->advance(5000);
        $id = $this->seed();
        $deadline = new TaskDeadline($this->clock);
        $deadline->bindJob($id, $this->lifecycle, $this->handler);
        $deadline->beginBatchRun(0, 3600);
        $deadline->beginFile();
        $limit = SettingsRegistry::TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS + SettingsRegistry::TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS;
        self::assertSame((int) $this->clock->now() + 3600 + SettingsRegistry::TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS, $this->db->querySingle('SELECT deadline_clock FROM jobs'));
        $tasks = self::createMock(TaskLifecycleService::class);
        $tasks->expects(self::once())->method('terminateProcess')->willReturn(true);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());
        $duty = new JobDeadlineDuty($this->jobs, $this->lifecycle, $tasks, $publisher, $this->clock, $this->handler);

        $this->clock->advance(3600 + $limit - 1);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame('running', $this->jobs->getById($id)->getValue()->status);

        $this->clock->advance(60);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame('failed', $this->jobs->getById($id)->getValue()->status);
    }

    public function testFailedTerminationKeepsTheJobRunning(): void
    {
        $id = $this->seed(400);
        $tasks = $this->createMock(TaskLifecycleService::class);
        $tasks->expects(self::once())->method('terminateProcess')->willReturn(false);
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::never())->method('publishJobQueued');
        $duty = new JobDeadlineDuty($this->jobs, $this->lifecycle, $tasks, $publisher, $this->clock, $this->handler);
        self::assertTrue($duty->tick()->log($this->handler, __METHOD__)->isFailure());
        self::assertContains('Could not stop overdue task worker #' . $id . '.', $this->logger->messagesAt(LogLevel::Error));
        self::assertSame('running', $this->jobs->getById($id)->getValue()->status);
    }

    /** A file bookkeeping failure does not strand a worker that the backstop already stops. */
    public function testFailedFileSweepStillFinalizesTheStoppedWorker(): void
    {
        $id = $this->seed(400);
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->method('requestStopOfOverdueRun')->willReturnCallback(fn(int $jobId, ProcessIdentity $worker, int $clock): Result
            => $this->lifecycle->requestStopOfOverdueRun($jobId, $worker, $clock));
        $lifecycle->expects(self::once())->method('updateDeadline')->with($id, null, null)
            ->willReturn(Result::successWithInt(1));
        $lifecycle->expects(self::once())->method('finalizeUnresolvedJobFiles')->with($id, 'failed')
            ->willReturn(Result::databaseFailure('File bookkeeping failed.'));
        $lifecycle->expects(self::once())->method('markFinished')->with(
            $id,
            'failed',
            'Stopped after 5 seconds, the time limit per run. The task did not stop on its own.',
        )
            ->willReturnCallback(fn(int $jobId, string $status, string $reason): Result
                => $this->lifecycle->markFinished($jobId, $status, $reason));
        $tasks = $this->createMock(TaskLifecycleService::class);
        $tasks->expects(self::once())->method('terminateProcess')->with(self::callback(static fn(ProcessIdentity $worker): bool => $worker->pid === getmypid() && $worker->startMark !== ''))->willReturn(true);
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())->method('publishJobQueued')->with($id, 'system-test', 'failed')
            ->willReturn(Result::success());
        $duty = new JobDeadlineDuty($this->jobs, $lifecycle, $tasks, $publisher, $this->clock, $this->handler);
        $this->logger->entries = [];

        self::assertTrue($duty->tick()->log($this->handler, __METHOD__)->isSuccess());
        $finished = $this->jobs->getById($id);
        self::assertTrue($finished->isSuccess());
        self::assertSame('failed', $finished->getValue()->status);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Error));
    }

    public function testADeadlineThatChangedAfterSelectionIsLeftRunning(): void
    {
        $id = $this->seed(400);
        $old = $this->jobs->getById($id)->getValue();
        self::assertTrue($this->lifecycle->updateDeadline($id, (int) $this->clock->now() + 30, 'Next file')->isSuccess());
        $current = $this->jobs->getById($id);
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('pastDeadlines')->willReturn(Result::successWithArray([$old]));
        $jobs->method('getById')->willReturn($current);
        $tasks = $this->createMock(TaskLifecycleService::class);
        $tasks->expects(self::never())->method('terminateProcess');
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::never())->method('publishJobQueued');
        $duty = new JobDeadlineDuty($jobs, $this->lifecycle, $tasks, $publisher, $this->clock, $this->handler);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame('running', $this->jobs->getById($id)->getValue()->status);
    }

    /**
     * A run that ends between the duty's read and its signal leaves its worker alone, because
     * that worker drains the queue on one process and may already be running the next run.
     * The worker here is a process this test starts, so the one process a wrong signal would
     * end is its own, and the stand-in for the signal ends it the way the real one would.
     */
    public function testARunThatEndsBetweenTheReadAndTheSignalKeepsItsWorkersNextRun(): void
    {
        $child = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            $pid = proc_get_status($child)['pid'];
            $worker = ProcessIdentity::none();
            for ($attempt = 0; $attempt < 50 && $worker->startMark === ''; $attempt++) {
                usleep(100_000);
                $worker = ProcessIdentity::of($pid);
            }
            self::assertSame(\App\Core\Process\ProcessPresence::Running, $worker->presenceBySpawning());
            $overdue = $this->seed(SettingsRegistry::TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS + 10, $pid);
            $read = $this->jobs->getById($overdue)->getValue();
            $next = $this->seed(null, $pid);
            // The duty reads the run while it is still going, and so does any read it makes
            // again. Right after its reads the run ends, and its worker takes the next run.
            $jobs = self::createStub(TaskJobRepository::class);
            $jobs->method('pastDeadlines')->willReturnCallback(function () use ($overdue, $read): Result {
                self::assertTrue($this->lifecycle->markFinished($overdue, 'completed')->isSuccess());

                return Result::successWithArray([$read]);
            });
            $jobs->method('getById')->willReturn(Result::successWithObject($read));
            $tasks = self::createStub(TaskLifecycleService::class);
            $tasks->method('terminateProcess')->willReturnCallback(static function () use ($child): bool {
                return proc_terminate($child);
            });
            $publisher = self::createStub(MercurePublisher::class);
            $publisher->method('publishJobQueued')->willReturn(Result::success());
            $duty = new JobDeadlineDuty($jobs, $this->lifecycle, $tasks, $publisher, $this->clock, $this->handler);

            self::assertTrue($duty->tick()->log($this->handler, __METHOD__)->isSuccess());

            self::assertTrue(proc_get_status($child)['running']);
            self::assertSame('completed', $this->jobs->getById($overdue)->getValue()->status);
            self::assertSame('running', $this->jobs->getById($next)->getValue()->status);
        } finally {
            proc_terminate($child);
            array_map(fclose(...), $pipes);
            proc_close($child);
        }
    }

    /**
     * The duty stores a stop request on the run before it signals the worker, so a worker
     * whose run ends in that moment reads the request and takes no other run.
     */
    public function testTheDutyStoresAStopRequestBeforeItSignals(): void
    {
        $id = $this->seed(SettingsRegistry::TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS + 10);
        $tasks = $this->createMock(TaskLifecycleService::class);
        $tasks->expects(self::once())->method('terminateProcess')->willReturnCallback(function () use ($id): bool {
            self::assertTrue(self::assertSucceeded($this->lifecycle->isCancelRequested($id)));

            return true;
        });
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());
        $duty = new JobDeadlineDuty($this->jobs, $this->lifecycle, $tasks, $publisher, $this->clock, $this->handler);

        self::assertTrue($duty->tick()->log($this->handler, __METHOD__)->isSuccess());

        self::assertSame('failed', $this->jobs->getById($id)->getValue()->status);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function limits(): iterable
    {
        yield 'file alone' => [0, 5, 'file'];
        yield 'run alone' => [5, 0, 'run'];
        yield 'file earlier by more than the headroom' => [1000, 5, 'file'];
        // The run deadline lies inside the file deadline's headroom, so the stored value is
        // the run's own and the backstop names it.
        yield 'file earlier within the headroom' => [10, 5, 'run'];
        yield 'run earlier' => [5, 10, 'run'];
        yield 'tie' => [5, 5, 'run'];
    }

    #[DataProvider('limits')]
    public function testPersistsEarlierLimitAndClearsFileAndRunBoundaries(int $run, int $file, string $scope): void
    {
        $id = $this->seed();
        $deadline = new TaskDeadline($this->clock);
        $deadline->bindJob($id, $this->lifecycle, $this->handler);
        $deadline->beginBatchRun($run, $file);
        $runAt = $this->jobs->getById($id)->getValue()->deadlineClock;
        $deadline->beginFile();
        $job = $this->jobs->getById($id)->getValue();
        self::assertNotNull($job->deadlineClock);
        self::assertStringContainsString('the time limit per ' . $scope . '.', $job->deadlineReason ?? '');
        $deadline->endFile();
        $deadline->endBatch(2);
        self::assertSame($runAt, $this->jobs->getById($id)->getValue()->deadlineClock);
        self::assertTrue($this->lifecycle->markFinished($id, 'completed')->isSuccess());
        $deadline->releaseJob();
        self::assertNull($this->jobs->getById($id)->getValue()->deadlineClock);
        self::assertNull($this->jobs->getById($id)->getValue()->deadlineReason);
    }

    public function testUnlimitedRunNeverWritesADeadline(): void
    {
        $repository = $this->createMock(TaskJobLifecycleRepository::class);
        $repository->expects(self::never())->method('updateDeadline');
        $deadline = new TaskDeadline($this->clock);
        $deadline->bindJob(1, $repository, $this->handler);
        $deadline->beginBatchRun(0, 0);
        $deadline->beginFile();
        $deadline->endFile();
        $deadline->releaseJob();
    }
}
