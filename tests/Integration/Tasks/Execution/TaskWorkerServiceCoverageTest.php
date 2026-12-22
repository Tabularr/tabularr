<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Execution;

use App\Config\Cli\RunEnvironment;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Cache\VersionedCache;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventBuffer;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRecorder;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerFactory;
use App\Core\Logging\ProcessLogRouter;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\FileUse\WriterHandoverRegistry;
use App\Library\Libraries\LibraryRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\MercurePresenceProbe;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\ExecutableTaskFactory;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\TaskProgressReporterFactory;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\Support\TaskTargetWait;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskWorkerService;
use App\Tasks\Execution\WorkerMemoryLimit;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\User\Find\FindMixedResolution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\FileUse\CompletenessInspectors;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;

/** Runs worker lifecycle boundaries in process with disposable migrated job rows. */
final class TaskWorkerServiceCoverageTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    /** @var array<string, string|false> */
    private array $environment = [];
    private string $memoryLimit;
    private TaskJobLifecycleRepository $lifecycle;
    private TaskWorkerService $worker;
    private ProcessLogRouter $router;
    private TaskDeadline $deadline;
    private int $executions = 0;

    /** The line the task ended a canceled run with, null where it left that to the worker. */
    private ?string $canceledLine = null;
    private ?TaskDefinition $definition = null;
    /** @var list<string> */
    private array $progress = [];
    /** @var list<string> Each progress line, with `validate` where the task's validate() ran. */
    private array $messages = [];
    private HeldPathAnswerProbe $probe;
    /** The worker's own run options, for a test of what the log files take. */
    private ?RunOptions $runOptions = null;
    /** @var list<bool> Whether a log file took the process's lines as the task ran. */
    private array $loggedToFile = [];

    /** @var list<bool> Whether a log file took the process's lines as each run's events were stored. */
    private array $savedWhileLoggingToFile = [];

    /** @var list<list<string>> The errors logged by the time each run's events were stored. */
    private array $errorsWhenStored = [];

    /** @var list<string|false> what each run told the processes it starts about its log file */
    private array $saidToChildren = [];

    protected function setUp(): void
    {
        foreach (['TASK_JOB_ID', 'TASK_ID', 'TASK_TRIGGER_SOURCE', 'TASK_STARTED_AT'] as $key) {
            $this->environment[$key] = getenv($key);
            putenv($key);
        }
        $this->memoryLimit = (string) ini_get('memory_limit');
        $this->probe = new HeldPathAnswerProbe();
        $this->createJobDatabase();
        $this->db->exec("UPDATE jobs SET task_key = 'coverage-task', status = 'starting' WHERE id = 1");
        // The run lists a queued, a processing and an unchanged file.
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state) VALUES (1, 1, 10, 0), (1, 2, 11, 1), (1, 3, 12, 3)');
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        ini_set('memory_limit', $this->memoryLimit);
    }

    /** Builds the service with a local task callback and a queue that starts no processes. */
    private function buildWorker(string $scenario): void
    {
        $runners = new SqliteRunnerFactory();
        $queue = new TaskQueueRepository($this->library, $runners, $this->logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), sameFile: new \App\Core\Files\SameFileOnDisk(null));
        $this->lifecycle = new TaskJobLifecycleRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, $runners, $this->logger, $queue, new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $runners, $this->logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($scenario === 'unknown' ? null : $this->definition ?? new TaskDefinition('coverage-task', 'CoverageTask', 'Coverage task', 'Test task', false, false, 1, TaskDefinition::SCOPE_USER, [], []));
        $task = self::createStub(ExecutableTask::class);
        $task->method('validate')->willReturnCallback(function () use ($scenario): Result {
            $this->messages[] = 'validate';

            return $scenario === 'invalid' ? Result::invalidArgumentFailure('Invalid target.') : Result::success();
        });
        $task->method('execute')->willReturnCallback(function () use ($scenario): Result {
            $this->executions++;
            $this->messages[] = 'execute';
            $this->loggedToFile[] = $this->runOptions?->logsToFile() ?? false;
            $this->saidToChildren[] = getenv(RunEnvironment::WRITES_LOG_FILE);
            if ($scenario === 'disappears') {
                $this->db->exec('DELETE FROM jobs WHERE id = 1');
            } elseif (str_starts_with($scenario, 'cancel-during')) {
                $this->db->exec("UPDATE jobs SET cancel_requested_at = '2026-01-01 00:00:00' WHERE id = 1");
            }
            if ($scenario === 'cancel-during-counted') {
                // The last progress write counted 4 files, and the run checked a fifth before it read the stop.
                $this->db->exec('UPDATE jobs SET result_total = 12, result_evaluated = 4 WHERE id = 1');

                return Result::successWithObject(new \App\Tasks\Execution\Models\TaskRunSummary(12, 5, 0, 7, 0, notReached: 7));
            }

            return $scenario === 'cancel-during-failure' ? Result::commandFailure('Task failed after cancel.') : Result::success();
        });
        $factory = self::createStub(ExecutableTaskFactory::class);
        $factory->method('create')->willReturn(match ($scenario) {
            'factory-failure' => Result::commandFailure('Factory unavailable.'),
            'invalid-instance' => Result::successWithArray(['task' => new \stdClass()]),
            default => Result::successWithArray(['task' => $task]),
        });
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('canceledLine')->willReturnCallback(fn(): ?string => $this->canceledLine);
        // The worker's start line, which the reporter writes as a running line of its own.
        $reporter->method('started')->willReturnCallback(function (string $label): void {
            $this->progress[] = 'running';
            $this->messages[] = 'Worker started for ' . $label . '.';
        });
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->progress[] = $status;
            $this->messages[] = $message;
        });
        $reporters = self::createStub(TaskProgressReporterFactory::class);
        $reporters->method('create')->willReturn($reporter);
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('claimNextEligible')->willReturn(null);
        $probe = self::createStub(MercurePresenceProbe::class);
        $probe->method('hasSubscribers')->willReturn(Result::runtimeFailure('No network in this test.'));
        $handler = new ResultHandler($this->logger);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $options = $this->runOptions ?? self::createStub(RunOptions::class);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($options);
        $config->method('getLogDir')->willReturn($this->directory . '/logs');
        $config->method('getLogFile')->willReturn($this->directory . '/logs/worker.log');
        $hydrator = self::createStub(ConfigSettingsHydrator::class);
        $hydrator->method('hydrate')->willReturn(Result::success());
        $this->router = new ProcessLogRouter();
        $events = new TaskRunEventRecorder(self::createStub(EventRecorder::class), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class));
        $eventFlusher = self::createStub(EventFlusher::class);
        $eventFlusher->method('flush')->willReturnCallback(function (): void {
            $this->savedWhileLoggingToFile[] = $this->runOptions?->logsToFile() ?? false;
            $this->errorsWhenStored[] = $this->logger->messagesAt(LogLevel::Error);
        });
        $this->deadline = new TaskDeadline(new SettableMonotonicClock());
        $this->worker = new TaskWorkerService(
            new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, $runners, $this->logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), ),
            $this->lifecycle,
            $registry,
            $factory,
            $handler,
            $this->logger,
            $reporters,
            $gate,
            new CachedMercurePresence($probe, new SettableMonotonicClock(), $handler, $this->logger),
            $config,
            $options,
            new WorkerMemoryLimit($this->logger, new \App\Core\Diagnostics\HostResources('', '')),
            self::createStub(VersionedCache::class),
            $hydrator,
            self::createStub(ReplaceableDatabase::class),
            new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $config, $options, new TaskLogCapture(), $this->router, new EventBuffer(), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new \App\Core\Net\AddressRedactor(), new \App\Core\Logging\RequestLogContext()),
            new TaskLogCapture(),
            self::createStub(TaskLogRepository::class),
            new WriterHandoverRegistry(),
            CompletenessInspectors::silent(),
            new EventBuffer(),
            $eventFlusher,
            $events,
            new TaskJobLifecycle($this->lifecycle, self::createStub(MercurePublisher::class), $handler, $this->logger, $registry, $events, new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), self::createStub(\App\Tasks\Execution\AwaitedOutages::class), self::createStub(\App\Tasks\Jobs\RunFolderHold::class)),
            self::createStub(JobSettingsRepository::class),
            self::createStub(LibraryRepository::class),
            $this->deadline,
            new TaskTargetWait(
                new PathAnswerWait($this->probe, $this->logger),
                new LibraryPathGuard($libraries, $this->logger, $handler),
            ),
            self::createStub(\App\Tasks\Execution\TaskHandler::class),
            self::createStub(MercurePublisher::class),
            new \App\Core\Database\Changes\SharedCountRefresher(new \Tests\Support\Database\KeptSharedCounts(), [new class (function (): void {
                $this->messages[] = 'shared counts counted again';
            }) implements \App\Core\Database\Changes\SharedCountSource {
                public function __construct(private readonly \Closure $counted) {}

                public function refreshSharedCounts(): void
                {
                    ($this->counted)();
                }
            }], [new class (function (): void {
                $this->messages[] = 'default folder view counted again';
            }) implements \App\Core\Database\Changes\RunEndCount {
                public function __construct(private readonly \Closure $counted) {}

                public function countAfterRun(): void
                {
                    ($this->counted)();
                }
            }], [new class (function (): void {
                $this->messages[] = 'folder views built before the run';
            }) implements \App\Core\Database\Changes\RunStartBuild {
                public function __construct(private readonly \Closure $built) {}

                public function buildBeforeRun(): void
                {
                    ($this->built)();
                }
            }]),
            new \App\Tasks\Execution\RunWait(),
            new \Tests\Support\Tasks\NoWaitingScans(),
            self::createStub(\App\Tasks\Jobs\RunFolderHold::class),
            self::createStub(\App\Tasks\System\HeldFolderScans::class),
        );
    }

    /**
     * A run with Write to Log File off writes no log file while it runs, and the worker's own lines
     * and the next run in the same process are written as ever.
     */
    public function testOnlyTheRunWithItsLogFileOffWritesNone(): void
    {
        $this->definition = (new TaskRegistry())->get(TaskKeys::of(FindMixedResolution::class));
        $options = $this->runOptions = new RunOptions([], ['formatting' => false]);
        $this->db->exec("UPDATE jobs SET options_json = '{\"write_log_file\":false}' WHERE id = 1");
        $this->buildWorker('success');

        self::assertTrue($this->worker->runJob(1)->isSuccess());
        self::assertSame([false], $this->loggedToFile);
        self::assertSame([true], $this->savedWhileLoggingToFile, 'A saved log or events that cannot be stored are a fault of Tabularr, which a log file takes.');
        self::assertTrue($options->logsToFile(), 'The worker writes its own lines after the run.');

        $this->db->exec("UPDATE jobs SET options_json = '{}', status = 'starting', finished_at = NULL WHERE id = 1");
        self::assertTrue($this->worker->runJob(1)->isSuccess());
        self::assertSame([false, true], $this->loggedToFile);
        self::assertSame(['0', '1'], $this->saidToChildren, 'The processes a run starts learn its choice.');
        self::assertFalse(getenv(RunEnvironment::WRITES_LOG_FILE), 'The choice ends with the run.');
    }

    /**
     * A run logs its failure before its events are stored, so the row belongs to the run, and once,
     * so the failure of a run with its log file off stays out of Tabularr's log.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testARunLogsItsFailureOnceAndAsItsOwn(bool $writes): void
    {
        $this->definition = (new TaskRegistry())->get(TaskKeys::of(FindMixedResolution::class));
        $this->runOptions = new RunOptions([], ['formatting' => false]);
        $this->db->exec('UPDATE jobs SET options_json = \'{"write_log_file":' . ($writes ? 'true' : 'false') . '}\' WHERE id = 1');
        $this->buildWorker('invalid');

        $result = $this->worker->runJob(1);

        self::assertTrue($result->isFailure());
        self::assertSame([['Invalid target.']], $this->errorsWhenStored);
        self::assertSame(['Invalid target.'], $this->logger->messagesAt(LogLevel::Error));
        self::assertSame('failed', $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function startupFailures(): iterable
    {
        yield 'unknown task' => ['unknown', 'Unknown task key: coverage-task', 'invalid_argument_failure'];
        yield 'factory failure' => ['factory-failure', 'Factory unavailable.', 'command_failure'];
        yield 'invalid instance' => ['invalid-instance', 'Executable instance is invalid.', 'logic_failure'];
        yield 'validation failure' => ['invalid', 'Invalid target.', 'command_failure'];
    }

    #[DataProvider('startupFailures')]
    public function testStartupFailuresCloseTheJobAndRunScope(string $scenario, string $message, string $subtype): void
    {
        $this->buildWorker($scenario);
        $result = $this->worker->runJob(1);
        self::assertSame(['failure', $subtype, $message, 'failed', $message, 0, [false, false, false, false]], [
            $result->getStatus()->value, $result->getSubtype()?->value, $result->getMessage(),
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'), $this->db->querySingle('SELECT error_message FROM jobs WHERE id = 1'),
            $this->executions, $this->runEnvironment(),
        ]);
    }

    public function testAMissingJobNeverExecutes(): void
    {
        $this->buildWorker('missing');
        $this->db->exec('DELETE FROM jobs WHERE id = 1');
        $result = $this->worker->runJob(1);
        self::assertSame(['failure', 'command_failure', 0, [], 0], [
            $result->getStatus()->value, $result->getSubtype()?->value, $this->executions, $this->progress,
            $this->db->querySingle('SELECT COUNT(*) FROM jobs WHERE id = 1'),
        ]);
    }

    public function testAJobThatDisappearsDuringExecutionIsNotRecreated(): void
    {
        $this->buildWorker('disappears');
        $result = $this->worker->runJob(1);
        self::assertSame(['success', 1, ['running', 'completed'], 0, [false, false, false, false]], [
            $result->getStatus()->value, $this->executions, $this->progress,
            $this->db->querySingle('SELECT COUNT(*) FROM jobs WHERE id = 1'), $this->runEnvironment(),
        ]);
    }

    /** @return iterable<string, array{string, int, list<string>, string}> */
    public static function cancellations(): iterable
    {
        yield 'before execution' => ['cancel-before', 0, [], 'The task is canceled before execution.'];
        yield 'during successful execution' => ['cancel-during-success', 1, ['running', 'canceled'], 'The task is canceled.'];
        yield 'during failed execution' => ['cancel-during-failure', 1, ['running', 'canceled'], 'The task is canceled.'];
    }

    /**
     * A task that ended its canceled run with a line of its own, such as how many marks a restore
     * wrote, keeps that line as the run's last and as its message, rather than the worker's own.
     */
    public function testACanceledRunKeepsTheLineItsTaskEndedItWith(): void
    {
        $this->canceledLine = 'Canceled after 4 marks were written. 4 were not seen on the server yet.';
        $this->buildWorker('cancel-during-success');

        self::assertTrue($this->worker->runJob(1)->isNoOp());

        self::assertSame(['canceled', $this->canceledLine], [$this->db->querySingle('SELECT status FROM jobs WHERE id = 1'), $this->db->querySingle('SELECT error_message FROM jobs WHERE id = 1')]);
        self::assertNotContains('The task is canceled by the user.', $this->messages);
    }

    /** @param list<string> $progress */
    #[DataProvider('cancellations')]
    public function testCancellationWinsAndSweepsOnlyUnresolvedFiles(string $scenario, int $executions, array $progress, string $message): void
    {
        $this->buildWorker($scenario);
        if ($scenario === 'cancel-before') {
            $this->db->exec("UPDATE jobs SET cancel_requested_at = '2026-01-01 00:00:00' WHERE id = 1");
        }
        $result = $this->worker->runJob(1);
        // File 10 was queued and file 11 was claimed, so the sweep says the run never reached the
        // first and was working on the second, and leaves file 12, which had ended.
        self::assertSame(['no_op', $message, 'canceled', $executions, $progress, $scenario === 'cancel-before' ? '0:,1:,3:' : '4:Not reached before the run was canceled,4:Canceled while the run was working on it,3:', [false, false, false, false]], [
            $result->getStatus()->value, $result->getMessage(), $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'),
            $this->executions, $this->progress,
            $this->db->querySingle("SELECT group_concat(l.state || ':' || COALESCE(r.summary, '')) FROM runtime.job_listed_files l
                LEFT JOIN runtime.job_file_reasons r ON r.job_id = l.job_id AND r.reason_id = l.reason_id WHERE l.job_id = 1"),
            $this->runEnvironment(),
        ]);
    }

    /**
     * A run that read its stop after the last progress write keeps the count it reached, because the
     * canceled sentence on the Task Dashboard is made from the job's stored counts, and a stop the
     * worker reads at its next file, as Cancel, a time limit, and a stop whose signal never came
     * all end, would otherwise leave the count of the write before it.
     */
    public function testACanceledRunStoresTheCountItReachedBeforeItEnds(): void
    {
        $this->buildWorker('cancel-during-counted');
        self::assertTrue($this->worker->runJob(1)->isNoOp());

        self::assertSame(['canceled', 12, 5, 7], [
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'),
            $this->db->querySingle('SELECT result_total FROM jobs WHERE id = 1'),
            $this->db->querySingle('SELECT result_evaluated FROM jobs WHERE id = 1'),
            $this->db->querySingle('SELECT result_skipped FROM jobs WHERE id = 1'),
        ]);
    }

    /**
     * A task whose target sits on a share that does not answer says it is waiting after the
     * job is marked running and before validate(), the task's first touch of its targets, and
     * goes on once the share answers.
     */
    public function testATargetOnASilentShareIsWaitedForBeforeTheTaskTouchesIt(): void
    {
        $target = '/media/silent-share/Show/episode.mkv';
        StoredRuns::giveTargets($this->db, 1, (string) json_encode([$target]));
        $this->probe = new HeldPathAnswerProbe([$target => 2]);
        $this->buildWorker('waits');

        self::assertTrue($this->worker->runJob(1)->isSuccess());

        $started = $this->firstMessageStartingWith('Worker started');
        $waiting = $this->firstMessageStartingWith('Waiting for ' . $target . ' to answer');
        $answered = array_search('Every folder answered. The task goes on.', $this->messages, true);
        $validated = array_search('validate', $this->messages, true);
        self::assertIsInt($answered);
        self::assertIsInt($validated);
        self::assertTrue($started < $waiting && $waiting < $answered && $answered < $validated, implode(' | ', $this->messages));
        self::assertSame(1, $this->executions);
        self::assertSame([$target], $this->probe->answered);
    }

    /**
     * A run whose stored list or plan is damaged ends as failed with the reason, and its task is never
     * reached, because without the list the task would work on its whole scope.
     */
    public function testARunWhoseListOrPlanIsDamagedEndsBeforeItsTask(): void
    {
        StoredRuns::giveTargets($this->db, 1, '["/media/a.mkv"]');
        $this->db->exec("UPDATE job_inputs SET target_paths_json = '[\"/media/a.mkv\"'");
        $this->buildWorker('success');

        $result = $this->worker->runJob(1);

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->messages);
        self::assertSame(0, $this->executions);
        self::assertSame(
            '["failed","The list of files of task #1 is missing or damaged, so no file was changed. Start the task again on the same files or folders."]',
            $this->db->querySingle('SELECT json_array(status, error_message) FROM jobs WHERE id = 1'),
        );
    }

    /** @return iterable<string, array{string, int}> */
    public static function endings(): iterable
    {
        yield 'a run that succeeded' => ['success', 1];
        yield 'a run that failed after it was stopped' => ['cancel-during-failure', 1];
        yield 'a run that never reached its task' => ['invalid', 0];
    }

    /**
     * The worker counts the stored counts every page shows again as its task ends, and the default
     * Folder view's count after them, before the run's row ends and the open pages refresh their
     * top bar, also for a run that failed or was stopped after its task wrote, and never for one
     * that did not reach its task.
     */
    #[DataProvider('endings')]
    public function testTheWorkerCountsTheSharedCountsAgainAsItsTaskEnds(string $scenario, int $times): void
    {
        $this->buildWorker($scenario);
        $this->worker->runJob(1)->log(new ResultHandler($this->logger), __METHOD__);
        self::assertSame($times, count(array_keys($this->messages, 'shared counts counted again', true)), implode(' | ', $this->messages));
        self::assertSame($times, count(array_keys($this->messages, 'default folder view counted again', true)), implode(' | ', $this->messages));
        if ($times === 1) {
            $counted = array_search('shared counts counted again', $this->messages, true);
            self::assertTrue(array_search('validate', $this->messages, true) < $counted && $counted < count($this->messages) - 1, implode(' | ', $this->messages));
        }
    }

    /**
     * The worker builds the Folder views a page read in the last day once its task is validated and
     * before the task runs, so the task's writes have not begun, and never for a run that did not
     * reach its task.
     */
    #[DataProvider('endings')]
    public function testTheWorkerBuildsTheFolderViewsBeforeItsTaskRuns(string $scenario, int $times): void
    {
        $this->buildWorker($scenario);
        $this->worker->runJob(1)->log(new ResultHandler($this->logger), __METHOD__);
        self::assertSame($times, count(array_keys($this->messages, 'folder views built before the run', true)), implode(' | ', $this->messages));
        if ($times === 1) {
            $built = array_search('folder views built before the run', $this->messages, true);
            self::assertTrue(array_search('validate', $this->messages, true) < $built && $built < array_search('execute', $this->messages, true), implode(' | ', $this->messages));
        }
    }

    private function firstMessageStartingWith(string $prefix): int
    {
        foreach ($this->messages as $index => $message) {
            if (str_starts_with($message, $prefix)) {
                return $index;
            }
        }
        self::fail('No progress line starts with "' . $prefix . '": ' . implode(' | ', $this->messages));
    }

    /** @return list<string|false> */
    private function runEnvironment(): array
    {
        return array_map(static fn(string $key): string|false => getenv($key), array_keys($this->environment));
    }
}
