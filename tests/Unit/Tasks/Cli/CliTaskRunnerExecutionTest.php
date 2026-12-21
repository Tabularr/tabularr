<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\TaskOptionArgParser;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Processors\BatchProcessor;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Cli\BatchProgressBridge;
use App\Tasks\Cli\BatchTaskCliExecutor;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Cli\CliTaskRunner;
use App\Tasks\Cli\SystemTaskCliExecutor;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerService;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\InMemoryLibraryFirstScans;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\Logging\DetachedLoggerFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\ToolAvailabilityFactory;

/** Pins exit codes after the runner dispatches to its real executors. */
final class CliTaskRunnerExecutionTest extends TestCase
{
    /** How many times a run counted again what its writes left stale as it ended. */
    private int $recounts = 0;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['TASK_ID', 'TASK_JOB_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    /** Cancellation is a worker no-op and currently returns exit zero. */
    #[DataProvider('systemCases')]
    public function testSystemTaskExitCodes(string $status, int $expected): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects(self::once())->method('createJob')->with(self::callback(static fn(array $payload): bool
            => $payload['task_key'] === TaskKeys::sync('plex') && is_array($payload['options'] ?? null) && ($payload['options']['check_files'] ?? null) === true))
            ->willReturn(Result::successWithInt(42));
        $jobs->method('storedFailure')->willReturn($status === 'completed_with_errors' ? 'One of two connections failed.' : null);
        $worker = $this->createMock(TaskWorkerService::class);
        $worker->expects(self::once())->method('runJob')->with(42)->willReturn(match ($status) {
            'failed' => Result::runtimeFailure('Worker failed.'),
            'canceled' => Result::noOp('The task is canceled.'),
            default => Result::success(),
        });

        $exit = $this->runner($jobs, $worker)->run(['run.php', '--run', TaskKeys::sync('plex'), '--option', 'check_files=true']);

        self::assertSame([$expected, TaskKeys::sync('plex'), '42'], [$exit, getenv('TASK_ID'), getenv('TASK_JOB_ID')]);
    }

    /** @return array<string, array{string, int}> */
    public static function systemCases(): array
    {
        return ['success' => ['completed', 0], 'failure' => ['failed', 1], 'a failed file' => ['completed_with_errors', 1], 'cancel' => ['canceled', 0]];
    }

    /** Batch executor results reach the runner's exit status. */
    #[DataProvider('batchCases')]
    public function testBatchTaskExitCodes(bool $failed, int $failedFiles): void
    {
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        putenv('TASK_JOB_ID=42');
        $processor = $failed ? null : $this->createMock(BatchProcessor::class);
        $processor?->expects(self::once())->method('run')->with(42);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($failed ? new \stdClass() : self::createStub(ProcessorInterface::class));

        $exit = $this->runner($jobs, self::createStub(TaskWorkerService::class), $processor, $instantiator, failedFiles: $failedFiles)
            ->run(['run.php', '--run', TaskKeys::of(EditTracks::class)]);

        self::assertSame([$failed || $failedFiles > 0 ? 1 : 0, TaskKeys::of(EditTracks::class)], [$exit, getenv('TASK_ID')]);
    }

    /**
     * A batch task run here runs outside the task worker, so it counts again what its writes left
     * stale as it ends, as the worker does. A system task runs through the worker, which does it.
     */
    #[DataProvider('batchCases')]
    public function testABatchRunCountsAgainAsItEnds(bool $failed, int $failedFiles): void
    {
        putenv('TASK_JOB_ID=42');
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($failed ? new \stdClass() : self::createStub(ProcessorInterface::class));

        $this->runner(self::createStub(TaskJobLifecycleRepository::class), self::createStub(TaskWorkerService::class), $failed ? null : self::createStub(BatchProcessor::class), $instantiator, failedFiles: $failedFiles)
            ->run(['run.php', '--run', TaskKeys::of(EditTracks::class)]);

        self::assertSame(1, $this->recounts);
    }

