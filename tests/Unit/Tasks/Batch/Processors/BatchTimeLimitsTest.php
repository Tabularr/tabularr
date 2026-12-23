<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Exceptions\FileNotFoundException;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\FileStop;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskPacing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** Exercises the real file loop with controlled elapsed time in every batch shape. */
final class BatchTimeLimitsTest extends TestCase
{
    use \Tests\Support\Tasks\ProvidesStoppableDeadline;

    /**
     * Stop is a row on the job, and the worker that holds a file is not always ended with it, so
     * the loop asks between two files. The file in work is finished, and the files after it get
     * no outcome, which the worker then records as not reached before the run was canceled.
     */
    public function testAStopAskedDuringAFileLeavesTheLaterFilesOfTheBatchUnprocessed(): void
    {
        $clock = new SettableMonotonicClock();
        $stored = false;
        $deadline = $this->deadlineOfAJob($clock, static function () use (&$stored): bool {
            return $stored;
        });
        $calls = 0;
        $task = $this->task(static function () use ($clock, &$stored, &$calls): Result {
            $calls++;
            $stored = true;
            $clock->advance(2);

            return Result::successWithObject(ProcessOutcome::evaluated());
        });
        $files = [new TaskRunFile('/one.mkv'), new TaskRunFile('/two.mkv'), new TaskRunFile('/three.mkv')];
        $batch = new BatchContext($files);
        $batch->setDeadline($deadline);

        $task->processBatch($batch);

        self::assertSame(1, $calls);
        self::assertTrue($batch->getOutcome($files[0])?->isEvaluated());
        self::assertNull($batch->getOutcome($files[1]));
        self::assertNull($batch->getOutcome($files[2]));
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        foreach (['single', 'season', 'all'] as $mode) {
            yield $mode => [$mode];
        }
    }

    /** @param \Closure(TaskRunFile): Result<ProcessOutcome> $work */
    private function task(\Closure $work, int $delay = 0, ?ResultHandler $handler = null): DeadlineFixtureTask
    {
        $options = self::createStub(RunOptions::class);
        $options->method('getDelaySeconds')->willReturn($delay);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($options);
        $task = new DeadlineFixtureTask($config, self::createStub(LoggerInterface::class), $handler ?? self::createStub(ResultHandler::class));
        $task->work = $work;
        return $task;
    }

