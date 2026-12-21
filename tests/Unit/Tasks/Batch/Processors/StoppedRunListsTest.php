<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedRenameRunRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\StoppedRename;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Processors\StoppedRunLists;
use App\Tasks\Batch\Processors\StoppedRunRecord;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\BuildsStoppedMoveLibraryRows;
use Tests\Support\Library\FinishesStoppedRenames;
use Tests\Support\Library\OwedRenameRunsFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run whose worker was killed after a rename reached the disk and before the run changed the library
 * leaves files at their new names and library rows at the old ones. Finish Stopped Renames reads the run's
 * list for Undo and has the row of each rename the disk shows made follow its file, for a video with
 * subtitles and one without, in every task that writes an Undo list. A rename the disk does not show
 * made keeps its row, and no row is deleted.
 */
final class StoppedRunListsTest extends LibraryMutationDatabaseTest
{
    use BuildsStoppedMoveLibraryRows;
    use CreatesTemporaryDirectories;
    use FinishesStoppedRenames;

    private const int JOB = 41;

    private const int MTIME = 1_700_000_000;

    private string $folder;

    private RuntimeProcessContext $process;

    private OwedRenameRunRepository $runs;

    /** @var array<string, mixed> The run's list for Undo, as the database gives it back. */
    private array $list = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = PathNormalizer::normalize($this->createTemporaryDirectory('stopped-run-lists'));
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Show', '" . \SQLite3::escapeString($this->folder) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        foreach ([10, 11, 12, 13] as $item) {
            $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ($item, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        }
        $this->process = new RuntimeProcessContext();
        $this->runs = OwedRenameRunsFactory::over($this->main, $this->process);
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function tasksAndSidecars(): iterable
    {
        foreach (RenameMoveList::TASK_CLASSES as $class) {
            foreach (['no subtitle', 'a subtitle the run wrote down', 'a subtitle the run renamed and did not write down yet'] as $subtitle) {
                yield substr($class, strrpos($class, '\\') + 1) . ', ' . $subtitle => [$class, $subtitle];
            }
        }
    }

    /**
     * @param class-string $task
     */
    #[DataProvider('tasksAndSidecars')]
    public function testTheRowsOfAKilledRunsRenamesFollowTheirFiles(string $task, string $subtitle): void
    {
        $moving = in_array($task, RenameMoveList::MOVING_TASK_CLASSES, true);
        $to = $moving ? $this->folder . '/Season 01' : $this->folder;
        if ($moving) {
            mkdir($to);
        }
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $to . '/Show - S01E01 New';
        $videoId = $this->seedFile($old . '.mkv', 'video one', 10);
        $subtitleId = $subtitle === 'no subtitle' ? 0 : $this->seedFile($old . '.en.srt', 'subtitle one', 10);
        $this->seedFile($this->folder . '/Show - S01E02 Old.mkv', 'video two', 11);
        $video = ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'] + ($task === RenameToEpisodeOrder::class ? [RenameMoveList::ITEM_KEY => 10, RenameMoveList::LINES_KEY => [$old . '.mkv' => '1:1']] : []);
        $this->runStarts($task, [
            $video,
            ...$subtitle === 'a subtitle the run wrote down' ? [['old_path' => $old . '.en.srt', 'new_path' => $new . '.en.srt', RenameMoveList::SIDECAR_OF_KEY => $new . '.mkv']] : [],
            ['old_path' => $this->folder . '/Show - S01E02 Old.mkv', 'new_path' => $to . '/Show - S01E02 New.mkv'],
        ]);
        // The worker renamed the first video and its subtitle and was killed before it changed the library
        // and before it renamed the second video.
        rename($old . '.mkv', $new . '.mkv');
        if ($subtitleId > 0) {
            rename($old . '.en.srt', $new . '.en.srt');
        }
        $this->killed();
        $record = $this->createMock(StoppedRunRecord::class);
        $record->expects($subtitle === 'a subtitle the run renamed and did not write down yet' ? self::once() : self::never())->method('writeBesideForUndo')
            ->with(self::JOB, self::anything(), [$old . '.mkv' => $new . '.mkv'], [$old . '.mkv' => [new SidecarMove($old . '.en.srt', $new . '.en.srt')]]);

        $renames = $this->finish($record);

        $live = $this->liveRows();
        self::assertSame(10, $live[$new . '.mkv'] ?? null, 'the video keeps its item at its new name');
        self::assertArrayNotHasKey($old . '.mkv', $live);
        if ($subtitleId > 0) {
            self::assertSame(10, $live[$new . '.en.srt'] ?? null, 'the subtitle follows its video');
            self::assertArrayNotHasKey($old . '.en.srt', $live);
        }
        self::assertSame(11, $live[$this->folder . '/Show - S01E02 Old.mkv'] ?? null, 'a rename the disk does not show made keeps its row');
        self::assertCount($subtitleId > 0 ? 3 : 2, $live, 'no row is deleted');
        self::assertSame([['id' => $videoId, 'deleted_reason' => $moving ? 'moved' : 'renamed']], $this->rows('SELECT id, deleted_reason FROM media_files WHERE id = ' . $videoId), 'the old row is set aside as a rename the library scan finds is');
        self::assertEquals(
            [new StoppedRename(self::JOB, [$old . '.mkv' => $new . '.mkv'] + ($subtitleId > 0 ? [$old . '.en.srt' => $new . '.en.srt'] : []), 0, null, true, false, [], true)],
            $renames,
        );
        self::assertCount(0, $this->runRows(), 'the run is done with');
    }

