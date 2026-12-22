<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\RuntimeProcessContext;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchFileDiscoverer;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Batch\Processors\BatchItemProcessorFactory;
use App\Tasks\Batch\Processors\BatchProcessor;
use App\Tasks\Batch\Processors\BatchRunReporter;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\GroupCompletionTrackerFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;

/**
 * The run-end flush of deferred (inconsequential) resolutions is wired in {@see
 * BatchProcessor::run()} as a `finally` around the batch loop. The single flush point
 * covering CLI, task-worker, and web-triggered runs. These tests pin both properties the
 * mutation checks demand:
 *
 * - a normal run flushes exactly once, at run end (never per batch. SINGLE mode's
 * batches of one would otherwise recreate the per-file writes);
 * - a batch that throws still flushes (deleting the `finally` must fail here).
 */
final class BatchProcessorDeferredFlushTest extends TestCase
{
    use ProvidesBatchLogPresenter;

    public function testRunFlushesDeferredResolutionsOnceAtRunEndNotPerBatch(): void
    {
        $itemProcessor = $this->createMock(BatchItemProcessor::class);
        // Three batches of one path each (the SINGLE-mode shape). The flush must still
        // happen exactly once, after all of them.
        $order = [];
        $itemProcessor->expects($this->exactly(3))->method('processBatchPaths')
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'batch';
            });
        $itemProcessor->expects($this->once())->method('flushDeferredResolutions')
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'flush';
            });

        $this->makeProcessor($itemProcessor, [
            ['paths' => ['/a'], 'mode' => 'single', 'label' => 'a', 'meta' => []],
            ['paths' => ['/b'], 'mode' => 'single', 'label' => 'b', 'meta' => []],
            ['paths' => ['/c'], 'mode' => 'single', 'label' => 'c', 'meta' => []],
        ])->run(1);

        self::assertSame(['batch', 'batch', 'batch', 'flush'], $order);
    }

    /**
     * The run has a task that knows where its files go write their moves down before the first batch,
     * and takes the moves its files did not make out again at its end, before the flush. A task that
     * knows nothing ahead is asked for nothing.
     */
    public function testARunWritesTheMovesOfItsFilesDownAheadAndSettlesThemAtItsEnd(): void
    {
        $batches = [
            ['paths' => ['/a'], 'mode' => 'single', 'label' => 'a', 'meta' => []],
            ['paths' => ['/b'], 'mode' => 'single', 'label' => 'b', 'meta' => []],
        ];
        $order = [];
        $itemProcessor = self::createStub(BatchItemProcessor::class);
        $note = static function (string $what, array $paths) use (&$order): void {
            $order[] = $what . ' ' . implode(',', array_filter($paths, is_string(...)));
        };
        $itemProcessor->method('writeMovesAhead')->willReturnCallback(static fn(array $paths) => $note('ahead', $paths));
        $itemProcessor->method('processBatchPaths')->willReturnCallback(static fn(array $paths) => $note('batch', $paths));
        $itemProcessor->method('settleMovesAhead')->willReturnCallback(function () use (&$order): void {
            $order[] = 'settle';
        });
        $itemProcessor->method('flushDeferredResolutions')->willReturnCallback(function () use (&$order): void {
            $order[] = 'flush';
        });
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(\App\Config\Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));

        $this->makeProcessor($itemProcessor, $batches, new AheadFlushFixtureProcessor($config, $logger, new \App\Core\Utils\ResultHandler($logger)))->run(1);
        self::assertSame(['ahead /a,/b', 'batch /a', 'batch /b', 'settle', 'flush'], $order);

        $order = [];
        $this->makeProcessor($itemProcessor, $batches)->run(1);
        self::assertSame(['batch /a', 'batch /b', 'settle', 'flush'], $order);
    }

    public function testRunStillFlushesWhenABatchThrows(): void
    {
        $itemProcessor = $this->createMock(BatchItemProcessor::class);
        $itemProcessor->method('processBatchPaths')
            ->willThrowException(new \RuntimeException('batch exploded'));
        $itemProcessor->expects($this->once())->method('flushDeferredResolutions');

        $processor = $this->makeProcessor($itemProcessor, [
            ['paths' => ['/a'], 'mode' => 'single', 'label' => 'a', 'meta' => []],
        ]);

        $this->expectException(\RuntimeException::class);
        $processor->run(1);
    }

    /** What the files owe a media server is sent after them, and after a batch that throws too. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testTheRunSendsWhatItOwesAfterItsLastFile(bool $throws): void
    {
        if ($throws) {
            $this->expectException(\RuntimeException::class);
        }
        $order = [];
        $note = static function (string $step) use (&$order): \Closure {
            return static function () use ($step, &$order): void {
                $order[] = $step;
            };
        };
        $itemProcessor = self::createStub(BatchItemProcessor::class);
        if ($throws) {
            $itemProcessor->method('processBatchPaths')->willThrowException(new \RuntimeException('batch exploded'));
        } else {
            $itemProcessor->method('processBatchPaths')->willReturnCallback($note('batch'));
        }
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('beginRun')->willReturnCallback($note('begin'));
        $broadcaster->method('endRun')->willReturnCallback($note('end'));

        try {
            $this->makeProcessor($itemProcessor, [['paths' => ['/a'], 'mode' => 'single', 'label' => 'a', 'meta' => []]], broadcaster: $broadcaster)->run(1);
        } finally {
            self::assertSame($throws ? ['begin', 'end'] : ['begin', 'batch', 'end'], $order);
        }
    }

    public function testRunInvokesOptionalCompletionHookAfterAllBatches(): void
    {
        $itemProcessor = self::createStub(BatchItemProcessor::class);
        $processorInterface = $this->createMockForIntersectionOfInterfaces([
            ProcessorInterface::class,
            RunCompletionProcessorInterface::class,
        ]);
        self::assertInstanceOf(ProcessorInterface::class, $processorInterface);
        self::assertInstanceOf(RunCompletionProcessorInterface::class, $processorInterface);
        $processorInterface->method('getDefaultSearchMode')->willReturn('');
        $processorInterface->method('getDefaultBatchMode')->willReturn('single');
        $processorInterface->expects($this->once())->method('afterRun');

        $this->makeProcessor($itemProcessor, [], $processorInterface)->run(1);
    }

    /**
 * @param list<array{paths: list<string>, mode: string, label: string, meta: array<string, string|null>}> $batches
 */
    private function makeProcessor(
        BatchItemProcessor $itemProcessor,
        array $batches,
        ?ProcessorInterface $processorInterface = null,
        ?LibraryChangeBroadcaster $broadcaster = null,
    ): BatchProcessor {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
        $runOptions->method('getBatchMode')->willReturn('');
        $runOptions->method('getDirectories')->willReturn([]);

        if ($processorInterface === null) {
            $processorInterface = self::createStub(ProcessorInterface::class);
            $processorInterface->method('getDefaultSearchMode')->willReturn('');
            $processorInterface->method('getDefaultBatchMode')->willReturn('single');
        }

        $fileDiscoverer = self::createStub(BatchFileDiscoverer::class);
        $fileDiscoverer->method('discover')->willReturn(['/a']);
        $fileDiscoverer->method('buildBatches')->willReturn($batches);

        $groupTracker = self::createStub(GroupCompletionTracker::class);
        $trackerFactory = self::createStub(GroupCompletionTrackerFactory::class);
        $trackerFactory->method('create')->willReturn($groupTracker);

        $itemProcessorFactory = self::createStub(BatchItemProcessorFactory::class);
        $itemProcessorFactory->method('create')->willReturn($itemProcessor);

        $processState = self::createStub(ProcessState::class);
        $processState->method('getTotalItems')->willReturn(1);
        $processState->method('getScopeFileCount')->willReturn(1);

        return new BatchProcessor(
            new \App\Core\Utils\SystemMonotonicClock(),
            $runOptions,
            $processorInterface,
            self::createStub(LoggerInterface::class),
            $fileDiscoverer,
            $processState,
            self::createStub(BatchRunReporter::class),
            $trackerFactory,
            $itemProcessorFactory,
            self::createStub(BatchProgressListener::class),
            new RuntimeProcessContext(),
            $this->silentBatchLogPresenter($processState),
            new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            self::createStub(\App\Tasks\Batch\Processors\StoppedSidecarMoves::class),
        );
    }
}

/** A task that knows where its files go, and works on none. */
#[\App\Tasks\Contracts\Task(key: 'fixture-ahead-flush', label: 'Ahead Flush', writesFiles: false, mutatesFiles: false)]
final class AheadFlushFixtureProcessor extends \App\Tasks\Batch\Processors\AbstractBatchProcessor implements \App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface, WritesMovesAheadInterface
{
    public function processItem(\App\MediaProcessing\Pipeline\Models\TaskRunFile $taskRunFile): \App\Core\Models\Result
    {
        return \App\Core\Models\Result::noOp();
    }
}
