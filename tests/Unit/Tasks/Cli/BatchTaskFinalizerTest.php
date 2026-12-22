<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Core\Logging\LoggerInterface;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class BatchTaskFinalizerTest extends TestCase
{
    public function testFinalizeReturnsSummaryCarryingEveryDisposition(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(1);
        $state->incrementTotalEvaluated(); // one evaluated no-op, no errors.

        // Result counts are persisted by TaskWorkerService from the returned
        // summary. The finalizer no longer holds a TaskJobRepository at all and
        // only aggregates, so the summary it returns is the single count source.
        $finalizer = new BatchTaskFinalizer(
            $state,
            self::createStub(LoggerInterface::class),
            new \App\Core\Logging\TaskLogCapture(),
            self::createStub(TaskLogRepository::class),
            new \App\Tasks\Execution\RunWait(),
        );

        $result = $finalizer->finalize(42, TaskKeys::of(RemoveNonEnglishSubtitles::class));

        $this->assertTrue($result->isSuccess());
        $summary = $result->getValue();
        $this->assertInstanceOf(TaskRunSummary::class, $summary);
        // The evaluated resolution survives into the summary, not dropped.
        $this->assertSame(1, $summary->total);
        $this->assertSame(1, $summary->evaluated);
        $this->assertSame('completed', $summary->terminalStatus());
    }

    /** The failed files the run's Process Files step reads are the run's own failures so far. */
    public function testTheFailedCountIsTheRunsFailuresSoFar(): void
    {
        $state = new ProcessState();
        $finalizer = new BatchTaskFinalizer($state, self::createStub(LoggerInterface::class), new \App\Core\Logging\TaskLogCapture(), self::createStub(TaskLogRepository::class), new \App\Tasks\Execution\RunWait());
        $state->incrementTotalFailed();
        $state->incrementTotalFailed(forConnection: true);

        $this->assertSame(2, $finalizer->failedCount());
    }

    /** A run its time limit stopped did not reach every file, and one the limit never stopped did. */
    public function testARunStoppedAtItsTimeLimitIsOneThatDidNotReachEveryFile(): void
    {
        $state = new ProcessState();
        $finalizer = new BatchTaskFinalizer($state, self::createStub(LoggerInterface::class), new \App\Core\Logging\TaskLogCapture(), self::createStub(TaskLogRepository::class), new \App\Tasks\Execution\RunWait());
        $this->assertFalse($finalizer->stoppedAtTheRunTimeLimit());

        $state->markRunTimeLimitReached(1, false);

        $this->assertTrue($finalizer->stoppedAtTheRunTimeLimit());
    }

    /**
 * The job-level log is written on the way out, once, with what the capture
 * buffer holds. Drop the call and a batch run's job log is simply empty - the
 * per-file logs still exist, so the task looks fine and the run's own
 * narrative is gone.
 */
    public function testTheBufferedJobLogIsWrittenOnceAgainstTheJobId(): void
    {
        $capture = new \App\Core\Logging\TaskLogCapture();
        $capture->appendJobLogLine('[INFO] started');
        $capture->appendJobLogLine('[INFO] finished');

        $repo = $this->createMock(TaskLogRepository::class);
        $repo->expects($this->once())
            ->method('writeJobLog')
            ->with(42, "[INFO] started\n[INFO] finished");

        $finalizer = new BatchTaskFinalizer(new ProcessState(), self::createStub(LoggerInterface::class), $capture, $repo, new \App\Tasks\Execution\RunWait());

        $this->assertTrue($finalizer->finalize(42, TaskKeys::of(RemoveNonEnglishSubtitles::class))->isSuccess());
    }

    /** A run that waited and looks again adds this look's log after the earlier ones. */
    public function testARunThatLooksAgainAddsToItsLog(): void
    {
        $capture = new \App\Core\Logging\TaskLogCapture();
        $capture->appendJobLogLine('[INFO] looked again');
        $repo = $this->createMock(TaskLogRepository::class);
        $repo->expects($this->never())->method('writeJobLog');
        $repo->expects($this->once())->method('appendJobLog')->with(42, '[INFO] looked again');
        $runWait = new \App\Tasks\Execution\RunWait();
        $runWait->beginRun(resumed: true);

        $finalizer = new BatchTaskFinalizer(new ProcessState(), self::createStub(LoggerInterface::class), $capture, $repo, $runWait);

        $this->assertTrue($finalizer->finalize(42, TaskKeys::of(RemoveNonEnglishSubtitles::class))->isSuccess());
    }

    /**
 * ...and an empty buffer writes NOTHING rather than an empty row. An empty
 * job_logs row reads as "the run produced no output", which is not the same
 * as "this run had no job-level buffer".
 */
    public function testAnEmptyBufferWritesNoJobLogRow(): void
    {
        $repo = $this->createMock(TaskLogRepository::class);
        $repo->expects($this->never())->method('writeJobLog');

        $finalizer = new BatchTaskFinalizer(
            new ProcessState(),
            self::createStub(LoggerInterface::class),
            new \App\Core\Logging\TaskLogCapture(),
            $repo,
            new \App\Tasks\Execution\RunWait(),
        );

        $this->assertTrue($finalizer->finalize(42, TaskKeys::of(RemoveNonEnglishSubtitles::class))->isSuccess());
    }

    public function testFinalizationCarriesTheRunRepetitionPolicyIntoItsSentence(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(1);
        $state->incrementTotalSkipped();
        $state->incrementTotalDeferred();
        $finalizer = new BatchTaskFinalizer($state, self::createStub(LoggerInterface::class), new \App\Core\Logging\TaskLogCapture(), self::createStub(TaskLogRepository::class), new \App\Tasks\Execution\RunWait());
        foreach ([false, true] as $repeats) {
            $summary = $finalizer->finalize(42, TaskKeys::of(RemoveNonEnglishSubtitles::class), $repeats)->getValue();
            self::assertInstanceOf(TaskRunSummary::class, $summary);
            self::assertSame($repeats, $summary->repeatsAutomatically);
            self::assertStringEndsWith($repeats ? 'The next scheduled run retries it.' : 'Retry it from the task list once it is free.', $summary->terminalMessage());
        }
    }

}
