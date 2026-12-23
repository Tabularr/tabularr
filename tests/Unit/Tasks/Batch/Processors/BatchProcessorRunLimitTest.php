<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\RuntimeProcessContext;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchFileDiscoverer;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Batch\Processors\BatchItemProcessorFactory;
use App\Tasks\Batch\Processors\BatchProcessor;
use App\Tasks\Batch\Processors\BatchRunReporter;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\GroupCompletionTrackerFactory;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\TaskDeadline;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\ProvidesBatchLogPresenter;

/**
 * A run fails at its limit only when the limit stopped or skipped a file, and before its first
 * file when the list of its files could not be saved.
 */
final class BatchProcessorRunLimitTest extends TestCase
{
    use ProvidesBatchLogPresenter;
    use \Tests\Support\Tasks\ProvidesStoppableDeadline;

    /** A move of six files that takes four seconds has six batches of one, so Stop is asked between batches too. */
    public function testAStopAskedDuringABatchStartsNoLaterBatch(): void
    {
        $clock = new SettableMonotonicClock();
        $stored = false;
        $deadline = $this->deadlineOfAJob($clock, static function () use (&$stored): bool {
            return $stored;
        });
        $batches = 0;
        $processor = $this->makeProcessor($clock, new ProcessState(), static function () use ($clock, &$stored, &$batches): void {
            $batches++;
            $stored = true;
            $clock->advance(2);
        }, $deadline, ['/a', '/b', '/c']);

        $processor->run(7);

        self::assertSame(1, $batches);
    }

    public function testAClockThatPassesAfterTheLastFileLeavesTheRunCompleted(): void
    {
        $clock = new SettableMonotonicClock();
        $state = new ProcessState();
        $processor = $this->makeProcessor($clock, $state, static function () use ($clock): void {
            $clock->advance(10);
        });

        $processor->run(1);

        self::assertSame(0, $state->getRunTimeLimitReachedSeconds());
        self::assertNotSame(JobLifecycle::Failed, TaskRunSummary::fromProcessState($state)->terminalLifecycle());
    }

    public function testALimitThatStoppedAFileFailsTheRun(): void
    {
        $clock = new SettableMonotonicClock();
        $state = new ProcessState();
        $deadline = new TaskDeadline($clock);
        $processor = $this->makeProcessor($clock, $state, static function () use ($clock, $deadline): void {
            $clock->advance(10);
            $deadline->markRunLimitApplied();
        }, $deadline);

        $processor->run(1);

        self::assertSame(5, $state->getRunTimeLimitReachedSeconds());
        self::assertSame(JobLifecycle::Failed, TaskRunSummary::fromProcessState($state)->terminalLifecycle());
    }

    /** A dry run changes nothing, so its line says what it found. */
    public function testADryRunTheLimitStoppedSaysWhatItFound(): void
    {
        foreach ([[true, 'before it found any file that would be modified.'], [false, 'before any file was modified.']] as [$dryRun, $ending]) {
            $clock = new SettableMonotonicClock();
            $state = new ProcessState();
            $deadline = new TaskDeadline($clock);
            $processor = $this->makeProcessor($clock, $state, static function () use ($clock, $deadline): void {
                $clock->advance(10);
                $deadline->markRunLimitApplied();
            }, $deadline, dryRun: $dryRun);

            $processor->run(1);

            self::assertStringEndsWith($ending, TaskRunSummary::fromProcessState($state)->terminalMessage());
        }
    }

    /**
     * A run whose list of files could not be saved works on no file, because it would change files
     * with no record of what it changed, and it fails with the reason as its sentence.
     */
    public function testARunWhoseListCannotBeSavedWorksOnNoFileAndFails(): void
    {
        $clock = new SettableMonotonicClock();
        $state = new ProcessState();
        $batches = 0;
        $listener = self::createStub(BatchProgressListener::class);
        $listener->method('listNotWritten')->willReturn(\App\Core\Models\ReaderMessage::DATABASE_DISK_FULL);
        $processor = $this->makeProcessor($clock, $state, static function () use (&$batches): void {
            $batches++;
        }, paths: ['/a', '/b'], listener: $listener);

        $processor->run(7);

        $summary = TaskRunSummary::fromProcessState($state);
        self::assertSame(0, $batches);
        self::assertSame(JobLifecycle::Failed, $summary->terminalLifecycle());
        self::assertSame(
            "Stopped before working on any file, because the list of the run's files could not be saved. The disk that holds the database is full. Free some space there and try again.",
            $summary->terminalMessage(),
        );
    }

    /**
     * @param \Closure(): void $work
     * @param list<string> $paths One batch is made of each.
     */
    private function makeProcessor(SettableMonotonicClock $clock, ProcessState $state, \Closure $work, ?TaskDeadline $deadline = null, array $paths = ['/a'], ?BatchProgressListener $listener = null, bool $dryRun = false): BatchProcessor
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
        $runOptions->method('getBatchMode')->willReturn('');
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getRunTimeLimitSeconds')->willReturn(5);
        $runOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        $processorInterface = self::createStub(ProcessorInterface::class);
        $processorInterface->method('getDefaultSearchMode')->willReturn('');
        $processorInterface->method('getDefaultBatchMode')->willReturn('single');

        $fileDiscoverer = self::createStub(BatchFileDiscoverer::class);
        $fileDiscoverer->method('discover')->willReturn($paths);
        $fileDiscoverer->method('buildBatches')->willReturn(array_map(
            static fn(string $path): array => ['paths' => [$path], 'mode' => 'single', 'label' => $path, 'meta' => []],
            $paths,
        ));

        $itemProcessor = self::createStub(BatchItemProcessor::class);
        $itemProcessor->method('processBatchPaths')->willReturnCallback($work);
        $itemProcessorFactory = self::createStub(BatchItemProcessorFactory::class);
        $itemProcessorFactory->method('create')->willReturn($itemProcessor);

        $trackerFactory = self::createStub(GroupCompletionTrackerFactory::class);
        $trackerFactory->method('create')->willReturn(self::createStub(GroupCompletionTracker::class));

        return new BatchProcessor(
            new \App\Core\Utils\SystemMonotonicClock(),
            $runOptions,
            $processorInterface,
            self::createStub(LoggerInterface::class),
            $fileDiscoverer,
            $state,
            self::createStub(BatchRunReporter::class),
            $trackerFactory,
            $itemProcessorFactory,
            $listener ?? self::createStub(BatchProgressListener::class),
            new RuntimeProcessContext(),
            $this->silentBatchLogPresenter($state),
            $deadline ?? new TaskDeadline($clock),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
            self::createStub(\App\Tasks\Batch\Processors\StoppedSidecarMoves::class),
        );
    }
}