    /** A run from the command line takes the memory a worker would, where the CLI php.ini gives less. */
    public function testARunAppliesTheWorkersMemoryLimit(): void
    {
        putenv('TASK_JOB_ID=42');
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $before = (string) ini_get('memory_limit');
        // A limit just over what this process holds, which stays under the worker's baseline.
        $low = intdiv(memory_get_usage(true), 1048576) + 32;
        if ($low >= \App\Config\SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB) {
            self::markTestSkipped('The test process already holds more than the worker baseline.');
        }
        ini_set('memory_limit', $low . 'M');
        try {
            $this->runner(self::createStub(TaskJobLifecycleRepository::class), self::createStub(TaskWorkerService::class), self::createStub(BatchProcessor::class), $instantiator)
                ->run(['run.php', '--run', TaskKeys::of(EditTracks::class)]);
            $applied = (string) ini_get('memory_limit');
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertSame(\App\Config\SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB . 'M', $applied);
    }

    /** @return array<string, array{bool, int}> */
    public static function batchCases(): array
    {
        return ['success' => [false, 0], 'failure' => [true, 0], 'a failed file' => [false, 1]];
    }

    /** Unknown tasks never reach either executor. */
    /**
     * Arguments the task's own validate() refuses are a usage error: exit 1 before any job
     * exists, so no failed task is recorded and Status gains nothing.
     */
    public function testArgumentsTheTaskRefusesAreAUsageErrorWithNoJob(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects(self::never())->method('createJob');
        $worker = $this->createMock(TaskWorkerService::class);
        $worker->expects(self::never())->method('runJob');
        $task = self::createStub(\App\Tasks\Execution\Contracts\ExecutableTask::class);
        $task->method('validate')->willReturn(
            Result::invalidArgumentFailure('This scan covers nothing. Add a path under Target Paths, or turn on Include All Libraries.', \App\Core\Models\LogLevel::Warning),
        );
        $taskFactory = self::createStub(\App\Tasks\Execution\ExecutableTaskFactory::class);
        $taskFactory->method('create')->willReturn(Result::successWithArray(['task' => $task]));

        $exit = $this->runner($jobs, $worker, taskFactory: $taskFactory)->run(['run.php', '--run', TaskKeys::scan('scan')]);

        self::assertSame(1, $exit);
    }

    /**
     * `--run-all true` scans every library, as the help says. The scan reads its scope from
     * `run_all` in its options, so the flag reaches validate() and the job, and the run's
     * card names its scope as a launch from the page does.
     */
    public function testRunAllScansEveryLibrary(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects(self::once())->method('createJob')->with(self::callback(static fn(array $payload): bool
            => is_array($payload['options'] ?? null) && ($payload['options']['run_all'] ?? null) === true
                && ($payload['target_summary'] ?? null) === 'All libraries'))
            ->willReturn(Result::successWithInt(42));
        $worker = $this->createMock(TaskWorkerService::class);
        $worker->expects(self::once())->method('runJob')->with(42)->willReturn(Result::success());
        $task = self::createStub(\App\Tasks\Execution\Contracts\ExecutableTask::class);
        $task->method('validate')->willReturnCallback(static fn(\App\Tasks\Execution\Context\TaskExecutionContext $context): Result
            => ($context->getConfig()['run_all'] ?? false) === true
                ? Result::success()
                : Result::invalidArgumentFailure('This scan covers nothing. Add a path under Target Paths, or turn on Include All Libraries.'));
        $taskFactory = self::createStub(\App\Tasks\Execution\ExecutableTaskFactory::class);
        $taskFactory->method('create')->willReturn(Result::successWithArray(['task' => $task]));

        $exit = $this->runner($jobs, $worker, taskFactory: $taskFactory, runOptions: RunOptionsFactory::fromCli(['run-all' => true]))
            ->run(['run.php', '--run', TaskKeys::scan('scan'), '--run-all', 'true']);

        self::assertSame(0, $exit);
    }

    public function testUnknownTaskFailsBeforeCreatingAJob(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects(self::never())->method('createJob');
        $worker = $this->createMock(TaskWorkerService::class);
        $worker->expects(self::never())->method('runJob');

        self::assertSame([1, false], [$this->runner($jobs, $worker)->run(['run.php', '--run', 'unknown-coverage-task']), getenv('TASK_ID')]);
    }

    /** Builds executors from inert leaves so no external tool or database runs. */
    private function runner(TaskJobLifecycleRepository $jobs, TaskWorkerService $worker, ?BatchProcessor $processor = null, ?TaskInstantiator $instantiator = null, ?\App\Tasks\Execution\ExecutableTaskFactory $taskFactory = null, int $failedFiles = 0, ?\App\Config\Cli\RunOptions $runOptions = null): CliTaskRunner
    {
        if ($taskFactory === null) {
            // A factory that builds nothing leaves the arguments to the worker, as before.
            $taskFactory = self::createStub(\App\Tasks\Execution\ExecutableTaskFactory::class);
            $taskFactory->method('create')->willReturn(Result::logicFailure('Not under test.'));
        }
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $registry = new TaskRegistry();
        $catalog = new CliTaskCatalog($registry);
        $sanitizer = new LaunchOptionSanitizer($logger);
        $options = $runOptions ?? RunOptionsFactory::with([]);
        $factory = $this->createMock(BatchProcessorFactory::class);
        $factory->expects($processor === null ? self::never() : self::once())->method('create')
            ->willReturn($processor ?? self::createStub(BatchProcessor::class));
        $publisher = self::createStub(MercurePublisher::class);
        $system = new SystemTaskCliExecutor($jobs, $worker, $logger, $handler, $registry, $sanitizer, $taskFactory);
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(Result::successWithObject(new TaskRunSummary($failedFiles, 0, $failedFiles, 0, 0)));
        $batch = new BatchTaskCliExecutor(
            $catalog,
            new \App\Tasks\Scripts\ScriptTaskLoader(new \App\Core\DataFolder\HandFilledFolder(sys_get_temp_dir() . '/no-script-tasks'), self::createStub(\App\Tasks\Scripts\ScriptTaskRepository::class), $instantiator ?? self::createStub(TaskInstantiator::class), self::createStub(ResultHandler::class), self::createStub(\App\Tasks\Scripts\ScriptTaskSwitch::class), self::createStub(\App\Tasks\Scripts\ScriptTaskMasterSwitch::class)),
            $factory,
            new TaskJobLifecycle($jobs, $publisher, $handler, $logger, $registry, self::createStub(TaskRunEventRecorder::class), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), self::createStub(\App\Tasks\Execution\AwaitedOutages::class), self::createStub(\App\Tasks\Jobs\RunFolderHold::class)),
            $options,
            $logger,
            $handler,
            new BatchProgressBridge(new \App\Core\Utils\SystemMonotonicClock(), $jobs, $publisher, $logger, $handler, self::createStub(DiscoveredFilesRecorder::class), new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class))),
            $finalizer,
            new TaskOptionApplier($options, new TaskRunOptions(), self::createStub(ExtensionGroupService::class)),
            $sanitizer,
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            self::jobSettings(),
            new \App\Tasks\Execution\WorkerMemoryLimit(self::createStub(\App\Core\Logging\LoggerInterface::class), new \App\Core\Diagnostics\HostResources('', '')),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
        );
        $hydrator = self::createStub(ConfigSettingsHydrator::class);
        $hydrator->method('hydrate')->willReturn(Result::success());
        $folders = self::createStub(WorkFolderService::class);
        $folders->method('create')->willReturn(Result::successWithArray([]));

        return new CliTaskRunner(
            $catalog,
            $system,
            $batch,
            self::createStub(Config::class),
            $options,
            $hydrator,
            $logger,
            $handler,
            new MercureSettings('', null, null, false),
            new TaskOptionArgParser(),
            $registry,
            FixedWritePolicy::readAndWrite(),
            $sanitizer,
            new LibraryPathGuard(self::createStub(LibraryRepository::class), $logger, $handler),
            $folders,
            DetachedLoggerFactory::create(self::createStub(Config::class), $options),
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::over(InMemoryLibraryFirstScans::none()),
            TitleTagPolicyFixture::unprotected(),
            new \App\Tasks\Execution\WorkerMemoryLimit(self::createStub(\App\Core\Logging\LoggerInterface::class), new \App\Core\Diagnostics\HostResources('', '')),
            new \App\Core\Database\Changes\SharedCountRefresher(new \Tests\Support\Database\KeptSharedCounts(), [], [new class (function (): void {
                $this->recounts++;
            }) implements \App\Core\Database\Changes\RunEndCount {
                public function __construct(private readonly \Closure $counted) {}

                public function countAfterRun(): void
                {
                    ($this->counted)();
                }
            }]),
        );
    }

    /** A job settings store whose every record succeeds. */
    private static function jobSettings(): \App\Tasks\Execution\History\JobSettingsRepository
    {
        $settings = self::createStub(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $settings->method('record')->willReturn(\App\Core\Models\Result::success());

        return $settings;
    }
}
