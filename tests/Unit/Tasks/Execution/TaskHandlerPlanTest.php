<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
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
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\CopyPlan;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Unit\Tasks\Plans\Fixtures\StubPlan;

/**
 * Launch-time plan validation: a plan may only ride a task that declares a
 * planClass, a requiresPlan task cannot launch without one, and a valid plan is
 * persisted with target paths derived from its entries.
 */
final class TaskHandlerPlanTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /**
     * The library this test's paths are in. TaskHandler refuses a launch naming a target
     * outside every configured root, so a fixture path has to be inside one.
     *
     * @var list<string>
     */
    private const array LIBRARY_ROOTS = ['D:/Media'];

    /** @var TaskRegistry&Stub */
    private TaskRegistry $registry;
    /** @var TaskJobRepository&Stub */
    private TaskJobRepository $repo;
    /** @var TaskJobLifecycleRepository&Stub */
    private TaskJobLifecycleRepository $lifecycleRepo;
    /** @var TaskQueueRepository&Stub */
    private TaskQueueRepository $queueRepo;
    /** @var QueuedJobGate&Stub */
    private QueuedJobGate $gate;
    /** @var Config&Stub */
    private Config $config;
    /** @var MercurePublisher&Stub */
    private MercurePublisher $publisher;

    protected function setUp(): void
    {
        $this->registry = self::createStub(TaskRegistry::class);
        $this->repo = self::createStub(TaskJobRepository::class);
        $this->lifecycleRepo = self::createStub(TaskJobLifecycleRepository::class);
        $this->queueRepo = self::createStub(TaskQueueRepository::class);
        $this->gate = self::createStub(QueuedJobGate::class);
        $this->config = self::createStub(Config::class);
        $this->config->method('getIntSetting')->willReturn(4);
        $this->publisher = self::createStub(MercurePublisher::class);
        $this->publisher->method('publishJobQueued')->willReturn(Result::success());
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
    }

    private function handler(): TaskHandler
    {
        return new TaskHandler(
            $this->registry,
            $this->repo,
            $this->lifecycleRepo,
            $this->queueRepo,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $this->publisher,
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
        );
    }

    /** @param class-string|null $planClass */
    private function definition(bool $requiresPlan, bool $mutatesFiles, ?string $planClass): TaskDefinition
    {
        return new TaskDefinition(
            'plan-task',
            'App\\Tasks\\User\\PlanTask',
            'Plan Task',
            'desc',
            true,   // canRunParallel
            true,   // allowDuplicateWhileRunning
            2,      // parallelLimit
            TaskDefinition::SCOPE_USER,
            [],
            [],
            'fa-bolt',
            'manage',
            true,   // supportsMultiSelect
            false,  // offersUndo
            [],
            $mutatesFiles,
            $requiresPlan,
            $planClass,
        );
    }

    public function testPlanRejectedWhenTaskDeclaresNoPlanClass(): void
    {
        $this->registry->method('get')->willReturn($this->definition(false, false, null));

        $result = $this->handler()->launch([
            'task_key' => 'plan-task',
            'plan'    => ['version' => 1, 'entries' => [['media_file_id' => 1, 'path' => 'a.mkv']]],
        ]);

        self::assertTrue($result->isFailure());
    }

    public function testRequiresPlanTaskRejectedWithoutPlan(): void
    {
        $this->registry->method('get')->willReturn($this->definition(true, false, StubPlan::class));

        $result = $this->handler()->launch([
            'task_key'      => 'plan-task',
            'target_paths' => ['a.mkv'],
        ]);

        self::assertTrue($result->isFailure());
    }

    public function testInvalidPlanIsRejected(): void
    {
        $this->registry->method('get')->willReturn($this->definition(true, false, StubPlan::class));

        // version 2 to StubPlan::fromArray fails
        $result = $this->handler()->launch([
            'task_key' => 'plan-task',
            'plan'    => ['version' => 2, 'entries' => [['media_file_id' => 1, 'path' => 'a.mkv']]],
        ]);

        self::assertTrue($result->isFailure());
    }

    public function testValidPlanIsPersistedAndTargetsDerivedFromEntries(): void
    {
        $this->registry->method('get')->willReturn($this->definition(true, false, StubPlan::class));
        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->gate->method('allTaskKeys')->willReturn(['plan-task']);
        $this->gate->method('claimNextEligible')->willReturn(null);
        $this->repo->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 900, 'task_key' => 'plan-task', 'status' => 'queued'])),
        ));

        $captured = null;
        $this->lifecycleRepo->method('createJob')->willReturnCallback(function (array $payload) use (&$captured): Result {
            $captured = $payload;
            return Result::successWithInt(900);
        });

        $result = $this->handler()->launch([
            'task_key' => 'plan-task',
            'plan'    => [
                'version' => 1,
                'entries' => [
                    ['media_file_id' => 1, 'path' => 'D:/Media/a.mkv'],
                    ['media_file_id' => 2, 'path' => 'D:/Media/b.srt'],
                ],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        self::assertIsArray($captured);
        // The validated plan is persisted…
        self::assertArrayHasKey('plan', $captured);
        $persistedPlan = $captured['plan'];
        self::assertIsArray($persistedPlan);
        self::assertSame(1, $persistedPlan['version']);
        // …and target_paths were derived from the plan's entry paths.
        self::assertSame(['D:/Media/a.mkv', 'D:/Media/b.srt'], $captured['target_paths']);
    }

    /** A copy into a folder the system runs programs from at sign-in is refused before a job exists. */
    public function testACopyIntoASignInFolderIsRefusedBeforeAJobExists(): void
    {
        $this->registry->method('get')->willReturn($this->definition(false, false, CopyPlan::class));
        $created = false;
        $this->lifecycleRepo->method('createJob')->willReturnCallback(static function () use (&$created): Result {
            $created = true;
            return Result::successWithInt(900);
        });

        $result = $this->handler()->launch([
            'task_key' => 'plan-task',
            'plan'     => [
                'version'         => 1,
                'destination_dir' => 'C:/ProgramData/Microsoft/Windows/Start Menu/Programs/StartUp',
                'entries'         => [['media_file_id' => 1, 'path' => 'D:/Media/a.mkv']],
            ],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('when someone signs in', $result->getMessage());
        self::assertFalse($created);
    }

    /** A copy into an ordinary folder outside every library still launches. */
    public function testACopyIntoAnOrdinaryFolderLaunches(): void
    {
        $this->registry->method('get')->willReturn($this->definition(false, false, CopyPlan::class));
        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->gate->method('allTaskKeys')->willReturn(['plan-task']);
        $this->gate->method('claimNextEligible')->willReturn(null);
        $this->repo->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 900, 'task_key' => 'plan-task', 'status' => 'queued'])),
        ));
        $this->lifecycleRepo->method('createJob')->willReturn(Result::successWithInt(900));

        $result = $this->handler()->launch([
            'task_key' => 'plan-task',
            'plan'     => [
                'version'         => 1,
                'destination_dir' => 'E:/Copies',
                'entries'         => [['media_file_id' => 1, 'path' => 'D:/Media/a.mkv']],
            ],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }
}
