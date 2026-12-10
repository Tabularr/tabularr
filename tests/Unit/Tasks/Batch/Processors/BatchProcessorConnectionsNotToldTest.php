<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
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
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Execution\TaskDeadline;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\ProvidesBatchLogPresenter;

/**
 * A run's closing line leads with the media managers it could not tell about its changes, which it
 * reads after the group completions, because those tell the managers about the finished titles.
 */
final class BatchProcessorConnectionsNotToldTest extends TestCase
{
    use ProvidesBatchLogPresenter;

    public function testTheClosingLineLeadsWithTheManagersTheRunCouldNotTell(): void
    {
        $order = [];
        $state = $this->runWith('Lab Sonarr did not answer, so it was not told about the changes.', $order);

        self::assertSame('Lab Sonarr did not answer, so it was not told about the changes.', $state->getClosingLead());
        self::assertSame(['flush group completions', 'read what was not told'], $order);
    }

    /** A task that reads the managers says what it did instead, as its marker words it. */
    public function testATaskThatReadsTheManagersSaysWhatItDidInstead(): void
    {
        $order = [];
        $state = $this->runWith('', $order, new #[\App\Tasks\Contracts\ReadsConnections(through: [\App\Connections\Registry\ConnectionRunWatch::class], one: 'its titles were not read', many: 'their titles were not read')] class implements ProcessorInterface {
            public function getDefaultBatchMode(): string
            {
                return 'file';
            }

            public function getDefaultSearchMode(): string
            {
                return 'all';
            }

            public function getSearchQuery(): ?\App\Core\Database\BuiltQuery
            {
                return null;
            }

            public function processBatch(\App\Tasks\Batch\Models\BatchContext $batch): void {}

            public function processItem(\App\MediaProcessing\Pipeline\Models\TaskRunFile $taskRunFile): \App\Core\Models\Result
            {
                return \App\Core\Models\Result::successWithObject(\App\Tasks\Batch\Results\ProcessOutcome::evaluated());
            }

            public function processItemCleanup(\App\MediaProcessing\Pipeline\Models\TaskRunFile $taskRunFile): void {}
        });

        self::assertSame(['flush group completions', 'read what was not told: its titles were not read / their titles were not read'], $order);
        self::assertSame('', $state->getClosingLead());
    }

    public function testARunThatToldEveryManagerHasNoLead(): void
    {
        $order = [];

        self::assertSame('', $this->runWith('', $order)->getClosingLead());
    }

    /** @param list<string> $order */
    private function runWith(string $notTold, array &$order, ?ProcessorInterface $processor = null): ProcessState
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('getBatchMode')->willReturn('');
        $runOptions->method('getDirectories')->willReturn([]);

        $fileDiscoverer = self::createStub(BatchFileDiscoverer::class);
        $fileDiscoverer->method('discover')->willReturn([]);
        $fileDiscoverer->method('buildBatches')->willReturn([]);
        $itemProcessorFactory = self::createStub(BatchItemProcessorFactory::class);
        $itemProcessorFactory->method('create')->willReturn(self::createStub(BatchItemProcessor::class));
        $tracker = self::createStub(GroupCompletionTracker::class);
        $tracker->method('flushLibraryGroupCompletions')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'flush group completions';
        });
        $trackerFactory = self::createStub(GroupCompletionTrackerFactory::class);
        $trackerFactory->method('create')->willReturn($tracker);
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('connectionsNotTold')->willReturnCallback(static function (string $one, string $many) use (&$order, $notTold): string {
            $order[] = 'read what was not told' . ($one === '' ? '' : ': ' . $one . ' / ' . $many);

            return $notTold;
        });
        $state = new ProcessState();

        (new BatchProcessor(
            new \App\Core\Utils\SystemMonotonicClock(),
            $runOptions,
            $processor ?? self::createStub(ProcessorInterface::class),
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
            $broadcaster,
            self::createStub(StoppedSidecarMoves::class),
        ))->run(7);

        return $state;
    }
}
