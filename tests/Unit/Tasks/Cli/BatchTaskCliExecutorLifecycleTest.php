<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\BatchProcessor;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Cli\BatchProgressBridge;
use App\Tasks\Cli\BatchTaskCliExecutor;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * CLI batches preserve their summaries and leave inherited jobs to their owner.
 */
final class BatchTaskCliExecutorLifecycleTest extends TestCase
{
    private string|false $originalTaskJobId;
    private int $outputLevel;
    /** @var array<string, list<mixed>> */
    private array $observed = [];
    /** @var list<int> */
    private array $recordedSettings = [];
    /** @var list<string> The stage lists the run's progress writes carried, in order. */
    private array $stagesWritten = [];

    /** Saves the caller's environment and starts an empty job observation record. */
    protected function setUp(): void
    {
        $this->originalTaskJobId = getenv('TASK_JOB_ID');
        putenv('TASK_JOB_ID');
        $this->outputLevel = ob_get_level();
        $this->observed = ['created' => [], 'finished' => [], 'counts' => [], 'progress' => [], 'published' => [], 'events' => [], 'swept' => [], 'runs' => [], 'finalized' => [], 'listeners' => [], 'overrides' => []];
    }

    /** Restores the job environment and releases output buffers left by a failed assertion. */
    protected function tearDown(): void
    {
        while (ob_get_level() > $this->outputLevel) {
            ob_end_clean();
        }
        putenv($this->originalTaskJobId === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $this->originalTaskJobId);
    }

