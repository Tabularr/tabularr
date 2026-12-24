<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Background\WorkPause;
use App\Core\Database\DatabaseCompaction;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Background\HeldWorkPause;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\ToolAvailabilityFactory;

/**
 * resumePendingJobs() is the boot/reboot recovery entry point the scheduler calls
 * every tick: nothing else drains the queue without a fresh launch, a finishing
 * worker, or a due schedule, so a box that reboots with jobs already queued would
 * otherwise sit idle. It must (a) force an orphan reconcile. Flipping the
 * dead-worker 'running' ghosts a reboot leaves. And (b) drain every eligible
 * queued job by spawning a worker for it.
 */
final class TaskHandlerResumeTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /**
     * The library this test's paths are in. TaskHandler refuses a launch naming a target
     * outside every configured root, so a fixture path has to be inside one.
     *
     * @var list<string>
     */
    private const array LIBRARY_ROOTS = ['/media'];

    /** @var TaskJobLifecycleRepository&MockObject */
    private TaskJobLifecycleRepository $lifecycleRepo;
    /** @var QueuedJobGate&Stub */
    private QueuedJobGate $gate;
    /** @var TaskWorkerLauncher&MockObject */
    private TaskWorkerLauncher $launcher;
    /** @var Config&Stub */
    private Config $config;

    protected function setUp(): void
    {
        $this->lifecycleRepo = $this->createMock(TaskJobLifecycleRepository::class);
        $this->gate = self::createStub(QueuedJobGate::class);
        $this->launcher = $this->createMock(TaskWorkerLauncher::class);
        $this->config = self::createStub(Config::class);
        // Bound the drain loop's iteration count.
        $this->config->method('maxParallelTasks')->willReturn(4);
        $this->gate->method('allTaskKeys')->willReturn(['test-task']);
    }

    public function testForcesReconcileThenDrainsNothingWhenQueueEmpty(): void
    {
        // The reconcile must be FORCED (true). An unforced call would be a guarded
        // no-op on the long-lived scheduler after its first tick, so reboot ghosts
        // would never clear.
        $this->lifecycleRepo->expects($this->once())
            ->method('reconcileOrphanedActiveJobs')
            ->with(true)
            ->willReturn(Result::successWithInt(0));

        // Nothing eligible to no worker is ever spawned.
        $this->gate->method('claimNextEligible')->willReturn(null);
        $this->launcher->expects($this->never())->method('launch');

        $this->handler()->resumePendingJobs();
    }

    public function testDrainsAnEligibleQueuedJobBySpawningAWorker(): void
    {
        $this->lifecycleRepo->expects($this->once())
            ->method('reconcileOrphanedActiveJobs')
            ->with(true)
            ->willReturn(Result::successWithInt(0));

        // One eligible job on the first claim, then nothing. The loop drains it and stops.
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id'                => 909,
            'task_key'           => 'test-task',
            'status'            => 'starting',
            'target_paths_json' => json_encode(['/media/x.mkv']),
        ]));
        $this->gate->method('claimNextEligible')
            ->willReturnOnConsecutiveCalls($job, null);

        // The queued job is handed to the worker launcher and its PID recorded.
        $this->launcher->expects($this->once())
            ->method('launch')
            ->with(909)
            ->willReturn(Result::successWithInt(NoSuchProcess::PID));
        $this->lifecycleRepo->expects($this->once())
            ->method('recordStartedWorker')
            ->with(909, self::callback(static fn(ProcessIdentity $worker): bool => $worker->pid === NoSuchProcess::PID))
            ->willReturn(Result::successWithInt(1));

        $this->handler()->resumePendingJobs();
    }

    /**
     * A stop that ended a run's worker starts the runs that wait without the sweep of orphaned
     * runs, which spawns a probe for every run that holds a worker.
     */
    public function testStartingTheWaitingRunsDrainsTheQueueWithoutTheSweep(): void
    {
        $this->lifecycleRepo->expects($this->never())->method('reconcileOrphanedActiveJobs');
        $this->gate->method('claimNextEligible')->willReturnOnConsecutiveCalls(
            self::assertSucceeded(TaskJob::fromRow(['id' => 913, 'task_key' => 'test-task', 'status' => 'starting'])),
            null,
        );
        $this->launcher->expects(self::once())->method('launch')->with(913)->willReturn(Result::successWithInt(NoSuchProcess::PID));
        $this->lifecycleRepo->method('recordStartedWorker')->willReturn(Result::successWithInt(1));

        $this->handler()->startWaitingRuns();
    }

    /**
     * A preview shares its data root with other servers, so it neither queues a job nor runs
     * one that another server queued.
     */
    public function testAServerThatRunsNoJobsDrainsNothingAndLaunchesNothing(): void
    {
        $this->lifecycleRepo->expects($this->never())->method('reconcileOrphanedActiveJobs');
        $this->lifecycleRepo->expects($this->never())->method('createJob');
        $this->launcher->expects($this->never())->method('launch');
        $this->gate->method('claimNextEligible')->willReturn(self::assertSucceeded(TaskJob::fromRow([
            'id' => 909,
            'task_key' => 'test-task',
            'status' => 'starting',
            'target_paths_json' => json_encode(['/media/x.mkv']),
        ])));

        putenv('APP_DISABLE_JOBS=1');
        try {
            $handler = $this->handler();
            $handler->resumePendingJobs();
            $handler->startWaitingRuns();
            $refused = $handler->launch(['task_key' => 'test-task']);
            $deferred = $handler->launchDeferred(['task_key' => 'test-task']);
        } finally {
            putenv('APP_DISABLE_JOBS');
        }

        self::assertTrue($refused->isFailure());
        self::assertSame('This server runs no jobs, because APP_DISABLE_JOBS is set.', $refused->getMessage());
        self::assertSame(LogLevel::Debug, $refused->getLogLevel(), 'A page render launches too, and a warning would be an Events row.');
        self::assertTrue($deferred->isFailure());
    }

    /**
     * A launch somebody asked for waits until the database is compacted before it writes anything,
     * so it queues its run rather than fail with "database is locked", and a launch a page makes as
     * it is drawn does not hold the page up.
     */
    public function testALaunchWaitsUntilTheDatabaseIsCompacted(): void
    {
        $lock = $this->createTemporaryDirectory('launch-pause') . '/compaction.lock';
        $script = dirname($lock) . '/hold.php';
        file_put_contents($script, '<?php $lock = fopen($argv[1], "c"); flock($lock, LOCK_EX); echo "held\n"; sleep(1);');
        $holder = proc_open([PHP_BINARY, $script, $lock], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($holder);
        self::assertSame("held\n", fgets($pipes[1]));
        $compaction = new DatabaseCompaction($lock);
        $underWay = [];
        $this->launcher->expects(self::never())->method('launch');
        $this->lifecycleRepo->expects(self::exactly(2))->method('reconcileOrphanedActiveJobs')->willReturnCallback(static function () use ($compaction, &$underWay): Result {
            $underWay[] = $compaction->isUnderWay();

            return Result::databaseFailure('The launch goes no further in this test.');
        });
        $handler = $this->handler(workPause: new WorkPause($compaction));

        self::assertTrue($handler->launchDeferred(['task_key' => 'test-task'])->isFailure());
        self::assertTrue($handler->launch(['task_key' => 'test-task'])->isFailure());
        proc_close($holder);

        self::assertSame([true, false], $underWay);
    }

    /** A launch from a page is told of a compaction that takes long, rather than hold a web worker through it. */
    public function testALaunchFromAPageIsToldOfALongCompaction(): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->createTemporaryDirectory('launch-told'), sinceSeconds: 60);
        $this->lifecycleRepo->expects(self::never())->method('reconcileOrphanedActiveJobs');
        $this->launcher->expects(self::never())->method('launch');

        $answer = $this->handler(workPause: $pause)->launch(['task_key' => 'test-task']);
        $holder->end();

        self::assertTrue($answer->isFailure());
        self::assertSame('Tabularr is compacting its database, so it cannot take a new task until that has finished. Try again in a few minutes.', $answer->asAnswer()->getMessage(), 'the page shows the reason rather than that the database reported an error');
    }

    /** The run is a row of the main database, so it is queued while runtime.db is compacted, and starts afterwards. */
    public function testALaunchIsTakenWhileOnlyTheRuntimeDatabaseIsCompacted(): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->createTemporaryDirectory('launch-taken'), sinceSeconds: 60, database: 'runtime');
        $this->lifecycleRepo->expects(self::once())->method('reconcileOrphanedActiveJobs')->willReturn(Result::databaseFailure('The launch goes no further in this test.'));
        $this->launcher->expects(self::never())->method('launch');

        self::assertTrue($this->handler(workPause: $pause)->launch(['task_key' => 'test-task'])->isFailure());
        $holder->end();
    }

    private function handler(?TaskQueueRepository $queue = null, ?WorkPause $workPause = null): TaskHandler
    {
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            self::createStub(TaskRegistry::class),
            self::createStub(TaskJobRepository::class),
            $this->lifecycleRepo,
            $queue ?? self::createStub(TaskQueueRepository::class),
            self::createStub(TaskPresetRepository::class),
            $this->launcher,
            self::createStub(MediaFileRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $publisher,
            $this->config,
            $this->gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
            workPause: $workPause,
        );
    }

    /**
     * A spawn that reports no pid, as on Windows, still records that the launcher's part is
     * done, with no worker. A worker that claimed a script job and handed it over here then
     * leaves no pid of its own on the run, which the sweep of orphaned runs would read as the
     * run's worker gone once it exits, and the fresh worker records itself.
     */
    public function testASpawnThatReportsNoPidRecordsNoWorker(): void
    {
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $claimed = self::assertSucceeded(TaskJob::fromRow(['id' => 912, 'task_key' => 'test-task', 'status' => 'starting', 'worker_pid' => 4242]));
        $this->gate->method('claimNextEligible')->willReturnOnConsecutiveCalls($claimed, null);
        $this->launcher->expects(self::once())->method('launch')->with(912)->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->expects(self::once())->method('recordStartedWorker')
            ->with(912, self::callback(static fn(ProcessIdentity $worker): bool => !$worker->isSet()))->willReturn(Result::successWithInt(1));

        $this->handler()->resumePendingJobs();
    }

    /** A failed spawn requeues its claim while the next eligible job starts. */
    public function testFailedSpawnRequeuesTheClaimAndContinuesDraining(): void
    {
        $this->lifecycleRepo->expects(self::once())->method('reconcileOrphanedActiveJobs')
            ->with(true)->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->expects(self::once())->method('recordStartedWorker')
            ->with(911, self::callback(static fn(ProcessIdentity $worker): bool => $worker->pid === NoSuchProcess::PID))->willReturn(Result::successWithInt(1));
        $first = self::assertSucceeded(TaskJob::fromRow(['id' => 910, 'task_key' => 'test-task', 'status' => 'starting']));
        $second = self::assertSucceeded(TaskJob::fromRow(['id' => 911, 'task_key' => 'test-task', 'status' => 'starting']));
        $this->gate->method('claimNextEligible')->willReturnOnConsecutiveCalls($first, $second, null);
        $this->launcher->expects(self::exactly(2))->method('launch')
            ->willReturnOnConsecutiveCalls(Result::runtimeFailure('Spawn failed.'), Result::successWithInt(NoSuchProcess::PID));
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('requeueClaimedJob')->with(910)->willReturn(Result::successWithBool(true));
        $this->handler($queue)->resumePendingJobs();
    }

}
