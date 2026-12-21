<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Cli\RunOptions;
use App\Core\Database\MainDatabase;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\TaskWorkerRunner;
use App\Tasks\Execution\TaskWorkerService;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streams\CapturingStreamFilter;

final class TaskWorkerRunnerTest extends TestCase
{
    public function testRunReturns1ForMissingJobId(): void
    {
        $runner = $this->createRunner();
        $exitCode = $this->rejectJobId($runner, ['task-worker.php']);

        $this->assertSame(1, $exitCode);
    }

    /**
 * A non-positive or unparseable id is rejected before any work starts. Job ids are
 * primary keys, so a 0 would otherwise be looked up, miss, and leave the worker
 * finalizing nothing while reporting a clean exit.
 */
    public function testANonPositiveOrUnparseableJobIdIsRejected(): void
    {
        foreach ([['0'], ['-5'], ['not-a-number']] as $args) {
            $runner = $this->createRunner();

            $this->assertSame(
                1,
                $this->rejectJobId($runner, ['task-worker.php', ...$args]),
                implode(' ', $args) . ' must be rejected, not run as job 0.',
            );
        }
    }

    public function testRunReturns0OnSuccess(): void
    {
        $workerService = self::createStub(TaskWorkerService::class);
        $workerService->method('runJob')->willReturn(
            Result::success('Job ok.')->withCategory('test'),
        );

        $db = self::createStub(MainDatabase::class);
        $db->method('getDatabasePath')->willReturn('/tmp/test.db');

        // The service logs each run's end as the run ends, so the runner adds no line of its own.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        $runner = $this->createRunner(
            workerService  : $workerService,
            mainDatabase: $db,
            logger: $logger,
        );
        $exitCode = $runner->run(['task-worker.php', '1']);

