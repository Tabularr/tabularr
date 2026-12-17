<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Execution\BatchTaskAdapter;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\ExecutableTaskFactory;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\System\MediaInfoSyncSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\Tasks\TaskKeys;

final class ExecutableTaskFactoryTest extends TestCase
{
    use ProvidesBatchLogPresenter;

    public function testCreateReturnsFailureForUnknownTask(): void
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(null);

        $factory = new ExecutableTaskFactory(
            self::createStub(TaskInstantiator::class),
            $registry,
            $this->createBatchAdapter(),
        );

        $result = $factory->create('nonexistent');

        $this->assertTrue($result->isFailure());
    }

    public function testCreateReturnsTaskForSystemTask(): void
    {
        $definition = new TaskDefinition(
            key                       : TaskKeys::scan('scan'),
            className                 : 'App\\Tasks\\System\\LibraryScanSystemTask',
            label                     : 'Library Scan',
            description               : 'Scans',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_SYSTEM,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $registry = $this->createMock(TaskRegistry::class);
        $registry->expects($this->atLeastOnce())->method('get')->with(TaskKeys::scan('scan'))->willReturn($definition);

        $task = self::createStub(ExecutableTask::class);

        $instantiator = $this->createMock(TaskInstantiator::class);
        $instantiator->expects($this->once())
            ->method('instantiate')
            ->with('App\\Tasks\\System\\LibraryScanSystemTask')
            ->willReturn($task);

        $factory = new ExecutableTaskFactory(
            $instantiator,
            $registry,
            $this->createBatchAdapter(),
        );

        $result = $factory->create(TaskKeys::scan('scan'));

        $this->assertTrue($result->isSuccess());
        $this->assertSame($task, $result->getValue()['task']);
    }

    public function testCreateReturnsFailureWhenInstantiatorThrows(): void
    {
        $definition = new TaskDefinition(
            key                       : TaskKeys::of(MediaInfoSyncSystemTask::class),
            className                 : 'App\\Tasks\\System\\MediaInfoSyncSystemTask',
            label                     : 'Sync',
            description               : 'Syncs',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_SYSTEM,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($definition);

        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')
            ->willThrowException(new \RuntimeException('Container error'));

        $factory = new ExecutableTaskFactory(
            $instantiator,
            $registry,
            $this->createBatchAdapter(),
        );

        $result = $factory->create(TaskKeys::of(MediaInfoSyncSystemTask::class));

        $this->assertTrue($result->isFailure());
    }


    // Helpers


    private function createBatchAdapter(): BatchTaskAdapter
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('all')->willReturn([]);

        $catalog = new CliTaskCatalog($registry);

        $bpFactory = new BatchProcessorFactory(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(RunOptions::class),
            self::createStub(LoggerInterface::class),
            self::createStub(\App\Tasks\Batch\Processors\BatchFileDiscoverer::class),
            self::createStub(ProcessState::class),
            self::createStub(\App\Tasks\Batch\Processors\BatchRunReporter::class),
            self::createStub(\App\Tasks\Batch\Processors\GroupCompletionTrackerFactory::class),
            self::createStub(\App\Tasks\Batch\Processors\BatchItemProcessorFactory::class),
            new \App\Core\Process\RuntimeProcessContext(),
            $this->silentBatchLogPresenter(),
            new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
            self::createStub(\App\Tasks\Batch\Processors\StoppedSidecarMoves::class),
        );

        $finalizer = new BatchTaskFinalizer(
            self::createStub(ProcessState::class),
            self::createStub(LoggerInterface::class),
            new \App\Core\Logging\TaskLogCapture(),
            self::createStub(TaskLogRepository::class),
            new \App\Tasks\Execution\RunWait(),
        );
        $jobSettings = self::createStub(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $jobSettings->method('record')->willReturn(\App\Core\Models\Result::success('ok'));

        return new BatchTaskAdapter(
            $catalog,
            new \App\Tasks\Scripts\ScriptTaskLoader(new \App\Core\DataFolder\HandFilledFolder(sys_get_temp_dir() . '/no-script-tasks'), self::createStub(\App\Tasks\Scripts\ScriptTaskRepository::class), self::createStub(TaskInstantiator::class), self::createStub(ResultHandler::class), self::createStub(\App\Tasks\Scripts\ScriptTaskSwitch::class), self::createStub(\App\Tasks\Scripts\ScriptTaskMasterSwitch::class)),
            $bpFactory,
            self::createStub(RunOptions::class),
            $finalizer,
            self::createStub(\App\Tasks\Execution\Support\WorkerBatchProgressListenerFactory::class),
            new \App\Tasks\Execution\Support\TaskTargetExpander(self::createStub(LoggerInterface::class)),
            new \App\Tasks\Execution\Support\StaleTargetResolver(
                self::createStub(\App\Library\Files\MediaFileRepository::class),
                self::createStub(\App\Library\Files\MediaFileEventRepository::class),
                self::createStub(TaskQueueRepository::class),
                self::createStub(\App\Library\TitleHistory\TitleHistoryRepository::class),
                self::createStub(LoggerInterface::class),
                self::createStub(ResultHandler::class),
            ),
            new \App\Tasks\Plans\TaskPlanRegistry(),
            new \App\Library\FileUse\WriterHandoverRegistry(),
            new \App\Tasks\Execution\Support\TaskOptionApplier(
                self::createStub(RunOptions::class),
                new \App\Tasks\Execution\TaskRunOptions(),
                self::createStub(\App\Library\Extensions\ExtensionGroupService::class),
            ),
            $jobSettings,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
    }
}
