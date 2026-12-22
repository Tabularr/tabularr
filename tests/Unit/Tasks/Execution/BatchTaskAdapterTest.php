<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Execution\BatchTaskAdapter;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Triggers\Trigger;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Tasks\StubsTaskRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class BatchTaskAdapterTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use StubsTaskRegistry;

    /** Webhook and scheduled jobs resolve rescans without values posted by the panel. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unattendedSources')]
    public function testUnattendedRunUsesRegistryRescansWithoutAStoredRow(string $source): void
    {
        $master = new RunOptions([]);
        $master->applyMasterDefaults([]);
        $master->beginRun();
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $factory = $this->createMock(BatchProcessorFactory::class);
        $batch = self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
        $factory->expects(self::once())->method('create')->willReturnCallback(
            static function () use ($master, $batch): \App\Tasks\Batch\Processors\BatchProcessor {
                self::assertTrue($master->isAskConnectionsToRescan());
                return $batch;
            },
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0),
        ));
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=42');
            $result = $adapter->execute(
                new TaskExecutionContext(42, 'task', ['target_paths' => ['/media/a.mkv']], [], null, triggerSource: $source),
                self::createStub(TaskProgressReporter::class),
            )->log(self::createStub(ResultHandler::class), __METHOD__);
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A retry's run options name the run it retries, which its File List Source line reads. */
    public function testARetryNamesTheRunItRetriesOnItsRunOptions(): void
    {
        $master = new RunOptions([]);
        $master->applyMasterDefaults([]);
        $master->beginRun();
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $retried = [];
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturnCallback(
            static function () use ($master, &$retried): \App\Tasks\Batch\Processors\BatchProcessor {
                $retried[] = $master->getRetriedJobId();

                return self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
            },
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0),
        ));
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        foreach ([41, null] as $retryOf) {
            $adapter->execute(
                new TaskExecutionContext(0, 'task', ['target_paths' => ['/media/a.mkv']], [], null, retryOfJobId: $retryOf),
                self::createStub(TaskProgressReporter::class),
            )->log(self::createStub(ResultHandler::class), __METHOD__);
        }

        self::assertSame([41, null], $retried, 'A retry names the run it retries, and the next run names none.');
    }

    /** A run's options carry its job's trigger source, which tells a Bazarr run's new subtitle files apart. */
    public function testTheRunOptionsCarryTheTriggerSourceOfTheJob(): void
    {
        $master = new RunOptions([]);
        $master->applyMasterDefaults([]);
        $master->beginRun();
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $sources = [];
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturnCallback(
            static function () use ($master, &$sources): \App\Tasks\Batch\Processors\BatchProcessor {
                $sources[] = $master->getTriggerSource();

                return self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
            },
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0),
        ));
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        foreach ([Trigger::SOURCE_BAZARR, 'manual'] as $source) {
            $adapter->execute(
                new TaskExecutionContext(0, 'task', ['target_paths' => ['/media/a.en.srt']], [], null, triggerSource: $source),
                self::createStub(TaskProgressReporter::class),
            )->log(self::createStub(ResultHandler::class), __METHOD__);
        }

        self::assertSame([Trigger::SOURCE_BAZARR, 'manual'], $sources);
    }

    /**
     * A schedule's run says so on its run options, so a file that waits for its Detailed
     * MediaInfo is told the schedule takes it on its next run, and a person's run is not.
     */
    public function testTheRunOptionsSayWhetherAScheduleStartedTheRun(): void
    {
        $master = new RunOptions([]);
        $master->applyMasterDefaults([]);
        $master->beginRun();
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $seen = [];
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturnCallback(
            static function () use ($master, &$seen): \App\Tasks\Batch\Processors\BatchProcessor {
                $seen[] = [$master->isStartedByPersonOrSchedule(), $master->isStartedBySchedule()];

                return self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
            },
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0),
        ));
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        foreach (['schedule', 'manual', Trigger::SOURCE_BAZARR] as $source) {
            $adapter->execute(
                new TaskExecutionContext(0, 'task', ['target_paths' => ['/media/a.mkv']], [], null, triggerSource: $source),
                self::createStub(TaskProgressReporter::class),
            )->log(self::createStub(ResultHandler::class), __METHOD__);
        }

        self::assertSame([[true, true], [true, false], [false, false]], $seen);
    }

    /** A real run's run options name the dry run it carries out, which its File List Source line reads. */
    public function testARealRunNamesItsDryRunOnItsRunOptions(): void
    {
        $master = new RunOptions([]);
        $master->applyMasterDefaults([]);
        $master->beginRun();
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $named = [];
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturnCallback(
            static function () use ($master, &$named): \App\Tasks\Batch\Processors\BatchProcessor {
                $named[] = $master->getRealRunOfJobId();

                return self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
            },
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0),
        ));
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        foreach ([812, null] as $dryRun) {
            $adapter->execute(
                new TaskExecutionContext(0, 'task', ['target_paths' => ['/media/a.mkv']], [], null, realRunOfJobId: $dryRun),
                self::createStub(TaskProgressReporter::class),
            )->log(self::createStub(ResultHandler::class), __METHOD__);
        }

        self::assertSame([812, null], $named, 'A real run names its dry run, and the next run names none.');
    }

    /** @return array<string, array{string}> */
    public static function unattendedSources(): array
    {
        return ['webhook' => ['sonarr'], 'schedule' => ['schedule']];
    }

    /** @return list<array{bool, bool}> */
    public static function stageOptions(): array
    {
        return [
            [false, false],
            [true, false],
            [false, true],
            [true, true],
        ];
    }

    /**
     * A run whose files failed ends Process Files with errors, because the run's own tally says
     * so when its files are worked through, and one whose files all held ends it with the check mark.
     *
     * @return iterable<string, array{int, string}>
     */
    public static function failedFiles(): iterable
    {
        yield 'a file failed' => [1, 'partial'];
        yield 'every file held' => [0, 'done'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failedFiles')]
    public function testTheProcessStepSaysWhetherFilesOfTheRunFailed(int $failed, string $state): void
    {
        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturn(self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class));
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (?callable $value) use (&$provider): void {
                $provider = $value;
            },
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('failedCount')->willReturn($failed);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(1, 1 - $failed, $failed, 0, 0),
        ));
        $adapter = $this->createAdapter(
            masterOptions: new RunOptions([]),
            catalog: $this->createCatalog(['task' => ['class' => 'Some\\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=42');
            $result = $adapter->execute(new TaskExecutionContext(42, 'task', ['target_paths' => ['/media/a.mkv']], [], null), $reporter);
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsCallable($provider);
        $snapshot = $provider();
        self::assertInstanceOf(\App\Core\Progress\StageSnapshot::class, $snapshot);
        $states = [];
        foreach ($snapshot->stages as $stage) {
            $states[$stage->key] = $stage->state->value;
        }
        self::assertSame($state, $states['process']);
    }

    /**
     * A run that read a Stop between two groups of files did not reach every file, so Process files
     * stays unended, which the Task Monitor shows as stopped, as a canceled console run leaves it,
     * and the finalizing line, which says the processing is complete, is not written.
     */
    public function testARunStoppedByAStopLeavesProcessFilesUnended(): void
    {
        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $deadline = new \App\Tasks\Execution\TaskDeadline(new \App\Core\Utils\SystemMonotonicClock());
        $jobs = self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class);
        $jobs->method('isCancelRequested')->willReturn(\App\Core\Models\Result::successWithBool(true));
        $deadline->readsStopOf(42, $jobs, new ResultHandler(self::createStub(LoggerInterface::class)));
        // The run reads the Stop between two groups and breaks off.
        $run = self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
        $run->method('run')->willReturnCallback(static function () use ($deadline): void {
            $deadline->stopAsked();
        });
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturn($run);
        $provider = null;
        $lines = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (?callable $value) use (&$provider): void {
                $provider = $value;
            },
        );
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$lines): void {
            $lines[] = $message;
        });
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('failedCount')->willReturn(0);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(3, 1, 0, 0, 0),
        ));
        $adapter = $this->createAdapter(
            masterOptions: new RunOptions([]),
            catalog: $this->createCatalog(['task' => ['class' => 'Some\\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
            deadline: $deadline,
        );
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=42');
            $result = $adapter->execute(new TaskExecutionContext(42, 'task', ['target_paths' => ['/media/a.mkv']], [], null), $reporter);
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsCallable($provider);
        $snapshot = $provider();
        self::assertInstanceOf(\App\Core\Progress\StageSnapshot::class, $snapshot);
        $states = [];
        foreach ($snapshot->stages as $stage) {
            $states[$stage->key] = $stage->state->value;
        }
        // The stand-in run reached no file, so the step stays as the files left it, never done.
        self::assertSame('pending', $states['process']);
        self::assertSame('pending', $states['finish']);
        self::assertNotContains(\App\Tasks\Execution\Support\BatchRunStages::FINALIZING_LINE, $lines);
    }

    /**
     * A run stopped at its time limit did not reach every file either, so Process files stays
     * unended and Finish is not reached, as for a Stop, and the finalizing line is not written.
     */
    public function testARunStoppedAtItsTimeLimitLeavesProcessFilesUnended(): void
    {
        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturn(self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class));
        $provider = null;
        $lines = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (?callable $value) use (&$provider): void {
                $provider = $value;
            },
        );
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$lines): void {
            $lines[] = $message;
        });
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('failedCount')->willReturn(0);
        $finalizer->method('stoppedAtTheRunTimeLimit')->willReturn(true);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(3, 1, 0, 0, 0),
        ));
        $adapter = $this->createAdapter(
            masterOptions: new RunOptions([]),
            catalog: $this->createCatalog(['task' => ['class' => 'Some\\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=42');
            $result = $adapter->execute(new TaskExecutionContext(42, 'task', ['target_paths' => ['/media/a.mkv']], [], null), $reporter);
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsCallable($provider);
        $snapshot = $provider();
        self::assertInstanceOf(\App\Core\Progress\StageSnapshot::class, $snapshot);
        $states = [];
        foreach ($snapshot->stages as $stage) {
            $states[$stage->key] = $stage->state->value;
        }
        self::assertSame('pending', $states['process']);
        self::assertSame('pending', $states['finish']);
        self::assertNotContains(\App\Tasks\Execution\Support\BatchRunStages::FINALIZING_LINE, $lines);
    }

    /** The run's option is on by default, so the stage is left out only when both say no. */
    #[\PHPUnit\Framework\Attributes\DataProvider('stageOptions')]
    public function testThePublishedStagesHonorTheRunsAndThePlansChoice(bool $ask, bool $planAsk): void
    {
        $master = new RunOptions([]);
        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturn(self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class));
        $provider = null;
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects(self::once())->method('setStageSnapshotProvider')->willReturnCallback(
            static function (?callable $value) use (&$provider): void {
                $provider = $value;
            },
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(
            new \App\Tasks\Execution\Models\TaskRunSummary(1, 1, 0, 0, 1),
        ));
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=42');
            $result = $adapter->execute(new TaskExecutionContext(42, 'task', [
                'target_paths' => ['/media/a.mkv'], 'ask_connections_to_rescan' => $ask,
            ], [], null, ['ask_connections_to_rescan' => $planAsk]), $reporter);
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsCallable($provider);
        $snapshot = $provider();
        self::assertInstanceOf(\App\Core\Progress\StageSnapshot::class, $snapshot);
        $states = [];
        foreach ($snapshot->stages as $stage) {
            $states[$stage->key] = $stage->state->value;
        }
        $expected = ['find' => 'active', 'match' => 'pending', 'process' => 'done'];
        if ($ask || $planAsk) {
            $expected['connections'] = 'skipped';
        }
        $expected['finish'] = 'done';
        self::assertSame($expected, $states);
    }

    public function testValidationRejectsTargetsThatCoerceToEmptyStrings(): void
    {
        $adapter = $this->createAdapter();
        foreach ([[''], [null, false, []], [7 => '', 12 => null]] as $paths) {
            $context = new TaskExecutionContext(1, TaskKeys::of(ConvertToMp4::class), ['target_paths' => $paths], [], null);
            $refused = $adapter->validate($context);
            self::assertTrue($refused->isInvalidArgumentFailure());
            self::assertSame(NameMark::fromStars('This task needs a path. Add one under *Target Paths*.'), $refused->getMessage());
            self::assertSame(LogLevel::Warning, $refused->getLogLevel(), 'A schedule that runs on nothing keeps its Events row.');
        }
        $context = new TaskExecutionContext(1, TaskKeys::of(ConvertToMp4::class), ['target_paths' => [9 => 123]], [], null);
        self::assertTrue($adapter->validate($context)->isSuccess());
    }

    public function testAZeroJobIdDoesNotRecordDefaultsAndProgressClosesProcessing(): void
    {
        $settings = $this->createMock(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $settings->expects(self::never())->method('record');
        $master = new RunOptions([]);
        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $factory = self::createStub(BatchProcessorFactory::class);
        $batch = self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
        $factory->method('create')->willReturn($batch);
        $reporter = $this->createMock(TaskProgressReporter::class);
        $calls = [];
        $reporter->expects(self::exactly(2))->method('emit')->willReturnCallback(
            static function (string $status, int $percent, string $message, ?string $path, string $level) use (&$calls): void {
                $calls[] = [$status, $percent, $message, $path, $level];
            },
        );
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog([TaskKeys::of(ConvertToMp4::class) => ['class' => 'Some\\Processor', 'label' => 'Convert To MP4', 'defaults' => []]]),
            instantiator: $instantiator,
            jobSettings: $settings,
            factory: $factory,
        );
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=0');
            $result = $adapter->execute(new TaskExecutionContext(0, TaskKeys::of(ConvertToMp4::class), ['target_paths' => [12, 34]], [], null), $reporter);
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['12', '34'], $master->getFiles());
        self::assertSame([
            ['running', 5, 'Starting batch task: Convert To MP4', null, 'info'],
            ['running', 95, 'Task processing is complete. Finalizing the task.', null, 'info'],
        ], $calls);
    }

    // File List Source on each launch path

    /**
     * Each way a batch run starts, as the job's trigger source and what it names. The trigger
     * sources are the ones each launch writes: TriggerHookController for the Servarr, Bazarr
     * and script triggers, the Run Task panel's `manual`, ScheduledTaskLauncher for a
     * schedule, and JobsController's default for an API call. `all` is a run that sends
     * runAll, which the job carries as `run_all`.
     *
     * @return array<string, array{string, string}>
     */
    public static function launchPaths(): array
    {
        return [
            'Sonarr trigger' => ['sonarr', 'file'],
            'Radarr trigger' => ['radarr', 'file'],
            'Bazarr subtitle call' => [Trigger::SOURCE_BAZARR, 'file'],
            'Bazarr folder call' => [Trigger::SOURCE_BAZARR, 'folder'],
            'script trigger with folders' => [Trigger::SOURCE_SCRIPT, 'folder'],
            'script trigger with files' => [Trigger::SOURCE_SCRIPT, 'file'],
            'script trigger with none' => [Trigger::SOURCE_SCRIPT, 'none'],
            'script trigger with runAll' => [Trigger::SOURCE_SCRIPT, 'all'],
            'API call' => ['external', 'folder'],
            'API call with runAll' => ['external', 'all'],
            'Run Task panel on a folder' => ['manual', 'folder'],
            'Run Task panel on files' => ['manual', 'file'],
            'schedule' => [ScheduledTaskLauncher::TRIGGER_SCHEDULE, 'folder'],
            'schedule Run Now' => [ScheduledTaskLauncher::TRIGGER_MANUAL, 'folder'],
            'schedule catch-up' => [ScheduledTaskLauncher::TRIGGER_CATCHUP, 'folder'],
        ];
    }

    /**
     * Where the folders a launch names stand: inside a library that has finished its first scan,
     * outside every library, as a work folder does, or inside a library whose first scan has not
     * finished.
     */
    private const array PLACES = ['in a scanned library', 'outside every library', 'in a library in its first scan'];

    /** @return array<string, array{string, string, string, string, string}> */
    public static function launchPathsAtEachFileSource(): array
    {
        $cases = [];
        foreach (self::launchPaths() as $name => [$triggerSource, $target]) {
            foreach (FileSource::values() as $fileSource) {
                foreach ([SearchMode::QUERY, SearchMode::FILESYSTEM] as $taskMode) {
                    foreach (self::PLACES as $place) {
                        $cases[$name . ', ' . $fileSource . ', ' . $taskMode . ' task, ' . $place] = [$triggerSource, $target, $fileSource, $taskMode, $place];
                    }
                }
            }
        }

        return $cases;
    }

    /**
     * The worker hands the job's trigger source and its File List Source option to the run, and
     * the run reads its files from the source the File List Source table names, wherever its
     * folders stand. A run that names nothing is refused before it searches.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('launchPathsAtEachFileSource')]
    public function testEachLaunchPathReadsItsFilesFromTheSourceItsFileSourceNames(string $triggerSource, string $target, string $fileSource, string $taskMode, string $place): void
    {
        $folder = $this->createTemporaryDirectory('file-source');
        $file = $folder . '/S01E01.mkv';
        touch($file);
        $targets = match ($target) {
            'file' => [$file],
            'folder' => [$folder],
            default => [],
        };
        $master = new RunOptions([]);
        $master->applyMasterDefaults([]);
        $master->beginRun();
        $processor = self::launchProcessor($taskMode);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $source = null;
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturnCallback(
            static function () use ($master, $processor, $place, &$source): \App\Tasks\Batch\Processors\BatchProcessor {
                $source = self::discovererFor($master, $place)->source($processor, SearchMode::resolve($master, $processor->getDefaultSearchMode()));
                return self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
            },
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0)));
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
        );
        // A preset or the Run Task panel sets File List Source as one of the job's options, and a
        // runAll launch writes run_all beside it.
        $config = ['target_paths' => $targets, 'file_source' => $fileSource] + ($target === 'all' ? ['run_all' => true] : []);
        $context = new TaskExecutionContext(0, 'task', $config, $targets, null, triggerSource: $triggerSource);

        $validated = $adapter->validate($context);
        if ($validated->isSuccess()) {
            $adapter->execute($context, self::createStub(TaskProgressReporter::class))->log(self::createStub(ResultHandler::class), __METHOD__);
        }

        $expected = self::expectedSource($triggerSource, $target, $fileSource, $taskMode, $place);
        self::assertSame($expected === null, $validated->isFailure(), 'Only a run that names nothing is refused.');
        self::assertSame($expected, $source);
        self::assertSame($target === 'all', $master->isRunAll(), 'Only a runAll launch covers the whole scope.');
    }

    /** A CLI run keeps the baseline, so it reads the source a person's run does, and `--file-source` overrides it. */
    #[\PHPUnit\Framework\Attributes\DataProvider('cliRuns')]
    public function testACliRunReadsItsFilesFromTheSourceItsFileSourceNames(string $fileSource, string $taskMode, string $expected): void
    {
        $runOptions = \Tests\Support\RunOptionsFactory::fromCli(['dir' => ['/library/Show'], 'file-source' => $fileSource]);
        $processor = self::launchProcessor($taskMode);

        self::assertTrue($runOptions->isStartedByPersonOrSchedule());
        self::assertSame($expected, self::discovererFor($runOptions)->source($processor, SearchMode::resolve($runOptions, $taskMode)));
    }

    /** @return array<string, array{string, string, string}> */
    public static function cliRuns(): array
    {
        $cases = [];
        foreach (FileSource::values() as $fileSource) {
            foreach ([SearchMode::QUERY, SearchMode::FILESYSTEM] as $taskMode) {
                $cases[$fileSource . ', ' . $taskMode . ' task'] = [$fileSource, $taskMode, (string) self::expectedSource('cli', 'folder', $fileSource, $taskMode)];
            }
        }

        return $cases;
    }

    /**
     * The File List Source table. Named files are walked. Disk walks and Library Database reads the
     * library, through the task's query for a query task. Automatic walks for a trigger or an
     * API call and follows the task for a person, a schedule or the CLI, except that it walks
     * where the library does not hold the files yet: a folder outside every library, or a library
     * whose first scan has not finished. A runAll run reads as named folders do, and reaches every
     * library, so a library in its first scan makes it walk too, while a folder of its own stands
     * nowhere.
     */
    private static function expectedSource(string $triggerSource, string $target, string $fileSource, string $taskMode, string $place = 'in a scanned library'): ?string
    {
        $library = $taskMode === SearchMode::QUERY ? SearchMode::QUERY : SearchMode::DATABASE;
        $personOrSchedule = in_array($triggerSource, ['manual', 'cli', 'schedule', 'schedule-manual', 'schedule-catchup'], true);
        $libraryLacksFiles = $place === 'in a library in its first scan' || ($place === 'outside every library' && $target === 'folder');

        return match (true) {
            $target === 'none' => null,
            $target === 'file', $fileSource === FileSource::DISK => SearchMode::FILESYSTEM,
            $fileSource === FileSource::DATABASE => $library,
            $personOrSchedule && $libraryLacksFiles => SearchMode::FILESYSTEM,
            $personOrSchedule => $taskMode,
            default => SearchMode::FILESYSTEM,
        };
    }

    private static function launchProcessor(string $taskMode): ProcessorInterface
    {
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getDefaultSearchMode')->willReturn($taskMode);
        $processor->method('getSearchQuery')->willReturn(new \App\Core\Database\BuiltQuery('SELECT mf.file_path FROM media_files mf WHERE mf.deleted_at IS NULL'));

        return $processor;
    }

    private static function discovererFor(RunOptions $runOptions, string $place = 'in a scanned library'): \App\Tasks\Batch\Processors\BatchFileDiscoverer
    {
        return new \App\Tasks\Batch\Processors\BatchFileDiscoverer(
            $runOptions,
            self::createStub(\App\Library\Scanner\FileSearch::class),
            self::createStub(\App\Library\Files\LiveFileSnapshotRepository::class),
            self::createStub(\App\Library\Paths\TitlePathResolver::class),
            self::createStub(\App\Library\Paths\MediaTypeClassifier::class),
            self::createStub(LoggerInterface::class),
            new \App\Tasks\Batch\Models\ProcessState(),
            self::librariesWith($place),
            new \App\MediaInfo\Filter\FilterSqlCompiler(new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            new \App\Tasks\Facts\LiveFileQuery(\Tests\Support\RunOptionsFactory::with(), new \App\MediaProcessing\Pipeline\Utils\QueryPathFilter()),
            self::firstScans($place),
        );
    }

    /**
     * Libraries that hold every folder a launch names, or none of them when the folders stand
     * outside every library, as a work folder does.
     */
    private static function librariesWith(string $place): \App\Config\Registry\LibraryRegistry
    {
        $registry = self::createStub(\App\Config\Registry\LibraryRegistry::class);
        $registry->method('findLibraryPathForPath')->willReturnCallback(static fn(string $path): ?\App\Config\Model\LibraryPath => $place === 'outside every library'
            ? null
            : new \App\Config\Model\LibraryPath($path, 'series', 1, null, false));

        return $registry;
    }

    /** First scans that every library has finished, or one library's that has not. */
    private static function firstScans(string $place): \App\Library\Libraries\LibraryFirstScans
    {
        $firstScans = self::createStub(\App\Library\Libraries\LibraryFirstScans::class);
        $firstScans->method('pendingFor')->willReturn(\App\Core\Models\Result::successWithArray($place === 'in a library in its first scan' ? [['id' => 1, 'name' => 'Series']] : []));

        return $firstScans;
    }

    /**
     * @param array<string, array{class: string, label?: string, defaults?: array<string, mixed>, planClass?: class-string, resolvesStaleTargets?: bool, resolvesSidecars?: bool}> $userTasks
     */
    private function createCatalog(array $userTasks = []): CliTaskCatalog
    {
        $definitions = [];
        foreach ($userTasks as $key => $task) {
            $definitions[] = new \App\Tasks\Execution\Models\TaskDefinition(
                $key,
                $task['class'],
                $task['label'] ?? 'Test Task',
                '',
                true,
                false,
                1,
                \App\Tasks\Execution\Models\TaskDefinition::SCOPE_USER,
                [],
                $task['defaults'] ?? [],
                planClass: $task['planClass'] ?? null,
                resolvesSidecars: $task['resolvesSidecars'] ?? false,
                resolvesStaleTargets: $task['resolvesStaleTargets'] ?? true,
                movesFiles: $task['movesFiles'] ?? false,
            );
        }

        return new CliTaskCatalog($this->registryOf(...$definitions));
    }

    private function createAdapter(
        ?RunOptions         $masterOptions = null,
        ?CliTaskCatalog     $catalog = null,
        ?TaskInstantiator   $instantiator = null,
        ?BatchTaskFinalizer $finalizer = null,
        ?TaskRunOptions     $taskRunOptions = null,
        ?\App\Tasks\Execution\History\JobSettingsRepository $jobSettings = null,
        ?\App\Tasks\Plans\TaskPlanRegistry $plans = null,
        ?BatchProcessorFactory $factory = null,
        ?\App\Library\TitleTags\TitleTagTaskScope $tagScope = null,
        ?\App\Tasks\Execution\Support\StaleTargetResolver $staleTargetResolver = null,
        ?\App\Library\FileUse\WriterHandoverRegistry $handover = null,
        ?\App\Tasks\Execution\History\TaskFileHistoryRepository $history = null,
        ?\App\Tasks\Execution\TaskDeadline $deadline = null,
    ): BatchTaskAdapter {
        $finalizer ??= self::createStub(BatchTaskFinalizer::class);

        // Build a real listener factory (the listener it returns is final and cannot
        // be auto-doubled). Its collaborators are mocked; the listener is never
        // actually invoked because the BatchProcessor mock's run() is a no-op.
        $listenerFactory = new \App\Tasks\Execution\Support\WorkerBatchProgressListenerFactory(
            self::createStub(\App\Tasks\Batch\Progress\DiscoveredFilesRecorder::class),
            self::createStub(\App\Realtime\Mercure\MercurePublisher::class),
            self::createStub(ResultHandler::class),
        );

        // StaleTargetResolver is final; build a real one with mocked repos. With the
        // repos returning nothing, every missing target "gives up" and is passed
        // through unchanged. So it does not perturb these adapter tests.
        $mediaFiles = self::createStub(\App\Library\Files\MediaFileRepository::class);
        $mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(null));
        $staleTargetResolver ??= new \App\Tasks\Execution\Support\StaleTargetResolver(
            $mediaFiles,
            self::createStub(\App\Library\Files\MediaFileEventRepository::class),
            self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class),
            self::noRenamedFolder(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );

        // The adapter no longer takes TaskRunOptions directly. TaskOptionApplier owns
        // seeding it, for both the worker and the CLI. Tests that assert on the run's
        // options still pass their own holder in and read it back through the applier.
        $resolvedMasterOptions = $masterOptions ?? self::createStub(RunOptions::class);
        if ($jobSettings === null) {
            $jobSettings = self::createStub(\App\Tasks\Execution\History\JobSettingsRepository::class);
            $jobSettings->method('record')->willReturn(\App\Core\Models\Result::success('ok'));
        }

        return new BatchTaskAdapter(
            $catalog ?? $this->createCatalog(),
            $this->builtInLoader($instantiator),
            $factory ?? self::createStub(BatchProcessorFactory::class),
            $resolvedMasterOptions,
            $finalizer,
            $listenerFactory,
            new \App\Tasks\Execution\Support\TaskTargetExpander(self::createStub(LoggerInterface::class)),
            $staleTargetResolver,
            $plans ?? new \App\Tasks\Plans\TaskPlanRegistry(),
            $handover ?? new \App\Library\FileUse\WriterHandoverRegistry(),
            new \App\Tasks\Execution\Support\TaskOptionApplier(
                $resolvedMasterOptions,
                $taskRunOptions ?? new TaskRunOptions(),
                self::createStub(\App\Library\Extensions\ExtensionGroupService::class),
            ),
            $jobSettings,
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $tagScope,
            null,
            taskFileHistory: $history,
            deadline: $deadline,
        );
    }


    // validate()


    public function testValidateFailsWhenNoTargetPathsAndNotRunAll(): void
    {
        $adapter = $this->createAdapter();
        $context = new TaskExecutionContext(
            jobId      : 1,
            taskKey     : TaskKeys::of(ConvertToMp4::class),
            config     : [],
            targetPaths: [],
            mediaFileId: null,
        );

        $result = $adapter->validate($context);
        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Target Paths', $result->getMessage());
    }

    public function testValidatePassesWhenTargetPathsPresent(): void
    {
        $adapter = $this->createAdapter();
        $context = new TaskExecutionContext(
            jobId      : 2,
            taskKey     : TaskKeys::of(ConvertToMp4::class),
            config     : ['target_paths' => ['/media/shows/SomeShow']],
            targetPaths: ['/media/shows/SomeShow'],
            mediaFileId: null,
        );

        $result = $adapter->validate($context);
        $this->assertTrue($result->isSuccess());
    }

    public function testValidatePassesWhenRunAllTrue(): void
    {
        $adapter = $this->createAdapter();
        $context = new TaskExecutionContext(
            jobId      : 3,
            taskKey     : TaskKeys::of(ConvertToMp4::class),
            config     : ['run_all' => true],
            targetPaths: [],
            mediaFileId: null,
        );

        $result = $adapter->validate($context);
        $this->assertTrue($result->isSuccess());
    }


    // execute(). Guard: empty dirs + files to abort


    /**
 * The adapter is the only thing that seeds a run's task options, and the tasks that
 * read them (EmbedSubtitles' subtitle_extensions, FixSubtitleFiles' whole option set) fall back to
 * their own defaults when nothing was seeded. So dropping the seed would silently
 * ignore every user-chosen option rather than fail. Nothing caught that until this
 * test: removing the initialize() call left all 502 task tests green.
 *
 * Seeding happens before the empty-targets guard, so this asserts on the options
 * even though the run itself then aborts.
 */
    public function testExecuteSeedsTheRunsTaskOptionsFromTheJobsMergedConfig(): void
    {
        $runOptions = new TaskRunOptions();

        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('getDirectories')->willReturn([]);
        $masterOptions->method('getFiles')->willReturn([]);

        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);

        $catalog = $this->createCatalog([TaskKeys::of(EmbedSubtitles::class) => ['class' => 'Some\\Processor', 'defaults' => []]]);

        $adapter = $this->createAdapter($masterOptions, $catalog, $instantiator, null, $runOptions);
        $context = new TaskExecutionContext(
            jobId      : 99,
            taskKey     : TaskKeys::of(EmbedSubtitles::class),
            config     : ['target_paths' => [], 'subtitle_extensions' => 'srt,ass', 'clean_subtitle_text' => true],
            targetPaths: [],
            mediaFileId: null,
        );

        $adapter->execute($context, self::createStub(TaskProgressReporter::class))
            ->log(self::createStub(ResultHandler::class), __METHOD__);

        $this->assertSame('srt,ass', $runOptions->get('subtitle_extensions'), 'The run must carry the job\'s task-specific options.');
        $this->assertTrue($runOptions->get('clean_subtitle_text'));
    }

    /**
     * The run records under its own job the default each option had before the run's own
     * options, including one the run set, for the task monitor to compare against.
     */
    public function testExecuteRecordsTheDefaultsTheRunUsed(): void
    {
        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('getDirectories')->willReturn([]);
        $masterOptions->method('getFiles')->willReturn([]);

        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $catalog = $this->createCatalog([TaskKeys::of(EmbedSubtitles::class) => ['class' => 'Some\\Processor', 'defaults' => ['subtitle_extensions' => 'srt', 'languages' => ['en']]]]);

        $jobSettings = $this->createMock(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $jobSettings->expects($this->once())->method('record')
            ->with(99, $this->callback(static function (array $record): bool {
                $task = \App\Tasks\Execution\Models\RunSettingSource::Task;
                return $record['languages'] === ['value' => ['en'], 'source' => $task]
                    && $record['subtitle_extensions'] === ['value' => 'srt', 'source' => $task]
                    && is_array($record['dry_run'] ?? null)
                    && ($record['dry_run']['source'] ?? null) === \App\Tasks\Execution\Models\RunSettingSource::Settings;
            }))
            ->willReturn(\App\Core\Models\Result::success('ok'));

        $adapter = $this->createAdapter($masterOptions, $catalog, $instantiator, null, null, $jobSettings);
        $context = new TaskExecutionContext(
            jobId      : 99,
            taskKey     : TaskKeys::of(EmbedSubtitles::class),
            config     : ['target_paths' => [], 'subtitle_extensions' => 'srt,ass'],
            targetPaths: [],
            mediaFileId: null,
        );

        $adapter->execute($context, self::createStub(TaskProgressReporter::class))
            ->log(self::createStub(ResultHandler::class), __METHOD__);
    }

    /** A later run must not inherit the previous run's options from the shared holder. */
    public function testSeedingARunReplacesThePreviousRunsOptionsWholesale(): void
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize(['subtitle_extensions' => 'sup', 'clean_subtitle_text' => true]);

        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('getDirectories')->willReturn([]);
        $masterOptions->method('getFiles')->willReturn([]);

        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);

        $catalog = $this->createCatalog([TaskKeys::of(EmbedSubtitles::class) => ['class' => 'Some\\Processor', 'defaults' => []]]);

        $adapter = $this->createAdapter($masterOptions, $catalog, $instantiator, null, $runOptions);
        $context = new TaskExecutionContext(
            jobId      : 100,
            taskKey     : TaskKeys::of(EmbedSubtitles::class),
            config     : ['target_paths' => []],
            targetPaths: [],
            mediaFileId: null,
        );

        $adapter->execute($context, self::createStub(TaskProgressReporter::class))
            ->log(self::createStub(ResultHandler::class), __METHOD__);

        $this->assertNull($runOptions->get('subtitle_extensions'), 'The previous run\'s options must not survive into this one.');
        $this->assertNull($runOptions->get('clean_subtitle_text'));
    }

    public function testExecuteFailsWhenDirsAndFilesAreEmpty(): void
    {
        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('getDirectories')->willReturn([]);
        $masterOptions->method('getFiles')->willReturn([]);

        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);

        $catalog = $this->createCatalog([TaskKeys::of(ConvertToMp4::class) => ['class' => 'Some\\Processor', 'defaults' => []]]);

        $adapter = $this->createAdapter($masterOptions, $catalog, $instantiator);
        $context = new TaskExecutionContext(
            jobId      : 99,
            taskKey     : TaskKeys::of(ConvertToMp4::class),
            config     : ['target_paths' => []],
            targetPaths: [],
            mediaFileId: null,
        );

        $result = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('name no folder and no file', $result->getMessage());
    }


    /**
     * A real run that names its dry run reads the dry run's found files a page at a time, so it
     * runs on them alone. When the task history no longer keeps that list, or the run cannot read
     * it, the run fails and says so, rather than running on nothing or on the dry run's whole
     * scope, which its targets name for its path locks.
     *
     * @param list<array{seq: int, path: string}>|null $rows the dry run's found files, or null for a run with no history to read them from
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[['seq' => 1, 'path' => '/media/A/one.mkv'], ['seq' => 2, 'path' => '/media/B/two.mkv']], true])]
    #[\PHPUnit\Framework\Attributes\TestWith([[], false])]
    #[\PHPUnit\Framework\Attributes\TestWith([null, false])]
    public function testARealRunOnTheFilesADryRunFoundRunsOnThemOrFails(?array $rows, bool $runs): void
    {
        $master = new RunOptions([]);
        $master->applyMasterDefaults([]);
        $master->beginRun();
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::launchProcessor(SearchMode::FILESYSTEM));
        $ran = false;
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturnCallback(static function () use (&$ran): \App\Tasks\Batch\Processors\BatchProcessor {
            $ran = true;
            return self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
        });
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0)));
        $history = null;
        if ($rows !== null) {
            $history = self::createStub(\App\Tasks\Execution\History\TaskFileHistoryRepository::class);
            $history->method('foundFilePageOfDryRun')->willReturnCallback(
                static fn(int $jobId, int $after): \App\Core\Models\Result => \App\Core\Models\Result::successWithArray(array_values(array_filter($rows, static fn(array $row): bool => $row['seq'] > $after))),
            );
        }
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
            history: $history,
        );
        $scope = sys_get_temp_dir();
        $context = new TaskExecutionContext(0, 'task', ['target_paths' => [$scope], 'found_by_dry_run' => 7], [$scope], null, triggerSource: Trigger::SOURCE_SCRIPT);

        $result = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        $named = [];
        foreach ($master->getNamedFilePages()?->each() ?? [] as $page) {
            $named = [...$named, ...$page];
        }

        self::assertSame($runs, $ran, $result->getMessage());
        self::assertSame(!$runs, $result->isFailure(), $result->getMessage());
        self::assertSame([], $master->getDirectories(), 'The run never walks the dry run\'s scope.');
        if ($runs) {
            self::assertSame(['/media/A/one.mkv', '/media/B/two.mkv'], $named);
        } else {
            self::assertStringContainsString('dry run #7', $result->getMessage());
        }
    }

    /**
     * A runAll run with a title-tag scope asks the tags across every library, and the
     * tagged files, read a page at a time, are then the whole run, so a run whose tags match
     * nothing fails with "No directories or files to process" rather than running over every library.
     *
     * @param list<string>|null $expectedFiles the files the run covers, or null when it never starts
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tagScopedRunAll')]
    public function testARunAllRunWithATagScopeRunsOnlyTheTaggedFiles(string $tag, ?array $expectedFiles): void
    {
        $db = new \App\Core\Database\SqliteConnection(':memory:');
        $mainDatabase = self::createStub(\App\Core\Database\MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new \App\Core\Database\Schema\CurrentSchema($mainDatabase, new \App\Core\Database\Schema\SchemaDdlOperations($mainDatabase, $logger)))->create();
        $now = '2026-11-21 00:00:00';
        foreach ([1 => '/media/A/one.mkv', 2 => '/media/B/two.mkv'] as $id => $path) {
            self::assertTrue($db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'T{$id}', '/media/t{$id}', 'movie', '{$now}', '{$now}')"));
            self::assertTrue($db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, {$id}, '{$now}', '{$now}')"));
            self::assertTrue($db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$id}, '{$path}', '" . basename($path) . "', 'mkv', 1, 1, '{$now}')"));
        }
        self::assertTrue($db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'anime', 'anime', 'anime', '{$now}', '{$now}')"));
        self::assertTrue($db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (2, 1, 'person', '', '{$now}')"));

        $master = new RunOptions([]);
        $master->applyMasterDefaults([]);
        $master->beginRun();
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::launchProcessor(SearchMode::FILESYSTEM));
        $ran = false;
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturnCallback(static function () use (&$ran): \App\Tasks\Batch\Processors\BatchProcessor {
            $ran = true;
            return self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
        });
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0)));
        $adapter = $this->createAdapter(
            masterOptions: $master,
            catalog: $this->createCatalog(['task' => ['class' => 'Some\\Processor', 'defaults' => []]]),
            instantiator: $instantiator,
            finalizer: $finalizer,
            factory: $factory,
            tagScope: new \App\Library\TitleTags\TitleTagTaskScope($mainDatabase, $logger, new \App\Core\Database\SqliteRunnerFactory()),
        );
        $context = new TaskExecutionContext(0, 'task', ['run_all' => true, 'required_title_tags' => [$tag]], [], null, triggerSource: Trigger::SOURCE_SCRIPT);

        self::assertTrue($adapter->validate($context)->isSuccess());
        $result = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        $named = [];
        foreach ($master->getNamedFilePages()?->each() ?? [] as $page) {
            $named = [...$named, ...$page];
        }
        $db->close();

        self::assertSame($expectedFiles !== null, $ran, $result->getMessage());
        self::assertSame($expectedFiles === null, $result->isFailure(), $result->getMessage());
        if ($expectedFiles === null) {
            self::assertStringContainsString('name no folder and no file', $result->getMessage());
        }
        self::assertSame([], $master->getFiles(), 'The run holds no list of the tagged files.');
        self::assertSame($expectedFiles ?? [], $named, 'The run reads the tagged files a page at a time.');
        self::assertFalse($master->isRunAll(), 'The tagged files replace the whole scope.');
    }

    /** @return array<string, array{string, list<string>|null}> */
    public static function tagScopedRunAll(): array
    {
        return [
            'a tag one title carries' => ['anime', ['/media/B/two.mkv']],
            'a tag no title carries' => ['nobody', null],
        ];
    }


    // execute(). Target paths are set on the run options before running processor


    public function testExecuteSetsTargetPathsOnTheRunOptions(): void
    {
        $targetPaths = ['/media/shows/SomeShow/Season 01'];

        $capturedDefaults = [];
        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('getDirectories')->willReturn($targetPaths);
        $masterOptions->method('getFiles')->willReturn([]);
        // setScriptDefaults is now called more than once (merged per-run options +
        // the files/directories split); capture every call and assert the split.
        $masterOptions->method('setScriptDefaults')->willReturnCallback(
            function (array $overrides) use (&$capturedDefaults): void {
                $capturedDefaults[] = $overrides;
            },
        );

        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);

        $catalog = $this->createCatalog([TaskKeys::of(ConvertToMp4::class) => ['class' => 'Some\\Processor', 'defaults' => []]]);

        // The finalizer must be stubbed: `Result` is final, so PHPUnit cannot
        // auto-generate finalize()'s return and execute() dies partway.
        // `assertTrue($result->isSuccess() || $result->isFailure())` would hide it:
        // that accepts either outcome, so the run could fail for a pure test-setup
        // reason and still look green.
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(
            \App\Core\Models\Result::successWithObject(
                new \App\Tasks\Execution\Models\TaskRunSummary(
                    total: 1,
                    evaluated: 1,
                    failed: 0,
                    skipped: 0,
                    changed: 0,
                ),
                '',
                LogLevel::Debug,
            ),
        );

        $adapter = $this->createAdapter($masterOptions, $catalog, $instantiator, $finalizer);
        $context = new TaskExecutionContext(
            jobId      : 100,
            taskKey     : TaskKeys::of(ConvertToMp4::class),
            config     : ['target_paths' => $targetPaths],
            targetPaths: $targetPaths,
            mediaFileId: null,
        );

        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=100');
            $result = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        $this->assertTrue($result->isSuccess(), 'execute() message: ' . $result->getMessage());
        $this->assertContains(['files' => $targetPaths, 'directories' => []], $capturedDefaults);
    }


    // execute(). Propagates the finalizer's TaskRunSummary payload


    public function testExecutePropagatesFinalizerSummary(): void
    {
        $targetPaths = ['/media/shows/SomeShow/Season 01'];

        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('getDirectories')->willReturn($targetPaths);
        $masterOptions->method('getFiles')->willReturn([]);

        $processor = self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);

        $catalog = $this->createCatalog([TaskKeys::of(ConvertToMp4::class) => ['class' => 'Some\\Processor', 'defaults' => []]]);

        $summary = new \App\Tasks\Execution\Models\TaskRunSummary(
            total: 1,
            evaluated: 1,
            failed: 0,
            skipped: 0,
            changed: 0,
        );
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(
            \App\Core\Models\Result::successWithObject($summary, '', LogLevel::Debug),
        );

        $adapter = $this->createAdapter($masterOptions, $catalog, $instantiator, $finalizer);
        $context = new TaskExecutionContext(
            jobId      : 101,
            taskKey     : TaskKeys::of(ConvertToMp4::class),
            config     : ['target_paths' => $targetPaths],
            targetPaths: $targetPaths,
            mediaFileId: null,
        );

        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=101');
            $result = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        $this->assertTrue($result->isSuccess(), 'execute() message: ' . $result->getMessage());
        // The finalizer's counts, in the task's own words for its rows and its blocked rows.
        $outcome = $result->getValue();
        $this->assertInstanceOf(\App\Tasks\Execution\Models\TaskRunSummary::class, $outcome);
        $this->assertEquals($summary->inWords($outcome->words), $outcome);
        $this->assertSame($summary->total, $outcome->total);
    }

    /** Plan entries supply discovery paths and the per-file registry. */
    public function testPlanHydrationSelectsItsEntriesInsteadOfPostedPaths(): void
    {
        $master = new RunOptions([]);
        $master->beginRun();
        $plans = new \App\Tasks\Plans\TaskPlanRegistry();
        $catalog = $this->createCatalog(['plan-task' => [
            'class' => 'Some\\Processor', 'defaults' => [],
            'planClass' => \Tests\Unit\Tasks\Plans\Fixtures\StubPlan::class,
            'resolvesStaleTargets' => false,
        ]]);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $adapter = $this->createAdapter($master, $catalog, $instantiator, plans: $plans);
        $context = new TaskExecutionContext(
            0,
            'plan-task',
            ['target_paths' => ['/wrong.mkv']],
            [],
            null,
            ['version' => 1, 'entries' => [['media_file_id' => 23, 'path' => '/media/plan.mkv']]],
        );
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=0');
            $result = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }
        $entry = $plans->entryForPath('/media/plan.mkv');
        self::assertSame([true, ['/media/plan.mkv'], 23, null], [
            $result->isSuccess(), $master->getFiles(), $entry instanceof \App\Tasks\Plans\PlanEntry ? $entry->mediaFileId : null,
            $plans->entryForPath('/wrong.mkv'),
        ]);
    }

    /**
     * A launch that left its plan's entries to the start of the run has them read then, with the run's
     * own id, so the run works on the files that reading found, and a refusal that only the reading
     * finds ends the run with its reason.
     */
    public function testARunWhosePlanIsReadAtItsStartRunsOnWhatTheReadingFound(): void
    {
        foreach ([true, false] as $reads) {
            $master = new RunOptions([]);
            $master->beginRun();
            $plans = new \App\Tasks\Plans\TaskPlanRegistry();
            $catalog = $this->createCatalog(['plan-task' => [
                'class' => 'Some\\Processor', 'defaults' => [],
                'planClass' => \Tests\Unit\Tasks\Plans\Fixtures\StubPlan::class,
                'resolvesStaleTargets' => false,
            ]]);
            $asked = [];
            $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, \App\Tasks\Batch\Contracts\ReadsItsPlanAtRunStartInterface::class]);
            $processor->method('readsPlanAtRunStart')->willReturn(true);
            $processor->method('readPlanAtRunStart')->willReturnCallback(static function (array $plan, int $jobId) use (&$asked, $reads): \App\Core\Models\Result {
                $asked[] = $jobId;

                return $reads
                    ? \App\Core\Models\Result::successWithArray(['entries' => [['media_file_id' => 23, 'path' => '/media/read.mkv']]] + $plan)
                    : \App\Core\Models\Result::invalidArgumentFailure('The files that task #9 moved are already back where they were.');
            });
            $instantiator = self::createStub(TaskInstantiator::class);
            $instantiator->method('instantiate')->willReturn($processor);
            $finalizer = self::createStub(BatchTaskFinalizer::class);
            $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0)));
            $adapter = $this->createAdapter($master, $catalog, $instantiator, $finalizer, plans: $plans);
            $context = new TaskExecutionContext(0, 'plan-task', ['target_paths' => ['/media/now']], [], null, ['version' => 1, 'entries' => []]);
            $failed = [];
            $reporter = self::createStub(TaskProgressReporter::class);
            $reporter->method('emit')->willReturnCallback(static function (string $stage, int $percent, string $message) use (&$failed): void {
                if ($stage === 'failed') {
                    $failed[] = $message;
                }
            });
            $previous = getenv('TASK_JOB_ID');
            try {
                putenv('TASK_JOB_ID=77');
                $result = $adapter->execute($context, $reporter);
            } finally {
                putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
            }
            if ($reads) {
                self::assertSame([true, [77], ['/media/read.mkv'], []], [$result->isSuccess(), $asked, $master->getFiles(), $failed]);
            } else {
                self::assertSame([false, [77], ['The files that task #9 moved are already back where they were.']], [$result->isSuccess(), $asked, $failed]);
            }
        }
    }

    /**
     * A file that is not at its path is dropped when the run's files are looked for, so a task that
     * can put a planned source back under its name is asked before that, with the plan.
     */
    public function testAPlannedRunLetsItsTaskRestoreItsSourcesBeforeItLooksForThem(): void
    {
        $master = new RunOptions([]);
        $master->beginRun();
        $catalog = $this->createCatalog(['plan-task' => [
            'class' => 'Some\\Processor', 'defaults' => [],
            'planClass' => \Tests\Unit\Tasks\Plans\Fixtures\StubPlan::class,
            'resolvesStaleTargets' => false,
        ]]);
        $seen = [];
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, \App\Tasks\Batch\Contracts\RestoresPlannedSourcesInterface::class]);
        $processor->method('restorePlannedSources')->willReturnCallback(static function (\App\Tasks\Plans\PlanInterface $plan) use (&$seen, $master): void {
            $seen[] = [$plan->targetPaths(), $master->getFiles()];
        });
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $adapter = $this->createAdapter($master, $catalog, $instantiator, plans: new \App\Tasks\Plans\TaskPlanRegistry());
        $context = new TaskExecutionContext(0, 'plan-task', [], [], null, ['version' => 1, 'entries' => [['media_file_id' => 23, 'path' => '/media/plan.mkv']]]);
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=0');
            $ran = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([[['/media/plan.mkv'], []]], $seen);
    }

    /**
     * A task that writes a planned file only while its size and modified time are what Edit
     * Subtitles read names the plan's files to the file use checks, which then leave the two-minute
     * wait to that comparison. A task that does not compare them names nothing.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testAPlannedRunOfATaskThatComparesItsFilesAdmitsThem(bool $compares): void
    {
        $master = new RunOptions([]);
        $master->beginRun();
        $catalog = $this->createCatalog(['plan-task' => [
            'class' => 'Some\\Processor', 'defaults' => [],
            'planClass' => \Tests\Unit\Tasks\Plans\Fixtures\StubPlan::class,
            'resolvesStaleTargets' => false,
        ]]);
        $processor = $compares
            ? self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, \App\Tasks\Batch\Contracts\ComparesPlannedFilesInterface::class])
            : self::createStub(ProcessorInterface::class);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $handover = new \App\Library\FileUse\WriterHandoverRegistry();
        $adapter = $this->createAdapter($master, $catalog, $instantiator, plans: new \App\Tasks\Plans\TaskPlanRegistry(), handover: $handover);
        $context = new TaskExecutionContext(0, 'plan-task', [], [], null, ['version' => 1, 'entries' => [['media_file_id' => 23, 'path' => '/media/plan.srt']]]);
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=0');
            $ran = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame($compares, $handover->isPlannedFile('/media/plan.srt'));
    }

    /**
     * A planned file that is not at its path is traded for the one live file of the same item, but
     * not when the task says where the file is now, as Accept says of a split's original that a
     * stopped install sent to the trash. Trading it would make the run's item another file, and
     * Accept would book the split on that file's row.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testAPlannedFileTheTaskSaysWhereItIsKeepsItsPath(bool $taskKnowsThePlace): void
    {
        $dir = $this->createTemporaryDirectory('adapter-relocated');
        $newPlace = $dir . '/Show - S01E01-E02 [1080p].mkv';
        file_put_contents($newPlace, 'video');
        $planned = $dir . '/Show - S01E01-E02.mkv';
        $mediaFiles = self::createStub(\App\Library\Files\MediaFileRepository::class);
        $mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 23, 'media_item_id' => 5, 'edge_hash' => 'same', 'file_size' => 5]));
        $mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([['id' => 24, 'file_path' => $newPlace, 'edge_hash' => 'same', 'file_size' => 5]]);
        $events = self::createStub(\App\Library\Files\MediaFileEventRepository::class);
        $events->method('findForwardReplacement')->willReturn(\App\Core\Models\Result::successWithNullableInt(null));
        $jobs = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $jobs->method('hasActiveJobForPath')->willReturn(\App\Core\Models\Result::successWithBool(false));
        $resolver = new \App\Tasks\Execution\Support\StaleTargetResolver($mediaFiles, $events, $jobs, self::noRenamedFolder(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        $master = new RunOptions([]);
        $master->beginRun();
        $plans = new \App\Tasks\Plans\TaskPlanRegistry();
        $catalog = $this->createCatalog(['plan-task' => [
            'class' => 'Some\\Processor', 'defaults' => [],
            'planClass' => \Tests\Unit\Tasks\Plans\Fixtures\StubPlan::class,
        ]]);
        $asked = [];
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, \App\Tasks\Batch\Contracts\RelocatesSourcesInterface::class]);
        $processor->method('relocatedSource')->willReturnCallback(static function (string $path) use (&$asked, $plans, $taskKnowsThePlace, $dir): ?string {
            // The task finds a file's place through its plan entry, so the entry is there when it is asked.
            $asked[] = [$path, $plans->entryForPath($path) !== null];

            return $taskKnowsThePlace ? $dir . '/trash/Show - S01E01-E02.mkv' : null;
        });
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $adapter = $this->createAdapter($master, $catalog, $instantiator, plans: $plans, staleTargetResolver: $resolver);
        $context = new TaskExecutionContext(0, 'plan-task', [], [], null, ['version' => 1, 'entries' => [['media_file_id' => 23, 'path' => $planned]]]);
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=0');
            $ran = $adapter->execute($context, self::createStub(TaskProgressReporter::class));
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        $expected = $taskKnowsThePlace ? $planned : $newPlace;
        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([$expected], $master->getFiles());
        self::assertSame([[$planned, true]], $asked);
        self::assertNotNull($plans->entryForPath($expected));
    }

    /** Plan validation stops batch creation on an unsupported version. */
    public function testInvalidPlanReturnsItsFailureBeforeBatchCreation(): void
    {
        $catalog = $this->createCatalog(['plan-task' => [
            'class' => 'Some\\Processor', 'defaults' => [],
            'planClass' => \Tests\Unit\Tasks\Plans\Fixtures\StubPlan::class,
        ]]);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $factory = $this->createMock(BatchProcessorFactory::class);
        $factory->expects(self::never())->method('create');
        $adapter = $this->createAdapter(catalog: $catalog, instantiator: $instantiator, factory: $factory);
        $result = $adapter->execute(new TaskExecutionContext(
            0,
            'plan-task',
            [],
            [],
            null,
            ['version' => 2, 'entries' => []],
        ), self::createStub(TaskProgressReporter::class));
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    /** Discovery failure preserves its Result and stops batch creation. */
    public function testDiscoveryFailurePropagatesBeforeBatchCreation(): void
    {
        $failure = \App\Core\Models\Result::runtimeFailure('Discovery failed.');
        $processor = self::createStub(\App\Tasks\Batch\Processors\AbstractBatchProcessor::class);
        $processor->method('prepareDiscovery')->willReturn($failure);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor);
        $factory = $this->createMock(BatchProcessorFactory::class);
        $factory->expects(self::never())->method('create');
        $adapter = $this->createAdapter(catalog: $this->createCatalog([
            'task' => ['class' => 'Some\\Processor', 'defaults' => []],
        ]), instantiator: $instantiator, factory: $factory);
        $result = $adapter->execute(new TaskExecutionContext(0, 'task', [], [], null), self::createStub(TaskProgressReporter::class));
        self::assertSame($failure, $result);
    }

    /** Finalizer failure preserves its Result at the worker boundary. */
    public function testFinalizerFailurePropagatesInsteadOfBecomingACompletedRun(): void
    {
        $failure = \App\Core\Models\Result::databaseFailure('Summary persistence failed.');
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn($failure);
        $master = new RunOptions([]);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $adapter = $this->createAdapter($master, $this->createCatalog([
            'task' => ['class' => 'Some\\Processor', 'defaults' => []],
        ]), $instantiator, $finalizer);
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=42');
            $result = $adapter->execute(
                new TaskExecutionContext(42, 'task', ['target_paths' => ['/media/a.mkv']], [], null),
                self::createStub(TaskProgressReporter::class),
            );
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }
        self::assertSame($failure, $result);
    }

    /**
     * A run whose plan says whether it asks connections to rescan, as the Undo of Move Files carries the undone
     * run's choice, has its batch write down its moves for a stop by that plan, whatever the option says, and a
     * plan that says nothing leaves it to the option.
     */
    public function testARunWritesDownItsMovesForAStopAsItsPlanAsksConnections(): void
    {
        foreach ([[['ask_connections_to_rescan' => true], true], [['ask_connections_to_rescan' => false], false], [[], null]] as [$asks, $expected]) {
            $master = new RunOptions([]);
            $master->beginRun();
            self::assertTrue($master->isAskConnectionsToRescan(), 'the option is on, so a plan that asks nothing differs from one that says no');
            $catalog = $this->createCatalog(['move-task' => [
                'class' => 'Some\\Processor', 'defaults' => [],
                'planClass' => \Tests\Unit\Tasks\Plans\Fixtures\StubPlan::class,
                'resolvesStaleTargets' => false,
                'movesFiles' => true,
            ]]);
            $instantiator = self::createStub(TaskInstantiator::class);
            $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
            $given = [];
            $factory = self::createStub(BatchProcessorFactory::class);
            $factory->method('create')->willReturnCallback(function (ProcessorInterface $processor, mixed $listener = null, bool $listsGoneFiles = false, mixed $needs = null, ?bool $asksConnections = null) use (&$given): \App\Tasks\Batch\Processors\BatchProcessor {
                $given[] = $asksConnections;

                return self::createStub(\App\Tasks\Batch\Processors\BatchProcessor::class);
            });
            $finalizer = self::createStub(BatchTaskFinalizer::class);
            $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject(new \App\Tasks\Execution\Models\TaskRunSummary(0, 0, 0, 0, 0)));
            $adapter = $this->createAdapter($master, $catalog, $instantiator, $finalizer, plans: new \App\Tasks\Plans\TaskPlanRegistry(), factory: $factory);

            $result = $adapter->execute(new TaskExecutionContext(0, 'move-task', ['target_paths' => ['/media/a.mkv']], [], null, ['version' => 1, 'entries' => [['media_file_id' => 23, 'path' => '/media/a.mkv']]] + $asks), self::createStub(TaskProgressReporter::class));

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame([$expected ?? $master->isAskConnectionsToRescan()], $given, json_encode($asks) ?: '');
        }
    }

    /** Batch exceptions produce a runtime failure with the original reason. */
    public function testBatchExceptionBecomesARunFailureWithItsReason(): void
    {
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willThrowException(new \RuntimeException('Batch exploded.'));
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $adapter = $this->createAdapter(new RunOptions([]), $this->createCatalog([
            'task' => ['class' => 'Some\\Processor', 'defaults' => []],
        ]), $instantiator, factory: $factory);
        $result = $adapter->execute(
            new TaskExecutionContext(0, 'task', ['target_paths' => ['/media/a.mkv']], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        self::assertSame([true, 'Task failed: Batch exploded.'], [$result->isRuntimeFailure(), $result->getMessage()]);
        self::assertNotNull($result->eventKey(), 'The worker logs the failure again, and the key makes both lines one row on the Events page.');
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $job
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tierCases')]
    public function testOnlyDeclaredHigherTiersOverrideLowerValues(array $defaults, array $job, int $expected): void
    {
        $master = new RunOptions([]);
        $master->applyMasterDefaults(['tasks.default_delay_seconds' => 13]);
        $master->beginRun();
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $adapter = $this->createAdapter($master, $this->createCatalog([
            'task' => ['class' => 'Some\\Processor', 'defaults' => $defaults],
        ]), $instantiator);
        $adapter->execute(new TaskExecutionContext(0, 'task', $job, [], null), self::createStub(TaskProgressReporter::class))
            ->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame($expected, $master->getDelaySeconds());
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, int}> */
    public static function tierCases(): array
    {
        return [
            'settings survive an absent declaration' => [[], [], 13],
            'task overrides settings' => [['delay_seconds' => 7], [], 7],
            'job overrides task' => [['delay_seconds' => 7], ['delay_seconds' => 2], 2],
        ];
    }


    /** The worker receives the item counts and their terminal lifecycle. */
    #[\PHPUnit\Framework\Attributes\DataProvider('outcomeCases')]
    public function testItemCountsReachTheWorkerWithTheDerivedTerminalStatus(int $failed, string $status): void
    {
        $state = new \App\Tasks\Batch\Models\ProcessState();
        $state->setTotalItems(3 + $failed);
        $state->incrementTotalEvaluated();
        $state->incrementTotalEvaluated();
        $state->incrementTotalChanged();
        $state->incrementTotalMatched();
        $state->incrementTotalSkipped();
        for ($i = 0; $i < $failed; $i++) {
            $state->incrementTotalFailed();
        }
        $summary = \App\Tasks\Execution\Models\TaskRunSummary::fromProcessState($state);
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('finalize')->willReturn(\App\Core\Models\Result::successWithObject($summary));
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $adapter = $this->createAdapter(new RunOptions([]), $this->createCatalog([
            'task' => ['class' => 'Some\\Processor', 'defaults' => []],
        ]), $instantiator, $finalizer);
        $previous = getenv('TASK_JOB_ID');
        try {
            putenv('TASK_JOB_ID=43');
            $result = $adapter->execute(
                new TaskExecutionContext(43, 'task', ['target_paths' => ['/media/a.mkv']], [], null),
                self::createStub(TaskProgressReporter::class),
            );
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }
        $actual = $result->isSuccess() ? $result->getValue() : null;
        self::assertSame([$status, 3 + $failed, 2, $failed, 1, 1, 1], [
            $actual?->terminalLifecycle()->value, $actual?->total, $actual?->evaluated,
            $actual?->failed, $actual?->skipped, $actual?->changed, $actual?->matched,
        ]);
    }

    /** @return array<string, array{int, string}> */
    public static function outcomeCases(): array
    {
        return ['no failed items' => [0, 'completed'], 'partial failure' => [1, 'completed_with_errors'],
            'multiple failures' => [2, 'completed_with_errors']];
    }

    /** A plan class outside the contract produces a logic failure. */
    public function testMisconfiguredPlanClassIsAReportedLogicFailure(): void
    {
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(ProcessorInterface::class));
        $adapter = $this->createAdapter(catalog: $this->createCatalog([
            'task' => ['class' => 'Some\\Processor', 'defaults' => [], 'planClass' => \stdClass::class],
        ]), instantiator: $instantiator);
        $result = $adapter->execute(
            new TaskExecutionContext(0, 'task', [], [], null, ['version' => 1]),
            self::createStub(TaskProgressReporter::class),
        );
        self::assertSame(
            [true, 'planClass stdClass for task task does not implement PlanInterface.'],
            [$result->isLogicFailure(), $result->getMessage()],
        );
    }


    /** An unknown task produces an argument failure naming its ID. */
    public function testUnknownTaskReportsItsId(): void
    {
        $adapter = $this->createAdapter(catalog: $this->createCatalog([]));
        $result = $adapter->execute(
            new TaskExecutionContext(0, 'missing', [], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        self::assertSame([true, 'Task not found in user tasks: missing'], [$result->isInvalidArgumentFailure(), $result->getMessage()]);
    }

    /** A nonprocessor task produces a logic failure naming its class. */
    public function testNonProcessorTaskReportsItsClass(): void
    {
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(new \stdClass());
        $adapter = $this->createAdapter(catalog: $this->createCatalog([
            'task' => ['class' => \stdClass::class, 'defaults' => []],
        ]), instantiator: $instantiator);
        $result = $adapter->execute(
            new TaskExecutionContext(0, 'task', [], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        self::assertSame(
            [true, 'Task class does not implement ProcessorInterface: stdClass'],
            [$result->isLogicFailure(), $result->getMessage()],
        );
    }


    /** A Title History in which no title folder was renamed. */
    private static function noRenamedFolder(): \App\Library\TitleHistory\TitleHistoryRepository
    {
        $history = self::createStub(\App\Library\TitleHistory\TitleHistoryRepository::class);
        $history->method('foldersNow')->willReturn(\App\Core\Models\Result::successWithArray([]));

        return $history;
    }
}