    /** An owned job stores every summary count and its terminal verdict. */
    #[DataProvider('summaries')]
    public function testOwnedJobClosesWithItsSummary(TaskRunSummary $summary, string $status, string $message, string $sentence, bool $dryRun, bool $isFailureCount): void
    {
        $result = $this->executor($summary)->execute('test-task', ['dry_run' => $dryRun]);

        // The job keeps every option the run resolved, the one the command line set included.
        $created = $this->observed['created'][0] ?? null;
        self::assertIsArray($created);
        $options = $created['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame($dryRun, $options['dry_run'] ?? null);
        unset($created['options']);
        $this->observed['created'][0] = $created;
        self::assertSame([9], $this->recordedSettings, 'the job keeps the defaults its options were compared with');

        self::assertSame([
            'created' => [['preset_snapshots' => [], 'task_key' => 'test-task', 'status' => 'running', 'worker' => getmypid(), 'target_paths' => ['/media/tv'], 'trigger_source' => 'cli', 'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation)->toArray(), 'result_columns' => []]],
            'finished' => [[9, $status, $status === 'completed' ? null : $message, null, $isFailureCount]],
            'counts' => [[9, ['total' => $summary->total, 'evaluated' => $summary->evaluated, 'failed' => $summary->failed, 'skipped' => $summary->skipped, 'deferred' => 0, 'changed' => $summary->changed, 'matched' => $summary->matched, 'would_change' => $summary->wouldChange, 'scope_file_count' => $summary->scopeFileCount]]],
            // The run writes its step list once its files are worked through and once its
            // results are written, each with the line a run of the task worker shows then.
            'progress' => [[9, 'running', 5, 'CLI task started.'], [9, 'running', 95, BatchRunStages::FINALIZING_LINE], [9, 'running', 95, BatchRunStages::FINALIZING_LINE], [9, $status, 100, $message]],
            'published' => [[9, 'running', 5, 'CLI task started.', '/media/tv', 'test-task', 'cli'], [9, 'running', 95, BatchRunStages::FINALIZING_LINE, '/media/tv', 'test-task', 'cli'], [9, 'running', 95, BatchRunStages::FINALIZING_LINE, '/media/tv', 'test-task', 'cli'], [9, $status, 100, $message, '/media/tv', 'test-task', 'cli']],
            'events' => [[EventType::TaskStarted, "Started 'Test task' on 1 file.", 9], [$status === 'completed' ? EventType::TaskFinished : EventType::TaskFailed, $sentence, 9]],
            'swept' => [[9, $status]], 'runs' => [9], 'finalized' => [[9, 'test-task']], 'listeners' => [BatchProgressBridge::class],
            'overrides' => [['dry_run' => $dryRun]],
            'result' => $status === 'completed' ? [true, 'Batch task completed.', 'BatchTaskCliExecutor'] : [false, $message, 'BatchTaskCliExecutor'], 'environment' => '9', 'output_level' => $this->outputLevel,
        ], $this->snapshot($result), 'owned-summary');
    }

    /**
     * A console run's Process Files ends with errors when files of the run failed and with the
     * check mark when every file held, in the stage list it writes once its files are worked through.
     */
    #[DataProvider('summaries')]
    public function testTheProcessStepSaysWhetherFilesOfTheRunFailed(TaskRunSummary $summary, string $status, string $message, string $sentence, bool $dryRun, bool $isFailureCount): void
    {
        $result = $this->executor($summary)->execute('test-task', ['dry_run' => $dryRun]);

        self::assertSame($status === 'completed', $result->isSuccess(), $result->getMessage());
        $written = $this->stagesWritten[0] ?? null;
        self::assertIsString($written);
        $problem = null;
        $states = [];
        foreach (\App\Core\Progress\StageSnapshot::fromJson($written, $problem)->stages as $stage) {
            $states[$stage->key] = $stage->state->value;
        }
        self::assertSame($summary->failed > 0 ? 'partial' : 'done', $states['process'] ?? null);
    }

    /**
     * A console run its time limit stopped did not reach every file, so the stage lists it writes
     * leave Process Files unended and Finish not reached, as a run of the task worker leaves them.
     */
    public function testAConsoleRunStoppedAtItsTimeLimitLeavesProcessFilesUnended(): void
    {
        $result = $this->executor(new TaskRunSummary(7, 3, 0, 0, 0), timeLimitStopped: true)->execute('test-task');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $problem = null;
        foreach ($this->stagesWritten as $written) {
            $states = [];
            foreach (\App\Core\Progress\StageSnapshot::fromJson($written, $problem)->stages as $stage) {
                $states[$stage->key] = $stage->state->value;
            }
            self::assertNotSame('done', $states['process'] ?? null);
            self::assertNotSame('done', $states['finish'] ?? null);
        }
    }

    /**
     * A console run whose Cancel was pressed reads it between two groups, as a run of a worker
     * does, and ends canceled after it writes what it holds and marks the files it did not reach,
     * as after a Ctrl+C, and the process returns rather than being ended, so Cancel on Windows
     * never has to end it.
     */
    public function testAConsoleRunWhoseCancelWasAskedEndsCanceled(): void
    {
        $result = $this->executor(new TaskRunSummary(7, 3, 0, 0, 3), cancelAsked: true)->execute('test-task');

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame('Job #9 was canceled.', $result->getMessage());
        self::assertSame([9], $this->observed['runs']);
        self::assertSame([[9, 'canceled']], $this->observed['swept']);
        self::assertSame([[9, 'canceled', 'Canceled by user (Cancel).', null, false]], $this->observed['finished']);
        self::assertSame([9, 'canceled', 0, 'CLI task canceled by user.'], $this->observed['progress'][count($this->observed['progress']) - 1] ?? null);
        self::assertSame($this->outputLevel, ob_get_level(), 'The run gave back the output it captured.');
    }

    /** Supplies successful, partial failure, and dry run summaries.
     * @return iterable<string, array{TaskRunSummary, string, string, string, bool, bool}>
     */
    public static function summaries(): iterable
    {
        yield 'success' => [new TaskRunSummary(7, 5, 0, 2, 3, 1, 0, 11), 'completed', 'Completed: 5 checked, 3 changed, 1 match, 2 skipped of 7.', "'Test task' finished: 3 of 5 files modified. 2 files were skipped.", false, false];
        yield 'item failure' => [new TaskRunSummary(7, 4, 1, 2, 3, 1, 0, 11), 'completed_with_errors', '1 of 7 files failed, 4 were checked, 3 changed, 1 matched, and 2 were skipped.', "'Test task' finished with 1 file failed; 3 of 5 files modified. 2 files were skipped.", false, true];
        yield 'dry run' => [new TaskRunSummary(7, 5, 0, 2, 0, 1, 3, 11), 'completed', 'Completed: 5 checked, 3 would change, 1 match, 2 skipped of 7.', "Dry run of 'Test task' finished: 3 of 5 files would be modified. 2 files were skipped.", true, false];
    }

    /** A file the command named and the run could not see fails the run and the job. */
    public function testANamedFileNotSeenFailsTheRun(): void
    {
        $result = $this->executor(new TaskRunSummary(0, 0, 0, 0, 0, unseenFiles: ['/media/gone.srt']))->execute('test-task');
        $finished = $this->observed['finished'][0] ?? null;

        self::assertSame(
            [false, 'Named file not found: /media/gone.srt. It is missing or not a file, or a folder above it is closed to this account.', 'completed_with_errors'],
            [$result->isSuccess(), $result->getMessage(), is_array($finished) ? $finished[1] ?? null : null],
        );
    }

    /** A run inside a parent's job reports its failed files too, and so does one its time limit stopped. */
    #[DataProvider('failedRuns')]
    public function testAnInheritedRunReportsItsFailure(TaskRunSummary $summary, string $message): void
    {
        putenv('TASK_JOB_ID=42');
        $result = $this->executor($summary)->execute('test-task');

        self::assertSame([false, $message], [$result->isSuccess(), $result->getMessage()]);
    }

    /** @return iterable<string, array{TaskRunSummary, string}> */
    public static function failedRuns(): iterable
    {
        yield 'a failed file' => [new TaskRunSummary(1, 0, 1, 0, 0), '1 of 1 file failed.'];
        yield 'the time limit' => [
            new TaskRunSummary(7, 4, 0, 3, 3, runTimeLimitReachedSeconds: 60),
            'Stopped after 1 minute, the time limit per run, after going through 7 of 7 files, and 3 files were modified.',
        ];
    }

    /** Inherited jobs still aggregate results without making lifecycle transitions. */
    #[DataProvider('inheritedOutcomes')]
    public function testInheritedJobStaysUnderItsParent(bool $throws): void
    {
        putenv('TASK_JOB_ID= 42 ');
        $error = new RuntimeException('The batch crashed.');
        $executor = $this->executor(new TaskRunSummary(1, 1, 0, 0, 1), $throws ? $error : null);
        $result = null;
        $caught = null;
        try {
            $result = $executor->execute('test-task');
        } catch (RuntimeException $exception) {
            Result::runtimeFailure($exception->getMessage())->log(new ResultHandler(self::createStub(LoggerInterface::class)), __METHOD__);
            $caught = $exception;
        }
        self::assertSame([
            'created' => [], 'finished' => [], 'counts' => [], 'progress' => [], 'published' => [], 'events' => [], 'swept' => [],
            'runs' => $throws ? [] : [42], 'finalized' => $throws ? [] : [[42, 'test-task']], 'listeners' => [BatchProgressBridge::class],
            'overrides' => [],
            'result' => $throws ? null : [true, 'Batch task completed.', 'BatchTaskCliExecutor'],
            'environment' => ' 42 ', 'output_level' => $this->outputLevel, 'exception' => $throws ? $error : null,
        ], $this->snapshot($result) + ['exception' => $caught], 'inherited-owner');
        self::assertSame([], $this->recordedSettings, 'the parent job already keeps its settings');
    }

    /** Supplies both outcomes for a job owned by the parent worker.
     * @return array<string, array{bool}>
     */
    public static function inheritedOutcomes(): array
    {
        return ['success' => [false], 'exception' => [true]];
    }

    /** Exceptions close owned jobs before reaching the caller. */
    public function testExceptionClosesOwnedJobAndPreservesTheException(): void
    {
        $error = new RuntimeException('The batch crashed.');
        $executor = $this->executor(new TaskRunSummary(0, 0, 0, 0, 0), $error);
        $caught = null;
        try {
            $executor->execute('test-task')->log(new ResultHandler(self::createStub(LoggerInterface::class)), __METHOD__);
        } catch (RuntimeException $exception) {
            Result::runtimeFailure($exception->getMessage())->log(new ResultHandler(self::createStub(LoggerInterface::class)), __METHOD__);
            $caught = $exception;
        }
        self::assertSame([
            [[9, 'failed', 'CLI task failed: The batch crashed.', null, false]],
            [[9, 'running', 5, 'CLI task started.'], [9, 'failed', 100, 'CLI task failed: The batch crashed.']],
            [9, 'failed', 37, 'CLI task failed: The batch crashed.', '/media/tv', 'test-task', 'cli'],
            [[EventType::TaskStarted, "Started 'Test task' on 1 file.", 9], [EventType::TaskFailed, "'Test task' failed.", 9]],
            [], [], $error, $this->outputLevel,
        ], [$this->observed['finished'], $this->observed['progress'], $this->observed['published'][1] ?? null, $this->observed['events'], $this->observed['counts'], $this->observed['finalized'], $caught, ob_get_level()], 'owned-exception');
    }

    /** A failed discovery Result returns before creating a job or processor. */
    public function testDiscoveryFailureReturnsTheOriginalResult(): void
    {
        $failure = Result::runtimeFailure('Discovery is unavailable.');
        $processor = self::createStub(AbstractBatchProcessor::class);
        $processor->method('prepareDiscovery')->willReturn($failure);
        $result = $this->executor(new TaskRunSummary(0, 0, 0, 0, 0), processor: $processor)->execute('test-task');
        $result->log(new ResultHandler(self::createStub(LoggerInterface::class)), __METHOD__);
        self::assertSame([$failure, [], [], []], [$result, $this->observed['created'], $this->observed['runs'], $this->observed['finalized']], 'failed-result');
    }

    /** Builds the executor with a real lifecycle and observed repository writes. */
    /**
     * A run started from the command line closes in the task's own words, as one the worker runs
     * does, so Ask Connections to Rescan says "not rescanned" where it would say "blocked".
     */
    public function testAnOwnedJobClosesInTheTaskOwnWords(): void
    {
        $definition = new TaskDefinition('test-task', ProcessorInterface::class, 'Test task', '', true, false, 1, TaskDefinition::SCOPE_USER, [], [], resultWords: ['blocked' => 'not rescanned']);
        $result = $this->executor(new TaskRunSummary(total: 18, evaluated: 14, failed: 0, skipped: 4, changed: 0, blockedSkipped: 4), definition: $definition)->execute('test-task');

        self::assertTrue($result->isSuccess());
        self::assertSame([9, 'completed', 100, 'Completed: 14 files checked, 4 not rescanned.'], $this->observed['progress'][count($this->observed['progress']) - 1] ?? null);
    }

    private function executor(TaskRunSummary $summary, ?RuntimeException $error = null, ?ProcessorInterface $processor = null, ?TaskDefinition $definition = null, bool $cancelAsked = false, bool $timeLimitStopped = false): BatchTaskCliExecutor
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $options = self::createStub(RunOptions::class);
        $options->method('getDirectories')->willReturn([' /media/tv ', '']);
        $options->method('setScriptDefaults')->willReturnCallback(function (array $values): void {
            $this->observed['overrides'][] = $values;
        });
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($definition ?? new TaskDefinition('test-task', ProcessorInterface::class, 'Test task', '', true, false, 1, TaskDefinition::SCOPE_USER, [], []));
        $catalog = new CliTaskCatalog($registry);
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn($processor ?? self::createStub(ProcessorInterface::class));
        $repo = self::createStub(TaskJobLifecycleRepository::class);
        $repo->method('createJob')->willReturnCallback(function (array $payload): Result {
            $snapshot = $payload['result_snapshot'] ?? null;
            $payload['result_snapshot'] = $snapshot instanceof TaskResultSnapshot ? $snapshot->toArray() : $snapshot;
            // The run's worker is this process, which the expectation names by its id.
            $worker = $payload['worker'] ?? null;
            $payload['worker'] = $worker instanceof ProcessIdentity ? $worker->pid : $worker;
            $this->observed['created'][] = $payload;
            return Result::successWithInt(9);
        });
        foreach (['markRunning', 'updateWorkerPid'] as $method) {
            $repo->method($method)->willReturn(Result::successWithInt(1));
        }
        $repo->method('isCancelRequested')->willReturn(Result::successWithBool($cancelAsked));
        // How far the run got, which a failed run's closing event carries.
        $repo->method('storedPercent')->willReturn(37);
        foreach (['markFinished' => 'finished', 'updateResultCounts' => 'counts', 'updateProgress' => 'progress', 'finalizeUnresolvedJobFiles' => 'swept'] as $method => $key) {
            $repo->method($method)->willReturnCallback(function (...$args) use ($key): Result {
                // A progress write is read by its first four values, and a sweep by the job and the
                // status, because its file in flight is left to the sweep to read.
                if ($key === 'progress' && is_string($args[5] ?? null)) {
                    $this->stagesWritten[] = $args[5];
                }
                $this->observed[$key][] = match ($key) {
                    'progress' => array_slice($args, 0, 4),
                    'swept' => array_slice($args, 0, 2),
                    default => $args,
                };
                return Result::successWithInt(1);
            });
        }
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, MercureEvent $event): Result {
            $payload = $event->toArray();
            $this->observed['published'][] = [$jobId, $payload['status'], $payload['percent'], $payload['message'], $payload['current_file'], $payload['task_key'], $payload['trigger_source']];
            return Result::success();
        });
        $events = self::createStub(EventRecorder::class);
        $events->method('record')->willReturnCallback(function (EventType $type, string $message, ?int $jobId = null): void {
            $this->observed['events'][] = [$type, $message, $jobId];
        });
        $batch = $this->createMock(BatchProcessor::class);
        if ($processor instanceof AbstractBatchProcessor) {
            $batch->expects(self::never())->method('run');
        } elseif ($error !== null) {
            $batch->expects(self::once())->method('run')->with((int) (getenv('TASK_JOB_ID') ?: 9))->willThrowException($error);
        } else {
            $batch->expects(self::once())->method('run')->willReturnCallback(function (int $jobId): void {
                $this->observed['runs'][] = $jobId;
            });
        }
        $factory = self::createStub(BatchProcessorFactory::class);
        $factory->method('create')->willReturnCallback(function (ProcessorInterface $task, BatchProgressListener $listener) use ($batch): BatchProcessor {
            $this->observed['listeners'][] = $listener::class;
            return $batch;
        });
        $finalizer = self::createStub(BatchTaskFinalizer::class);
        $finalizer->method('failedCount')->willReturn($summary->failed);
        $finalizer->method('stoppedAtTheRunTimeLimit')->willReturn($timeLimitStopped);
        $finalizer->method('finalize')->willReturnCallback(function (int $jobId, string $taskName) use ($summary): Result {
            $this->observed['finalized'][] = [$jobId, $taskName];
            return Result::successWithObject($summary);
        });
        return new BatchTaskCliExecutor(
            $catalog,
            new \App\Tasks\Scripts\ScriptTaskLoader(new \App\Core\DataFolder\HandFilledFolder(sys_get_temp_dir() . '/no-script-tasks'), self::createStub(\App\Tasks\Scripts\ScriptTaskRepository::class), $instantiator, self::createStub(ResultHandler::class), self::createStub(\App\Tasks\Scripts\ScriptTaskSwitch::class), self::createStub(\App\Tasks\Scripts\ScriptTaskMasterSwitch::class)),
            $factory,
            new TaskJobLifecycle($repo, $publisher, $handler, $logger, $registry, new TaskRunEventRecorder($events, self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class)), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), self::createStub(\App\Tasks\Execution\AwaitedOutages::class), self::createStub(\App\Tasks\Jobs\RunFolderHold::class)),
            $options,
            $logger,
            $handler,
            new BatchProgressBridge(new \App\Core\Utils\SystemMonotonicClock(), $repo, $publisher, $logger, $handler, self::createStub(DiscoveredFilesRecorder::class), new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class))),
            $finalizer,
            new TaskOptionApplier($options, new TaskRunOptions(), self::createStub(ExtensionGroupService::class)),
            new LaunchOptionSanitizer($logger),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            $this->jobSettings(),
            new \App\Tasks\Execution\WorkerMemoryLimit(self::createStub(\App\Core\Logging\LoggerInterface::class), new \App\Core\Diagnostics\HostResources('', '')),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            jobs: $repo,
        );
    }

    /** Returns the repository effects and the executor's result.
     * @param Result<null>|null $result
     * @return array<string, mixed>
     */
    private function snapshot(?Result $result): array
    {
        return $this->observed + ['result' => $result === null ? null : [$result->isSuccess(), $result->getMessage(), $result->getCategory()], 'environment' => getenv('TASK_JOB_ID'), 'output_level' => ob_get_level()];
    }

    /** A job settings store that notes each job it records and succeeds. */
    private function jobSettings(): \App\Tasks\Execution\History\JobSettingsRepository
    {
        $settings = self::createStub(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $settings->method('record')->willReturnCallback(function (int $jobId): Result {
            $this->recordedSettings[] = $jobId;

            return Result::success();
        });

        return $settings;
    }
}
