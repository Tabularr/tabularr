<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Process\RuntimeProcessContext;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\LeavesScopeUncheckedInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchFileDiscoverer;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Batch\Processors\BatchItemProcessorFactory;
use App\Tasks\Batch\Processors\BatchProcessor;
use App\Tasks\Batch\Processors\BatchRunReporter;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\GroupCompletionTrackerFactory;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use App\Tasks\Logging\BatchLogPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;

/**
 * The per-file banner survives a run that inherited a silenced presenter.
 *
 * {@see BatchLogPresenter} is a process-lifetime singleton and a worker drains many runs
 * through it, so the banner switch is per-run state that only
 * {@see BatchProcessor::run()} zeroes. Removing that `beginRun()` call passes every other
 * test in the suite, because they build the presenter at the Silent threshold and assert
 * on nothing it emits. This test runs an item through the real `run()` over a
 * {@see CollectingLogSink} and reads the line back.
 */
final class BatchProcessorBannerTest extends TestCase
{
    private const string SEPARATOR = '--------------------------------------------------------------------------';

    public function testARunRestoresTheBannerASilencedPresenterLeftBehind(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->logger($sink);
        $processState = $this->processState();
        $presenter = new BatchLogPresenter($logger, $processState);

        // What the previous run on this process left on the singleton.
        $presenter->setShowItemPath(false);

        $item = self::createStub(TaskRunFile::class);
        $item->method('getRealPath')->willReturn('/lib/movie.mkv');

        // The per-item loop the real BatchItemProcessor drives, standing in for it. The
        // banner is composed as a preamble, so the item's own line is what emits it.
        $itemProcessor = self::createStub(BatchItemProcessor::class);
        $itemProcessor->method('processBatchPaths')->willReturnCallback(
            static function () use ($presenter, $item, $logger): void {
                $presenter->beginItem($item);
                $logger->info('processed');
            },
        );

        $this->makeProcessor($itemProcessor, $presenter, $processState)->run(1);

        self::assertSame(
            [self::SEPARATOR, 'File (1/1): /lib/movie.mkv', self::SEPARATOR, 'processed'],
            $this->bannerLines($sink),
        );
    }

    /** A processor that looks at the whole run does so once, before the first batch. */
    public function testAProcessorIsGivenEveryFileBeforeTheFirstBatch(): void
    {
        $processState = $this->processState();
        $logger = $this->logger(new CollectingLogSink());
        $said = new \ArrayObject();
        $item = self::createStub(BatchItemProcessor::class);
        $item->method('processBatchPaths')->willReturnCallback(static fn() => $said->append('batch'));
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, RunStartProcessorInterface::class]);
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $processor->method('getDefaultSearchMode')->willReturn('');
        $processor->method('getDefaultBatchMode')->willReturn('single');
        $processor->method('beforeRun')->willReturnCallback(static function (array $files) use ($said): void {
            $said->append($files);
        });

        $this->makeProcessor($item, new BatchLogPresenter($logger, $processState), $processState, $processor)->run(1);

        self::assertSame([['/lib/movie.mkv'], 'batch'], $said->getArrayCopy());
    }

    public function testAProcessorsClosingNoteIsTheRuns(): void
    {
        $processState = new ProcessState();
        $logger = $this->logger(new CollectingLogSink());
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, ClosingNoteInterface::class]);
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $processor->method('getDefaultSearchMode')->willReturn('');
        $processor->method('getDefaultBatchMode')->willReturn('single');
        $processor->method('closingNote')->willReturn('One more thing.');

        $this->makeProcessor(self::createStub(BatchItemProcessor::class), new BatchLogPresenter($logger, $processState), $processState, $processor)->run(1);

        self::assertSame('One more thing.', $processState->getClosingNote());
        $processState->setTotalItems(1);
        self::assertStringEndsWith(' One more thing.', TaskRunSummary::fromProcessState($processState)->terminalMessage());
    }

    /**
     * A processor whose closing note names what it left unchecked marks the run as one that covered
     * less than it was asked to, so the run keeps its sentence on its row and in its monitor, and a
     * processor that left nothing unchecked does not.
     */
    public function testAProcessorThatLeftPartOfItsScopeUncheckedMarksTheRun(): void
    {
        foreach ([true, false] as $left) {
            $processState = new ProcessState();
            $logger = $this->logger(new CollectingLogSink());
            $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, ClosingNoteInterface::class, LeavesScopeUncheckedInterface::class]);
            self::assertInstanceOf(ProcessorInterface::class, $processor);
            $processor->method('getDefaultSearchMode')->willReturn('');
            $processor->method('getDefaultBatchMode')->willReturn('single');
            $processor->method('closingNote')->willReturn($left ? '3 HEVC videos were not checked.' : '');
            $processor->method('leftScopeUnchecked')->willReturn($left);

            $this->makeProcessor(self::createStub(BatchItemProcessor::class), new BatchLogPresenter($logger, $processState), $processState, $processor)->run(1);

            $summary = TaskRunSummary::fromProcessState($processState);
            self::assertSame($left, $summary->scopeIncomplete);
            self::assertSame($left, TaskTerminalVerdict::fromOutcome($summary)->storedMessage() !== null, 'The run keeps its sentence only when it left part of its scope unchecked.');
        }
    }

    /**
 * The emitted lines from the banner onwards, so the reporter's own start and end
 * lines do not pin this test to their wording.
 *
 * @return list<string>
 */
    private function bannerLines(CollectingLogSink $sink): array
    {
        $messages = $sink->messages();
        $start = array_search(self::SEPARATOR, $messages, true);

        return $start === false ? $messages : array_values(array_slice($messages, $start));
    }

    private function makeProcessor(
        BatchItemProcessor $itemProcessor,
        BatchLogPresenter $presenter,
        ProcessState $processState,
        ?ProcessorInterface $processorInterface = null,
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
        $fileDiscoverer->method('discover')->willReturn(['/lib/movie.mkv']);
        $fileDiscoverer->method('buildBatches')->willReturn([
            ['paths' => ['/lib/movie.mkv'], 'mode' => 'single', 'label' => 'movie', 'meta' => []],
        ]);

        $trackerFactory = self::createStub(GroupCompletionTrackerFactory::class);
        $trackerFactory->method('create')->willReturn(self::createStub(GroupCompletionTracker::class));

        $itemProcessorFactory = self::createStub(BatchItemProcessorFactory::class);
        $itemProcessorFactory->method('create')->willReturn($itemProcessor);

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
            $presenter,
            new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
            self::createStub(\App\Tasks\Batch\Processors\StoppedSidecarMoves::class),
        );
    }

    private function logger(CollectingLogSink $sink): Logger
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        return new Logger(
            LogThreshold::Debug,
            LogThreshold::Debug,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$sink],
            new TaskLogCapture(),
        );
    }

    private function processState(): ProcessState
    {
        $processState = self::createStub(ProcessState::class);
        $processState->method('getCurrentItemNumber')->willReturn(1);
        $processState->method('getTotalItems')->willReturn(1);
        $processState->method('getScopeFileCount')->willReturn(1);

        return $processState;
    }
}
