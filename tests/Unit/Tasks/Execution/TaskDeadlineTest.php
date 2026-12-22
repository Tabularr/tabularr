<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\FileStop;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TimeLimit;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** Pins elapsed-time budgets and reset behavior across reused worker runs. */
final class TaskDeadlineTest extends TestCase
{
    use \Tests\Support\Tasks\ProvidesStoppableDeadline;

    /**
     * A run of 100,000 files asks between every two of them, so the job's row is read at most
     * once in a second, and a Stop that was read once stays for the rest of the run.
     */
    public function testAStopRequestIsReadFromTheJobAtMostOnceASecondAndStaysOnceRead(): void
    {
        $clock = new SettableMonotonicClock();
        $stored = false;
        $reads = 0;
        $deadline = $this->deadlineOfAJob($clock, static function () use (&$stored): bool {
            return $stored;
        }, $reads);

        self::assertFalse($deadline->stopAsked());
        $stored = true;
        self::assertFalse($deadline->stopAsked());
        self::assertSame(1, $reads);

        $clock->advance(1.0);
        self::assertTrue($deadline->stopAsked());
        $stored = false;
        self::assertTrue($deadline->stopAsked());
        self::assertSame(2, $reads);

        $deadline->releaseJob();
        self::assertFalse($deadline->stopAsked());
    }

    /**
     * A run a person started in a console reads its Stop request as a worker's run does, and
     * stores no deadline on its job, because nothing ends a console run at a deadline it stored.
     */
    public function testAConsoleRunReadsItsStopRequestAndStoresNoDeadline(): void
    {
        $repository = $this->createMock(TaskJobLifecycleRepository::class);
        $repository->expects(self::never())->method('updateDeadline');
        $repository->method('isCancelRequested')->willReturn(Result::successWithBool(true));
        $deadline = new TaskDeadline(new SettableMonotonicClock());

        $deadline->readsStopOf(7, $repository, new ResultHandler(self::createStub(LoggerInterface::class)));
        $deadline->beginBatchRun(60, 10);
        $deadline->beginFile();

        self::assertTrue($deadline->stopAsked());
        $deadline->releaseJob();
        self::assertFalse($deadline->stopAsked());
    }

    public function testARunWithoutAJobIsNeverAskedToStop(): void
    {
        self::assertFalse((new TaskDeadline(new SettableMonotonicClock()))->stopAsked());
    }

