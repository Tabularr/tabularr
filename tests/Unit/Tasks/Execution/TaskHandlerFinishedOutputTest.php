<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskPreset;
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
use App\Tasks\User\Audio\FixAudioDelay;
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Run Task sends every value its panel shows, so a launch that names the Finished Output the task
 * has by default stores none, and the run follows the setting. A value that differs was chosen,
 * and it stays. Every way to start a run goes through the one launch.
 */
final class TaskHandlerFinishedOutputTest extends TestCase
{
    use AssertsResults;

    /** @var list<mixed> The options of each job the launch made. */
    private array $created = [];

    /** One registry for every launch, because reading each task's attribute is most of the test's time. */
    private static ?TaskRegistry $registry = null;

    public static function tearDownAfterClass(): void
    {
        self::$registry = null;
    }

    /** @param array<string, mixed>|null $presetOptions */
    private function handler(string $key, string $setting, ?array $presetOptions = null): TaskHandler
    {
        $logger = new SpyLogger();
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 900, 'task_key' => $key, 'status' => 'queued', 'target_paths_json' => '["/media/Movies/Movie.mkv"]']));
        $jobs->method('getById')->willReturn(Result::successWithObject($job));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback(function (array $payload): Result {
            $this->created[] = $payload['options'] ?? [];
            return Result::successWithInt(900);
        });
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $queue->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $queue->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $queue->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([$key]);
        $gate->method('claimNextEligible')->willReturn(null);
        $presets = self::createStub(TaskPresetRepository::class);
        $presets->method('getByIdsOrdered')->willReturn(Result::successWithArray($presetOptions === null ? [] : [new TaskPreset(12, 'Cleanup', $key, null, $presetOptions, '', '', null, null)]));
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFinishedOutputSettingValue')->willReturn($setting);
        $config->method('runOptions')->willReturn($runOptions);
        return new TaskHandler(
            self::$registry ??= new TaskRegistry(),
            $jobs,
            $lifecycle,
            $queue,
            $presets,
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler($logger),
            $logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media/Movies']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }

    /** @return iterable<string, array{class-string, string, array<string, mixed>|null, string|null, string|null}> */
    public static function launches(): iterable
    {
        yield 'nothing is named' => [ConvertToMkv::class, 'always-wait', null, null, null];
        yield 'the shown default is sent back' => [ConvertToMkv::class, 'always-wait', null, 'always-wait', null];
        yield 'a person chose Install for the run' => [ConvertToMkv::class, 'always-wait', null, 'install', 'install'];
        yield 'a person chose Always Wait for the run' => [ConvertToMkv::class, 'install', null, 'always-wait', 'always-wait'];
        yield 'the preset chose Install' => [ConvertToMkv::class, 'always-wait', ['finished_output' => 'install'], null, 'install'];
        yield 'a task with a value of its own, sent back under a stricter setting' => [FixAudioDelay::class, 'always-wait', null, 'always-wait', null];
        yield 'a task with a value of its own, sent back under a looser setting' => [FixAudioDelay::class, 'install', null, 'wait-when-unsure', null];
        yield 'a person chose the value the task declares under a stricter setting' => [FixAudioDelay::class, 'always-wait', null, 'wait-when-unsure', 'wait-when-unsure'];
    }

    /**
     * @param class-string $task
     * @param array<string, mixed>|null $preset
     */
    #[DataProvider('launches')]
    public function testOnlyAChosenValueIsStoredWhateverStartsTheRun(string $task, string $setting, ?array $preset, ?string $sent, ?string $stored): void
    {
        $key = TaskKeys::of($task);
        $handler = $this->handler($key, $setting, $preset);
        foreach (['manual', 'api', 'webhook', 'schedule', 'dialog'] as $trigger) {
            $this->created = [];
            $input = ['task_key' => $key, 'target_paths' => ['/media/Movies/Movie.mkv'], 'trigger_source' => $trigger, 'options' => $sent === null ? [] : ['finished_output' => $sent]];
            $input += $preset === null ? [] : ['preset_ids' => [12]];
            self::assertSucceeded($handler->launch($input));

            self::assertSame([$stored], $this->storedValues(), $trigger);
        }
    }

    /** @return list<mixed> The Finished Output each job was made with. */
    private function storedValues(): array
    {
        return array_map(static fn(mixed $options): mixed => is_array($options) ? $options['finished_output'] ?? null : null, $this->created);
    }
}
