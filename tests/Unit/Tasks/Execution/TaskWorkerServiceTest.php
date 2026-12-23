<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\SettingsRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Diagnostics\HostResources;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LoggerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\ProcessLogRouter;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\FileUse\WriterHandoverRegistry;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\MercurePresenceProbe;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\ExecutableTaskFactory;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\Support\DesktopNotice;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\TaskProgressReporterFactory;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskWorkerService;
use App\Tasks\Execution\WorkerMemoryLimit;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileUse\CompletenessInspectors;
use Tests\Support\Tasks\TaskKeys;

final class TaskWorkerServiceTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use \Tests\Support\AssertsResults;
    private ?\App\Realtime\Mercure\MercurePublisher $publisherForRun = null;
    private int $presenceClosed = 0;

    private string $emittedLevel = '';

    /** @var array<string, array{value: mixed, source: \App\Tasks\Execution\Models\RunSettingSource}> */
    private array $scanSettings = [];
    /** @var array{status: string, error: ?string}|null Captured markFinished args. */
    private ?array $markFinished = null;

    /** The failure cause the captured markFinished call carried. */
    private ?FailureCause $markFinishedCause = null;

    /** PHP's memory limit at the first read of a job. */
    private ?string $memoryLimitAtRead = null;

    /** @var string Captured terminal emit message. */
    private string $emittedMessage = '';

    /** @var list<string> Every emitted status message, in order. */
    private array $emittedMessages = [];

    /** @var array<mixed> The fields the terminal emit carried. */
    private array $terminalExtra = [];

    /**
 * Captured updateResultCounts payload (string keys to int counts), or null if
 * never called. Typed loosely because PHPUnit's willReturnCallback cannot
 * carry the argument's generic shape; the tests assert the exact values.
 *
 * @var array<array-key, mixed>|null
 */
    private ?array $capturedCounts = null;

    /**
 * Ordered record of the per-run reset and the task's execute(), so a test can
 * assert the run boundary happens *before* the task reads any flag. Not merely
 * that it happens at some point.
 *
 * @var list<string>
 */
    private array $callOrder = [];

    /** @var list<string> The sweep of the run's files and its canceled write, in the order they ran. */
    private array $endingOrder = [];
    /** @var list<bool> Whether each run began as the one the process was started for. */
    private array $runsOfTheCommandLine = [];

    /**
 * The router the service redirects the process log through, kept so a test can
 * assert the redirection did not survive the job. Set by {@see runWithExecuteResult()}.
 */
    private ?ProcessLogRouter $processLogRouter = null;

    /** The job's target path in the fixture row below. */
    private const string TARGET_PATH = '/media/x.mkv';

    /** The wait a run asks for, which the worker reads when the task returns. */
    private \App\Tasks\Execution\RunWait $runWait;

    /** @var array{int, string, string}|null The run, the time and the line the worker put the run back in the queue with. */
    private ?array $returnedToQueue = null;

    /** The probe the worker's target wait asks, kept so a test can see what was asked. */
    private ?\Tests\Support\Files\HeldPathAnswerProbe $targetProbe = null;

    /** The fixture job's `queued_at`, as canonical naive UTC. */
    private const string QUEUED_AT = '2026-07-06 00:00:00';

    /**
 * The writer-handover registry the service seeds per job, kept so a test can
 * assert both halves of the wiring: seeded for the running job, and cleared
 * with the rest of the run environment afterwards.
 */
    private ?WriterHandoverRegistry $handoverRegistry = null;

    /**
 * Whether the job's own target path read as handed over WHILE the task was
 * executing. The only moment it can be observed, since the run environment is
 * cleared on the way out.
 */
    private ?bool $handoverDuringExecute = null;

    /** @var array<string, mixed> The options the task ran with. */
    private array $executedConfig = [];

    /**
 * Every event the run recorded, in order, as `type => message`. The worker is the
 * only lifecycle authority, so this is what the Events page would show for the run.
 *
 * @var list<array{type: string, message: string}>
 */
    private array $recordedEvents = [];

    /** An {@see EventRecorder} that records into {@see $recordedEvents} and nowhere else. */
    /** Cancellation preserves the no-op result and stays out of health events. */
    #[\PHPUnit\Framework\Attributes\DataProvider('cancellationPoints')]
    public function testUserCancellationIsInformational(int $cancelAt, string $message): void
    {
        $result = $this->runWithExecuteResult(Result::success(), cancelAt: $cancelAt);
        self::assertTrue($result->isNoOp());
        $this->assertNormalResult($result, $message);
        self::assertNotNull($this->markFinished);
        self::assertSame('canceled', $this->markFinished['status']);
        if ($cancelAt === 2) {
            self::assertSame('info', $this->emittedLevel);
            // The canceled write clears the file the run was working on, which the sweep names.
            self::assertSame(['sweep', 'emit canceled'], $this->endingOrder);
        }
    }

    /** @return iterable<string, array{int, string}> */
    public static function cancellationPoints(): iterable
    {
        yield 'before execution' => [1, 'The task is canceled before execution.'];
        yield 'after execution' => [2, 'The task is canceled.'];
    }

    private function spyRecorder(): EventRecorder
    {
        $recorder = self::createStub(EventRecorder::class);
        $recorder->method('record')->willReturnCallback(
            function (EventType $type, string $message): void {
                $this->recordedEvents[] = ['type' => $type->value, 'message' => $message];
            },
        );

        return $recorder;
    }

    public function testSystemRunExpiresAndClearsDeadlineAtWorkerBoundary(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $result = $this->runWithExecuteResult(
            Result::commandFailure('Command timed out after 5s: tool'),
            deadline: $deadline,
            onExecute: static function () use ($clock, $deadline): void {
                self::assertSame(5.0, $deadline->secondsLeft());
                $clock->advance(6);
            },
            systemTask: true,
        );
        self::assertTrue($result->isFailure());
        self::assertNotNull($this->markFinished);
        self::assertIsString($this->markFinished['error']);
        self::assertSame('failed', $this->markFinished['status']);
        self::assertStringContainsString('Stopped after 5 seconds, the time limit per run.', $this->markFinished['error']);
        self::assertSame('Stopped after 5 seconds, the time limit per run.', $this->emittedMessage);
        self::assertNull($deadline->secondsLeft());
        self::assertFalse($deadline->runLimitReached());
    }

    public function testASystemTaskThatSucceedsPastItsLimitKeepsItsOutcome(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $result = $this->runWithExecuteResult(
            Result::success('done'),
            deadline: $deadline,
            onExecute: static function () use ($clock): void {
                $clock->advance(6);
            },
            systemTask: true,
        );
        self::assertTrue($result->isSuccess());
        self::assertNotNull($this->markFinished);
        self::assertSame('completed', $this->markFinished['status']);
    }

    /** @return list<string> */
    private function recordedTypes(): array
    {
        return array_map(
            static fn(array $event): string => $event['type'],
            $this->recordedEvents,
        );
    }

    /**
 * Drive runSingleJob() with a task whose execute() returns the given payload,
 * capturing the resulting markFinished() call and terminal progress message.
 *
 * @param Result<TaskOutcome|null> $executeResult
 * @param TaskLogCapture|null $capture Override the job-log capture buffer, for the
 * tests that assert what reaches `task.job_logs` at teardown.
 * @param TaskLogRepository|null $logRepository Override the job-log store, same.
 * @param bool $writerHandover The job's `writer_handover`. Whether the launch
 * recorded that its caller had finished writing the paths it named.
 * @param list<string> $scriptKeys The keys the registry says a script declares.
 * @return Result<null>
 */
    private function runWithExecuteResult(
        Result              $executeResult,
        ?TaskLogCapture     $capture = null,
        ?TaskLogRepository  $logRepository = null,
        bool                $writerHandover = false,
        string              $triggerSource = 'manual',
        ?string              $taskKey = null,
        ?\App\Tasks\Execution\TaskDeadline $deadline = null,
        ?\Closure $onExecute = null,
        bool $systemTask = false,
        ?LoggerInterface $logger = null,
        int $cancelAt = 0,
        ?QueuedJobGate $queuedJobGate = null,
        ?\App\Tasks\Execution\TaskHandler $taskHandler = null,
        array $scriptKeys = [],
        bool $hasEnded = false,
        bool $terminalWriteFails = false,
        int $launchRetries = 0,
        ?string $startedAt = null,
        bool $stopAskedBeforeTheWait = false,
    ): Result {
        $taskKey ??= TaskKeys::of(RemoveNonEnglishSubtitles::class);
        $this->returnedToQueue = null;
        $this->markFinished = null;
        $this->markFinishedCause = null;
        $this->emittedMessage = '';
        $this->emittedMessages = [];
        $this->capturedCounts = null;
        $this->callOrder = [];
        $this->endingOrder = [];
        $this->runsOfTheCommandLine = [];
        $this->handoverDuringExecute = null;
        $this->handoverRegistry = new WriterHandoverRegistry();
        $this->recordedEvents = [];

        $row = [
            'id'         => 42, 'task_key' => $taskKey, 'status' => 'running',
            'percent'    => 0, 'target_paths_json' => '["' . self::TARGET_PATH . '"]',
            'trigger_source' => $triggerSource,
            'writer_handover' => $writerHandover ? 1 : 0,
            'queued_at'  => self::QUEUED_AT, 'created_at' => '2026-07-06 00:00:00',
            'updated_at' => '2026-07-06 00:00:00', 'started_at' => $startedAt,
        ];
        $job = self::assertSucceeded(TaskJob::fromRow($row));

        // The row answers with the status the run's terminal write left, so a worker that asks
        // whether its run has ended reads what it wrote.
        /** @var array<int, string> $endedStatus */
        $endedStatus = [];
        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('watchedFiles')->willReturn(Result::successWithArray(['/media/TV/Show/a.mkv'], '', LogLevel::Debug));
        $repo->method('progressStages')->willReturn(Result::successWithObject(new \App\Core\Progress\StageSnapshot([
            new \App\Core\Progress\Stage('read', 'Read files', \App\Core\Progress\StageState::Done, 30, 30),
            new \App\Core\Progress\Stage('process', 'Process files', \App\Core\Progress\StageState::Pending),
        ]), '', LogLevel::Debug));
        $repo->method('getById')->willReturnCallback(function (int $id) use ($row, &$endedStatus): Result {
            $this->memoryLimitAtRead ??= (string) ini_get('memory_limit');
            $read = self::assertSucceeded(TaskJob::fromRow(['id' => $id, 'status' => $endedStatus[$id] ?? 'running'] + $row));

            return Result::successWithObject($read, '', LogLevel::Debug);
        });

        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $cancelChecks = 0;
        $lifecycle->method('isCancelRequested')->willReturnCallback(static function () use ($cancelAt, &$cancelChecks): Result {
            return Result::successWithBool($cancelAt > 0 && ++$cancelChecks >= $cancelAt, '', LogLevel::Debug);
        });
        $lifecycle->method('updateDeadline')->willReturn(Result::successWithInt(1));
        $lifecycle->method('markClaimedRunning')->willReturn(Result::successWithInt($hasEnded ? 0 : 1, '', LogLevel::Debug));
        $lifecycle->method('launchRetriesOf')->willReturn(Result::successWithInt($launchRetries, '', LogLevel::Debug));
        $lifecycle->method('updateWorkerPid')->willReturn(Result::successWithInt(1, '', LogLevel::Debug));
        $lifecycle->method('finalizeUnresolvedJobFiles')->willReturnCallback(function (): Result {
            $this->endingOrder[] = 'sweep';

            return Result::successWithInt(0, '', LogLevel::Debug);
        });
        $lifecycle->method('returnToQueue')->willReturnCallback(
            function (int $jobId, string $notBefore, string $line) use ($stopAskedBeforeTheWait): Result {
                if ($stopAskedBeforeTheWait) {
                    return Result::successWithBool(false, '', LogLevel::Debug);
                }
                $this->returnedToQueue = [$jobId, $notBefore, $line];

                return Result::successWithBool(true, '', LogLevel::Debug);
            },
        );
        $lifecycle->method('updateResultCounts')->willReturnCallback(
            function (int $jobId, array $counts): Result {
                $this->capturedCounts = $counts;
                return Result::successWithInt(1, '', LogLevel::Debug);
            },
        );
        $lifecycle->method('markFinished')->willReturnCallback(
            function (int $jobId, string $status, ?string $error = null, ?FailureCause $cause = null) use ($terminalWriteFails, &$endedStatus): Result {
                $this->markFinished = ['status' => $status, 'error' => $error];
                $this->markFinishedCause = $cause;
                if ($terminalWriteFails) {
                    return Result::databaseFailure('database is locked');
                }
                $endedStatus[$jobId] = $status;
                return Result::success('', LogLevel::Debug);
            },
        );

        $definition = new TaskDefinition(
            $taskKey,
            'Some\\Processor',
            'Remove subs',
            'desc',
            false,
            false,
            1,
            $systemTask ? TaskDefinition::SCOPE_SYSTEM : TaskDefinition::SCOPE_USER,
            [],
            $systemTask ? ['run_time_limit_seconds' => 5] : [],
        );
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($definition);
        if ((new TaskRegistry())->isScanFamily($taskKey)) {
            $registry = self::createStub(TaskRegistry::class);
            $registry->method('get')->willReturn((new TaskRegistry())->get($taskKey));
        }
        $registry->method('isScript')->willReturnCallback(static fn(string $key): bool => in_array($key, $scriptKeys, true));
        $registry->method('isScanFamily')->willReturnCallback(static fn(string $key): bool => (new TaskRegistry())->isScanFamily($key));

        $task = self::createStub(ExecutableTask::class);
        $task->method('validate')->willReturn(Result::success('', LogLevel::Debug));
        $task->method('execute')->willReturnCallback(
            function (\App\Tasks\Execution\Context\TaskExecutionContext $context) use ($executeResult, $onExecute): Result {
                $this->executedConfig = $context->getConfig();
                $onExecute?->__invoke();
                $this->callOrder[] = 'execute';
                // Sampled here because the declaration is run-scoped: by the time
                // runJob() returns it has been cleared with the run environment.
                $this->handoverDuringExecute = $this->handoverRegistry?->isHandedOver(
                    self::TARGET_PATH,
                    (int) DbClock::parse(self::QUEUED_AT) - 117,
                );
                return $executeResult;
            },
        );

        $factory = self::createStub(ExecutableTaskFactory::class);
        $factory->method('create')->willReturn(Result::successWithArray(['task' => $task], '', LogLevel::Debug));

        $reporter = self::createStub(TaskProgressReporter::class);
        // The worker's start line, which the reporter writes as a line of its own.
        $reporter->method('started')->willReturnCallback(function (string $label): void {
            $this->emittedMessages[] = 'Worker started for ' . $label . '.';
        });
        $reporter->method('emit')->willReturnCallback(
            function (string $status, int $percent, string $message, ?string $file = null, string $level = 'info', array $extra = []): void {
                $this->emittedLevel = $level;
                $this->emittedMessages[] = $message;
                if ($status === 'canceled') {
                    $this->endingOrder[] = 'emit canceled';
                }
                // The terminal emit is the last one (100% completed / 0% failed).
                if (in_array($status, ['completed', 'completed_with_errors', 'failed'], true)) {
                    $this->emittedMessage = $message;
                    $this->terminalExtra = $extra;
                }
            },
        );
        $reporterFactory = self::createStub(TaskProgressReporterFactory::class);
        $reporterFactory->method('create')->willReturn($reporter);

        // runJob() chains into the next eligible job after this one; return no next
        // job so it runs exactly the single job under test and stops.
        if ($queuedJobGate === null) {
            $queuedJobGate = self::createStub(QueuedJobGate::class);
            $queuedJobGate->method('allTaskKeys')->willReturn([]);
            $queuedJobGate->method('claimNextEligible')->willReturn(null);
        }

        // CachedMercurePresence is final (unmockable): build a real one whose
        // probe always fails to presence Unknown, so no presence traffic occurs
        // in this lifecycle-focused test. resetForRun()/flushMetrics() run for real.
        $presenceProbe = self::createStub(MercurePresenceProbe::class);
        $presenceProbe->method('hasSubscribers')->willReturn(Result::runtimeFailure('presence unavailable in test'));
        $presenceProbe->method('closeConnection')->willReturnCallback(function (): void {
            $this->presenceClosed++;
        });
        $presence = new CachedMercurePresence(
            $presenceProbe,
            new SystemMonotonicClock(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('beginRun')->willReturnCallback(
            function (array $overrides = [], bool $ofCommandLine = false): void {
                $this->callOrder[] = 'beginRun';
                $this->runsOfTheCommandLine[] = $ofCommandLine;
            },
        );

        // The two halves of "what can this job see": flush the cross-worker version
        // memo, then re-read config.json + app_settings through it. Recorded in order
        // because a hydrate() that ran against an unflushed memo would return the
        // worker's boot-time snapshot and satisfy a call-count assertion anyway.
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('beginRequest')->willReturnCallback(
            function (): void {
                $this->callOrder[] = 'beginRequest';
            },
        );

        $hydrator = self::createStub(ConfigSettingsHydrator::class);
        $hydrator->method('hydrate')->willReturnCallback(
            function (Config $config): Result {
                $this->callOrder[] = 'hydrate';
                return Result::success('', LogLevel::Debug);
            },
        );

        // A real router (it is final and holds no I/O until a record is written), so
        // the teardown assertions below observe the actual redirection state rather
        // than a recorded call.
        $this->processLogRouter = new ProcessLogRouter();

        $settingsRepository = self::createStub(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $settingsRepository->method('record')->willReturnCallback($this->recordSettings(...));
        $libraryRepository = self::createStub(\App\Library\Libraries\LibraryRepository::class);
        $libraryRepository->method('listActivePaths')->willReturn(Result::successWithArray([self::TARGET_PATH]));
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $service = new TaskWorkerService(
            $repo,
            $lifecycle,
            $registry,
            $factory,
            $logger !== null ? new ResultHandler($logger) : self::createStub(ResultHandler::class),
            $logger ?? self::createStub(LoggerInterface::class),
            $reporterFactory,
            $queuedJobGate,
            $presence,
            $config,
            $runOptions,
            new WorkerMemoryLimit(self::createStub(LoggerInterface::class), new HostResources('', '')),
            $versionedCache,
            $hydrator,
            self::createStub(ReplaceableDatabase::class),
            new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $config, $runOptions, new TaskLogCapture(), $this->processLogRouter, new \App\Core\Events\EventBuffer(), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new \App\Core\Net\AddressRedactor(), new \App\Core\Logging\RequestLogContext()),
            $capture ?? new TaskLogCapture(),
            $logRepository ?? self::createStub(TaskLogRepository::class),
            $this->handoverRegistry,
            CompletenessInspectors::silent(),
            new \App\Core\Events\EventBuffer(),
            self::createStub(\App\Core\Events\EventFlusher::class),
            new \App\Tasks\Execution\Support\TaskRunEventRecorder($this->spyRecorder(), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class)),
            new \App\Tasks\Execution\TaskJobLifecycle(
                $lifecycle,
                self::createStub(\App\Realtime\Mercure\MercurePublisher::class),
                $logger !== null ? new ResultHandler($logger) : self::createStub(ResultHandler::class),
                $logger ?? self::createStub(LoggerInterface::class),
                $registry,
                new \App\Tasks\Execution\Support\TaskRunEventRecorder($this->spyRecorder(), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class)),
                new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'),
                self::createStub(\App\Tasks\Execution\AwaitedOutages::class),
                self::createStub(\App\Tasks\Jobs\RunFolderHold::class),
            ),
            $settingsRepository,
            $libraryRepository,
            deadline: $deadline ?? new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            targetWait: new \App\Tasks\Execution\Support\TaskTargetWait(
                new \App\Core\Files\PathAnswerWait($this->targetProbe = new \Tests\Support\Files\HeldPathAnswerProbe(), self::createStub(LoggerInterface::class)),
                new \App\Library\Access\LibraryPathGuard($libraryRepository, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)),
            ),
            taskHandler: $taskHandler ?? self::createStub(\App\Tasks\Execution\TaskHandler::class),
            publisher: $this->publisherForRun ?? self::createStub(\App\Realtime\Mercure\MercurePublisher::class),
            sharedCounts: new \App\Core\Database\Changes\SharedCountRefresher(new \Tests\Support\Database\KeptSharedCounts(), []),
            runWait: $this->runWait ??= new \App\Tasks\Execution\RunWait(),
            owedFolders: new \Tests\Support\Tasks\NoWaitingScans(),
            folderHold: self::createStub(\App\Tasks\Jobs\RunFolderHold::class),
            heldFolders: self::createStub(\App\Tasks\System\HeldFolderScans::class),
        );

        // Exercise the private runSingleJob() through the public runJob() entry point
        // (its thin job-chaining wrapper) rather than reflecting into it: the gate above
        // makes runJob run this one job and return its Result unchanged.
        return $service->runJob(42);
    }


    /** @return array{0: QueuedJobGate, 1: \App\Tasks\Execution\TaskHandler&MockObject} */
    private function nextJobAndHandler(string $nextTaskKey, int $handedOver): array
    {
        $next = self::assertSucceeded(TaskJob::fromRow(['id' => 43, 'task_key' => $nextTaskKey, 'status' => 'starting']));
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([]);
        $gate->method('claimNextEligible')->willReturnOnConsecutiveCalls($next, null);
        $handler = $this->createMock(\App\Tasks\Execution\TaskHandler::class);
        $handler->expects(self::exactly($handedOver))->method('startClaimed')->with($next)->willReturn(true);

        return [$gate, $handler];
    }

    /** A worker that ran a script job hands the next job to a fresh worker, so it never outlives the script. */
    public function testAWorkerThatRanAScriptJobHandsTheNextJobToAFreshWorker(): void
    {
        [$gate, $handler] = $this->nextJobAndHandler(TaskKeys::of(RemoveNonEnglishSubtitles::class), 1);

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), taskKey: '5d117bce', queuedJobGate: $gate, taskHandler: $handler, scriptKeys: ['5d117bce']));

        self::assertSame(1, count(array_keys($this->callOrder, 'execute', true)));
    }

    /** A claimed script job starts in a worker of its own, so each version of the file loads in a new process. */
    public function testAClaimedScriptJobStartsInAFreshWorker(): void
    {
        [$gate, $handler] = $this->nextJobAndHandler('5d117bce', 1);

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), queuedJobGate: $gate, taskHandler: $handler, scriptKeys: ['5d117bce']));

        self::assertSame(1, count(array_keys($this->callOrder, 'execute', true)));
    }

    /**
     * Stop ends the worker of the run it was asked for at any moment after the request, so a
     * worker whose run was asked to stop takes no other run, which that stop would end too.
     */
    public function testAWorkerWhoseRunWasAskedToStopTakesNoOtherRun(): void
    {
        $gate = $this->createMock(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([]);
        $gate->expects(self::never())->method('claimNextEligible');

        // The request lands after the worker's own two checks, as the run ends.
        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), cancelAt: 3, queuedJobGate: $gate));

        self::assertSame('completed', $this->markFinished['status'] ?? null);
    }

    /**
     * A run whose terminal write did not land still reads as going, so Stop or the deadline
     * duty may signal its worker at any moment. That worker therefore takes no other run,
     * which the signal would end too, and the sweep of orphaned runs ends the row.
     */
    public function testAWorkerWhoseRunDidNotEndInItsRowTakesNoOtherRun(): void
    {
        $gate = $this->createMock(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([]);
        $gate->expects(self::never())->method('claimNextEligible');

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), queuedJobGate: $gate, terminalWriteFails: true));

        self::assertSame('completed', $this->markFinished['status'] ?? null);
    }

    /** A run that was queued again because its launcher stopped first says so in its log when it starts. */
    public function testARunQueuedAgainAfterItsLauncherStoppedSaysWhyItStartedLate(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), logger: $logger, launchRetries: 1));

        self::assertContains(
            'This run started late, because the Tabularr process that was starting it stopped before the run began, so Tabularr queued the run again.',
            $logger->messagesAt(LogLevel::Info),
        );
    }

    /** A run that started on time has no such line. */
    public function testARunThatStartedOnTimeSaysNothingAboutStartingLate(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), logger: $logger));

        self::assertSame([], array_filter($logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'started late')));
    }

    public function testBuiltInJobsStillChainOnOneWorker(): void
    {
        [$gate, $handler] = $this->nextJobAndHandler(TaskKeys::of(RemoveNonEnglishSubtitles::class), 0);

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), queuedJobGate: $gate, taskHandler: $handler));

        self::assertSame(2, count(array_keys($this->callOrder, 'execute', true)));
    }

    /**
     * The read of a job decodes its whole plan, and the plan of a move of 50,273 files does not fit
     * in PHP's own limit of 128 MB, so the worker takes its own limit before it reads the job.
     */
    public function testTheWorkerRaisesItsMemoryLimitBeforeItReadsTheJob(): void
    {
        $before = (string) ini_get('memory_limit');
        ini_set('memory_limit', '512M');
        try {
            self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug)));
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB . 'M', $this->memoryLimitAtRead);
    }

    /**
     * A limit a person set for one run is that run's, so the queue and the next run are read under
     * the worker's own. PHP refuses a limit below what the process already uses, which hundreds of
     * test classes before this one can pass, so it runs in a process of its own.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testALowerLimitOfOneRunEndsWithIt(): void
    {
        $atClaim = null;
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([]);
        $gate->method('claimNextEligible')->willReturnCallback(static function () use (&$atClaim): null {
            $atClaim = (string) ini_get('memory_limit');

            return null;
        });
        $before = (string) ini_get('memory_limit');
        try {
            self::assertSucceeded($this->runWithExecuteResult(
                Result::success('', LogLevel::Debug),
                onExecute: static function (): void {
                    ini_set('memory_limit', SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB . 'M');
                },
                queuedJobGate: $gate,
            ));
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertSame(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB . 'M', $atClaim);
    }

    /**
     * What a person wrote on the command line is meant for the run it started. The run the same
     * process takes from the queue afterwards has folders, files, and options of its own.
     */
    public function testOnlyTheRunTheProcessWasStartedForObeysItsCommandLine(): void
    {
        [$gate, $handler] = $this->nextJobAndHandler(TaskKeys::of(RemoveNonEnglishSubtitles::class), 0);

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), queuedJobGate: $gate, taskHandler: $handler));

        self::assertSame([true, false], $this->runsOfTheCommandLine);
    }

    /**
     * A worker that takes the next run after its own logs a finished line for each run, naming
     * that run. On 2026-11-27 the worker of Library Scan #7 went on to Library Scan #8 and
     * Optimize Databases #15, and its one line, "Job #7 finished", came after #15 had ended, so
     * the scan read as running until then.
     */
    public function testEachRunAWorkerTakesLogsItsOwnFinishedLine(): void
    {
        [$gate, $handler] = $this->nextJobAndHandler(TaskKeys::of(RemoveNonEnglishSubtitles::class), 0);
        $logger = new \Tests\Support\Logging\SpyLogger();

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), logger: $logger, queuedJobGate: $gate, taskHandler: $handler));

        $finished = array_values(array_filter($logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, ' finished with status ')));
        self::assertSame([
            'Job #42, Remove subs, finished with status success. The task is complete.',
            'Job #43, Remove subs, finished with status success. The task is complete.',
        ], $finished);
    }

    /**
     * The peak line gives PHP's own memory against its PHP memory limit, which is about half of
     * what the process holds, so it says so and names where the whole figure is, at debug level.
     */
    public function testEachRunsPeakLineSaysItIsPhpMemory(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), logger: $logger));

        $peaks = array_values(array_filter($logger->messagesAt(LogLevel::Debug), static fn(string $line): bool => str_contains($line, ' peaked at ')));
        self::assertCount(1, $peaks);
        self::assertMatchesRegularExpression(
            '/^Run #42 peaked at \d+ [KMG]?B of PHP memory, (against its PHP memory limit of \d+ [KMG]?B|which no PHP memory limit bounds)\. The whole process used more, which the memory panel shows\.$/',
            $peaks[0],
        );
    }

    /**
     * The peak and the limit are named in one unit, so the line never reads "74 MB" against
     * "768M", and a process with no PHP memory limit says so rather than "-1".
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('memoryLimits')]
    public function testThePeakLineNamesThePeakAndTheLimitInOneUnit(string $limit, string $named): void
    {
        $previous = (string) ini_get('memory_limit');
        ini_set('memory_limit', $limit);
        try {
            $logger = new \Tests\Support\Logging\SpyLogger();
            self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), logger: $logger));
        } finally {
            ini_set('memory_limit', $previous);
        }

        $peaks = array_values(array_filter($logger->messagesAt(LogLevel::Debug), static fn(string $line): bool => str_contains($line, ' peaked at ')));
        self::assertCount(1, $peaks);
        self::assertMatchesRegularExpression('/^Run #42 peaked at \d+ MB of PHP memory, ' . preg_quote($named, '/') . '\. The whole process/', $peaks[0]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function memoryLimits(): iterable
    {
        yield 'megabytes' => ['768M', 'against its PHP memory limit of 768 MB'];
        yield 'gigabytes' => ['2G', 'against its PHP memory limit of 2 GB'];
        yield 'no limit' => ['-1', 'which no PHP memory limit bounds'];
    }

    /**
     * The hub closes an idle keep-alive connection from its side, and on 2026-11-27 the worker of
     * run #25 still held two such sockets in CLOSE-WAIT. The worker closes both of its kept
     * connections to the hub after each run it takes.
     */
    /**
     * On 2026-11-28 a Get Recent Changes run that ended Completed with errors logged "finished
     * with status success", because the line named the worker's own result. The line names the
     * status the run's row ended in.
     */
    public function testARunThatEndedWithErrorsLogsThatItFinishedWithErrors(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        $summary = new TaskRunSummary(total: 3, evaluated: 2, failed: 1, skipped: 0, changed: 2);

        self::assertSucceeded($this->runWithExecuteResult(Result::successWithObject($summary, '', LogLevel::Debug), logger: $logger));

        $finished = array_values(array_filter($logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'Job #42, ')));
        self::assertCount(1, $finished);
        self::assertStringStartsWith('Job #42, Remove subs, finished with errors.', $finished[0]);
    }

    public function testTheWorkerClosesItsConnectionsToTheHubAfterEachRun(): void
    {
        [$gate, $handler] = $this->nextJobAndHandler(TaskKeys::of(RemoveNonEnglishSubtitles::class), 0);
        $publisher = $this->createMock(\App\Realtime\Mercure\MercurePublisher::class);
        $publisher->expects(self::exactly(2))->method('closeConnection');
        $this->publisherForRun = $publisher;

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug), queuedJobGate: $gate, taskHandler: $handler));

        self::assertSame(2, $this->presenceClosed);
    }

    /**
     * A job read leaves out the files a watcher's events named, so the worker of a scan reads
     * them on their own and the scan still reads the edge hash of each one. Another task gets none.
     */
    public function testAScanRunsWithTheFilesTheWatcherNamed(): void
    {
        self::assertSucceeded($this->runWithExecuteResult(Result::success(), taskKey: TaskKeys::scan('scan')));
        self::assertSame(['/media/TV/Show/a.mkv'], $this->executedConfig[TaskJob::WATCHED_FILES_OPTION] ?? null);

        self::assertSucceeded($this->runWithExecuteResult(Result::success('', LogLevel::Debug)));
        self::assertArrayNotHasKey(TaskJob::WATCHED_FILES_OPTION, $this->executedConfig);
    }

    // The job-level log reaches task.job_logs for EVERY task, not just batch ones.

    /**
     * Captures the worker settings written before execution.
     * @param array<string, array{value: mixed, source: \App\Tasks\Execution\Models\RunSettingSource}> $settings
     * @return Result<null>
     */
    private function recordSettings(int $jobId, array $settings): Result
    {
        $this->scanSettings = $settings;
        return Result::success();
    }

    /**
     * A scan asks its own folders through LibraryRootWait, which goes on without one that stays
     * silent, so the worker does not wait on them first. Any other task still does.
     */
    public function testOnlyANonScanTaskWaitsForItsFoldersInTheWorker(): void
    {
        $scan = $this->runWithExecuteResult(Result::success(), taskKey: TaskKeys::scan('scan'));
        self::assertTrue($scan->isSuccess());
        self::assertNotNull($this->targetProbe);
        self::assertSame([], $this->targetProbe->asked);

        $other = $this->runWithExecuteResult(Result::success());
        self::assertTrue($other->isSuccess());
        self::assertNotNull($this->targetProbe);
        self::assertNotSame([], $this->targetProbe->asked);
    }

    /** The started status names the task alone, because the monitor's Scope card lists the paths. */
    public function testTheStartedStatusLeavesThePathsToTheScopeCard(): void
    {
        $result = $this->runWithExecuteResult(Result::success());
        self::assertTrue($result->isSuccess());
        self::assertContains('Worker started for Remove subs.', $this->emittedMessages);
        foreach ($this->emittedMessages as $message) {
            self::assertStringNotContainsString(self::TARGET_PATH, $message);
        }
    }

    public function testScanRecordsTheEffectiveWorkerLimitAndScope(): void
    {
        $previous = (string) ini_get('memory_limit');
        try {
            $result = $this->runWithExecuteResult(Result::success(), taskKey: TaskKeys::scan('scan-and-update'));
            self::assertTrue($result->isSuccess());
            self::assertSame('All libraries', $this->scanSettings[\App\Tasks\Execution\ScanRunSettings::SCOPE_KEY]['value']);
            $bytes = \App\Core\Diagnostics\AppMemoryProbe::parseMemoryLimit((string) ini_get('memory_limit'));
            self::assertSame($bytes === null ? null : intdiv($bytes, 1048576), $this->scanSettings[\App\Tasks\Execution\ScanRunSettings::MEMORY_KEY]['value']);
            self::assertArrayNotHasKey('timeout_seconds', $this->scanSettings);
        } finally {
            ini_set('memory_limit', $previous);
        }
    }


    /**
     * A system task's captured job log is persisted at teardown, not thrown away
     * at process exit.
     *
     * The flush cannot live only in BatchTaskFinalizer, which is reached solely
     * through the batch pipeline. A library scan fills the capture buffer for its
     * whole run with `[Enrichment]` shape lines so they survive log rotation. The
     * dashboard's "Logs" button is gated on a `job_logs` row existing.
 */
    public function testASystemTasksJobLogIsPersistedAtTeardown(): void
    {
        $capture = new TaskLogCapture();
        $capture->appendJobLogLine('[Enrichment] Enrichment ran in 2 lane(s).');

        $written = [];
        $logRepository = self::createStub(TaskLogRepository::class);
        $logRepository->method('appendJobLog')->willReturnCallback(
            static function (int $jobId, string $rawOutput) use (&$written): void {
                $written[] = [$jobId, $rawOutput];
            },
        );

        $summary = new TaskRunSummary(total: 1, evaluated: 1, failed: 0, skipped: 0, changed: 0);
        $result = $this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            $capture,
            $logRepository,
        );

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $written, 'the job log is written exactly once');
        self::assertSame(42, $written[0][0], 'written against the job that produced it');
        self::assertStringContainsString('[Enrichment] Enrichment ran in 2 lane(s).', $written[0][1]);
    }

    /**
 * The teardown flush must not fabricate an empty row for a task that logged nothing
 *. The "Logs" button is gated on the row EXISTING, so an empty row is a button that
 * opens onto nothing. It is also the batch case: the finalizer has already flushed by
 * the time teardown runs, leaving the buffer empty.
 */
    public function testNoJobLogRowIsWrittenWhenNothingWasCaptured(): void
    {
        $logRepository = $this->createMock(TaskLogRepository::class);
        $logRepository->expects(self::never())->method('appendJobLog');

        $summary = new TaskRunSummary(total: 1, evaluated: 1, failed: 0, skipped: 0, changed: 0);
        $result = $this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            new TaskLogCapture(),
            $logRepository,
        );

        self::assertTrue($result->isSuccess());
    }

    /**
 * A run that FAILED is the one whose log someone actually wants, so the flush lives
 * in the `finally` rather than beside the success path.
 */
    public function testAFailedRunStillPersistsItsJobLog(): void
    {
        $capture = new TaskLogCapture();
        $capture->appendJobLogLine('[Enrichment] died halfway');

        $written = [];
        $logRepository = self::createStub(TaskLogRepository::class);
        $logRepository->method('appendJobLog')->willReturnCallback(
            static function (int $jobId, string $rawOutput) use (&$written): void {
                $written[] = $rawOutput;
            },
        );

        $result = $this->runWithExecuteResult(
            Result::commandFailure('the task blew up'),
            $capture,
            $logRepository,
        );

        self::assertTrue($result->isFailure(), 'the run really did fail');
        self::assertCount(1, $written, 'a dead run keeps its log');
        self::assertStringContainsString('died halfway', $written[0]);
    }

    /**
 * The teardown flush must APPEND, or it destroys a batch job's log.
 *
 * A batch job is flushed twice. `BatchTaskFinalizer` drains the capture buffer and
 * stores the whole run's output. And then keeps logging into the SAME live sink
 * (its own closing debug line first, then the worker's terminal bookkeeping). So by
 * the time the teardown flush runs, the buffer holds a short footer, and sending
 * that through the replacing upsert would overwrite thousands of captured lines with
 * a handful.
 *
 * This test replays exactly that sequence: content, a finalizer-style drain, more
 * content, teardown. The assertion that matters is the one about `writeJobLog`.
 */
    public function testTheTeardownFlushAppendsSoItCannotClobberAnEarlierWrite(): void
    {
        $capture = new TaskLogCapture();
        $capture->appendJobLogLine('[Batch] processed 4,000 files');

        // The finalizer's flush: it DRAINS, and the sink stays live afterwards.
        $finalizerPayload = $capture->flushJobLogBuffer();
        self::assertNotNull($finalizerPayload);
        self::assertStringContainsString('processed 4,000 files', $finalizerPayload);

        // Everything logged after it. The finalizer's own closing line, and whatever the
        // worker says while marking the job terminal. Lands in the emptied buffer.
        $capture->appendJobLogLine('[BatchTaskFinalizer] Finalized job 42.');

        $appended = [];
        $logRepository = $this->createMock(TaskLogRepository::class);
        $logRepository->expects(self::never())->method('writeJobLog');
        $logRepository->method('appendJobLog')->willReturnCallback(
            static function (int $jobId, string $rawOutput) use (&$appended): void {
                $appended[] = $rawOutput;
            },
        );

        $summary = new TaskRunSummary(total: 1, evaluated: 1, failed: 0, skipped: 0, changed: 0);
        $result = $this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            $capture,
            $logRepository,
        );

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $appended, 'the tail is stored once');
        self::assertStringContainsString('Finalized job 42.', $appended[0]);
        self::assertStringNotContainsString(
            'processed 4,000 files',
            $appended[0],
            'the tail is only the tail — the earlier payload is already stored, and it is '
            . 'the append (not a re-send) that keeps it',
        );
    }


    // The event history a run contributes: two lines for a user-initiated run,
    // and for a background run only what it actually did.


    /**
     * `bin/task-worker.php` given the id of a run another worker already runs leaves it alone.
     * The claim changes only a run waiting at `starting`, so the second worker neither runs the
     * task nor writes a start to the Events page, and a Stop asked of the run is left to the
     * worker that runs it, which ends it.
     */
    public function testASecondWorkerOnARunAnotherWorkerRunsLeavesItAlone(): void
    {
        $executed = false;
        // The run's saved log is its own worker's, so nothing this worker wrote is added to it.
        $capture = new TaskLogCapture();
        $capture->appendJobLogLine('A line of the second worker');
        $logRepository = $this->createMock(TaskLogRepository::class);
        $logRepository->expects(self::never())->method('appendJobLog');
        $result = $this->runWithExecuteResult(
            Result::success('', LogLevel::Debug),
            $capture,
            $logRepository,
            onExecute: static function () use (&$executed): void {
                $executed = true;
            },
            cancelAt: 1,
            hasEnded: true,
        );

        $this->assertTrue($result->isNoOp(), $result->getMessage());
        $this->assertFalse($executed);
        $this->assertSame([], $this->recordedTypes());
        $this->assertNull($this->markFinished, 'The run is the other worker\'s to end.');
    }

    /**
     * A run whose task asks to wait goes back to the queue as the same run, with the time it
     * looks again and the line its row shows meanwhile, and the open pages get the checklist it
     * stored for the wait, so a Stages list shows its unfinished stages as waiting. It has not
     * ended, so it gets no terminal write and no end on the Events page.
     */
    public function testARunThatAsksToWaitGoesBackToTheQueueAsTheSameRun(): void
    {
        $at = 1_796_000_000;
        $published = [];
        $this->publisherForRun = self::createStub(\App\Realtime\Mercure\MercurePublisher::class);
        $this->publisherForRun->method('publishTaskEvent')->willReturnCallback(static function (int $jobId, \App\Realtime\Mercure\Events\TaskProgressEvent $event) use (&$published): Result {
            $stages = $event->toArray()['stages'] ?? null;
            $published[] = [$event->toArray()['status'] ?? null, is_array($stages) ? $stages['stages'] ?? null : null];

            return Result::success('', LogLevel::Debug);
        });
        $summary = new TaskRunSummary(total: 3, evaluated: 0, failed: 0, skipped: 3, changed: 0);
        $result = $this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            onExecute: function () use ($at): void {
                $this->runWait->waitUntil($at, 'The Voice (2011) waits for S26E07. This run looks again at 3:42 PM.');
            },
        );

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame([42, DbClock::fromTimestamp($at), 'The Voice (2011) waits for S26E07. This run looks again at 3:42 PM.'], $this->returnedToQueue);
        $this->assertNull($this->markFinished, 'A run that waits has not ended.');
        $this->assertSame(['task.started'], $this->recordedTypes());
        $this->assertSame([['queued', [
            ['key' => 'read', 'label' => 'Read files', 'state' => 'done', 'done' => 30, 'total' => 30, 'note' => '', 'elapsed_ms' => null, 'figure' => ''],
            ['key' => 'process', 'label' => 'Process files', 'state' => 'pending', 'done' => null, 'total' => null, 'note' => '', 'elapsed_ms' => null, 'figure' => ''],
        ]]], $published, 'The open pages change the row and its Stages list in place to the run that waits.');
        $this->publisherForRun = null;
    }

    /** A run that waited and looks again started once, so it records no second start. */
    public function testARunThatLooksAgainRecordsNoSecondStart(): void
    {
        $resumed = null;
        $summary = new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 0);
        self::assertSucceeded($this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            onExecute: function () use (&$resumed): void {
                $resumed = $this->runWait->resumed();
            },
            startedAt: '2026-07-06 00:01:00',
        ));

        $this->assertTrue($resumed);
        $this->assertSame(['task.finished'], $this->recordedTypes());
        $this->assertSame('completed', $this->markFinished['status'] ?? null);
    }

    /** A stop asked before the run could go back to the queue ends it as any run ends. */
    public function testAStopAskedBeforeTheWaitEndsTheRun(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 0, failed: 0, skipped: 3, changed: 0);
        self::assertSucceeded($this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            onExecute: function (): void {
                $this->runWait->waitUntil(1_796_000_000, 'waits');
            },
            stopAskedBeforeTheWait: true,
        ));

        $this->assertNull($this->returnedToQueue);
        $this->assertNotNull($this->markFinished);
    }

    /** A run the user asked for records both ends, and never its transcript. */
    public function testAUserInitiatedRunRecordsStartedAndFinished(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 3);
        $this->assertTrue($this->runWithExecuteResult(Result::successWithObject($summary, '', LogLevel::Debug))->isSuccess());

        $this->assertSame(['task.started', 'task.finished'], $this->recordedTypes());
        $this->assertStringContainsString('on 1 file.', $this->recordedEvents[0]['message']);
        $this->assertSame("'Remove subs' finished: 3 files modified.", $this->recordedEvents[1]['message']);
    }

    /** A background run that changed nothing is not news; it records nothing at all. */
    public function testABackgroundRunThatChangedNothingRecordsNothing(): void
    {
        $summary = new TaskRunSummary(total: 400, evaluated: 400, failed: 0, skipped: 0, changed: 0);
        $this->assertTrue($this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            triggerSource: 'watch',
        )->isSuccess());

        $this->assertSame([], $this->recordedTypes());
    }

    /** A background run that changed something records the finish, with what set it off. */
    public function testANotableBackgroundRunRecordsOnlyItsFinishWithTheTrigger(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 3);
        $this->assertTrue($this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            triggerSource: 'sonarr',
        )->isSuccess());

        $this->assertSame(['task.finished'], $this->recordedTypes());
        $this->assertStringEndsWith(
            'files modified. Sonarr started this run after importing new files.',
            $this->recordedEvents[0]['message'],
        );
    }

    /** A system task that says it did nothing is filtered by the same rule. */
    public function testAnUnnotableSystemOutcomeIsNotRecordedInTheBackground(): void
    {
        $this->assertTrue($this->runWithExecuteResult(
            Result::successWithObject(new SystemTaskOutcome('Nothing to prune.', false), '', LogLevel::Debug),
            triggerSource: 'schedule',
        )->isSuccess());

        $this->assertSame([], $this->recordedTypes());
    }

    /**
     * A scheduled run that found nothing new raises no desktop notification, and neither does
     * one that failed, because the Events page and the badges report it.
     */
    public function testAScheduledRunWithNoNewsRaisesNoDesktopNotification(): void
    {
        self::assertSucceeded($this->runWithExecuteResult(
            Result::successWithObject(new SystemTaskOutcome('0.1.0 is the newest release on the beta channel.', false), '', LogLevel::Debug),
            triggerSource: 'schedule',
        ));
        self::assertSame([DesktopNotice::KEY => false], $this->terminalExtra);

        $failed = $this->runWithExecuteResult(Result::runtimeFailure('The update feed could not be reached.'), triggerSource: 'schedule');
        self::assertTrue($failed->isFailure());
        self::assertSame([DesktopNotice::KEY => false], $this->terminalExtra);
    }

    /** A scheduled run that brings news, such as a new version, raises one. */
    public function testAScheduledRunWithNewsRaisesADesktopNotification(): void
    {
        self::assertSucceeded($this->runWithExecuteResult(
            Result::successWithObject(new SystemTaskOutcome('Update available: 0.2.0.', true, news: true), '', LogLevel::Debug),
            triggerSource: 'schedule',
        ));

        self::assertSame([DesktopNotice::KEY => true], $this->terminalExtra);
    }

    /** A run a person started raises one, whatever it found. */
    public function testARunAPersonStartedRaisesADesktopNotification(): void
    {
        self::assertSucceeded($this->runWithExecuteResult(
            Result::successWithObject(new SystemTaskOutcome('0.1.0 is the newest release on the beta channel.', false), '', LogLevel::Debug),
        ));

        self::assertSame([DesktopNotice::KEY => true], $this->terminalExtra);
    }

    /** Item failures are an event whoever started the run. */
    public function testABackgroundRunWithItemErrorsIsAlwaysRecordedAsFailed(): void
    {
        $summary = new TaskRunSummary(total: 3, evaluated: 2, failed: 1, skipped: 0, changed: 0);
        $this->assertTrue($this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            triggerSource: 'schedule',
        )->isSuccess());

        $this->assertSame(['task.failed'], $this->recordedTypes());
    }

    /** So is a run that could not start at all. */
    public function testAFatalExecuteFailureIsRecordedAsFailed(): void
    {
        $this->assertTrue($this->runWithExecuteResult(
            Result::commandFailure('ffmpeg is not installed.'),
            triggerSource: 'schedule',
        )->isFailure());

        $this->assertSame(['task.failed'], $this->recordedTypes());
        // The curated row names the action; the Result's technical detail is already
        // captured separately as Health/log detail.
        $this->assertSame("'Remove subs' failed.", $this->recordedEvents[0]['message']);
    }

    /** A run that met a database error ends with the shared sentence, and its Result keeps the text for the log. */
    public function testARunThatMetADatabaseErrorKeepsItsTextOutOfTheRun(): void
    {
        $result = $this->runWithExecuteResult(
            Result::databaseFailure('execute failed (5): database is locked'),
            triggerSource: 'schedule',
        );

        self::assertTrue($result->isFailure());
        self::assertSame(['status' => 'failed', 'error' => ReaderMessage::DATABASE_BUSY], $this->markFinished);
        self::assertSame(ReaderMessage::DATABASE_BUSY, $this->emittedMessage);
        self::assertSame('execute failed (5): database is locked', $result->getCause()?->getMessage());
    }

    public function testANoticeFailureLeavesOnlyItsPlainTaskEvent(): void
    {
        $buffer = new \App\Core\Events\EventBuffer();
        $config = self::createStub(Config::class);
        $logger = new \App\Core\Logging\Logger(
            \App\Core\Logging\LogThreshold::Silent,
            \App\Core\Logging\LogThreshold::Info,
            new \App\Core\Logging\LogClock($config),
            'test',
            1,
            new \App\Core\Logging\ConsoleSink(self::createStub(RunOptions::class), false),
            [],
            eventSink: $buffer,
        );
        $sentence = 'MediaInfo cannot be installed because the download server cannot be reached.';
        $result = $this->runWithExecuteResult(
            Result::runtimeFailure($sentence, LogLevel::Notice),
            triggerSource: 'schedule',
            logger: $logger,
        );

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertSame($sentence, $result->getMessage());
        self::assertSame($sentence, $this->emittedMessage);
        self::assertSame(['status' => 'failed', 'error' => $sentence], $this->markFinished);
        self::assertSame([['type' => 'task.failed', 'message' => $sentence]], $this->recordedEvents);
        self::assertSame([], $buffer->drain());
    }

    /** A failure only the internet explains keeps that cause on the job row, and a local one keeps none. */
    public function testAnInternetFailureKeepsItsCauseOnTheJob(): void
    {
        $sentence = 'FFmpeg cannot be installed because the download server cannot be reached.';
        $internet = $this->runWithExecuteResult(Result::runtimeFailure($sentence, LogLevel::Notice)->withFailureReason(FailureCause::Internet));

        self::assertTrue($internet->isFailure());
        self::assertSame(['status' => 'failed', 'error' => $sentence], $this->markFinished);
        self::assertSame(FailureCause::Internet, $this->markFinishedCause);

        $local = $this->runWithExecuteResult(Result::runtimeFailure('The staging folder is full.'));
        self::assertTrue($local->isFailure());
        self::assertNull($this->markFinishedCause);
    }

    public function testACatchUpOutcomeSaysTheScheduleWasMissed(): void
    {
        $summary = new TaskRunSummary(total: 2, evaluated: 2, failed: 0, skipped: 0, changed: 2);

        self::assertTrue($this->runWithExecuteResult(
            Result::successWithObject($summary, '', LogLevel::Debug),
            triggerSource: 'schedule-catchup',
        )->isSuccess());

        self::assertSame(['task.finished'], $this->recordedTypes());
        self::assertStringEndsWith(
            'files modified. A schedule started this run to catch up a missed time.',
            $this->recordedEvents[0]['message'],
        );
    }


    // Terminal status is derived from the task's TaskRunSummary payload.


    public function testAllNoOpSummaryMarksJobCompleted(): void
    {
        // 1 discovered, evaluated (no effect), no errors to 'completed', no error msg.
        $summary = new TaskRunSummary(total: 1, evaluated: 1, failed: 0, skipped: 0, changed: 0);
        $result = $this->runWithExecuteResult(Result::successWithObject($summary, '', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertNotNull($this->markFinished);
        $this->assertSame('completed', $this->markFinished['status']);
        $this->assertNull($this->markFinished['error']);
        $this->assertStringContainsString('1 checked', $this->emittedMessage);
    }

    public function testSummaryWithItemErrorsMarksCompletedWithErrorsNotFailed(): void
    {
        // execute() returned success and the summary has failed > 0: the run reached
        // normal finalization, so it is 'completed_with_errors'. NOT a run-level
        // 'failed', and the worker still returns success (the partial-error state is
        // recorded in the job status, not by failing the run).
        $summary = new TaskRunSummary(total: 3, evaluated: 2, failed: 1, skipped: 0, changed: 2);
        $result = $this->runWithExecuteResult(Result::successWithObject($summary, '', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertNotNull($this->markFinished);
        $this->assertSame('completed_with_errors', $this->markFinished['status']);
        $this->assertNotNull($this->markFinished['error']);
        $this->assertStringContainsString('1 of 3 files failed', (string) $this->markFinished['error']);
    }

    /**
 * A run that got at nothing because a file use check blocked every candidate is not
     * an error. But it is work that did not happen. Emitting at `info`
     * with `markFinished(error: null)` would discard the only sentence saying
     * so and leave the run indistinguishable from a filter matching nothing.
 */
    public function testARunDeniedEveryFileKeepsItsExplanationOnTheJob(): void
    {
        $summary = new TaskRunSummary(total: 1, evaluated: 0, failed: 0, skipped: 1, changed: 0, deferred: 1, deferredCauses: ['tdarr' => 1]);
        $result = $this->runWithExecuteResult(Result::successWithObject($summary, '', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertNotNull($this->markFinished);
        // Still 'completed'. Nothing was attempted, so nothing errored.
        $this->assertSame('completed', $this->markFinished['status']);
        $this->assertNotNull(
            $this->markFinished['error'],
            'the run must keep the sentence explaining why it accomplished nothing',
        );
        $this->assertStringContainsString('because it is in progress or queued in Tdarr', (string) $this->markFinished['error']);
        $this->assertStringContainsString('Nothing was processed', $this->emittedMessage);
    }

    /** The counterweight: an ordinary all-skipped run stays quiet. */
    public function testAnAllSkippedRunWithNoDeferralsStaysQuiet(): void
    {
        $summary = new TaskRunSummary(total: 5, evaluated: 0, failed: 0, skipped: 5, changed: 0);
        $result = $this->runWithExecuteResult(Result::successWithObject($summary, '', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertNotNull($this->markFinished);
        $this->assertSame('completed', $this->markFinished['status']);
        $this->assertNull($this->markFinished['error']);
    }

    public function testNullPayloadKeepsCompletedBehavior(): void
    {
        // A payload-less success to 'completed', generic message, and (having no
        // summary) no result-count write.
        $result = $this->runWithExecuteResult(Result::success('done', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertNotNull($this->markFinished);
        $this->assertSame('completed', $this->markFinished['status']);
        $this->assertNull($this->markFinished['error']);
        $this->assertSame('Task completed.', $this->emittedMessage);
        $this->assertNull($this->capturedCounts, 'A null payload must not write result counts.');
    }


    // A system task's own closing sentence reaches the dashboard.


    /**
 * The message on the task's SystemTaskOutcome IS the terminal progress line.
 * I.e. `jobs.latest_log_line`, the "Last:" header and the activity cards. Tasks
     * must not emit this themselves. The worker's later terminal emit would overwrite
     * it with "Task completed.", so every system task reported nothing about its run.
 */
    public function testSystemTaskOutcomeMessageBecomesTheTerminalLine(): void
    {
        $outcome = new SystemTaskOutcome('Updated the statistics of all libraries: 2,482 titles, 138,820 files.');
        $result = $this->runWithExecuteResult(Result::successWithObject($outcome, '', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertNotNull($this->markFinished);
        $this->assertSame('completed', $this->markFinished['status']);
        $this->assertSame(
            'Updated the statistics of all libraries: 2,482 titles, 138,820 files.',
            $this->emittedMessage,
        );
        $this->assertNull($this->capturedCounts, 'A system outcome carries no counts to persist.');
    }

    /** A blank sentence is no sentence. Fall back rather than blanking the line. */
    public function testBlankOutcomeMessageFallsBackToTheGenericLine(): void
    {
        $result = $this->runWithExecuteResult(
            Result::successWithObject(new SystemTaskOutcome('   '), '', LogLevel::Debug),
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame('Task completed.', $this->emittedMessage);
    }

    public function testSummaryPayloadPersistsResultCounts(): void
    {
        // The worker is the single result-accounting authority: any task returning
        // a TaskRunSummary (batch or system) has its counts persisted here, so
        // system tasks stop reporting 0/0.
        $summary = new TaskRunSummary(total: 10, evaluated: 10, failed: 0, skipped: 0, changed: 4, scopeFileCount: 12);
        $result = $this->runWithExecuteResult(Result::successWithObject($summary, '', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertNotNull($this->capturedCounts);
        $this->assertSame(12, $this->capturedCounts['scope_file_count']);
        $this->assertSame(10, $this->capturedCounts['total']);
        $this->assertSame(10, $this->capturedCounts['evaluated']);
        $this->assertSame(4, $this->capturedCounts['changed']);
        $this->assertSame(0, $this->capturedCounts['failed']);
        $this->assertSame(0, $this->capturedCounts['skipped']);
    }

    public function testExecuteFailureMarksJobFailed(): void
    {
        $result = $this->runWithExecuteResult(Result::runtimeFailure('boom'));

        $this->assertTrue($result->isFailure());
        $this->assertNotNull($this->markFinished);
        $this->assertSame('failed', $this->markFinished['status']);
    }


    // The job's own log file, and the teardown that keeps it the job's.


    /**
 * A job's output belongs in `<task id>.log`, and the worker is the only process
 * that cannot know that name at boot. It is spawned before a job is picked, then
 * drains jobs for hours. So it redirects its process log per job.
 *
 * The failing-path variant is the one that matters: this process runs the NEXT job
 * too, so a redirection left standing by an early return would file that job's
 * output under this job's name. Mutation check. Drop the `finally` in
 * `runSingleJob()` and the second case fails.
 */
    public function testTheTaskLogRedirectionIsClosedAfterASuccessfulJob(): void
    {
        $result = $this->runWithExecuteResult(Result::success('done', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertNotNull($this->processLogRouter);
        $base = new \Tests\Support\Logging\CollectingLogSink();
        $this->processLogRouter->useBaseSink($base);
        $this->processLogRouter->write(new \App\Core\Logging\LogRecord(LogLevel::Info, 'after job', ''));
        self::assertSame(['after job'], $base->messages());
    }

    public function testTheTaskLogRedirectionIsClosedAfterAFailedJob(): void
    {
        $result = $this->runWithExecuteResult(Result::runtimeFailure('boom'));

        $this->assertTrue($result->isFailure());
        $this->assertNotNull($this->processLogRouter);
        $base = new \Tests\Support\Logging\CollectingLogSink();
        $this->processLogRouter->useBaseSink($base);
        $this->processLogRouter->write(new \App\Core\Logging\LogRecord(LogLevel::Info, 'after job', ''));
        self::assertSame(['after job'], $base->messages());
    }

    /**
 * The same boundary is what clears the run environment. It is process-scoped and
 * read by every subprocess this job spawns (lane children, mediainfo workers) plus
 * TaskRunHistory, so a leaked TASK_ID makes the next job's children claim the
 * previous job's identity.
 */
    public function testTheRunEnvironmentIsClearedAfterAFailedJob(): void
    {
        $result = $this->runWithExecuteResult(Result::runtimeFailure('boom'));

        $this->assertTrue($result->isFailure());
        $this->assertFalse(getenv('TASK_ID'));
        $this->assertFalse(getenv('TASK_JOB_ID'));
        $this->assertFalse(getenv('TASK_TRIGGER_SOURCE'));
    }

    /**
 * A worker process chains many jobs on one container, and Config is a singleton,
 * so every job must start from a rebuilt per-run flag state. Asserting the order
 * matters as much as the call: a reset that ran *after* the task read its flags
 * would satisfy "beginRun was called" and still hand the task stale values.
 */
    public function testEachJobResetsThePerRunConfigStateBeforeTheTaskRuns(): void
    {
        $result = $this->runWithExecuteResult(Result::success('done', LogLevel::Debug));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            ['beginRequest', 'hydrate', 'beginRun', 'execute'],
            $this->callOrder,
            'The per-run Config reset must happen at the job boundary, before the task executes.',
        );
    }

    /**
 * The regression this order exists to prevent.
 *
 * A worker drains the queue on one process, and VersionedCache holds its version
 * memo for the whole "request". So without a flush at the job boundary, a
 * config.json change made after the worker started is invisible to every job it
 * goes on to run. That is not a stale-read-once problem: the worker never catches
 * up, because nothing else in the drain loop clears the memo.
 *
 * Asserting the ORDER is the whole test. `hydrate()` reads through the same memo,
 * so a hydrate that runs before the flush re-reads the boot-time snapshot and looks
 * exactly like a successful refresh; and both must precede `beginRun()`, which
 * rebuilds the per-run option tiers from whatever Config is holding by then.
 */
    public function testTheCacheMemoIsFlushedBeforeConfigIsReReadAtEachJobBoundary(): void
    {
        $result = $this->runWithExecuteResult(Result::success('done', LogLevel::Debug));
        $this->assertTrue($result->isSuccess());

        $flush = array_search('beginRequest', $this->callOrder, true);
        $reRead = array_search('hydrate', $this->callOrder, true);
        $perRun = array_search('beginRun', $this->callOrder, true);

        $this->assertIsInt($flush, 'The job boundary must flush the cross-worker cache version memo.');
        $this->assertIsInt($reRead, 'The job boundary must re-hydrate Config from config.json and app_settings.');
        $this->assertIsInt($perRun);
        $this->assertLessThan(
            $reRead,
            $flush,
            'Hydrating before the flush re-reads the memoized boot-time snapshot — a refresh that refreshes nothing.',
        );
        $this->assertLessThan(
            $perRun,
            $reRead,
            'beginRun() rebuilds the option tiers from Config, so Config has to be fresh first.',
        );
    }


    // Writer handover. Part of the run environment this worker publishes


    /**
 * A hook launches a task against the file its caller just finished writing.
 * A Servarr import, a Bazarr post-processing command. And the launching
 * endpoint records that on the `jobs` row. The worker is what carries the
 * declaration into the run environment, so the mtime probe does not read that
 * write as a live writer.
 */
    public function testAJobThatDeclaredAHandoverDeclaresItsTargetPathsAsHandedOver(): void
    {
        $result = $this->runWithExecuteResult(
            Result::success('done', LogLevel::Debug),
            writerHandover: true,
        );
        $this->assertTrue($result->isSuccess());

        $this->assertTrue(
            $this->handoverDuringExecute,
            'the file the hook launched this run for must not read as still being written',
        );
    }

    /**
 * A job whose row declared nothing vouches for nothing. Every internal launch,
 * which is the pre-handover behavior.
 */
    public function testAJobThatDeclaredNothingDeclaresNoHandover(): void
    {
        $result = $this->runWithExecuteResult(Result::success('done', LogLevel::Debug));
        $this->assertTrue($result->isSuccess());

        $this->assertFalse($this->handoverDuringExecute);
    }

    /**
 * The declaration vouches for the files ONE launch named. A worker drains job
 * after job for hours, so one left standing would exempt those paths from the
 * mtime probe for every job after it.
 */
    public function testTheHandoverDoesNotSurviveTheJobThatDeclaredIt(): void
    {
        $result = $this->runWithExecuteResult(
            Result::success('done', LogLevel::Debug),
            writerHandover: true,
        );
        $this->assertTrue($result->isSuccess());

        $this->assertNotNull($this->handoverRegistry);
        $this->assertFalse(
            $this->handoverRegistry->isHandedOver(self::TARGET_PATH, (int) DbClock::parse(self::QUEUED_AT) - 117),
            'the run environment is cleared on the way out, and this is part of it',
        );
    }

    /** A run that ended before its worker got to it is not run, because its files are no longer locked for it. */
    public function testAWorkerLeavesARunThatHasEnded(): void
    {
        $result = $this->runWithExecuteResult(Result::success('', LogLevel::Debug), hasEnded: true);

        self::assertFalse($result->isFailure());
        self::assertNotContains('execute', $this->callOrder);
        self::assertNull($this->markFinished);
    }
}
