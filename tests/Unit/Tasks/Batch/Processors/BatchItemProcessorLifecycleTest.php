<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\TrashedWithMoves;
use App\Library\FileUse\FileUseInspector;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmDiscTrees;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\SettlesFoundPathsInterface;
use App\Tasks\Batch\Contracts\SettlesLibraryFilesInterface;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\NarrowsInBuffers;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Progress\DeferredResolutionBuffer;
use App\Tasks\Batch\Progress\TaskFileChangeNotifier;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SettledFile;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskPacing;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\Staging\StagingSkipSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RunOptionsFactory;
use Tests\Support\TitleTagPolicyFixture;

/**
 * Pins routing, claim release and the facts each batch hands the file-change notifier through
 * the public batch lifecycle.
 */
final class BatchItemProcessorLifecycleTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\ProvidesStoppableDeadline;

    /** @var list<array<mixed>> */
    private array $events = [];
    private ProcessState $state;

    /** @var list<string> What each file's row was told happened to the file. */
    private array $reasons = [];

    private ?TaskLogCapture $capture = null;

    /**
     * Lists the item results and their routing and count expectations.
     * @return iterable<string, array{string, string, bool, list<int>}>
     */
    public static function outcomes(): iterable
    {
        yield 'changed' => ['changed', 'evaluated', false, [2, 0, 0, 2, 0, 0]];
        yield 'matched' => ['matched', 'evaluated', false, [2, 0, 0, 0, 2, 0]];
        yield 'predicted change' => ['wouldChange', 'evaluated', false, [2, 0, 0, 0, 0, 2]];
        yield 'no effect' => ['evaluated', 'evaluated', true, [2, 0, 0, 0, 0, 0]];
        yield 'skipped after claim' => ['skipped', 'skipped', true, [0, 2, 0, 0, 0, 0]];
        yield 'failed outcome' => ['failed', 'failed', false, [0, 0, 2, 0, 0, 0]];
        yield 'failure result' => ['failure', 'failed', false, [0, 0, 2, 0, 0, 0]];
    }

    /**
     * Each batch releases its claim before persisting one authoritative result.
     * @param list<int> $counts
     */
    #[DataProvider('outcomes')]
    public function testEachOutcomeReleasesItsOriginalClaimAndRoutesOnceAcrossBatches(
        string $kind,
        string $status,
        bool $buffered,
        array $counts,
    ): void {
        $processor = $this->processor($kind);
        for ($batch = 0; $batch < 2; $batch++) {
            $processor->processBatchPaths([__FILE__], BatchMode::SINGLE, 'one file');
            $processor->flushDeferredResolutions();
        }

        $route = $buffered
            ? [['buffer', 101, $status, $status === 'evaluated'], ['emitBatch', $status, [101]]]
            : [['history', $status, 201, 101], ['emit', $status, 101]];
        $oneBatch = array_merge(
            [['claim', 9, 101, __FILE__], ['release', 9, 101, __FILE__], ['reconcile', 101]],
            $buffered ? [] : $route,
            [['repopulate', [201]], ['notify', 9, $kind === 'changed' ? ['content_replaced'] : []], ['groupDone', $kind === 'changed']],
            $buffered ? $route : [],
        );
        self::assertSame(array_merge($oneBatch, $oneBatch), $this->events);
        self::assertSame($counts, $this->counts());
    }

    /**
     * A Stop read between two files of a season leaves the files after it with no row and no
     * count, so the sweep at the run's end marks them not reached before the run was canceled,
     * rather than as checked and unchanged. Each still counts as done in its title and season,
     * so the title the batch changed is still told about, as it was before the stop.
     */
    public function testAStopReadPartwayThroughASeasonLeavesTheLaterFilesWithNoRow(): void
    {
        $folder = $this->createTemporaryDirectory('stopped-season');
        $paths = [];
        foreach (['S01E01', 'S01E02', 'S01E03'] as $episode) {
            $paths[] = $path = $folder . '/Show ' . $episode . '.mkv';
            file_put_contents($path, 'video');
        }
        $clock = new SettableMonotonicClock();
        $stored = false;
        $deadline = $this->deadlineOfAJob($clock, static function () use (&$stored): bool {
            return $stored;
        });
        $processor = $this->processor('evaluated', deadline: $deadline, afterItem: static function () use ($clock, &$stored): void {
            $stored = true;
            $clock->advance(2);
        });

        $processor->processBatchPaths($paths, BatchMode::SEASON, 'Season 1', ['titlePath' => $folder, 'seasonKey' => 'Season 01']);
        $processor->flushDeferredResolutions();

        self::assertSame([1, 0, 0, 0, 0, 0], $this->counts());
        self::assertSame([['buffer', 101, 'evaluated', true]], array_values(array_filter($this->events, static fn(array $event): bool => $event[0] === 'buffer')));
        self::assertCount(3, array_filter($this->events, static fn(array $event): bool => $event[0] === 'groupDone'));
    }

    /** A task that asks for it has an item written to the library with its rename, once, and before its claim goes. */
    /** A task that knows where its files go is asked to write their moves down ahead with the run's results. */
    public function testTheMovesOfFilesAreWrittenDownAheadWithTheRunsResults(): void
    {
        $task = new AheadWritingFixtureProcessor(self::createStub(Config::class), self::createStub(LoggerInterface::class), new ResultHandler(self::createStub(LoggerInterface::class)));
        $recorder = new TaskResultRecorder(self::createStub(TaskResultRepository::class), self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 9);

        $this->processor('evaluated', settling: $task, recorder: $recorder)->writeMovesAhead(['/library/Title/1.mkv', '/library/Title/2.mkv']);
        $this->processor('evaluated', recorder: $recorder)->writeMovesAhead(['/library/Title/3.mkv']);

        self::assertSame(['written 2 from 1.mkv'], $task->events);
        self::assertSame([$recorder], $task->recorders);
    }

    public function testAnItemReconciledAtOnceIsNotReconciledAgainWithItsBatch(): void
    {
        $this->processor('changedAtOnce')->processBatchPaths([__FILE__], BatchMode::SINGLE, 'one file');

        self::assertSame([
            ['claim', 9, 101, __FILE__], ['reconcile', 101], ['release', 9, 101, __FILE__],
            ['history', 'evaluated', 201, 101], ['emit', 'evaluated', 101], ['repopulate', [201]], ['notify', 9, ['content_replaced']], ['groupDone', true],
        ], $this->events);
    }

    /**
     * A file a batch moved to the trash with another, such as a video's NFO file, has no output of
     * its own, so the batch asks for it to be recorded once it recorded the file it went with, and
     * the run that ends normally leaves it to no later task.
     */
    public function testTheBatchRecordsTheFilesItMovedWithAnotherAfterItsOwnFiles(): void
    {
        $this->processor('changed', recordsTrashedWith: true)->processBatchPaths([__FILE__], BatchMode::SINGLE, 'one file');

        $reconciled = array_search(['reconcile', 101], $this->events, true);
        $recorded = array_search(['trashedWith'], $this->events, true);
        self::assertIsInt($reconciled);
        self::assertIsInt($recorded, 'The batch asks for the files moved with another to be recorded.');
        self::assertGreaterThan($reconciled, $recorded, 'It asks once the file they went with is recorded.');
        self::assertCount(1, array_keys($this->events, ['trashedWith'], true));
    }

    /** An interrupted item releases its claim and leaves completion counts unchanged. */
    public function testAnUnexpectedItemExitReleasesTheClaimBeforeItPropagates(): void
    {
        $processor = $this->processor('throw');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Item interrupted');
        try {
            $processor->processBatchPaths([__FILE__], BatchMode::SINGLE, 'one file');
        } finally {
            self::assertSame([
                ['claim', 9, 101, __FILE__],
                ['release', 9, 101, __FILE__],
            ], $this->events);
            self::assertSame([0, 0, 0, 0, 0, 0], $this->counts());
        }
    }

    /**
     * A path its processor settled while providing it gets the settled row, with no claim,
     * no identity and no processItem() call, so a path that names no file is never
     * registered. The next path the processor did not settle runs as usual.
     */
    public function testASettledProvidedPathIsRecordedAsSettledWithoutAnIdentity(): void
    {
        $task = new SettlingFixtureProcessor(...$this->fixtureServices());
        $missing = '/library/Title/Episode.en.srt';
        $task->settled = [$missing => ProcessOutcome::failed()->withReport(FileReport::summary('The received file is gone'))];
        $processor = $this->processor('evaluated', $task);

        $processor->processBatchPaths([$missing], BatchMode::SINGLE, 'one upload');
        $processor->flushDeferredResolutions();

        self::assertSame([], $task->processed, 'a settled path never reaches processItem()');
        // No identity on either side of the history row, and no per-file push, since the row names no file id.
        self::assertSame([['groupDone', false], ['history', 'failed', null, null]], $this->events);
        self::assertSame([0, 0, 1, 0, 0, 0], $this->counts());
    }

    /** A found path its processor settles is recorded with no identity, and the next one runs as usual. */
    public function testASettledFoundPathIsRecordedWithoutAnIdentity(): void
    {
        $task = new FoundPathSettlingFixtureProcessor(...$this->fixtureServices());
        $left = dirname(__FILE__) . '/.plexmatch';
        $task->settled = [$left => ProcessOutcome::skipped()->withReport(FileReport::summary('Left alone'))];
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatusByPath')->willReturnCallback(function (int $jobId, string $path, string $status): Result {
            $this->events[] = ['status by path', $path, $status];
            return Result::success();
        });
        $processor = $this->processor('evaluated', $task, $lifecycle);

        $processor->processBatchPaths([$left], BatchMode::SINGLE, 'one path');
        $processor->flushDeferredResolutions();

        self::assertSame([], $task->processed);
        self::assertSame([0, 1, 0, 0, 0, 0], $this->counts());
        self::assertContains(['status by path', $left, 'skipped'], $this->events);
        self::assertSame([], array_filter($this->events, static fn(array $event): bool => $event[0] === 'claim'));
    }

    /** A file a Stop ended while it was in work gets no result of its own, so the run's log keeps why. */
    public function testAFileAStopEndedKeepsItsLinesInTheRunsLog(): void
    {
        $processor = $this->processor('stopped');

        $processor->processBatchPaths([__FILE__], BatchMode::SINGLE, 'one path');
        $processor->flushDeferredResolutions();

        self::assertSame([0, 0, 0, 0, 0, 0], $this->counts());
        self::assertStringContainsString('The read was stopped', (string) $this->capture?->flushJobLogBuffer());
    }

    /** The run's log names a settled path and what became of it, and says nothing of one that was right. */
    public function testASettledPathHasItsLineInTheRunsLog(): void
    {
        $task = new FoundPathSettlingFixtureProcessor(...$this->fixtureServices());
        $folder = dirname(__FILE__) . '/';
        $task->settled = [
            $folder . 'a.nfo' => ProcessOutcome::skipped()->withReport(FileReport::summary('Left alone.')),
            $folder . 'b.nfo' => ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would write it')),
            $folder . 'c.nfo' => ProcessOutcome::unchanged(FileReport::summary('It is right')),
            $folder . 'd.nfo' => ProcessOutcome::failed()->withReport(FileReport::summary('The disk is full')),
        ];
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatusByPath')->willReturn(Result::success());
        $processor = $this->processor('evaluated', $task, $lifecycle);

        $processor->processBatchPaths(array_keys($task->settled), BatchMode::SINGLE, 'paths');

        $log = (string) $this->capture?->flushJobLogBuffer();
        self::assertSame(1, preg_match('#a\.nfo.*Skipped: Left alone\.
.*b\.nfo.*Would write it
.*d\.nfo.*Failed: The disk is full\.#s', $log), $log);
        self::assertStringNotContainsString('c.nfo', $log);
    }

    /**
     * A path settled as a library file keeps that file's id, so a removed file's row is
     * recorded against it. A row with no effect joins the batched writes, and a matched row
     * is written at once with its values recorded after it.
     */
    public function testASettledLibraryFileKeepsItsIdAndRecordsItsValuesAfterItsOutcome(): void
    {
        $task = new LibraryFileSettlingFixtureProcessor(...$this->fixtureServices());
        $task->settled = [
            '/library/Here.mkv'    => new ProcessOutcome(ItemResolution::Evaluated, writeRunHistory: false),
            '/library/Gone.mkv'    => new ProcessOutcome(ItemResolution::Evaluated, matched: true, writeRunHistory: false),
            '/library/Nameless.mkv' => new ProcessOutcome(ItemResolution::Evaluated, writeRunHistory: false),
        ];
        $task->files = [
            '/library/Here.mkv' => new SettledFile(41),
            '/library/Gone.mkv' => new SettledFile(42, ['why' => 'Gone from disk']),
        ];
        $results = self::createStub(TaskResultRepository::class);
        $results->method('linkFile')->willReturnCallback(function (int $jobId, int $fileId, ?int $groupId, array $values): Result {
            $this->events[] = ['values', $fileId, $values];
            return Result::success();
        });
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatus')->willReturnCallback(function (int $jobId, int $fileId, string $status, ?bool $matched): Result {
            $this->events[] = ['status', $fileId, $status, $matched];
            return Result::success();
        });
        $lifecycle->method('updateJobFileStatusByPath')->willReturnCallback(function (int $jobId, string $path, string $status): Result {
            $this->events[] = ['status by path', $path, $status];
            return Result::success();
        });
        $processor = $this->processor('evaluated', $task, $lifecycle, new TaskResultRecorder($results, $lifecycle, self::createStub(LoggerInterface::class), 9));

        $processor->processBatchPaths(array_keys($task->settled), BatchMode::SINGLE, 'history');
        $processor->flushDeferredResolutions();

        self::assertSame([], $task->processed);
        self::assertSame([
            ['groupDone', false], ['groupDone', false], ['groupDone', false],
            ['status', 42, 'evaluated', true],
            ['emit', 'evaluated', 42],
            ['values', 42, ['why' => 'Gone from disk']],
            ['status by path', '/library/Nameless.mkv', 'evaluated'],
            ['buffer', 41, 'evaluated', false],
            ['emitBatch', 'evaluated', [41]],
        ], array_values(array_filter($this->events, static fn(array $event): bool => $event[0] !== 'history')));
        self::assertSame([3, 0, 0, 0, 1, 0], $this->counts());
    }

    /** @return array{Config, LoggerInterface, ResultHandler} */
    private function fixtureServices(): array
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));

        return [$config, self::createStub(LoggerInterface::class), new ResultHandler(self::createStub(LoggerInterface::class))];
    }

    /** Whichever task copied the file, its row says that the copy lost its Dolby Vision record, once. */
    public function testTheRowOfAFileWhoseCopyLostItsDolbyVisionRecordSaysSo(): void
    {
        $lost = new \App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords();
        $processor = $this->processor('changed', lost: $lost, afterItem: static fn() => $lost->note(__FILE__));
        $processor->processBatchPaths([__FILE__], BatchMode::SINGLE, 'one file');

        self::assertCount(1, $this->reasons);
        self::assertStringEndsWith(\App\Tasks\Batch\Results\LostDolbyVisionReport::SENTENCE, $this->reasons[0]);
        self::assertFalse($lost->take(__FILE__));

        // A note no batch took, such as one of a run that was stopped, does not wait for a later one.
        $lost->note(__FILE__ . '.mov');
        $this->processor('changed', lost: $lost)->processBatchPaths([__FILE__], BatchMode::SINGLE, 'one file');
        self::assertStringNotContainsString('Dolby Vision', $this->reasons[1]);
        self::assertFalse($lost->take(__FILE__ . '.mov'));
    }

    /** Builds a real item orchestrator with controlled persistence boundaries. */
    private function processor(
        string $kind,
        ?AbstractBatchProcessor $settling = null,
        ?TaskJobLifecycleRepository $lifecycle = null,
        ?TaskResultRecorder $recorder = null,
        ?\App\Core\Files\HoldingShare $holdingShare = null,
        bool $recordsTrashedWith = false,
        ?TaskDeadline $deadline = null,
        ?\Closure $afterItem = null,
        ?\App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords $lost = null,
    ): BatchItemProcessor {
        $this->events = [];
        $this->state = new ProcessState();
        $this->state->setTotalItems(2);
        $options = self::createStub(RunOptions::class);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($options);
        $config->method('getStringSetting')->willReturnArgument(1);
        $capture = $this->capture = new TaskLogCapture();
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            $capture,
        );
        $handler = new ResultHandler(self::createStub(LoggerInterface::class));
        $deadline ??= new TaskDeadline(new SettableMonotonicClock());
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(
            function (int $jobId, int $fileId, ?string $path): Result {
                $this->events[] = ['claim', $jobId, $fileId, $path];
                return Result::successWithBool(true);
            },
        );
        $queue->method('releaseFileClaim')->willReturnCallback(
            function (int $jobId, int $fileId, ?string $path): Result {
                $this->events[] = ['release', $jobId, $fileId, $path];
                return Result::successWithInt(1);
            },
        );
        $claim = new FileMutationClaim($queue, $logger, 9, $deadline);
        $task = new LifecycleFixtureProcessor($config, $logger, $handler);
        $task->kind = $kind;
        $task->afterItem = $afterItem;
        if ($kind === 'throw') {
            $task->interruption = self::createStub(ProcessorInterface::class);
            $task->interruption->method('processItem')->willThrowException(new \RuntimeException('Item interrupted'));
        }
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createTaskRunFile')->willReturnCallback(static fn(string $path): TaskRunFile => new TaskRunFile($path));
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn('/library/Title');
        $filter = self::createStub(FilterEvaluator::class);
        $filter->method('passesFilters')->willReturn(true);
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturn(['media_file_id' => 101]);
        $history = self::createStub(TaskRunHistory::class);
        $history->method('currentTaskKey')->willReturn('fixture-lifecycle');
        $history->method('add')->willReturnCallback(
            function (TaskRunFile $item, string $status, ?int $outputId, ?int $inputId): Result {
                $this->events[] = ['history', $status, $outputId, $inputId];
                return Result::successWithInt(77);
            },
        );
        $history->method('addResolvedBatch')->willReturnCallback($this->recordBufferedEntries(...));
        $listener = self::createStub(BatchProgressListener::class);
        $listener->method('onFileStatusChanged')->willReturnCallback(function (string $status, int $id, string $lane = '', string $reason = ''): void {
            $this->reasons[] = $reason;
            $this->events[] = ['emit', $status, $id];
        });
        $listener->method('onFileStatusBatch')->willReturnCallback(function (string $status, array $ids): void {
            $this->events[] = ['emitBatch', $status, $ids];
        });
        $groups = self::createStub(GroupCompletionTracker::class);
        $groups->method('markGroupFileDone')->willReturnCallback(function (TaskRunFile $item, bool $rescan): void {
            $this->events[] = ['groupDone', $rescan];
        });
        $reconciler = self::createStub(OutputFileReconciler::class);
        $reconciler->method('reconcile')->willReturnCallback($this->recordReconciliation(...));
        $reconciler->method('repopulateMediaInfo')->willReturnCallback(function (array $ids): void {
            $this->events[] = ['repopulate', $ids];
        });
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishAddRemove')->willReturn(Result::success());
        $notifier = self::createStub(TaskFileChangeNotifier::class);
        $notifier->method('notify')->willReturnCallback(function (int $jobId, array $facts): void {
            $kinds = [];
            foreach ($facts as $fact) {
                $kinds[] = $fact instanceof MediaMutationFact ? $fact->kind->value : 'not a fact';
            }
            $this->events[] = ['notify', $jobId, $kinds];
        });
        $logs = self::createStub(TaskLogRepository::class);
        $buffer = new DeferredResolutionBuffer($history, $logs, $capture, $listener, $handler, $logger, 100, 3600.0, static fn(): float => 0.0);
        $policy = self::createStub(WritePolicy::class);
        $policy->method('verdictFor')->willReturn(WriteVerdict::allowed());
        $policy->method('placementVerdictFor')->willReturn(WriteVerdict::allowed());
        $skips = self::createStub(StagingSkips::class);
        $skips->method('forTask')->willReturn(new StagingSkipSet([], []));

        return new BatchItemProcessor(
            $options,
            $logger,
            $factory,
            $history,
            $titles,
            $filter,
            new FileUseInspector([]),
            $registrar,
            self::createStub(MediaFileScopeRepository::class),
            $logs,
            $lifecycle ?? self::createStub(TaskJobLifecycleRepository::class),
            $this->state,
            $reconciler,
            new TaskRowMutationDispatcher($publisher, $handler),
            $notifier,
            $handler,
            new BatchLogPresenter($logger, $this->state),
            $capture,
            $policy,
            self::createStub(StagedOutputHolder::class),
            $skips,
            new FilmDiscTrees(self::createStub(MediaTypeClassifier::class), new FilmFileRoleParser()),
            TitleTagPolicyFixture::unprotected(),
            $settling ?? $task,
            $groups,
            $listener,
            $buffer,
            $deadline,
            self::createStub(TaskPacing::class),
            9,
            $claim,
            $recorder,
            holdingShare: $holdingShare,
            trashedWithMoves: $recordsTrashedWith ? $this->trashedWithMoves() : null,
            lostDolbyVisionRecords: $lost,
        );
    }

    /** Records each time the batch asks for the files it moved to the trash with another to be recorded. */
    private function trashedWithMoves(): TrashedWithMoves
    {
        $moves = self::createStub(TrashedWithMoves::class);
        $moves->method('recordMovedHere')->willReturnCallback(function (): void {
            $this->events[] = ['trashedWith'];
        });

        return $moves;
    }

    /**
     * Records the buffered resolution at the history boundary.
     * @param list<array{mediaFileId: int, status: string, writeHistory: bool}> $entries
     * @return Result<array<int, int|false>>
     */
    private function recordBufferedEntries(array $entries): Result
    {
        foreach ($entries as $entry) {
            $this->events[] = ['buffer', $entry['mediaFileId'], $entry['status'], $entry['writeHistory']];
        }
        return Result::successWithArray([]);
    }

    /**
     * Records the input identity and supplies the reconciled output identity, with a
     * replacement fact for an item the task changed.
     *
     * @param list<TaskRunFile> $items
     * @param array<int, array{inputId: int|null, outputId: int|null}> $ids
     * @param list<MediaMutationFact> $facts
     * @return list<int>
     */
    private function recordReconciliation(array $items, BatchContext $context, array &$ids, array &$facts = []): array
    {
        $item = $items[0] ?? null;
        if ($item === null) {
            return [];
        }
        $inputId = $ids[spl_object_id($item)]['inputId'];
        $this->events[] = ['reconcile', $inputId];
        $ids[spl_object_id($item)] = ['inputId' => $inputId, 'outputId' => 201];
        if ($context->getOutcome($item)?->changed === true) {
            $facts[] = MediaMutationFact::contentReplaced((int) $inputId, 201);
        }
        return [201];
    }

    /**
     * A share mounted at /mnt/share on Linux whose root answers or not, counting how often it
     * is asked.
     */
    private function share(bool $answers, int &$asked): \App\Core\Files\HoldingShare
    {
        $mounts = $this->createTemporaryDirectory('lifecycle-mounts') . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\n//nas/share /mnt/share cifs rw 0 0\n");
        $table = new \App\Core\Files\MountTable($mounts);
        $probe = new class ($answers, $asked) implements \App\Core\Files\PathAnswerProbe {
            public function __construct(private readonly bool $answers, private int &$asked) {}

            public function await(array $paths, float $patienceSeconds, \Closure $onSilence, float $startSeconds = \App\Config\SettingsRegistry::CHILD_START_SECONDS): \App\Core\Files\PathAnswers
            {
                $this->asked++;

                return $this->answers ? \App\Core\Files\PathAnswers::answered() : \App\Core\Files\PathAnswers::silent($paths);
            }
        };

        return new \App\Core\Files\HoldingShare(
            new \App\Core\Files\NetworkShareLookup($table, \App\Core\Platform\HostPlatform::Linux),
            $table,
            \App\Core\Platform\HostPlatform::Linux,
            static fn(): \App\Core\Files\PathAnswerProbe => $probe,
            static fn(string $root): bool => $answers,
        );
    }

    /**
     * A file the run does not find on a share that stopped answering fails with a sentence that
     * names the share, rather than being skipped as gone, and the run asks the share once.
     */
    public function testAFileNotFoundOnAShareThatStoppedAnsweringFailsAndNamesTheShare(): void
    {
        $asked = 0;
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatusByPath')->willReturn(Result::success());
        $processor = $this->processor('evaluated', lifecycle: $lifecycle, holdingShare: $this->share(false, $asked));

        $processor->processBatchPaths(['/mnt/share/Show/a.mkv', '/mnt/share/Show/b.mkv'], BatchMode::SINGLE, 'paths');
        $processor->flushDeferredResolutions();

        self::assertSame([0, 0, 2, 0, 0, 0], $this->counts());
        self::assertSame(1, $asked, 'the share is asked once for the run');
        $log = (string) $this->capture?->flushJobLogBuffer();
        self::assertStringContainsString(
            'The share /mnt/share stopped answering, so Tabularr could not reach /mnt/share/Show/b.mkv and left it as it is. '
            . 'Check that the server of the share is on and that the computer Tabularr runs on can reach it, then run the task again.',
            $log,
        );
        self::assertStringNotContainsString('File not found', $log);
    }

    /** A file the run does not find on a share that answers is gone, and is skipped as not found. */
    public function testAFileNotFoundOnAShareThatAnswersIsSkippedAsNotFound(): void
    {
        $asked = 0;
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatusByPath')->willReturn(Result::success());
        $processor = $this->processor('evaluated', lifecycle: $lifecycle, holdingShare: $this->share(true, $asked));

        $processor->processBatchPaths(['/mnt/share/Show/a.mkv'], BatchMode::SINGLE, 'paths');
        $processor->flushDeferredResolutions();

        self::assertSame([0, 1, 0, 0, 0, 0], $this->counts());
        self::assertSame(1, $asked);
    }

    /**
     * Reads the resolution and effect counters in a fixed order.
     * @return list<int>
     */
    private function counts(): array
    {
        return [
            $this->state->getTotalEvaluated(), $this->state->getTotalSkipped(), $this->state->getTotalFailed(),
            $this->state->getTotalChanged(), $this->state->getTotalMatched(), $this->state->getTotalWouldChange(),
        ];
    }
}

