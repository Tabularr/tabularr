<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\TestCase;

final class RenameMoveListTest extends TestCase
{
    public function testRecordAppendsTheMoveToTheJobsGroup(): void
    {
        $repository = $this->createMock(TaskResultRepository::class);
        $repository->expects(self::once())->method('appendToGroupList')
            ->with(3, 'rename-moves', 'moves', ['old_path' => '/a/old.mkv', 'new_path' => '/a/new.mkv'])
            ->willReturn(Result::successWithInt(1));
        $recorder = new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 3);

        RenameMoveList::record($recorder, '/a/old.mkv', '/a/new.mkv');
        RenameMoveList::record(null, '/a/x.mkv', '/a/y.mkv');
    }

    /**
     * The video that left a name last is followed through its later moves, a sidecar's move and
     * a move from another name of the stem aside, though it went back to a name it had before.
     */
    public function testTheVideoThatLeftANameIsFoundWhereItIsNow(): void
    {
        $moves = [
            [1, ['old_path' => '/s/E02.mkv', 'new_path' => '/s/E07.mkv', 'item_id' => 4]],
            [2, ['old_path' => '/s/E02.mkv', 'new_path' => '/s/E03.mkv', 'item_id' => 5]],
            [2, ['old_path' => '/s/E02.en.srt', 'new_path' => '/s/E03.en.srt', 'sidecar_of' => '/s/E03.mkv']],
            [2, ['old_path' => '/s/E02 - Other.mkv', 'new_path' => '/s/E09.mkv']],
            [3, ['old_path' => '/s/E03.mkv', 'new_path' => '/t/E04.mkv', 'item_id' => 5]],
            [4, ['old_path' => '/t/E04.mkv', 'new_path' => '/s/E03.mkv', 'item_id' => 5]],
            [5, ['old_path' => '/s/E03.mkv', 'new_path' => '/u/E04.mkv', 'item_id' => 5]],
        ];
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('groupListItemsStartingWith')->willReturnCallback(static function (string $group, string $list, string $field, string $prefix) use ($moves): Result {
            $rows = [];
            foreach ($moves as $index => [$jobId, $item]) {
                if (is_string($item[$field] ?? null) && str_starts_with($item[$field], $prefix)) {
                    $rows[] = ['job_id' => $jobId, 'index' => $index, 'item' => $item, 'since' => 1_700_000_000 + $jobId];
                }
            }

            return Result::successWithArray($rows);
        });
        $recorder = new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 9);

        self::assertSame(['old_path' => '/s/E02.mkv', 'now' => '/u/E04.mkv', 'item_id' => 5, 'since' => 1_700_000_002], RenameMoveList::videoThatLeft($recorder, '/s/E02.mkv'), 'The run that left the name says since when.');
        self::assertSame(['old_path' => '/s/E02.mkv', 'now' => '/u/E04.mkv', 'item_id' => 5, 'since' => 1_700_000_002], RenameMoveList::videoThatLeft($recorder, '/s/E02.mp4'), 'Any video of the stem.');
        self::assertNull(RenameMoveList::videoThatLeft($recorder, '/s/E05.mkv'));
        self::assertNull(RenameMoveList::videoThatLeft(null, '/s/E02.mkv'));
    }

    /**
     * A title folder the run renamed after its files carries each of those files along, so the
     * undo finds them in the new folder and gives them their names back there.
     */
    public function testAFolderMoveCarriesTheEarlierMovesOfItsFilesAlong(): void
    {
        $values = [
            RenameMoveList::LIST_KEY => [
                ['old_path' => '/tv/show/a.mkv', 'new_path' => '/tv/show/Show - S01E01.mkv', 'item_id' => 4],
                ['old_path' => '/tv/show/a.srt', 'new_path' => '/tv/show/Show - S01E01.srt', 'sidecar_of' => '/tv/show/Show - S01E01.mkv'],
                ['old_path' => '/tv/other/b.mkv', 'new_path' => '/tv/other/B.mkv'],
            ],
            RenameMoveList::FOLDERS_KEY => [['old_path' => '/tv/show', 'new_path' => '/tv/Show (2020)']],
        ];

        self::assertSame([
            ['old_path' => '/tv/Show (2020)/a.mkv', 'new_path' => '/tv/Show (2020)/Show - S01E01.mkv', 'item_id' => 4],
            ['old_path' => '/tv/Show (2020)/a.srt', 'new_path' => '/tv/Show (2020)/Show - S01E01.srt', 'sidecar_of' => '/tv/Show (2020)/Show - S01E01.mkv'],
            ['old_path' => '/tv/other/b.mkv', 'new_path' => '/tv/other/B.mkv'],
        ], RenameMoveList::followingFolders(RenameMoveList::fromGroupValues($values), RenameMoveList::foldersFromGroupValues($values)));
        self::assertCount(3, RenameMoveList::fromGroupValues($values), 'A folder move is no file the undo counts.');
    }

    public function testFromGroupValuesKeepsOnlyCompleteMovesInOrder(): void
    {
        $moves = RenameMoveList::fromGroupValues(['moves' => [
            ['old_path' => '/a/1', 'new_path' => '/a/2'],
            ['old_path' => '', 'new_path' => '/a/3'],
            'not a move',
            ['old_path' => '/a/4'],
            ['old_path' => '/a/5', 'new_path' => '/a/6'],
        ]]);

        self::assertSame([
            ['old_path' => '/a/1', 'new_path' => '/a/2'],
            ['old_path' => '/a/5', 'new_path' => '/a/6'],
        ], $moves);
        self::assertSame([], RenameMoveList::fromGroupValues([]));
        self::assertSame([], RenameMoveList::fromGroupValues(['moves' => 'broken']));
    }

    /**
     * Every task Undo takes back writes its own moves or takes the contract that has the batch write
     * them, and every task that takes the contract is one Undo takes back.
     */
    public function testEveryTaskUndoTakesBackHasItsMovesWrittenDown(): void
    {
        $writesItsOwn = [\App\Tasks\User\Manage\RenameFiles::class, \App\Tasks\User\Rename\RenameFromTemplate::class, \App\Tasks\User\Rename\RenameToEpisodeOrder::class];
        $contracted = array_values(array_filter(
            array_map(static fn(\App\Tasks\Execution\Models\TaskDefinition $definition): string => $definition->getClassName(), (new \App\Tasks\Execution\TaskRegistry())->all()),
            static fn(string $class): bool => is_a($class, \App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface::class, true),
        ));
        sort($contracted);
        $listed = array_values(array_diff(RenameMoveList::TASK_CLASSES, $writesItsOwn));
        sort($listed);

        self::assertSame($listed, $contracted);
        foreach ($contracted as $class) {
            $source = '';
            foreach ([$class, ...array_values(class_parents($class) ?: [])] as $of) {
                if ($of !== \App\Tasks\Batch\Processors\AbstractBatchProcessor::class) {
                    $source .= (string) file_get_contents(dirname(__DIR__, 5) . '/src/' . str_replace('\\', '/', substr($of, strlen('App\\'))) . '.php');
                }
            }
            self::assertStringContainsString('$this->writeMovesForUndo(', $source, $class . ' writes its moves down before it makes them.');
        }
        self::assertSame([], array_values(array_diff(RenameMoveList::MOVING_TASK_CLASSES, RenameMoveList::TASK_CLASSES)));
    }
}
