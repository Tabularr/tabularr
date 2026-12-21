<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarMove;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\KeepsItsOwnUndoListInterface;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The batch writes down each move of a task that takes {@see RecordsMovesForUndoInterface}, as the
 * rename tasks write their own, so the run's Undo puts each file back, and writes nothing for a task
 * that does not take it or for a dry run.
 */
final class AbstractBatchProcessorRecordsMovesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array<int, array{string, string, array<array-key, mixed>}> The group, the list, and the item of each append. */
    private array $appended = [];

    /** The folder the moves of {@see WritingFirstFixtureTask} are made in. */
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = PathNormalizer::normalize($this->createTemporaryDirectory('moves-for-undo'));
        file_put_contents($this->folder . '/a.mkv', 'a');
    }

    /** A move is on the disk before the file moves, and the result of the file does not write it twice. */
    public function testAMoveWrittenDownBeforeItIsMadeIsInTheListOnce(): void
    {
        $seen = [];
        $this->runWith(WritingFirstFixtureTask::class, $this->folder . '/a.mkv', $this->moved(), function () use (&$seen): void {
            $seen = $this->moves();
            rename($this->folder . '/a.mkv', $this->folder . '/b.mkv');
        });

        $move = ['old_path' => $this->folder . '/a.mkv', 'new_path' => $this->folder . '/b.mkv'];
        self::assertSame([$move], $seen);
        self::assertSame([$move], $this->moves());
    }

    /** A move that failed leaves the list, and one whose later step failed stays, because the file is at its new path. */
    public function testAMoveThatWasNotMadeLeavesTheList(): void
    {
        $this->runWith(WritingFirstFixtureTask::class, $this->folder . '/a.mkv', null, static function (): void {});
        self::assertSame([], $this->moves());

        $this->runWith(WritingFirstFixtureTask::class, $this->folder . '/a.mkv', null, fn() => rename($this->folder . '/a.mkv', $this->folder . '/b.mkv'));
        self::assertCount(1, $this->moves());
    }

    /** A task that threw before the file moved leaves nothing for Undo either. */
    public function testAMoveThatATaskThrewBeforeLeavesTheList(): void
    {
        $this->expectException(\DivisionByZeroError::class);
        try {
            $this->runWith(WritingFirstFixtureTask::class, $this->folder . '/a.mkv', null, static fn(): int => intdiv(1, 0));
        } finally {
            self::assertSame([], $this->moves());
        }
    }

    private function moved(): ProcessOutcome
    {
        return (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile($this->folder . '/b.mkv', OutputKind::Move))->report(FileReport::summary('Renamed'))->build();
    }

    /** @return list<array<array-key, mixed>> */
    private function moves(): array
    {
        return array_values(array_map(static fn(array $append): array => $append[2], array_filter($this->appended, static fn(array $append): bool => $append[1] === RenameMoveList::LIST_KEY)));
    }

    public function testAMoveAndTheSidecarsThatFollowedItAreWrittenDown(): void
    {
        $this->runWith(RecordingFixtureTask::class, '/tv/Show/Show S01E06.mkv', (new ProcessOutcomeBuilder())->markChanged()->withOutputs([
            new OutputFile('/tv/Show/Season 01/Show S01E06.mkv', OutputKind::Move),
            ...OutputFile::movedSidecars([new SidecarMove('/tv/Show/Show S01E06.en.srt', '/tv/Show/Season 01/Show S01E06.en.srt')]),
        ])->report(FileReport::summary('Moved into Season 01'))->build());

        self::assertSame([
            [RenameMoveList::GROUP_KEY, RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]],
            [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/tv/Show/Show S01E06.mkv', 'new_path' => '/tv/Show/Season 01/Show S01E06.mkv']],
            [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/tv/Show/Show S01E06.en.srt', 'new_path' => '/tv/Show/Season 01/Show S01E06.en.srt', RenameMoveList::SIDECAR_OF_KEY => '/tv/Show/Season 01/Show S01E06.mkv']],
        ], $this->appended);
    }

    /** A sidecar renamed beside a video that kept its name has no move of a video to follow, so it is written down as a move of its own. */
    public function testASidecarRenamedBesideAVideoThatStayedIsWrittenDownOnItsOwn(): void
    {
        $this->runWith(RecordingFixtureTask::class, '/tv/Show/Show S01E06.mkv', (new ProcessOutcomeBuilder())->markChanged()
            ->withOutputs(OutputFile::movedSidecars([new SidecarMove('/tv/Show/Show S01E06.en’.srt', '/tv/Show/Show S01E06.en.srt')]))
            ->report(FileReport::summary('Replaced special characters in the name of 1 sidecar'))->build());

        self::assertSame([[RenameMoveList::GROUP_KEY, RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]], [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/tv/Show/Show S01E06.en’.srt', 'new_path' => '/tv/Show/Show S01E06.en.srt']]], $this->appended);
    }

    /** A file a rename registers anew, as a subtitle the library did not hold, is written down as it moved. */
    public function testAFileRegisteredUnderItsNewNameIsWrittenDownWhenItLeftItsOldName(): void
    {
        $this->runWith(RecordingFixtureTask::class, '/gone/Show S01E06.srt', (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile('/gone/Show S01E06.en.srt', OutputKind::AddIndependent))
            ->report(FileReport::summary('Renamed to Show S01E06.en.srt'))->build());

        self::assertSame([[RenameMoveList::GROUP_KEY, RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]], [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/gone/Show S01E06.srt', 'new_path' => '/gone/Show S01E06.en.srt']]], $this->appended);
    }

    public function testATaskWithoutTheContractAndADryRunWriteNothing(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile('/tv/Show/Season 01/a.mkv', OutputKind::Move))->report(FileReport::summary('Moved'))->build();

        $this->runWith(PlainMovingFixtureTask::class, '/tv/Show/a.mkv', $outcome);
        $this->runWith(RecordingFixtureTask::class, '/tv/Show/a.mkv', (new ProcessOutcomeBuilder())->markWouldChange()->withOutput(new OutputFile('/tv/Show/Season 01/a.mkv', OutputKind::Move))->report(FileReport::summary('Would move'))->build(), dryRun: true);
        $this->runWith(KeepingItsOwnListFixtureTask::class, '/tv/Show/a.mkv', null, dryRun: true);

        self::assertSame([], $this->appended);
    }

    /**
     * A task that writes its list for Undo itself, as Rename from Template does through Rename Files,
     * has the batch write down whether the run asks connections to rescan before its first file, so its
     * Undo asks the servers as the run did when the run took the choice from its option tiers.
     */
    public function testARunThatKeepsItsOwnListWritesDownWhetherItAskedConnections(): void
    {
        $this->runWith(KeepingItsOwnListFixtureTask::class, '/movies/Film.mkv', (new ProcessOutcomeBuilder())->markChanged()->report(FileReport::summary('Renamed'))->build(), asks: true);

        self::assertSame([
            [RenameMoveList::GROUP_KEY, RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => true]],
            [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/movies/Film.mkv', 'new_path' => '/movies/Film (2001).mkv']],
        ], $this->appended);
    }

    /** Every task whose runs Undo puts back writes down whether the run asked connections, through one of the two contracts. */
    public function testEveryTaskUndoReadsWritesDownWhetherItAskedConnections(): void
    {
        foreach (RenameMoveList::TASK_CLASSES as $class) {
            self::assertTrue(
                is_subclass_of($class, RecordsMovesForUndoInterface::class) || is_subclass_of($class, KeepsItsOwnUndoListInterface::class),
                $class . ' writes down whether its run asked connections to rescan.',
            );
        }
    }

    /**
     * @param class-string<RecordingFixtureTask|PlainMovingFixtureTask|WritingFirstFixtureTask|KeepingItsOwnListFixtureTask> $class
     * @param ?\Closure(): mixed $moves What a {@see WritingFirstFixtureTask} does once the move is written down.
     */
    private function runWith(string $class, string $path, ?ProcessOutcome $outcome, ?\Closure $moves = null, bool $asks = false, bool $dryRun = false): void
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isAskConnectionsToRescan')->willReturn($asks);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $config->method('runOptions')->willReturn($runOptions);
        $task = new $class($config, $logger, new ResultHandler($logger));
        $task->result = $outcome === null ? Result::fileSystemFailure('Could not rename the file') : Result::successWithObject($outcome);
        if ($task instanceof WritingFirstFixtureTask) {
            $task->moves = $moves;
        }
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(/** @param array<string, mixed> $item */ function (int $jobId, string $group, string $list, array $item): Result {
            $this->appended[] = [$group, $list, $item];

            return Result::success();
        });
        $repository->method('groupListItemsStartingWith')->willReturnCallback(function (string $group, string $list, string $field, string $prefix): Result {
            $rows = [];
            foreach ($this->appended as $index => [, $of, $item]) {
                if ($of === $list && ($item[$field] ?? '') === $prefix) {
                    $rows[] = ['job_id' => 7, 'index' => $index, 'item' => $item, 'since' => null];
                }
            }

            return Result::successWithArray($rows);
        });
        $repository->method('rewriteGroupListItem')->willReturnCallback(function (int $jobId, string $group, string $list, int $position): Result {
            unset($this->appended[$position]);

            return Result::successWithInt(1);
        });
        $recorder = new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);

        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn($path);
        $outcomes = [];
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn([$taskRunFile]);
        $batch->method('shouldContinueBatch')->willReturn(true);
        $batch->method('getResultRecorder')->willReturn($recorder);
        $batch->method('setOutcome')->willReturnCallback(
            static function (TaskRunFile $item, ProcessOutcome $outcome) use (&$outcomes): void {
                $outcomes[spl_object_id($item)] = $outcome;
            },
        );
        $batch->method('getOutcome')->willReturnCallback(
            static fn(TaskRunFile $item): ?ProcessOutcome => $outcomes[spl_object_id($item)] ?? null,
        );
        $task->processBatch($batch);
    }
}

#[Task(key: 'fixture-records-moves', label: 'Recording Moves', writesFiles: false, mutatesFiles: false)]
final class RecordingFixtureTask extends AbstractBatchProcessor implements RecordsMovesForUndoInterface
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result ?? Result::noOp();
    }
}