        $this->assertSame(0, $exitCode);
    }

    public function testRunReturns1OnFailure(): void
    {
        $workerService = self::createStub(TaskWorkerService::class);
        $workerService->method('runJob')->willReturn(
            Result::runtimeFailure('Job failed.')->withCategory('test'),
        );

        $db = self::createStub(MainDatabase::class);
        $db->method('getDatabasePath')->willReturn('/tmp/test.db');

        $runner = $this->createRunner(
            workerService  : $workerService,
            mainDatabase: $db,
        );
        $exitCode = $runner->run(['task-worker.php', '1']);

        $this->assertSame(1, $exitCode);
    }

    public function testRunReturns0OnNoOp(): void
    {
        $workerService = self::createStub(TaskWorkerService::class);
        $workerService->method('runJob')->willReturn(
            Result::noOp('Nothing to do.')->withCategory('test'),
        );

        $db = self::createStub(MainDatabase::class);
        $db->method('getDatabasePath')->willReturn('/tmp/test.db');

        $runner = $this->createRunner(
            workerService  : $workerService,
            mainDatabase: $db,
        );
        $exitCode = $runner->run(['task-worker.php', '1']);

        $this->assertSame(0, $exitCode);
    }

    /**
 * The orphan-finalization guard is observed through its public entry point:
 * when TaskWorkerService::runJob() throws, run()'s catch block finalizes the job.
 * That path passes the exception message as `'Worker crashed: ' . $e->getMessage()`,
 * so these drive the real crash channel rather than reflecting into the private
 * finalizeOrphanedJob().
 */
    public function testCrashFinalizesAsCanceledWhenCancelRequested(): void
    {
        $job = $this->job(status: 'running', cancelRequestedAt: '2026-01-01T00:00:00+00:00');

        $jobRepository = self::createStub(TaskJobRepository::class);
        $jobRepository->method('getById')->willReturn(Result::successWithObject($job));
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('markFinished')
            ->willReturnCallback(function (int $id, string $status, ?string $message): Result {
                $this->assertSame(1, $id);
                $this->assertSame('canceled', $status);
                $this->assertSame('Worker exited before cancellation was finalized.', $message);
                return Result::success('marked finished.')->withCategory('test');
            });

        $exitCode = $this->runWithCrashingWorker('boom', $jobRepository, $lifecycle);

        $this->assertSame(1, $exitCode);
    }

    public function testCrashFinalizesAsFailedWhenNoCancelRequested(): void
    {
        $job = $this->job(status: 'running', cancelRequestedAt: null);

        $jobRepository = self::createStub(TaskJobRepository::class);
        $jobRepository->method('getById')->willReturn(Result::successWithObject($job));
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('markFinished')
            ->willReturnCallback(function (int $id, string $status, ?string $message): Result {
                $this->assertSame('failed', $status);
                // The crash reason is carried verbatim from the thrown exception.
                $this->assertSame('Worker crashed: disk full', $message);
                return Result::success('marked finished.')->withCategory('test');
            });

        $exitCode = $this->runWithCrashingWorker('disk full', $jobRepository, $lifecycle);

        $this->assertSame(1, $exitCode);
    }

    /**
     * A crashed run records how it ended on the Events page, where its start row may be
     * already, so it does not read as still going. A canceling one records its cancel.
     */
    public function testACrashedRunRecordsHowItEnded(): void
    {
        foreach ([[null, JobLifecycle::Failed, "'%s' failed."], ['2026-01-01T00:00:00+00:00', JobLifecycle::Canceled, "Canceled '%s'."]] as [$cancelRequestedAt, $ended, $sentence]) {
            $jobRepository = self::createStub(TaskJobRepository::class);
            $jobRepository->method('getById')->willReturn(Result::successWithObject($this->job(status: 'running', cancelRequestedAt: $cancelRequestedAt)));
            $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
            $lifecycle->method('markFinished')->willReturn(Result::success('marked finished.')->withCategory('test'));
            $stoppedRunEvent = $this->createMock(StoppedRunEvent::class);
            $stoppedRunEvent->expects($this->once())->method('record')->with(1, $ended, $sentence, LogLevel::Error);

            self::assertSame(1, $this->runWithCrashingWorker('disk full', $jobRepository, $lifecycle, $stoppedRunEvent));
        }
    }

    public function testCrashDoesNotFinalizeAnAlreadyTerminalJob(): void
    {
        $job = $this->job(status: 'completed', cancelRequestedAt: null);

        $jobRepository = self::createStub(TaskJobRepository::class);
        $jobRepository->method('getById')->willReturn(Result::successWithObject($job));
        // A job that already reached a terminal status must not be re-finalized.
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->never())->method('markFinished');

        $exitCode = $this->runWithCrashingWorker('boom', $jobRepository, $lifecycle);

        $this->assertSame(1, $exitCode);
    }


    /** A crash after normal finalization preserves a run with item errors. */
    public function testCrashPreservesCompletedWithErrors(): void
    {
        $jobRepository = self::createStub(TaskJobRepository::class);
        $jobRepository->method('getById')->willReturn(Result::successWithObject(
            $this->job(status: 'completed_with_errors', cancelRequestedAt: null),
        ));
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->never())->method('markFinished');

        self::assertSame(1, $this->runWithCrashingWorker('boom', $jobRepository, $lifecycle));
    }

    // Helpers


    /**
 * Run the worker for job #1 with a TaskWorkerService whose runJob() throws,
 * driving run()'s catch to finalizeOrphanedJob path. Returns the process exit code.
 */
    private function runWithCrashingWorker(
        string $crashMessage,
        TaskJobRepository $jobRepository,
        TaskJobLifecycleRepository $lifecycle,
        ?StoppedRunEvent $stoppedRunEvent = null,
    ): int {
        $workerService = self::createStub(TaskWorkerService::class);
        $workerService->method('runJob')->willThrowException(new \RuntimeException($crashMessage));

        $db = self::createStub(MainDatabase::class);
        $db->method('getDatabasePath')->willReturn('/tmp/test.db');

        $runner = $this->createRunner(
            workerService             : $workerService,
            taskJobRepository         : $jobRepository,
            taskJobLifecycleRepository: $lifecycle,
            mainDatabase           : $db,
            stoppedRunEvent        : $stoppedRunEvent,
        );

        return $runner->run(['task-worker.php', '1']);
    }

    private function job(string $status, ?string $cancelRequestedAt): TaskJob
    {
        return new TaskJob(
            id               : 1,
            taskKey           : 'test',
            status           : $status,
            percent          : 50,
            targetPaths      : [],
            triggerSource    : 'web',
            latestLogLine    : null,
            errorMessage     : null,
            resultTotal      : 0,
            resultEvaluated  : 0,
            resultFailed     : 0,
            resultSkipped    : 0,
            resultChanged    : 0,
            options          : [],
            plan             : [],
            workerPid        : null,
            cancelRequestedAt: $cancelRequestedAt,
            canceledAt       : null,
            queuedAt         : '2026-01-01T00:00:00+00:00',
            startedAt        : null,
            finishedAt       : null,
            createdAt        : '2026-01-01T00:00:00+00:00',
            updatedAt        : '2026-01-01T00:00:00+00:00',
        );
    }

    /**
     * Captures the usage refusal so Infection receives no expected STDERR output.
     * @param list<string> $argv
     */
    private function rejectJobId(TaskWorkerRunner $runner, array $argv): int
    {
        $name = 'task-worker-test.stderr';
        if (!in_array($name, stream_get_filters(), true)) {
            self::assertTrue(stream_filter_register($name, CapturingStreamFilter::class));
        }
        $output = '';
        $filter = stream_filter_append(STDERR, $name, STREAM_FILTER_WRITE, static function (string $text) use (&$output): void {
            $output .= $text;
        });
        self::assertIsResource($filter);
        try {
            $exitCode = $runner->run($argv);
        } finally {
            stream_filter_remove($filter);
        }
        self::assertStringContainsString('Missing job ID', $output);
        return $exitCode;
    }

    private function createRunner(
        ?TaskWorkerService          $workerService = null,
        ?TaskJobRepository          $taskJobRepository = null,
        ?TaskJobLifecycleRepository $taskJobLifecycleRepository = null,
        ?MainDatabase            $mainDatabase = null,
        ?LoggerInterface            $logger = null,
        ?ResultHandler              $resultHandler = null,
        ?StoppedRunEvent            $stoppedRunEvent = null,
        ?RunOptions                 $runOptions = null,
    ): TaskWorkerRunner {
        return new TaskWorkerRunner(
            $workerService ?? self::createStub(TaskWorkerService::class),
            $taskJobRepository ?? self::createStub(TaskJobRepository::class),
            $taskJobLifecycleRepository ?? self::createStub(TaskJobLifecycleRepository::class),
            $mainDatabase ?? self::createStub(MainDatabase::class),
            $logger ?? self::createStub(LoggerInterface::class),
            $resultHandler ?? self::createStub(ResultHandler::class),
            self::createStub(\App\Core\Events\EventFlusher::class),
            \Tests\Support\Tasks\StoppedRunLogs::inDirectory(),
            $stoppedRunEvent ?? self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class),
            $runOptions ?? new RunOptions([]),
            new \App\Tasks\Execution\RunStopSignal(new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)), self::createStub(LoggerInterface::class)),
        );
    }
}