/** Returns controlled item results after taking the framework's mutation claim. */
final class LifecycleFixtureProcessor extends AbstractBatchProcessor
{
    public string $kind = 'evaluated';
    public ?ProcessorInterface $interruption = null;
    /** @var (\Closure(): void)|null Runs after each item, as a Stop that comes while a file is worked on. */
    public ?\Closure $afterItem = null;

    /**
     * Returns the configured result after acquiring the item's mutation claim.
     * @return Result<ProcessOutcome|null>
     */
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $taskRunFile->setDbIdentityResolver(static fn(): array => ['media_file_id' => 201]);
        if ($this->interruption !== null) {
            return $this->interruption->processItem($taskRunFile);
        }
        if ($this->kind === 'failure') {
            return Result::runtimeFailure('Item refused');
        }
        if ($this->kind === 'stopped') {
            $taskRunFile->setItemDataValue('__file_log', "The read was stopped\n");

            return Result::runtimeFailure('The read was stopped')->withFailureReason(\App\Core\Models\RunStop::Stop);
        }
        $outcome = match ($this->kind) {
            'changed', 'changedAtOnce' => ProcessOutcome::changed(needsUpdate: true),
            'matched' => ProcessOutcome::matched(),
            'wouldChange' => ProcessOutcome::wouldChange(),
            'skipped' => ProcessOutcome::skipped(),
            'failed' => ProcessOutcome::failed(),
            default => ProcessOutcome::evaluated(),
        };
        return Result::successWithObject($outcome);
    }

    protected function afterItemSuccess(TaskRunFile $taskRunFile, BatchContext $batch): void
    {
        if ($this->afterItem !== null) {
            ($this->afterItem)();
        }
        if ($this->kind === 'changedAtOnce') {
            $batch->reconcileItem($taskRunFile);
            $batch->reconcileItem($taskRunFile);
        }
    }
}