    /** The case of 855 on lab guest 1624: a rename that changes only the letter case, of a video without subtitles. */
    public function testALetterCaseRenameOfAVideoFollowsIt(): void
    {
        $old = $this->folder . '/Case Clip (2020).mkv';
        $new = $this->folder . '/CASE CLIP (2020).mkv';
        $this->seedFile($old, 'case clip', 12);
        $this->runStarts(\App\Tasks\User\Manage\RenameFiles::class, [['old_path' => $old, 'new_path' => $new]]);
        rename($old, $this->folder . '/case-only');
        rename($this->folder . '/case-only', $new);
        $this->killed();

        $this->finish();

        self::assertSame([$new => 12], $this->liveRows());
    }

    /** A run that is still at work, as another worker's is, keeps its record and its rows. */
    public function testARunThatStillWorksIsLeftToItself(): void
    {
        $old = $this->folder . '/Show - S01E03 Old.mkv';
        $this->seedFile($old, 'video three', 12);
        $this->runStarts(\App\Tasks\User\Manage\RenameFiles::class, [['old_path' => $old, 'new_path' => $this->folder . '/Show - S01E03 New.mkv']]);
        rename($old, $this->folder . '/Show - S01E03 New.mkv');

        self::assertSame([], $this->finish());
        self::assertSame([$old => 12], $this->liveRows());
        self::assertCount(1, $this->runRows());
    }

    /**
     * A file the library lists at the new name already keeps that row, and so does the file it lists by the old
     * name, because a reader that knows only the two names cannot tell which row is whose, as after files traded
     * names. The next library scan reads both.
     */
    public function testARenameToANameTheLibraryListsIsLeftToTheScan(): void
    {
        $one = $this->folder . '/Show - S01E01.mkv';
        $two = $this->folder . '/Show - S01E02.mkv';
        $this->seedFile($one, 'video one', 10);
        $this->seedFile($two, 'the video of two', 11);
        $this->runStarts(\App\Tasks\User\Manage\RenameFiles::class, [['old_path' => $one, 'new_path' => $two], ['old_path' => $two, 'new_path' => $this->folder . '/Show - S01E03.mkv']]);
        rename($two, $this->folder . '/Show - S01E03.mkv');
        rename($one, $two);
        $this->killed();

        $this->finish();

        self::assertSame([$one => 10, $two => 11], $this->liveRows());
    }