    #[DataProvider('modes')]
    public function testFileLimitFailsOnlyTheStoppedFileAndTheNextFileRuns(string $mode): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(0, 5);
        $calls = 0;
        $task = $this->task(static function () use ($clock, &$calls): Result {
            $calls++;
            if ($calls === 1) {
                $clock->advance(5);
                return Result::commandFailure('child stopped')->withFailureReason(FileStop::TimeLimit);
            }
            return Result::successWithObject(ProcessOutcome::evaluated());
        });
        $files = [new TaskRunFile('/one.mkv'), new TaskRunFile('/two.mkv')];
        $batch = new BatchContext($files);
        $batch->setDeadline($deadline);
        $task->processBatch($batch);
        self::assertSame(2, $calls);
        self::assertTrue($batch->getOutcome($files[0])?->isFailed());
        self::assertSame('Stopped after 5 seconds, the time limit per file.', $batch->getOutcome($files[0])->report?->summary);
        self::assertTrue($batch->getOutcome($files[1])?->isEvaluated());
        self::assertNull($deadline->secondsLeft());
    }

    public function testACompletedFileKeepsItsOutcomePastTheDeadline(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(0, 5);
        $task = $this->task(static function () use ($clock): Result {
            $clock->advance(5.1);
            return Result::successWithObject(ProcessOutcome::evaluated());
        });
        $file = new TaskRunFile('/one.mkv');
        $batch = new BatchContext([$file]);
        $batch->setDeadline($deadline);
        $task->processBatch($batch);
        self::assertTrue($batch->getOutcome($file)?->isEvaluated());
        self::assertNull($batch->getOutcome($file)->report);
    }

    #[DataProvider('modes')]
    public function testRunLimitStopsTheCurrentFileAndSkipsLaterBatches(string $mode): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(5, 100);
        $calls = 0;
        $task = $this->task(static function () use ($clock, &$calls): Result {
            $calls++;
            $clock->advance(5);
            return Result::commandFailure('child stopped')->withFailureReason(RunStop::TimeLimit);
        });
        $files = [new TaskRunFile('/one.mkv'), new TaskRunFile('/two.mkv'), new TaskRunFile('/three.mkv')];
        foreach ([array_slice($files, 0, 2), array_slice($files, 2)] as $items) {
            $batch = new BatchContext($items);
            $batch->setDeadline($deadline);
            $task->processBatch($batch);
            foreach ($items as $file) {
                $outcome = $batch->getOutcome($file);
                self::assertNotNull($outcome);
                if ($file === $files[0]) {
                    self::assertTrue($outcome->isSkipped(), 'A file the run limit stopped is left for the next run, as a file it did not reach.');
                    self::assertSame(FileReport::REASON_RUN_TIME_LIMIT_STOPPED, $outcome->report?->summary);
                    self::assertSame('Stopped at the time limit per run', $outcome->report->summary);
                } else {
                    self::assertTrue($outcome->isSkipped());
                    self::assertSame(FileReport::REASON_RUN_TIME_LIMIT, $outcome->report?->summary);
                }
            }
        }
        self::assertSame(1, $calls);
        self::assertTrue($deadline->runLimitApplied(), 'The run is one the limit stopped.');
        $state = new ProcessState();
        $state->setTotalItems(3);
        foreach ($files as $ignored) {
            $state->incrementTotalSkipped();
            $state->incrementTotalSkippedRunTimeLimit();
        }
        $state->markRunTimeLimitReached(5, false);
        $summary = TaskRunSummary::fromProcessState($state);
        self::assertSame($summary->total, $summary->evaluated + $summary->failed + $summary->skipped);
        self::assertSame(3, $summary->notReached);
        self::assertSame(JobLifecycle::Failed, $summary->terminalLifecycle());
        self::assertSame('Stopped after 5 seconds, the time limit per run, before any file was modified.', $summary->terminalMessage());
        $state->reset();
        self::assertSame(0, $state->getRunTimeLimitReachedSeconds());
        self::assertSame(0, $state->getTotalSkippedRunTimeLimit());
    }

    /**
     * The failure itself says what stopped the work, and the clock decides nothing. A file the run
     * limit or a Stop ended is logged at Info, because an Error makes an Events page row for a stop
     * the limit or a person asked for. Every other failure keeps its level, its failed result, and its
     * own cause, even when a limit passed before it.
     *
     * @return iterable<string, array{?WorkStop, LogLevel, ?string}>
     */
    public static function endings(): iterable
    {
        yield 'the run limit stopped the work' => [RunStop::TimeLimit, LogLevel::Info, 'Stopped at the time limit per run'];
        yield 'a Stop ended the work' => [RunStop::Stop, LogLevel::Info, null];
        yield 'the file limit stopped the work' => [FileStop::TimeLimit, LogLevel::Error, 'Stopped after 5 seconds, the time limit per file.'];
        yield 'the file failed for its own cause' => [null, LogLevel::Error, 'The new file is not what was expected'];
    }

    #[DataProvider('endings')]
    public function testAFileReadsWhatEndedItsWorkWhateverTheClockSays(?WorkStop $stop, LogLevel $level, ?string $summary): void
    {
        foreach (['no limit passed' => [100, 100], 'the run limit passed' => [5, 100], 'the file limit passed' => [100, 5]] as $name => [$runLimit, $fileLimit]) {
            if ($stop === FileStop::TimeLimit && $fileLimit !== 5) {
                continue;
            }
            $clock = new SettableMonotonicClock();
            $deadline = new TaskDeadline($clock);
            $deadline->beginBatchRun($runLimit, $fileLimit);
            $levels = [];
            $handler = self::createStub(ResultHandler::class);
            $handler->method('log')->willReturnCallback(static function (Result $result) use (&$levels): void {
                $levels[] = $result->getLogLevel();
            });
            $task = $this->task(static function () use ($clock, $stop): Result {
                $clock->advance(5);

                return Result::commandFailure('The new file is not what was expected')
                    ->withCause(WorkStops::mark(Result::commandFailure('the cause'), $stop));
            }, handler: $handler);
            $file = new TaskRunFile('/one.mkv');
            $batch = new BatchContext([$file]);
            $batch->setDeadline($deadline);

            $task->processBatch($batch);

            $outcome = $batch->getOutcome($file);
            self::assertSame([$level], $levels, $name);
            self::assertSame($stop === RunStop::Stop, $batch->isNotReached($file), $name . ': the sweep names a file a Stop ended as canceled while the run worked on it');
            self::assertSame($summary, $outcome?->report?->summary, $name);
            self::assertSame($level === LogLevel::Error, $outcome?->isFailed() ?? false, $name);
            self::assertSame($stop === RunStop::TimeLimit, $deadline->runLimitApplied(), $name);
        }
    }

    /** An exception is never a stop, so its file fails with the exception's own message. */
    public function testAnExceptionAfterALimitKeepsItsCause(): void
    {
        foreach ([[5, 100], [100, 5]] as [$runLimit, $fileLimit]) {
            $clock = new SettableMonotonicClock();
            $deadline = new TaskDeadline($clock);
            $deadline->beginBatchRun($runLimit, $fileLimit);
            $task = $this->task(static function () use ($clock): Result {
                $clock->advance(5);
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a library that throws)
                throw new FileNotFoundException('File does not exist.');
            });
            $file = new TaskRunFile('/one.mkv');
            $batch = new BatchContext([$file]);
            $batch->setDeadline($deadline);

            $task->processBatch($batch);

            self::assertTrue($batch->getOutcome($file)?->isFailed());
            self::assertSame('File does not exist.', $batch->getOutcome($file)->report?->summary);
            self::assertFalse($deadline->runLimitApplied());
        }
    }

    /** A file an earlier step replaced on disk keeps an outcome, so the new file is still recorded. */
    public function testAStopAfterAStepReplacedTheFileKeepsAnOutcome(): void
    {
        $file = new TaskRunFile('/one.avi');
        $task = $this->task(static function (TaskRunFile $file): Result {
            self::assertTrue($file->recordReplacement(new FileReplacement('/one.avi', '/one.mkv', '/trash/one.avi', true))->isSuccess());

            return Result::commandFailure('stopped', LogLevel::Info)->withFailureReason(RunStop::Stop);
        });
        $batch = new BatchContext([$file]);
        $batch->setDeadline(new TaskDeadline(new SettableMonotonicClock()));

        $task->processBatch($batch);

        self::assertFalse($batch->isNotReached($file));
        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertFalse($batch->getOutcome($file)->writeRunHistory, 'The next run takes the file again.');
        self::assertSame('Changed, but not finished before the run was canceled', $batch->getOutcome($file)->report?->summary);
    }

    /** A file whose earlier step changed it is a modified one when the run limit ends a later step. */
    public function testAFileChangedBeforeTheRunLimitCountsAsModifiedAndSaysSo(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(5, 0);
        $files = [new TaskRunFile('/one.avi'), new TaskRunFile('/two.avi')];
        $task = $this->task(static function (TaskRunFile $file) use ($clock): Result {
            self::assertTrue($file->recordReplacement(new FileReplacement('/one.avi', '/one.mkv', '/trash/one.avi', true))->isSuccess());
            $clock->advance(5);

            return Result::commandFailure('stopped')->withFailureReason(RunStop::TimeLimit);
        });
        $batch = new BatchContext($files);
        $batch->setDeadline($deadline);

        $task->processBatch($batch);

        $outcome = $batch->getOutcome($files[0]);
        self::assertTrue($outcome?->changed);
        self::assertFalse($outcome->writeRunHistory, 'The next run takes the file again.');
        self::assertSame('Changed, but not finished before the time limit per run', $outcome->report?->summary);
        self::assertSame(FileReport::REASON_RUN_TIME_LIMIT, $batch->getOutcome($files[1])?->report?->summary);
        self::assertTrue($deadline->runLimitApplied());
        $state = new ProcessState();
        $state->setTotalItems(2);
        $state->incrementTotalEvaluated();
        $state->incrementTotalChanged();
        $state->incrementTotalSkipped();
        $state->incrementTotalSkippedRunTimeLimit();
        $state->markRunTimeLimitReached(5, false);
        self::assertSame('Stopped after 5 seconds, the time limit per run, after 1 of 2 files was modified.', TaskRunSummary::fromProcessState($state)->terminalMessage());

        $last = new ProcessState();
        $last->setTotalItems(1);
        $last->incrementTotalEvaluated();
        $last->incrementTotalChanged();
        $last->markRunTimeLimitReached(5, false);
        self::assertSame(JobLifecycle::Failed, TaskRunSummary::fromProcessState($last)->terminalLifecycle(), 'The run did not finish its last file.');
    }

    public function testSkippedFilesDoNotAddDelays(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(0, 5);
        $sleeps = [];
        $pacing = new TaskPacing(new ProcessState(), $deadline, static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $task = $this->task(static fn(): Result => Result::successWithObject(ProcessOutcome::evaluated()), 3);
        $task->skipPaths = ['/before.mkv', '/middle.mkv', '/after.mkv'];
        $batch = new BatchContext(array_map(static fn(string $path): TaskRunFile => new TaskRunFile($path), ['/before.mkv', '/one.mkv', '/middle.mkv', '/two.mkv', '/after.mkv']));
        $batch->setDeadline($deadline);
        $batch->setPacing($pacing);
        $task->processBatch($batch);
        self::assertSame([3.0], $sleeps);
    }

    public function testDelayCrossesBatchBoundariesAndCannotUseTheFileBudget(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(10, 1);
        $state = new ProcessState();
        $sleeps = [];
        $pacing = new TaskPacing($state, $deadline, static function (float $seconds) use ($clock, &$sleeps): void {
            $sleeps[] = $seconds;
            $clock->advance($seconds);
        });
        $task = $this->task(static fn(): Result => Result::successWithObject(ProcessOutcome::evaluated()), 3);
        foreach ([new TaskRunFile('/one.mkv'), new TaskRunFile('/two.mkv')] as $file) {
            $batch = new BatchContext([$file]);
            $batch->setDeadline($deadline);
            $batch->setPacing($pacing);
            $task->processBatch($batch);
            self::assertTrue($batch->getOutcome($file)?->isEvaluated());
        }
        self::assertSame([3.0], $sleeps);
        $clock->advance(6);
        $pacing->beforeItem(3);
        self::assertSame([3.0, 1.0], $sleeps);
        self::assertTrue($deadline->runLimitReached());
        $state->reset();
        self::assertFalse($state->hasStartedItem());
    }
}

/** Supplies controlled work to the real batch lifecycle. */
#[Task(key: 'deadline-fixture', label: 'Deadline fixture', writesFiles: false, mutatesFiles: false)]
final class DeadlineFixtureTask extends AbstractBatchProcessor
{
    /** @var \Closure(TaskRunFile): Result<ProcessOutcome> */
    public \Closure $work;
    /** @var list<string> */
    public array $skipPaths = [];

    protected function shouldProcessItem(TaskRunFile $taskRunFile, BatchContext $batch): bool
    {
        return !in_array($taskRunFile->getRealPath(), $this->skipPaths, true);
    }


    /** @return Result<ProcessOutcome> */
    public function processItem(TaskRunFile $file): Result
    {
        return ($this->work)($file);
    }
}
