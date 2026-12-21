<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Cli\BatchProgressBridge;
use App\Tasks\Cli\BatchTaskCliExecutor;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Covers the CLI batch executor's input-validation front door. The two guards
 * that reject a bad task before any BatchProcessor runs. These are exactly the
 * checks PHPStan cannot see (bin/ is excluded) and the last net against a typo'd
 * or misdeclared task class.
 *
 * The full run path (BatchProcessorFactory->create()->run() + finalize) drives a
 * real BatchProcessor and the whole job lifecycle; that is an integration concern
 * and is documented as out of unit scope below. The final collaborators
 * (CliTaskCatalog, TaskJobLifecycle, BatchProgressBridge, TaskOptionApplier) are
 * built for real from mocked leaf dependencies since PHPUnit cannot double them.
 */
#[AllowMockObjectsWithoutExpectations]
final class BatchTaskCliExecutorTest extends TestCase
{
    /** @var TaskInstantiator&\PHPUnit\Framework\MockObject\MockObject */
    private TaskInstantiator $taskInstantiator;

    /** @var BatchProcessorFactory&\PHPUnit\Framework\MockObject\MockObject */
    private BatchProcessorFactory $processorFactory;

    private CliTaskCatalog $catalog;
    private BatchTaskCliExecutor $executor;

    protected function setUp(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = self::createStub(ResultHandler::class);
        $runOptions = self::createStub(RunOptions::class);
        $repo = self::createStub(TaskJobLifecycleRepository::class);
        $publisher = self::createStub(MercurePublisher::class);
        $recorder = self::createStub(DiscoveredFilesRecorder::class);

        $this->taskInstantiator = $this->createMock(TaskInstantiator::class);
        $this->processorFactory = $this->createMock(BatchProcessorFactory::class);

        // Real discovery over src/Tasks/User + system registry (no external I/O).
        $this->catalog = new CliTaskCatalog(new TaskRegistry());

        // Final classes to build real from mocked leaves.
        $lifecycle = new TaskJobLifecycle($repo, $publisher, $handler, $logger, new TaskRegistry(), new \App\Tasks\Execution\Support\TaskRunEventRecorder(self::createStub(\App\Core\Events\EventRecorder::class), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class)), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), self::createStub(\App\Tasks\Execution\AwaitedOutages::class), self::createStub(\App\Tasks\Jobs\RunFolderHold::class));
        $bridge = new BatchProgressBridge(new \App\Core\Utils\SystemMonotonicClock(), $repo, $publisher, $logger, $handler, $recorder, new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)));
        $applier = new TaskOptionApplier($runOptions, new TaskRunOptions(), self::createStub(\App\Library\Extensions\ExtensionGroupService::class));

        $this->executor = new BatchTaskCliExecutor(
            $this->catalog,
            new \App\Tasks\Scripts\ScriptTaskLoader(new \App\Core\DataFolder\HandFilledFolder(sys_get_temp_dir() . '/no-script-tasks'), self::createStub(\App\Tasks\Scripts\ScriptTaskRepository::class), $this->taskInstantiator, self::createStub(ResultHandler::class), self::createStub(\App\Tasks\Scripts\ScriptTaskSwitch::class), self::createStub(\App\Tasks\Scripts\ScriptTaskMasterSwitch::class)),
            $this->processorFactory,
            $lifecycle,
            $runOptions,
            $logger,
            $handler,
            $bridge,
            self::createStub(BatchTaskFinalizer::class),
            $applier,
            new LaunchOptionSanitizer($logger),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            self::jobSettings(),
            new \App\Tasks\Execution\WorkerMemoryLimit(self::createStub(\App\Core\Logging\LoggerInterface::class), new \App\Core\Diagnostics\HostResources('', '')),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
        );
    }

    public function testUnknownTaskReturnsInvalidArgumentFailureWithoutRunning(): void
    {
        // No BatchProcessor may be created for a task that isn't in the catalog.
        $this->processorFactory->expects(self::never())->method('create');
        $this->taskInstantiator->expects(self::never())->method('instantiate');

        $result = $this->executor->execute('this-task-does-not-exist-xyz');

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    public function testTaskClassNotImplementingProcessorInterfaceIsLogicFailure(): void
    {
        // A genuine user task exists in the catalog; simulate its class resolving
        // to something that is NOT a ProcessorInterface.
        $userKeys = $this->catalog->listUserKeys();
        self::assertNotEmpty($userKeys, 'expected user tasks to be discovered');
        $knownTask = $userKeys[0];

        $this->taskInstantiator->method('instantiate')->willReturn(new \stdClass());
        // The guard must trip before a processor is ever built.
        $this->processorFactory->expects(self::never())->method('create');

        $result = $this->executor->execute($knownTask);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isLogicFailure());
    }

    /**
     * A run from the command line gets the ceiling a worker gives the same task, not the CLI
     * php.ini's 128 MB, which a listing of a large library outgrew.
     */
    public function testARunGetsTheWorkersMemoryLimit(): void
    {
        $this->taskInstantiator->method('instantiate')->willReturn(new \stdClass());
        $inherited = (string) ini_get('memory_limit');
        // PHP refuses a limit below what the process already uses, which a long test run passes.
        $low = max(128, intdiv(memory_get_usage(true), 1048576) + 32);
        if ($low >= \App\Config\SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB) {
            self::markTestSkipped('This process already uses more than a worker gets.');
        }
        self::assertNotFalse(ini_set('memory_limit', $low . 'M'));
        try {
            $refused = $this->executor->execute($this->catalog->listUserKeys()[0]);
            $applied = (string) ini_get('memory_limit');
        } finally {
            ini_set('memory_limit', $inherited);
        }

        self::assertTrue($refused->isLogicFailure(), 'The run stops at the task class, after the limit.');
        self::assertSame(\App\Config\SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB . 'M', $applied);
    }

    // NOTE: the success path (job open to BatchProcessorFactory->create()->run() to
    // progress teardown to finalize to terminal status) exercises a real BatchProcessor
    // and the full task-job lifecycle. That is an integration test, not a hermetic
    // unit test, and is intentionally out of scope here; the two reachable validation
    // guards above are what a unit test can pin.

    /** A job settings store whose every record succeeds. */
    private static function jobSettings(): \App\Tasks\Execution\History\JobSettingsRepository
    {
        $settings = self::createStub(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $settings->method('record')->willReturn(\App\Core\Models\Result::success());

        return $settings;
    }
}