#[Task(key: 'fixture-writes-first', label: 'Writing First', writesFiles: false, mutatesFiles: false)]
final class WritingFirstFixtureTask extends AbstractBatchProcessor implements RecordsMovesForUndoInterface
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    /** @var ?\Closure(): mixed */
    public ?\Closure $moves = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $written = $this->writeMovesForUndo([$taskRunFile->getRealPath() => dirname($taskRunFile->getRealPath()) . '/b.mkv']);
        if ($written->isFailure()) {
            return $written;
        }
        ($this->moves ?? static fn(): null => null)();

        return $this->result ?? Result::noOp();
    }
}

#[Task(key: 'fixture-plain-moves', label: 'Plain Moves', writesFiles: false, mutatesFiles: false)]
final class PlainMovingFixtureTask extends AbstractBatchProcessor
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result ?? Result::noOp();
    }
}

#[Task(key: 'fixture-keeps-its-own-list', label: 'Keeping Its Own List', writesFiles: false, mutatesFiles: false)]
final class KeepingItsOwnListFixtureTask extends AbstractBatchProcessor implements KeepsItsOwnUndoListInterface
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if (!$this->runOptions->isDryRun()) {
            RenameMoveList::record($this->getResultRecorder(), $taskRunFile->getRealPath(), '/movies/Film (2001).mkv');
        }

        return $this->result ?? Result::noOp();
    }
}
