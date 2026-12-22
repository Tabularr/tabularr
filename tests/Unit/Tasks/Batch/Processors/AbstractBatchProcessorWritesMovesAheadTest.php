<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Rename\SidecarMove;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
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
 * Mirrors: src/Tasks/Batch/Processors/AbstractBatchProcessor.php
 *
 * A task that knows where its files go writes the moves of a batch down before the first of them moves,
 * the Undo list with one sync, the Sonarr and Radarr records once, and the media servers' title folders
 * once, so a run killed at any point of the batch leaves every file that moved known to all three, and
 * each file's own step writes nothing more.
 */
final class AbstractBatchProcessorWritesMovesAheadTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array<int, array{string, array<array-key, mixed>, bool}> The list, the item, and whether it was synced, of each append, by its place. */
    private array $appended = [];

    private string $folder = '';

    private TaskResultRecorder $recorder;

    protected function setUp(): void
    {
        $this->folder = PathNormalizer::normalize($this->createTemporaryDirectory('moves-ahead'));
        foreach (['a', 'b', 'c'] as $name) {
            file_put_contents("{$this->folder}/$name.mkv", $name);
        }
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(/** @param array<string, mixed> $item */ function (int $jobId, string $group, string $list, array $item, bool $isSynced = false): Result {
            $this->appended[] = [$list, $item, $isSynced];

            return Result::success();
        });
        $repository->method('groupListItemsStartingWith')->willReturnCallback(function (string $group, string $list, string $field, string $prefix): Result {
            $rows = [];
            foreach ($this->appended as $index => [$of, $item]) {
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
        $this->recorder = new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
    }

    public function testABatchIsWrittenDownWithOneSyncOfEachBeforeAnyOfItsFilesMoves(): void
    {
        $task = $this->task();

        self::assertTrue($task->writeMovesAhead($this->paths(), $this->recorder)->isSuccess());

        self::assertSame($this->planned(), $this->moves());
        self::assertSame(1, count(array_filter($this->appended, static fn(array $append): bool => $append[0] === RenameMoveList::LIST_KEY && $append[2])), 'one sync for the Undo list');
        self::assertSame([$this->planned()], $task->kept, 'one write of the records');
        self::assertSame([$this->plannedPairs()], $task->announced, 'one write of the title folders');
    }

    /**
     * A run killed at any point of the batch leaves every file that moved in the Undo list on the disk,
     * which is every append up to the last synced one, and in the records and the title folders, which
     * were written whole before the first file moved.
     */
    public function testARunKilledAtAnyPointOfTheBatchKnowsEveryFileThatMoved(): void
    {
        $task = $this->task();
        self::assertTrue($task->writeMovesAhead($this->paths(), $this->recorder)->isSuccess());
        $moved = [];
        foreach ($this->paths() as $path) {
            $this->process($task, $path, function () use ($path, &$moved): void {
                self::assertSame($this->planned(), $this->onTheDisk(), 'before ' . basename($path) . ' moves');
                rename($path, $this->planned()[$path]);
                $moved[] = $path;
                foreach ($moved as $one) {
                    self::assertArrayHasKey($one, $this->onTheDisk(), basename($one) . ' once ' . basename($path) . ' moved');
                }
            });
        }

        self::assertSame($this->planned(), $this->moves(), 'each file writes nothing more');
        self::assertSame(1, count(array_filter($this->appended, static fn(array $append): bool => $append[0] === RenameMoveList::LIST_KEY && $append[2])));
    }

    /** A file the run left before it reached the task is taken out again, as a move that was not made is. */
    public function testTheMovesABatchDidNotMakeLeaveTheList(): void
    {
        $task = $this->task();
        self::assertTrue($task->writeMovesAhead($this->paths(), $this->recorder)->isSuccess());
        $first = $this->paths()[0];
        $this->process($task, $first, fn() => rename($first, $this->planned()[$first]));

        $task->settleMovesAhead();

        self::assertSame([$first => $this->planned()[$first]], $this->moves());
    }

    /** A file that gets another name than the one written ahead is written down at that name, synced, and the other goes. */
    public function testAFileThatGetsAnotherNameIsWrittenDownAtIt(): void
    {
        $task = $this->task();
        self::assertTrue($task->writeMovesAhead($this->paths(), $this->recorder)->isSuccess());
        $first = $this->paths()[0];
        $task->renamedTo[$first] = "{$this->folder}/a (1).moved";
        $this->process($task, $first, static fn() => rename($first, "{$first}-gone"));

        self::assertSame("{$this->folder}/a (1).moved", $this->moves()[$first] ?? null);
        self::assertSame([RenameMoveList::LIST_KEY, ['old_path' => $first, 'new_path' => "{$this->folder}/a (1).moved"], true], end($this->appended));
        $ofFirst = array_filter($this->appended, static fn(array $append): bool => $append[0] === RenameMoveList::LIST_KEY && ($append[1]['old_path'] ?? '') === $first);
        self::assertCount(1, $ofFirst, 'the move written ahead under the name the file did not get is taken out');
    }

    /**
     * The sidecars a task wrote down to follow its video go into the list in the same write as the video's
     * move, before the video's synced move, so a run killed after they moved knows them, and the batch does
     * not write them again. A sidecar the step did not move leaves the list again.
     */
    public function testTheSidecarsGoIntoTheListInTheSameWriteAsTheirVideo(): void
    {
        file_put_contents("{$this->folder}/a.en.srt", 'a');
        file_put_contents("{$this->folder}/a.nfo", 'a');
        $task = $this->task();
        $task->sidecars = [new SidecarMove("{$this->folder}/a.en.srt", "{$this->folder}/a.moved.en.srt"), new SidecarMove("{$this->folder}/a.nfo", "{$this->folder}/a.moved.nfo")];
        $first = $this->paths()[0];
        $this->process($task, $first, function () use ($first): void {
            self::assertSame([
                [RenameMoveList::LIST_KEY, ['old_path' => "{$this->folder}/a.en.srt", 'new_path' => "{$this->folder}/a.moved.en.srt", RenameMoveList::SIDECAR_OF_KEY => "{$this->folder}/a.moved"], false],
                [RenameMoveList::LIST_KEY, ['old_path' => "{$this->folder}/a.nfo", 'new_path' => "{$this->folder}/a.moved.nfo", RenameMoveList::SIDECAR_OF_KEY => "{$this->folder}/a.moved"], false],
                [RenameMoveList::LIST_KEY, ['old_path' => $first, 'new_path' => "{$this->folder}/a.moved"], true],
            ], array_values(array_filter($this->appended, static fn(array $append): bool => $append[0] === RenameMoveList::LIST_KEY)), 'one synced write, the video last');
            rename($first, "{$this->folder}/a.moved");
            rename("{$this->folder}/a.en.srt", "{$this->folder}/a.moved.en.srt");
        });

        self::assertSame(["{$this->folder}/a.en.srt" => "{$this->folder}/a.moved.en.srt", $first => "{$this->folder}/a.moved"], $this->moves(), 'the subtitle that moved stays once, the NFO file that stayed leaves');
        self::assertCount(2, array_filter($this->appended, static fn(array $append): bool => $append[0] === RenameMoveList::LIST_KEY));
    }

    public function testADryRunAndATaskThatKnowsNothingAheadWriteNothing(): void
    {
        self::assertTrue($this->task(dryRun: true)->writeMovesAhead($this->paths(), $this->recorder)->isNoOp());
        $task = $this->task();
        $task->knowsAhead = false;
        self::assertTrue($task->writeMovesAhead($this->paths(), $this->recorder)->isNoOp());

        self::assertSame([], $this->appended);
        self::assertSame([], $task->kept);
        self::assertSame([], $task->announced);
    }

    private function task(bool $dryRun = false): AheadFixtureTask
    {
        $logger = new SpyLogger();
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn($dryRun);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($options);

        return new AheadFixtureTask($config, $logger, new ResultHandler($logger));
    }

    /** @return list<string> */
    private function paths(): array
    {
        return ["{$this->folder}/a.mkv", "{$this->folder}/b.mkv", "{$this->folder}/c.mkv"];
    }

    /** @return array<string, string> */
    private function planned(): array
    {
        return array_combine($this->paths(), array_map(static fn(string $path): string => substr($path, 0, -4) . '.moved', $this->paths()));
    }

    /** @return list<array{string, string}> */
    private function plannedPairs(): array
    {
        $pairs = [];
        foreach ($this->planned() as $oldPath => $newPath) {
            $pairs[] = [$oldPath, $newPath];
        }

        return $pairs;
    }

    /** @return array<string, string> Every move in the Undo list, by its old path. */
    private function moves(): array
    {
        $moves = [];
        foreach ($this->appended as [$list, $item]) {
            if ($list === RenameMoveList::LIST_KEY) {
                $moves[RowCast::string($item['old_path'] ?? null)] = RowCast::string($item['new_path'] ?? null);
            }
        }

        return $moves;
    }

    /** @return array<string, string> The moves of the Undo list a killed run leaves on the disk, which are those up to the last synced append. */
    private function onTheDisk(): array
    {
        $last = null;
        foreach ($this->appended as $index => [, , $isSynced]) {
            if ($isSynced) {
                $last = $index;
            }
        }
        $moves = [];
        foreach ($this->appended as $index => [$list, $item]) {
            if ($last !== null && $index <= $last && $list === RenameMoveList::LIST_KEY) {
                $moves[RowCast::string($item['old_path'] ?? null)] = RowCast::string($item['new_path'] ?? null);
            }
        }

        return $moves;
    }

    /** Runs the task on the file, whose step writes its move down for Undo as a moving task does and then calls `$move`. */
    private function process(AheadFixtureTask $task, string $path, \Closure $move): void
    {
        $task->move = $move;
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn($path);
        $outcomes = [];
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn([$taskRunFile]);
        $batch->method('shouldContinueBatch')->willReturn(true);
        $batch->method('getResultRecorder')->willReturn($this->recorder);
        $batch->method('setOutcome')->willReturnCallback(static function (TaskRunFile $item, ProcessOutcome $outcome) use (&$outcomes): void {
            $outcomes[spl_object_id($item)] = $outcome;
        });
        $batch->method('getOutcome')->willReturnCallback(static fn(TaskRunFile $item): ?ProcessOutcome => $outcomes[spl_object_id($item)] ?? null);
        $task->processBatch($batch);
    }
}

#[Task(key: 'fixture-writes-moves-ahead', label: 'Writing Moves Ahead', writesFiles: false, mutatesFiles: false)]
final class AheadFixtureTask extends AbstractBatchProcessor implements \App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface, WritesMovesAheadInterface
{
    public bool $knowsAhead = true;

    /** @var array<string, string> The new path a file gets in its own step where it is not the one planned. */
    public array $renamedTo = [];

    /** @var list<array<string, string>> */
    public array $kept = [];

    /** @var list<list<array{string, string}>> */
    public array $announced = [];

    public ?\Closure $move = null;

    /** @var list<SidecarMove> The sidecars the step writes down to follow the video. */
    public array $sidecars = [];

    #[\Override]
    protected function movesAheadOf(array $paths): array
    {
        if (!$this->knowsAhead) {
            return [];
        }
        $moves = [];
        foreach ($paths as $path) {
            $moves[$path] = substr($path, 0, -4) . '.moved';
        }

        return $moves;
    }

    /** @return Result<null> */
    #[\Override]
    protected function keepRecordsAhead(array $moves): Result
    {
        $this->kept[] = $moves;

        return Result::success();
    }

    #[\Override]
    protected function announceMovesAhead(array $moves): void
    {
        $this->announced[] = $moves;
    }

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        $newPath = $this->renamedTo[$path] ?? substr($path, 0, -4) . '.moved';
        $written = $this->writeMovesForUndo([$path => $newPath], $this->sidecars);
        if ($written->isFailure()) {
            return $written;
        }
        ($this->move ?? static fn(): null => null)();
        if (isset($this->renamedTo[$path])) {
            rename("{$path}-gone", $newPath);
        }

        $moved = array_values(array_filter($this->sidecars, static fn(SidecarMove $sidecar): bool => is_file($sidecar->newPath)));

        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->withOutputs([new OutputFile($newPath, OutputKind::Move), ...OutputFile::movedSidecars($moved)])->report(FileReport::summary('Moved'))->build());
    }
}
