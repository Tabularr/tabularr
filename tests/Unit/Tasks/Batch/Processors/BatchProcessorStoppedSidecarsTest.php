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

    public function testARunOfATaskThatWritesFilesMovesTheSidecarsAStoppedRunLeftBeforeItFindsItsFiles(): void
    {
        $order = [];
        $this->runWith(self::writingTask(), dryRun: false, order: $order);

        self::assertSame(['sidecars', 'discover'], $order);
    }

    public function testADryRunLeavesThemForALaterRun(): void
    {
        $order = [];
        $this->runWith(self::writingTask(), dryRun: true, order: $order);

        self::assertSame(['discover'], $order);
    }

    public function testATaskThatWritesNoFilesLeavesThemForALaterRun(): void
    {
        $order = [];
        $this->runWith(self::createStub(ProcessorInterface::class), dryRun: false, order: $order);

        self::assertSame(['discover'], $order);
    }

    /** @param list<string> $order */
    private function runWith(ProcessorInterface $processor, bool $dryRun, array &$order): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('getBatchMode')->willReturn('');
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        $fileDiscoverer = self::createStub(BatchFileDiscoverer::class);
        $fileDiscoverer->method('discover')->willReturnCallback(static function () use (&$order): array {
            $order[] = 'discover';

            return [];
        });
        $fileDiscoverer->method('buildBatches')->willReturn([]);
        $itemProcessorFactory = self::createStub(BatchItemProcessorFactory::class);
        $itemProcessorFactory->method('create')->willReturn(self::createStub(BatchItemProcessor::class));
        $trackerFactory = self::createStub(GroupCompletionTrackerFactory::class);
        $trackerFactory->method('create')->willReturn(self::createStub(GroupCompletionTracker::class));
        $stopped = self::createStub(StoppedSidecarMoves::class);
        $stopped->method('finish')->willReturnCallback(static function () use (&$order): int {
            $order[] = 'sidecars';

            return 0;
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
        ))->run(1);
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