    /** A row that cannot be read says nothing, and a run is never stopped by a database that is busy. */
    public function testAStopRequestThatCannotBeReadIsNoStop(): void
    {
        $repository = self::createStub(TaskJobLifecycleRepository::class);
        $repository->method('updateDeadline')->willReturn(Result::successWithInt(1));
        $repository->method('isCancelRequested')->willReturn(Result::databaseFailure('The database is busy.'));
        $deadline = new TaskDeadline(new SettableMonotonicClock());
        $deadline->bindJob(7, $repository, new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertFalse($deadline->stopAsked());
    }

    public function testFractionalTimePreservesTheOriginalRunDeadlineAfterABatch(): void
    {
        $clock = new SettableMonotonicClock();
        $writes = [];
        $deadline = $this->recordingDeadline($clock, $writes);
        $deadline->beginBatchRun(1000, 5);
        $deadline->beginFile();
        $clock->advance(0.75);
        $deadline->endBatch(2);
        self::assertCount(3, $writes);
        self::assertSame($writes[0], $writes[2]);
        self::assertSame(1000 - 5 - SettingsRegistry::TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS, $writes[0] - $writes[1]);
    }

    public function testFailedPublicationRetriesAndRebindingClearsThePreviousJob(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $writes = [];
        $repository = self::createStub(TaskJobLifecycleRepository::class);
        $repository->method('updateDeadline')->willReturnCallback(static function (int $id, ?int $at) use (&$writes): Result {
            $writes[] = [$id, $at];
            return count($writes) <= 2 ? Result::databaseFailure('Busy publication.') : Result::successWithInt(1);
        });
        $handler = new ResultHandler(self::createStub(LoggerInterface::class));
        $deadline->bindJob(7, $repository, $handler);
        $deadline->beginBatchRun(1000, 5);
        $deadline->beginFile();
        self::assertCount(2, $writes);
        $deadline->beginFile();
        self::assertCount(3, $writes);
        self::assertSame($writes[1], $writes[2]);
        $deadline->bindJob(8, $repository, $handler);
        self::assertSame([7, null], $writes[3]);
        self::assertNull($deadline->secondsLeft());
        self::assertSame(0, $deadline->runLimitSeconds());
        $deadline->beginSystemRun(10);
        self::assertSame(8, $writes[4][0]);
        $deadline->releaseJob();
        self::assertSame([8, null], $writes[5]);
        $deadline->beginSystemRun(10);
        self::assertCount(6, $writes);
    }

    public function testNegativeBudgetsAreUnlimited(): void
    {
        $deadline = new TaskDeadline(new SettableMonotonicClock());
        $deadline->beginBatchRun(-2, -3);
        $deadline->beginFile();
        self::assertSame([0, 0, null], [$deadline->runLimitSeconds(), $deadline->fileLimitSeconds(), $deadline->secondsLeft()]);
    }

    public function testNoRunOrUnlimitedRunHasNoDeadline(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        self::assertNull($deadline->secondsLeft());
        $deadline->beginBatchRun(0, 0);
        $deadline->beginFile();
        $clock->advance(100000);
        self::assertNull($deadline->secondsLeft());
        self::assertNull($deadline->reachedLimit());
        self::assertFalse($deadline->runLimitReached());
        self::assertFalse($deadline->fileLimitReached());
    }

    /** @return iterable<string, array{int, int, float, TimeLimit}> */
    public static function budgets(): iterable
    {
        yield 'file alone' => [0, 5, 5.0, TimeLimit::PerFile];
        yield 'run alone' => [5, 0, 3.0, TimeLimit::PerRun];
        yield 'file earlier' => [10, 5, 5.0, TimeLimit::PerFile];
        yield 'run earlier' => [5, 10, 3.0, TimeLimit::PerRun];
        yield 'tie' => [7, 5, 5.0, TimeLimit::PerRun];
    }

    #[DataProvider('budgets')]
    public function testEarlierBudgetWinsEvenWhenBothHavePassed(int $run, int $file, float $left, TimeLimit $limit): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun($run, $file);
        $clock->advance(2);
        self::assertNull($deadline->secondsLeft());
        $deadline->beginFile();
        self::assertSame($left, $deadline->secondsLeft());
        self::assertSame($run, $deadline->runLimitSeconds());
        self::assertSame($file, $deadline->fileLimitSeconds());
        $clock->advance($left - 0.25);
        self::assertSame(0.25, $deadline->secondsLeft());
        self::assertNull($deadline->reachedLimit());
        $clock->advance(20);
        self::assertSame(0.0, $deadline->secondsLeft());
        self::assertSame($limit, $deadline->reachedLimit());
        $deadline->endFile();
        self::assertNull($deadline->secondsLeft());
        self::assertFalse($deadline->fileLimitReached());
    }

    /**
     * Records every stored deadline as seconds from the run start, null when cleared.
     *
     * @param list<int|null> $writes
     */
    private function recordingDeadline(SettableMonotonicClock $clock, array &$writes): TaskDeadline
    {
        $repository = self::createStub(TaskJobLifecycleRepository::class);
        $deadline = new TaskDeadline($clock);
        $start = (int) $clock->now();
        $repository->method('updateDeadline')->willReturnCallback(
            static function (int $id, ?int $at) use (&$writes, $start): Result {
                $writes[] = $at === null ? null : $at - $start;
                return Result::successWithInt(1);
            },
        );
        $deadline->bindJob(1, $repository, new ResultHandler(self::createStub(LoggerInterface::class)));
        return $deadline;
    }

    public function testFilesStartingWithinTheHeadroomReuseTheStoredDeadline(): void
    {
        $clock = new SettableMonotonicClock();
        $writes = [];
        $deadline = $this->recordingDeadline($clock, $writes);
        $headroom = SettingsRegistry::TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS;
        $deadline->beginBatchRun(0, 60);
        for ($file = 0; $file < 50; $file++) {
            $deadline->beginFile();
            $clock->advance(1);
            $deadline->endFile();
        }
        self::assertCount(1, $writes, 'fifty one-second files inside the headroom store one deadline');
        self::assertEqualsWithDelta(60 + $headroom, $writes[0], 1);

        $clock->advance($headroom);
        $deadline->beginFile();
        self::assertCount(2, $writes, 'a file past the headroom stores a fresh deadline');
        self::assertGreaterThanOrEqual(50 + $headroom + 60, $writes[1], 'never earlier than the true deadline');
    }