/** Writes nothing, and says each time it is asked to write the moves of files down ahead. */
#[Task(key: 'fixture-ahead-writing', label: 'Ahead Writing', writesFiles: false, mutatesFiles: false)]
final class AheadWritingFixtureProcessor extends AbstractBatchProcessor implements \App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface, WritesMovesAheadInterface
{
    /** @var list<string> */
    public array $events = [];

    /** @var list<?TaskResultRecorder> */
    public array $recorders = [];

    #[\Override]
    public function writeMovesAhead(array $paths, ?TaskResultRecorder $recorder): Result
    {
        $this->events[] = 'written ' . count($paths) . ' from ' . basename($paths[0]);
        $this->recorders[] = $recorder;

        return Result::success();
    }

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::noOp();
    }
}

/** Provides its own files and settles the ones it names, recording every path it processes. */
final class SettlingFixtureProcessor extends AbstractBatchProcessor implements ProvidesOwnFilesInterface
{
    /** @var array<string, ProcessOutcome> */
    public array $settled = [];

    /** @var list<string> */
    public array $processed = [];

    /** @return list<string> */
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        return array_keys($this->settled);
    }

    public function settledOutcome(string $path): ?ProcessOutcome
    {
        return $this->settled[$path] ?? null;
    }

    /** @return Result<ProcessOutcome|null> */
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $this->processed[] = $taskRunFile->getRealPath();

        return Result::successWithObject(ProcessOutcome::evaluated());
    }
}

