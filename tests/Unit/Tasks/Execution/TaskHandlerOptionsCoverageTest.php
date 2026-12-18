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
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\ToolAvailabilityFactory;

/** Pins the immutable option payload and delayed-launch boundary. */
final class TaskHandlerOptionsCoverageTest extends TestCase
{
    public function testLaunchNormalizesPathsAndPersistsIndependentMetadata(): void
    {
        $result = $this->handler()->launchDeferred([
            'task_key' => ' coverage-task ', 'trigger_source' => ' webhook ', 'schedule_id' => '13',
            'media_file_id' => '5', 'writer_handover' => true,
            'target_paths' => [4 => '/media/a.mkv', 8 => '', 9 => '/media/a.mkv', 11 => '/media/b.mkv', 12 => '  '],
        ]);
        self::assertTrue($result->isSuccess());
        self::assertSame(['coverage-task', 'webhook', 13, 5, true, 0, ['/media/a.mkv', '/media/b.mkv']], [
            $this->created['task_key'], $this->created['trigger_source'], $this->created['schedule_id'],
            $this->created['media_file_id'], $this->created['writer_handover'], $this->created['percent'], $this->created['target_paths'],
        ]);
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame(['/media/a.mkv', '/media/b.mkv'], $payload['target_paths']);
        self::assertSame('webhook', $payload['trigger_source']);
        self::assertTrue($payload['queued_only']);
    }

    public function testALaunchStoresTheTasksResultSnapshotAndColumns(): void
    {
        self::assertTrue($this->handler()->launchDeferred(['task_key' => 'coverage-task', 'target_paths' => ['/media/a.mkv']])->isSuccess());

        $snapshot = $this->created['result_snapshot'];
        self::assertInstanceOf(\App\Tasks\Execution\Models\TaskResultSnapshot::class, $snapshot);
        self::assertSame(['profile' => 'finder', 'match' => 'Covered', 'layout' => [['result' => 'size']]], [
            'profile' => $snapshot->profile->value, 'match' => $snapshot->wording->match, 'layout' => $snapshot->layout,
        ]);
        self::assertSame([['key' => 'size', 'label' => 'Size', 'type' => 'bytes', 'scope' => 'file']], $this->created['result_columns']);
    }

    public function testNegativeDelayIsClampedToTheCurrentInstant(): void
    {
        $before = time();
        self::assertTrue($this->handler()->launchDelayed(['task_key' => 'coverage-task', 'target_paths' => ['/media/a.mkv']], -5)->isSuccess());
        $instant = strtotime(\App\Core\Utils\Cast::toString($this->created['not_before']) . ' UTC');
        self::assertGreaterThanOrEqual($before, $instant);
        self::assertLessThanOrEqual(time(), $instant);
    }

    /** @var array<string, mixed> */
    private array $created = [];

    /** Builds a deferred launch fixture with no worker or network activity. */
    private function handler(?TaskPresetRepository $presets = null, ?TaskQueueRepository $queue = null): TaskHandler
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(new TaskDefinition(
            key: 'coverage-task',
            className: 'Some\\Processor',
            label: 'Coverage task',
            description: '',
            canRunParallel: true,
            allowDuplicateWhileRunning: true,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [['key' => 'custom', 'type' => 'text']],
            defaultOptions: ['delay_seconds' => 17],
            resultColumns: [['key' => 'size', 'label' => 'Size', 'type' => 'bytes', 'scope' => 'file']],
            mutatesFiles: false,
            resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
            writesFiles: false,
            resultLayout: [['result' => 'size']],
            resultWords: ['match' => 'Covered'],
        ));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback(function (array $payload): Result {
            $this->created = array_filter($payload, is_string(...), ARRAY_FILTER_USE_KEY);
            return Result::successWithInt(90);
        });
        if ($queue === null) {
            $queue = self::createStub(TaskQueueRepository::class);
            $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
            $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
            $queue->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        }
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(4);
        $launcher = $this->createMock(TaskWorkerLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::never())->method('publishJobQueued');
        $logger = self::createStub(LoggerInterface::class);
        return new TaskHandler(
            $registry,
            $jobs,
            $lifecycle,
            $queue,
            $presets ?? self::createStub(TaskPresetRepository::class),
            $launcher,
            self::createStub(MediaFileRepository::class),
            new ResultHandler($logger),
            $logger,
            $publisher,
            $config,
            self::createStub(QueuedJobGate::class),
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }

    /** The immutable job stores preset options beneath per-run options. */
    public function testRunOverridesPresetWithoutCopyingTaskDefaultsIntoTheJob(): void
    {
        $preset = new TaskPreset(
            7,
            'Saved selection',
            'coverage-task',
            null,
            ['delay_seconds' => 11, 'custom' => 'preset', 'skip_processed' => false],
            '',
            '',
            null,
            null,
        );
        $presets = $this->createMock(TaskPresetRepository::class);
        $presets->expects(self::once())->method('getByIdsOrdered')->with([7], '')
            ->willReturn(Result::successWithArray([$preset]));
        $result = $this->handler($presets)->launchDeferred([
            'preset_ids' => [0, '7', 7, -1], 'target_paths' => ['/media/a.mkv'],
            'options' => ['delay_seconds' => 3, 'custom' => 'run', 'undeclared' => 'dropped'],
        ]);
        self::assertSame([true, ['delay_seconds' => 3, 'custom' => 'run', 'skip_processed' => false], [[
            'source_preset_id' => 7, 'preset_name' => 'Saved selection', 'task_key' => 'coverage-task',
            'options' => $preset->options,
        ]]], [$result->isSuccess(), $this->created['options'], $this->created['preset_snapshots']]);
    }

    /** An absent launch tier adds no task default to the job. */
    public function testAbsentTierDoesNotInventAnOption(): void
    {
        $this->handler()->launchDeferred(['task_key' => 'coverage-task', 'target_paths' => ['/media/a.mkv']])
            ->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame([], $this->created['options']);
    }

    /** A retry's origin reaches the job row, and a launch that names none stores none. */
    public function testTheRetryOriginReachesTheJobRow(): void
    {
        $handler = $this->handler();
        $handler->launchDeferred(['task_key' => 'coverage-task', 'target_paths' => ['/media/a.mkv'], 'retry_of_job_id' => 12])
            ->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame(12, $this->created['retry_of_job_id']);

        $handler->launchDeferred(['task_key' => 'coverage-task', 'target_paths' => ['/media/b.mkv']])
            ->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame(0, $this->created['retry_of_job_id']);
    }

    /** A real run's dry run reaches the job row apart from its options, and a launch that names none stores none. */
    public function testTheDryRunARealRunCarriesOutReachesTheJobRow(): void
    {
        $handler = $this->handler();
        $handler->launchDeferred(['task_key' => 'coverage-task', 'target_paths' => ['/media/a.mkv'], 'real_run_of_job_id' => 812])
            ->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame([812, []], [$this->created['real_run_of_job_id'], $this->created['options']]);

        $handler->launchDeferred(['task_key' => 'coverage-task', 'target_paths' => ['/media/b.mkv']])
            ->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame(0, $this->created['real_run_of_job_id']);
    }

    /** A delayed launch stores its instant without affecting the next launch. */
    public function testDelayedLaunchPersistsItsInstantAndResetsItForTheNextLaunch(): void
    {
        $handler = $this->handler();
        $before = time();
        $result = $handler->launchDelayed(['task_key' => 'coverage-task', 'target_paths' => ['/media/a.mkv']], 60);
        $value = $result->isSuccess() ? $result->getValue() : [];
        $payload = is_array($value) ? $value : [];
        $instant = strtotime(\App\Core\Utils\Cast::toString($this->created['not_before'] ?? '') . ' UTC');
        self::assertSame([true, true, true], [
            $instant >= $before + 60 && $instant <= time() + 60,
            ($payload['not_before'] ?? null) === $this->created['not_before'],
            $payload['queued_only'] ?? false,
        ]);
        $handler->launchDeferred(['task_key' => 'coverage-task', 'target_paths' => ['/media/b.mkv']])
            ->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame('', $this->created['not_before']);
    }

    /** A failed preset read creates no job and preserves its Result. */
    public function testPresetReadFailurePropagatesWithoutCreatingAJob(): void
    {
        $failure = Result::databaseFailure('Preset read failed.');
        $presets = self::createStub(TaskPresetRepository::class);
        $presets->method('getByIdsOrdered')->willReturn($failure);
        $result = $this->handler($presets)->launchDeferred(['preset_ids' => 7]);
        self::assertSame([true, $failure, []], [$result->isFailure(), $result, $this->created]);
    }
}
