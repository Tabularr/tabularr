<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Models\LogLevel;
use App\Core\Process\RuntimeProcessContext;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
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
use App\Tasks\Batch\Processors\RunStartNeeds;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskEventSentence;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\Tasks\FileNeedsDouble;

/**
 * A run whose every file needs a model that is not installed stops before its first file, lists no
 * file, and ends failed with the one sentence that names the model and where to install it, which is
 * the run's line, its event, and its closing sentence alike.
 */
#[AllowMockObjectsWithoutExpectations]
final class BatchProcessorStartNeedsTest extends TestCase
{
    private SpyLogger $logger;

    use ProvidesBatchLogPresenter;

    private const string SENTENCE = "Tesseract's English model is not installed, and every file of this run needs it, so the run stopped before its first file. Press Install beside Tesseract on Settings → Media Tools.";

    public function testARunWhoseEveryFileNeedsTheMissingModelStopsBeforeItsFirstFile(): void
    {
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects(self::never())->method('onFilesDiscovered');
        $itemProcessorFactory = $this->createMock(BatchItemProcessorFactory::class);
        $itemProcessorFactory->expects(self::never())->method('create');

        $state = $this->runWith(['/tv/a.mkv' => 'eng', '/tv/b.mkv' => 'eng'], $listener, $itemProcessorFactory);

        self::assertSame(self::SENTENCE, $state->getStoppedAtStart());
        $summary = TaskRunSummary::fromProcessState($state);
        self::assertSame(JobLifecycle::Failed, $summary->terminalLifecycle());
        self::assertSame(self::SENTENCE, $summary->terminalMessage());
        self::assertFalse($summary->messageIsFailureCount());
        $definition = (new TaskRegistry())->get('38fe7369');
        self::assertNotNull($definition);
        self::assertSame(self::SENTENCE, TaskEventSentence::forSummary($summary, $definition));
        // The run's failed event carries the sentence to the Events page with the run beside it,
        // so the processor's own line stays in the log and makes no second row of it.
        self::assertSame([], [...$this->logger->messagesAt(LogLevel::Warning), ...$this->logger->messagesAt(LogLevel::Error)]);
        self::assertContains(self::SENTENCE, $this->logger->messagesAt(LogLevel::Info));
    }

    /** A file that can be worked on keeps the run going, and the files are listed as before. */
    public function testARunWithAFileThatCanBeWorkedOnGoesOn(): void
    {
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects(self::once())->method('onFilesDiscovered');

        $state = $this->runWith(['/tv/a.mkv' => 'eng'], $listener, null);

        self::assertSame('', $state->getStoppedAtStart());
    }

    /** @param array<string, string> $waiting */
    private function runWith(array $waiting, BatchProgressListener $listener, ?BatchItemProcessorFactory $itemProcessorFactory): ProcessState
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('getBatchMode')->willReturn('');
        $runOptions->method('getDirectories')->willReturn([]);

        $fileDiscoverer = self::createStub(BatchFileDiscoverer::class);
        $fileDiscoverer->method('discover')->willReturn(['/tv/a.mkv', '/tv/b.mkv']);
        $fileDiscoverer->method('buildBatches')->willReturn([]);
        if ($itemProcessorFactory === null) {
            $itemProcessorFactory = self::createStub(BatchItemProcessorFactory::class);
            $itemProcessorFactory->method('create')->willReturn(self::createStub(BatchItemProcessor::class));
        }
        $trackerFactory = self::createStub(GroupCompletionTrackerFactory::class);
        $trackerFactory->method('create')->willReturn(self::createStub(GroupCompletionTracker::class));
        $state = new ProcessState();
        $this->logger = new SpyLogger();

        (new BatchProcessor(
            new \App\Core\Utils\SystemMonotonicClock(),
            $runOptions,
            self::createStub(ProcessorInterface::class),
            $this->logger,
            $fileDiscoverer,
            $state,
            self::createStub(BatchRunReporter::class),
            $trackerFactory,
            $itemProcessorFactory,
            $listener,
            new RuntimeProcessContext(),
            $this->silentBatchLogPresenter($state),
            new TaskDeadline(new SettableMonotonicClock()),
            self::createStub(LibraryChangeBroadcaster::class),
            self::createStub(StoppedSidecarMoves::class),
            startNeeds: RunStartNeeds::of([], new FileNeedsDouble($waiting, true)),
        ))->run(7);

        return $state;
    }
}