    public function testAStoredFileDeadlineIsWithdrawnWhenItNearsAndAfterASeveralFileBatch(): void
    {
        $clock = new SettableMonotonicClock();
        $writes = [];
        $deadline = $this->recordingDeadline($clock, $writes);
        $deadline->beginBatchRun(0, 60);
        $deadline->beginFile();
        $clock->advance(70);
        $deadline->endFile();
        self::assertSame(null, end($writes), 'a file deadline inside the headroom is withdrawn at file end');

        $deadline->beginFile();
        $deadline->endFile();
        $deadline->endBatch(1);
        self::assertNotNull(end($writes), 'a batch of one keeps the stored deadline');
        $deadline->endBatch(2);
        self::assertSame(null, end($writes), 'a batch of several withdraws it');
    }

    public function testAnEarlierRunDeadlineIsStoredWithoutHeadroom(): void
    {
        $clock = new SettableMonotonicClock();
        $writes = [];
        $deadline = $this->recordingDeadline($clock, $writes);
        $deadline->beginBatchRun(100, 3600);
        $deadline->beginFile();
        $deadline->endFile();
        $deadline->endBatch(2);
        self::assertCount(1, $writes);
        self::assertEqualsWithDelta(100, $writes[0], 1);
    }

    public function testTheRunLimitIsAppliedOnlyWhenMarkedAndResetsPerRun(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(5);
        self::assertNull($deadline->runLimitFailure());
        $clock->advance(5);
        self::assertSame('Stopped after 5 seconds, the time limit per run.', $deadline->runLimitFailure()?->getMessage());
        self::assertFalse($deadline->runLimitApplied(), 'a passed clock alone applies nothing');
        $deadline->markRunLimitApplied();
        self::assertTrue($deadline->runLimitApplied());
        $deadline->beginBatchRun(5, 0);
        self::assertFalse($deadline->runLimitApplied());
    }

    public function testFileClockResetsAndSystemClockAppliesBetweenFiles(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(100, 5);
        $deadline->beginFile();
        $clock->advance(5);
        self::assertTrue($deadline->fileLimitReached());
        $deadline->endFile();
        $deadline->beginFile();
        self::assertSame(5.0, $deadline->secondsLeft());
        $deadline->beginSystemRun(10);
        self::assertSame(10.0, $deadline->secondsLeft());
        $clock->advance(10);
        self::assertSame(TimeLimit::PerRun, $deadline->reachedLimit());
        $deadline->endRun();
        self::assertNull($deadline->secondsLeft());
        self::assertNull($deadline->reachedLimit());
        self::assertSame(0, $deadline->fileLimitSeconds());
        self::assertSame(0, $deadline->runLimitSeconds());
    }

    /** A command and a read are told which limit ends them, with the run winning a tie. */
    public function testItNamesWhatStopsTheWork(): void
    {
        foreach ([[5, 9, RunStop::TimeLimit], [9, 5, FileStop::TimeLimit], [5, 5, RunStop::TimeLimit], [0, 5, FileStop::TimeLimit], [5, 0, RunStop::TimeLimit], [0, 0, null]] as [$run, $file, $stop]) {
            $clock = new SettableMonotonicClock();
            $deadline = new TaskDeadline($clock);
            $deadline->beginBatchRun($run, $file);
            self::assertNull($deadline->nextStop(), 'no limit applies between two files');
            $deadline->beginFile();
            self::assertSame($stop, $deadline->nextStop());
            self::assertNull($deadline->stopNow());
            $clock->advance(5);
            self::assertSame($stop, $deadline->stopNow());
        }
    }

    /**
     * A task that goes on from its place ends a run its time limit stopped as Canceled, with a line
     * that says what it did and that the next run goes on, and only once the limit has passed.
     */
    public function testARunLimitStopIsCanceledWithALineThatSaysWhatTheRunDid(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(1800);
        self::assertNull($deadline->runLimitStop('Save Posters', 'it saved 12 posters'));

        $clock->advance(1800);
        $stop = $deadline->runLimitStop('Save Posters', 'it saved 12 posters', 'The rest wait.');

        self::assertNotNull($stop);
        self::assertTrue($stop->isSuccess());
        $outcome = $stop->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(JobLifecycle::Canceled->value, $outcome->terminalStatus());
        self::assertSame(NameMark::fromStars('*Save Posters* stopped at its time limit of 30 minutes after it saved 12 posters, and the next run goes on from there. The rest wait.'), $outcome->terminalMessage());
        self::assertSame(
            NameMark::fromStars('*Record Trash Moves* stopped at its time limit of 2 seconds, and the next run goes on from there.'),
            TaskDeadline::runLimitLine('Record Trash Moves', 2),
        );
    }
}