    /** The run of a task that writes no Undo list leaves no record, and a run that ends whole deletes its own. */
    public function testOnlyARunThatEndsBeforeItsEndLeavesItsRecord(): void
    {
        $lists = $this->runLists(self::createStub(TaskResultRepository::class));
        $lists->begin(self::JOB, \App\Tasks\User\Manage\CopyFiles::class);
        self::assertCount(0, $this->runRows());

        $lists->begin(self::JOB, \App\Tasks\User\Manage\RenameFiles::class);
        self::assertCount(1, $this->runRows());
        $lists->end(true);
        self::assertCount(0, $this->runRows());

        $lists->begin(self::JOB, \App\Tasks\User\Manage\RenameFiles::class);
        $lists->end(false);
        $rows = $this->runRows();
        self::assertCount(1, $rows);
        $row = $rows[0] ?? null;
        self::assertInstanceOf(\App\Library\Rename\OwedRenameRun::class, $row);
        self::assertSame(0, $row->writer->pid, 'a run that threw hands its record on, because its worker goes on');
        self::assertSame(self::JOB, $row->note->jobId);
    }

    /**
     * The run begins as {@see \App\Tasks\Batch\Processors\BatchProcessor} begins it, with its list written down
     * before each rename.
     *
     * @param class-string $task
     * @param list<array<string, mixed>> $moves
     */
    private function runStarts(string $task, array $moves): void
    {
        $this->list = [RenameMoveList::LIST_KEY => $moves];
        $this->process->beginRun(self::JOB, true);
        $this->recovery()->beginRun(self::JOB, $task);
    }

    /** The worker is killed: the run neither ends nor hands its record on, and its process is gone. */
    private function killed(): void
    {
        $this->process->endRun();
        foreach ($this->runRows() as $run) {
            self::assertTrue($this->runs->rows->takeOver($run->id, $run->writer, new ProcessIdentity(0, ''))->getValue());
        }
    }

    /** @return list<StoppedRename> What Finish Stopped Renames finds, as its task runs it. */
    private function finish(?StoppedRunRecord $record = null): array
    {
        return $this->recovery($record)->finish(7, dueOnly: true);
    }

    private function recovery(?StoppedRunRecord $record = null): StoppedSidecarMoves
    {
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValues')->willReturnCallback(fn(int $jobId, string $group): Result => Result::successWithArray($jobId === self::JOB && $group === RenameMoveList::GROUP_KEY ? $this->list : []));
        $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        $libraryRows = $this->libraryRows();

        return self::stoppedRenames(OwedSidecarMovesFactory::repository(), results: $results, libraryRows: $libraryRows, runLists: $this->runLists($results, $libraryRows, $record));
    }

    private function runLists(TaskResultRepository $results, ?StoppedMoveLibraryRows $libraryRows = null, ?StoppedRunRecord $record = null): StoppedRunLists
    {
        $logger = new SpyLogger();

        return new StoppedRunLists(
            $this->runs,
            $results,
            $libraryRows ?? $this->libraryRows(),
            $record ?? self::createStub(StoppedRunRecord::class),
            self::stoppedFolders(),
            new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler($logger), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository()),
            new ResultHandler($logger),
            $logger,
        );
    }

    private function libraryRows(): StoppedMoveLibraryRows
    {
        return $this->stoppedMoveLibraryRows($this->main, $this->logger, $this->folder);
    }

    /** @return list<\App\Library\Rename\OwedRenameRun> */
    private function runRows(): array
    {
        $rows = $this->runs->all();
        self::assertTrue($rows->isSuccess());

        return $rows->getValue();
    }

    /** @return array<string, int> The item of each live row, by its path. */
    private function liveRows(): array
    {
        $live = [];
        foreach ($this->rows('SELECT file_path, media_item_id FROM media_files WHERE deleted_at IS NULL ORDER BY file_path') as $row) {
            $live[\App\Core\Utils\RowCast::string($row['file_path'] ?? '')] = \App\Core\Utils\RowCast::int($row['media_item_id'] ?? 0);
        }

        return $live;
    }

    /** Writes the file and its live row of the item `$item`, and gives the row's id. */
    private function seedFile(string $path, string $contents, int $item): int
    {
        file_put_contents($path, $contents);
        touch($path, self::MTIME);
        $this->exec(sprintf(
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (%d, '%s', '%s', '%s', %d, %d, '2026-01-01 00:00:00')",
            $item,
            \SQLite3::escapeString($path),
            \SQLite3::escapeString(basename($path)),
            pathinfo($path, PATHINFO_EXTENSION),
            strlen($contents),
            self::MTIME,
        ));

        return (int) $this->db->querySingle('SELECT last_insert_rowid()');
    }
}