/** Settles the found paths it names. */
final class FoundPathSettlingFixtureProcessor extends AbstractBatchProcessor implements SettlesFoundPathsInterface
{
    use NarrowsInBuffers;

    /** @var array<string, ProcessOutcome> */
    public array $settled = [];

    /** @var list<string> */
    public array $processed = [];

    public function beginNarrowing(): void {}

    public function narrowBuffer(array $files): array
    {
        return $files;
    }

    public function filesAfterNarrowing(): array
    {
        return [];
    }

    public function settlePath(string $path): ?ProcessOutcome
    {
        return $this->settled[$path] ?? null;
    }

    /** @return Result<ProcessOutcome|null> */
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $this->processed[] = $taskRunFile->getRealPath();

        return Result::successWithObject(ProcessOutcome::evaluated());
    }
}

/** Settles every path it provides as the library file it names. */
final class LibraryFileSettlingFixtureProcessor extends AbstractBatchProcessor implements SettlesLibraryFilesInterface
{
    /** @var array<string, ProcessOutcome> */
    public array $settled = [];

    /** @var array<string, SettledFile> */
    public array $files = [];

    /** @var list<string> */
    public array $processed = [];

    /** @return list<string> */
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        return array_keys($this->settled);
    }

    public function settledOutcome(string $path): ?ProcessOutcome
    {
        return $this->settled[$path] ?? null;
    }

    public function settledFile(string $path): ?SettledFile
    {
        return $this->files[$path] ?? null;
    }

    /** @return Result<ProcessOutcome|null> */
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $this->processed[] = $taskRunFile->getRealPath();

        return Result::successWithObject(ProcessOutcome::evaluated());
    }
}
