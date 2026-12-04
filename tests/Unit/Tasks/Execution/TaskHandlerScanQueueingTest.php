<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\JoinedScan;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\User\Convert\CleanTrackTitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Queueing scan actions behind a running scan.
 *
 * The Libraries page keeps its scan controls live while a scan runs, so a second
 * action can be lined up behind the first instead of being locked out. Two
 * launch-time properties are what make that safe, and both fail silently if they
 * regress. The UI looks identical either way:
 *
 * - A scan-family launch RECORDS its gates on the job, which is the only channel
 * that reaches the worker. Lose the recorded copy and a queued "Force Update
 * MediaInfo" runs as a plain discovery scan. Succeeding, reporting correct
 * results, doing different work.
 * - An EXACT repeat of a launch already waiting collapses into it. Lose that and
 * every extra press stacks another full-library scan, which is precisely what
 * disabling the button is meant to prevent.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerScanQueueingTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /**
     * The library this test's paths are in. TaskHandler refuses a launch naming a target
     * outside every configured root, so a fixture path has to be inside one.
     *
     * @var list<string>
     */
    private const array LIBRARY_ROOTS = ['/media'];

    /** @var TaskRegistry&Stub */
    private TaskRegistry $registry;
    /** @var TaskJobRepository&Stub */
    private TaskJobRepository $repo;
    /** @var TaskJobLifecycleRepository&Stub */
    private TaskJobLifecycleRepository $lifecycleRepo;
    /** @var TaskQueueRepository&MockObject */
    private TaskQueueRepository $queueRepo;
    /** @var QueuedJobGate&Stub */
    private QueuedJobGate $gate;

    /**
 * The payload the job row would have been created from, captured on every
 * launch that gets that far. `null` means no job was created. Which is the
 * assertion for the collapse cases.
 *
 * @var array<string, mixed>|null
 */
    private ?array $createdJob = null;
    private bool $hasTaskConflict = false;

    protected function setUp(): void
    {
        $this->registry = self::createStub(TaskRegistry::class);
        $this->repo = self::createStub(TaskJobRepository::class);
        $this->lifecycleRepo = self::createStub(TaskJobLifecycleRepository::class);
        $this->queueRepo = $this->createMock(TaskQueueRepository::class);
        $this->gate = self::createStub(QueuedJobGate::class);
        $this->createdJob = null;

        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJob = $payload;

            return Result::successWithInt(900);
        });
        $this->queueRepo->method('countRunningByTaskKey')->willReturnCallback(
            fn(string $id): Result => Result::successWithInt($this->hasTaskConflict && $id === TaskKeys::of(DatabaseOptimizeSystemTask::class) ? 1 : 0),
        );
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('findQueuedJobForPath')->willReturn(Result::successWithInt(0));
        // No scan waits to be joined, which TaskHandlerScanJoinTest covers over real rows.
        $this->queueRepo->method('joinQueuedScan')->willReturn(Result::successWithObject(new JoinedScan()));
        $this->repo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id'                => 900,
            'task_key'           => TaskKeys::scan('scan'),
            'status'            => 'queued',
            'target_paths_json' => json_encode(['/media/Movies']),
        ]))));
        $this->gate->method('allTaskKeys')->willReturn([TaskKeys::scan('scan')]);
        $this->gate->method('claimNextEligible')->willReturn(null);
    }

    private function handler(?LoggerInterface $logger = null): TaskHandler
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            $this->registry,
            $this->repo,
            $this->lifecycleRepo,
            $this->queueRepo,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $logger ?? self::createStub(LoggerInterface::class),
            $publisher,
            $config,
            $this->gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)),
            self::createStub(WorkFolderService::class),
        );
    }

    public function testScanWaitsForOptimizeWithAQueueMessage(): void
    {
        $this->hasTaskConflict = true;
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->registry->method('conflictingTaskKeys')->willReturn([TaskKeys::of(DatabaseOptimizeSystemTask::class)]);
        $this->withActiveJobs(0);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Queued job #900 for Library Scan. It is waiting because a conflicting task is running.',
            LogCategory::forClass(TaskHandler::class),
        );
        $result = $this->handler($logger)->launch(['task_key' => TaskKeys::scan('scan'), 'target_paths' => ['/media/Movies']]);

        self::assertTrue($result->isSuccess());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertSame('The task is queued and starts when capacity frees.', $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame('queued', $payload['status']);
        self::assertSame('Waiting for a conflicting task to finish.', $this->createdJob['queue_message'] ?? null);
    }

    /**
     * A deferred launch asks for no worker, so its line names the next drain rather than a
     * capacity nothing checked, whatever else the queue holds.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('taskConflicts')]
    public function testADeferredLaunchSaysItWaitsForTheNextDrain(bool $conflict): void
    {
        $this->hasTaskConflict = $conflict;
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->registry->method('conflictingTaskKeys')->willReturn([TaskKeys::of(DatabaseOptimizeSystemTask::class)]);
        $this->withActiveJobs(0);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Queued job #900 for Library Scan. It waits for the next drain of the queue.',
            LogCategory::forClass(TaskHandler::class),
        );

        $result = $this->handler($logger)->launchDeferred(['task_key' => TaskKeys::scan('scan'), 'target_paths' => ['/media/Movies']]);

        self::assertTrue($result->isSuccess());
        self::assertSame('The task is queued and starts on the next drain of the queue.', $result->getMessage());
    }

    /** @return iterable<string, array{bool}> */
    public static function taskConflicts(): iterable
    {
        yield 'nothing else runs' => [false];
        yield 'a conflicting task runs' => [true];
    }

    /**
 * A scan-family definition with `mutatesFiles = false`, so the per-path
 * exclusivity query stays out of these tests: what gates queueing here is stated
 * explicitly per test via countActiveByTaskKey, which keeps each scenario about
 * one thing.
 */
    private function scanDefinition(string $taskKey): TaskDefinition
    {
        return new TaskDefinition(
            $taskKey,
            'App\\Tasks\\System\\LibraryScanSystemTask',
            'Library Scan',
            'desc',
            false,  // canRunParallel
            false,  // allowDuplicateWhileRunning
            1,      // parallelLimit
            TaskDefinition::SCOPE_SYSTEM,
            [],
            [],
            'fa-magnifying-glass',
            'system',
            true,   // supportsMultiSelect
            false,  // offersUndo
            [],     // resultColumns
            false,  // mutatesFiles to file-safe
            scanPreset: (new TaskRegistry())->get($taskKey)?->getScanPreset(),
        );
    }

    /** How many jobs of this task are already active (0 = the launch may start now). */
    private function withActiveJobs(int $count): void
    {
        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt($count));
    }

    // Recorded gates

    public function testAScanLaunchRecordsItsGatesOnTheJob(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(1);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::scan('scan'),
            'target_paths' => ['/media/Movies'],
            'scan_gates'   => 'force-populate-mediainfo',
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
        $this->assertSame(
            'force-populate-mediainfo',
            ((array) ($this->createdJob['options'] ?? []))['scan_gates'] ?? null,
            'A queued scan carries its gates on the job, because the job row is what reaches the worker that runs it.',
        );
    }

    /**
     * The ids Get Recent Changes from Managers and Servers carries for the folders it queues land
     * on the scan's job as engine plumbing, past the option sanitizer, because the job row is what
     * reaches the worker that runs the scan.
     */
    public function testAScanLaunchRecordsTheFeedItemIdsOnTheJob(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(1);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::scan('scan'),
            'target_paths'  => ['/media/Movies/Film'],
            'scan_gates'    => 'scan',
            'feed_item_ids' => [['jellyfin_main', '/media/Movies/Film', ['a1']]],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
        $this->assertSame(
            [['jellyfin_main', '/media/Movies/Film', ['a1']]],
            ((array) ($this->createdJob['options'] ?? []))['feed_item_ids'] ?? null,
        );
    }

    /** A launch leaves the process environment alone, so a later job in the same process never inherits its gates. */
    public function testAScanLaunchPublishesNoGatesToTheProcessEnvironment(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(0);

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::scan('scan'),
            'target_paths' => ['/media/Movies'],
            'scan_gates'   => 'scan',
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse(getenv('TASK_SCAN_GATES'));
    }

    /** A launch that names no kind records its task's own kind, so every scan job names one. */
    public function testALaunchWithoutGatesRecordsItsTasksKind(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan-and-update')));
        $this->withActiveJobs(1);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::scan('scan-and-update'),
            'target_paths' => ['/media/Movies'],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
        $this->assertSame('scan-and-update', ((array) ($this->createdJob['options'] ?? []))['scan_gates'] ?? null);
    }

    /** A scheduled Library Scan with no kind looks for the same options a watch scan of the folders records. */
    public function testALibraryScanWithoutAKindFoldsIntoAQueuedWatchScan(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(1);
        $this->queueRepo->expects($this->once())
            ->method('findQueuedDuplicateJob')
            ->with(TaskKeys::scan('scan'), ['/media/Movies'], ['scan_gates' => 'scan'], self::joinsEveryStart())
            ->willReturn(Result::successWithInt(512));

        $result = $this->handler()->launch([
            'task_key'       => TaskKeys::scan('scan'),
            'target_paths'   => ['/media/Movies'],
            'trigger_source' => 'schedule',
        ]);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        $this->assertSame(512, $value['job_id']);
        $this->assertTrue($value['deduplicated']);
        $this->assertNull($this->createdJob);
    }

    /** A Scan & Update started with no kind records its own kind, so it never matches a plain scan's options. */
    public function testAScanAndUpdateWithoutAKindNeverLooksLikeAPlainScan(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan-and-update')));
        $this->withActiveJobs(1);
        $this->queueRepo->expects($this->once())
            ->method('findQueuedDuplicateJob')
            ->with(TaskKeys::scan('scan-and-update'), ['/media/Movies'], ['scan_gates' => 'scan-and-update'], self::joinsEveryStart())
            ->willReturn(Result::successWithInt(0));

        $result = $this->handler()->launch([
            'task_key'     => TaskKeys::scan('scan-and-update'),
            'target_paths' => ['/media/Movies'],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
    }

    /** Gates are engine plumbing for the scan family only, not a key any task may carry. */
    public function testGatesAreNotRecordedOnANonScanTask(): void
    {
        $definition = new TaskDefinition(
            TaskKeys::of(CleanTrackTitles::class),
            'App\\Tasks\\User\\Convert\\CleanTrackTitles',
            'Remove Words from Track Titles',
            'desc',
            true,
            false,
            1,
            TaskDefinition::SCOPE_USER,
            [],
            [],
            'fa-bolt',
            'general',
            true,
            false,
            [],
            false,
        );
        $this->registry->method('get')->willReturn($definition);
        $this->registry->method('mutatingTaskKeys')->willReturn([]);
        $this->withActiveJobs(1);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(CleanTrackTitles::class),
            'target_paths' => ['/media/Movies'],
            'scan_gates'   => 'force-populate-mediainfo',
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
        $this->assertArrayNotHasKey('scan_gates', (array) ($this->createdJob['options'] ?? []));
    }

    // Exact-repeat collapse

    /**
     * A join test that takes a person's, a schedule's, and the watcher's queued run alike.
     *
     * @return Callback<\Closure>
     */
    private static function joinsEveryStart(): Callback
    {
        return self::callback(static fn(\Closure $mayJoin): bool => array_all(
            ['manual', 'schedule', 'watch'],
            static fn(string $origin): bool => $mayJoin(self::queuedFrom($origin)) === true,
        ));
    }

    private static function queuedFrom(string $origin): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow(['id' => 414, 'task_key' => TaskKeys::of(CleanTrackTitles::class), 'status' => 'queued', 'origin' => $origin]));
    }

    /** A trigger's launch of a user task never folds into a queued job a person started. */
    public function testATriggersLaunchOfAUserTaskCollapsesOnlyIntoATriggersJob(): void
    {
        $definition = new TaskDefinition(
            TaskKeys::of(CleanTrackTitles::class),
            'App\Tasks\User\Convert\CleanTrackTitles',
            'Remove Words from Track Titles',
            'desc',
            true,
            false,
            1,
            TaskDefinition::SCOPE_USER,
            [],
            [],
            'fa-bolt',
            'general',
            true,
            false,
            [],
            false,
        );
        $this->registry->method('get')->willReturn($definition);
        $this->registry->method('mutatingTaskKeys')->willReturn([]);
        $this->withActiveJobs(1);
        $mayJoin = null;
        $this->queueRepo->method('findQueuedDuplicateJob')
            ->willReturnCallback(static function (string $taskKey, array $paths, array $options, ?\Closure $join) use (&$mayJoin): Result {
                $mayJoin = $join;

                return Result::successWithInt(0);
            });

        $launched = $this->handler()->launch([
            'task_key'       => TaskKeys::of(CleanTrackTitles::class),
            'target_paths'   => ['/media/Movies'],
            'trigger_source' => 'bazarr',
        ]);

        $this->assertTrue($launched->isSuccess());
        $this->assertInstanceOf(\Closure::class, $mayJoin);
        $this->assertFalse($mayJoin(self::queuedFrom('manual')));
        $this->assertFalse($mayJoin(self::queuedFrom('schedule')));
        $this->assertTrue($mayJoin(self::queuedFrom('sonarr')));
        $this->assertTrue($mayJoin(self::queuedFrom('external')));
    }

    /** A scan reads no File List Source, so a watch scan and a person's scan still collapse. */
    public function testAScanCollapsesWhoeverStartedIt(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(1);
        $this->queueRepo->expects($this->once())
            ->method('findQueuedDuplicateJob')
            ->with(TaskKeys::scan('scan'), ['/media/Movies'], ['scan_gates' => 'scan'], self::joinsEveryStart())
            ->willReturn(Result::successWithInt(0));

        $launched = $this->handler()->launch([
            'task_key'       => TaskKeys::scan('scan'),
            'target_paths'   => ['/media/Movies'],
            'scan_gates'     => 'scan',
            'trigger_source' => 'watch',
        ]);

        $this->assertTrue($launched->isSuccess());
    }

    /** A person's scan takes over the job it folds into, and queues its own when it cannot. */
    #[\PHPUnit\Framework\Attributes\TestWith([1, 414])]
    #[\PHPUnit\Framework\Attributes\TestWith([0, 900])]
    public function testAPersonsScanFoldsOnlyIntoAJobItTakesOver(int $taken, int $expectedJob): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(1);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(414));
        $asked = [];
        $this->lifecycleRepo->method('takeOverQueuedJob')->willReturnCallback(static function (int $jobId, string $origin) use (&$asked, $taken): Result {
            $asked[] = [$jobId, $origin];

            return Result::successWithInt($taken);
        });

        $launched = $this->handler()->launch([
            'task_key' => TaskKeys::scan('scan'),
            'target_paths' => ['/media/Movies', '/media/Series'],
            'scan_gates' => 'scan',
            'trigger_source' => 'scan-all',
        ]);

        $this->assertTrue($launched->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $launched->getValue();
        $this->assertSame([[414, 'scan-all']], $asked);
        $this->assertSame($expectedJob, $value['job_id']);
    }

    /** An automatic scan takes nothing over. */
    public function testAnAutomaticScanFoldsWithoutTakingOver(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(1);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(414));
        $asked = 0;
        $this->lifecycleRepo->method('takeOverQueuedJob')->willReturnCallback(static function () use (&$asked): Result {
            $asked++;

            return Result::successWithInt(1);
        });

        $launched = $this->handler()->launch([
            'task_key' => TaskKeys::scan('scan'),
            'target_paths' => ['/media/Movies', '/media/Series'],
            'scan_gates' => 'scan',
            'trigger_source' => 'schedule',
        ]);

        $this->assertTrue($launched->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $launched->getValue();
        $this->assertSame([0, 414], [$asked, $value['job_id']]);
    }

    public function testAnExactRepeatCollapsesIntoTheJobAlreadyQueued(): void
    {
        $this->lifecycleRepo->method('takeOverQueuedJob')->willReturn(Result::successWithInt(1));
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(1);

        // Identity is the full launch. Task id, path set AND the options the gates
        // ride in. So the lookup is asserted to receive all three.
        $this->queueRepo->expects($this->once())
            ->method('findQueuedDuplicateJob')
            ->with(TaskKeys::scan('scan'), ['/media/Movies', '/media/Series'], ['scan_gates' => 'scan'])
            ->willReturn(Result::successWithInt(414));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::scan('scan'),
            'target_paths' => ['/media/Movies', '/media/Series'],
            'scan_gates'   => 'scan',
        ]);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        $this->assertSame(414, $value['job_id'], 'The caller is pointed at the job already doing this work.');
        $this->assertTrue($value['deduplicated']);
        $this->assertNull($this->createdJob, 'A collapsed repeat must not add a second identical scan to the queue.');
    }

    /**
 * The behavior the whole change exists for: a DIFFERENT scan action while one is
 * already waiting is not a duplicate and must queue on its own.
 */
    public function testADifferentScanActionStillQueuesAlongsideOne(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('deep-scan-and-update')));
        $this->withActiveJobs(1);
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::scan('deep-scan-and-update'),
            'target_paths' => ['/media/Movies'],
            'scan_gates'   => 'deep-scan-and-update',
        ]);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        $this->assertSame(900, $value['job_id']);
        $this->assertArrayNotHasKey('deduplicated', $value);
        $this->assertIsArray($this->createdJob);
    }

    /**
 * A launch with nothing in its way is not a repeat of anything. Consulting the
 * queue here would be, at best, wasted work and, at worst, a launch swallowed
 * because of a job the user can see is not running.
 */
    public function testALaunchThatCanStartNowIsNeverTreatedAsADuplicate(): void
    {
        $this->registry->method('get')->willReturn($this->scanDefinition(TaskKeys::scan('scan')));
        $this->withActiveJobs(0);

        $this->queueRepo->expects($this->never())->method('findQueuedDuplicateJob');

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::scan('scan'),
            'target_paths' => ['/media/Movies'],
            'scan_gates'   => 'scan',
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertIsArray($this->createdJob);
    }
}
