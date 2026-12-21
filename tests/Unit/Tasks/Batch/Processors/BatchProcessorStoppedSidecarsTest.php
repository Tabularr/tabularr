<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Database\BuiltQuery;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchFileDiscoverer;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Batch\Processors\BatchItemProcessorFactory;
use App\Tasks\Batch\Processors\BatchProcessor;
use App\Tasks\Batch\Processors\BatchRunReporter;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\GroupCompletionTrackerFactory;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskDeadline;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\ProvidesBatchLogPresenter;

/**
 * A run of a task that writes files first moves the sidecars a stopped run left behind, before it
 * finds its own files, and a dry run or a task that writes no files leaves them for a later run.
 */
final class BatchProcessorStoppedSidecarsTest extends TestCase
{
    use ProvidesBatchLogPresenter;

    /**
     * The run moves them with what the run asks of its connections and for its own job, so the
     * media servers and the run's task monitor hear of them, and it leaves out of its files the
     * ones the recovery names.
     */
    public function testARunOfATaskThatWritesFilesMovesTheSidecarsAStoppedRunLeftBeforeItFindsItsFiles(): void
    {
        $order = [];
        $this->runWith(self::writingTask(), dryRun: false, order: $order);

        self::assertSame(['sidecars job=7', 'begin job=7', 'discover leaving out /a/Old.en.srt', 'end whole'], $order);
    }

    /**
     * A run writes down that it may rename files before it finds its first file, so a worker that is killed
     * leaves the record for Finish Stopped Renames, and a run that throws hands the record on, because its
     * worker goes on to other runs.
     */
    public function testARunThatThrowsHandsItsRecordOn(): void
    {
        $order = [];
        try {
            $this->runWith(self::writingTask(), dryRun: false, order: $order, throws: true);
            self::fail('the run throws');
            // @phpstan-ignore catch.swallowedException (what is thrown is the observation under test)
        } catch (\RuntimeException $thrown) {
            self::assertSame('The disk went away.', $thrown->getMessage());
        }

        self::assertSame(['sidecars job=7', 'begin job=7', 'discover leaving out /a/Old.en.srt', 'end handed on', 'end whole'], $order);
    }

    /** A dry run names the moves the real run would make first and leaves those files out too. */
    public function testADryRunNamesTheMovesAndLeavesTheirFilesOut(): void
    {
        $order = [];
        $this->runWith(self::writingTask(), dryRun: true, order: $order);

        self::assertSame(['would move', 'discover leaving out /a/Old.en.srt', 'end whole'], $order, 'a dry run renames nothing, so it writes nothing down');
    }

    public function testATaskThatWritesNoFilesLeavesThemForALaterRun(): void
    {
        $order = [];
        $this->runWith(self::createStub(ProcessorInterface::class), dryRun: false, order: $order);

        self::assertSame(['discover', 'end whole'], $order);
    }

    /** @param list<string> $order */
    private function runWith(ProcessorInterface $processor, bool $dryRun, array &$order, bool $throws = false): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('getBatchMode')->willReturn('');
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isAskConnectionsToRescan')->willReturn(true);

        $fileDiscoverer = self::createStub(BatchFileDiscoverer::class);
        $fileDiscoverer->method('discover')->willReturnCallback(static function (mixed ...$arguments) use (&$order, $throws): array {
            $leftOut = $arguments[4] ?? [];
            $order[] = 'discover' . (is_array($leftOut) && $leftOut !== [] ? ' leaving out ' . implode(', ', array_map(static fn(mixed $path): string => is_string($path) ? $path : '', $leftOut)) : '');
            if ($throws) {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a run that ends in an error)
                throw new \RuntimeException('The disk went away.');
            }

            return [];
        });
        $fileDiscoverer->method('buildBatches')->willReturn([]);
        $itemProcessorFactory = self::createStub(BatchItemProcessorFactory::class);
        $itemProcessorFactory->method('create')->willReturn(self::createStub(BatchItemProcessor::class));
        $trackerFactory = self::createStub(GroupCompletionTrackerFactory::class);
        $trackerFactory->method('create')->willReturn(self::createStub(GroupCompletionTracker::class));
        $stopped = self::createStub(StoppedSidecarMoves::class);
        $stopped->method('finish')->willReturnCallback(static function (int $jobId) use (&$order): array {
            $order[] = 'sidecars job=' . $jobId;

            return [];
        });
        $stopped->method('wouldFinish')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'would move';
        });
        $stopped->method('leftOut')->willReturn(['/a/Old.en.srt']);
        $stopped->method('beginRun')->willReturnCallback(static function (int $jobId) use (&$order): void {
            $order[] = 'begin job=' . $jobId;
        });
        $stopped->method('endRun')->willReturnCallback(static function (bool $isWhole) use (&$order): void {
            $order[] = $isWhole ? 'end whole' : 'end handed on';
        });
        $state = new ProcessState();

        (new BatchProcessor(
            new \App\Core\Utils\SystemMonotonicClock(),
            $runOptions,
            $processor,
            self::createStub(LoggerInterface::class),
            $fileDiscoverer,
            $state,
            self::createStub(BatchRunReporter::class),
            $trackerFactory,
            $itemProcessorFactory,
            self::createStub(BatchProgressListener::class),
            new RuntimeProcessContext(),
            $this->silentBatchLogPresenter($state),
            new TaskDeadline(new SettableMonotonicClock()),
            self::createStub(LibraryChangeBroadcaster::class),
            $stopped,
        ))->run(7);
    }

    private static function writingTask(): ProcessorInterface
    {
        return new #[Task(key: 'f00dcafe', label: 'A Task That Writes Files', writesFiles: true)] class implements ProcessorInterface {
            public function getDefaultBatchMode(): string
            {
                return 'single';
            }

            public function getDefaultSearchMode(): string
            {
                return '';
            }

            public function getSearchQuery(): ?BuiltQuery
            {
                return null;
            }

            public function processBatch(BatchContext $batch): void {}

            public function processItem(TaskRunFile $taskRunFile): Result
            {
                return Result::successWithObject(ProcessOutcome::evaluated());
            }

            public function processItemCleanup(TaskRunFile $taskRunFile): void {}
        };
    }
}
