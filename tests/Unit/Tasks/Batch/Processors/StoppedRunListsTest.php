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
use App\Tasks\Batch\Processors\StoppedRenameFolders;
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
        // The library follows a title folder through every store that names its paths, the runtime ones too.
        \Tests\Support\RuntimeAttachment::ensure($this->db);
        (new \App\Core\Database\Schema\RuntimeSchema())->ensure($this->db);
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

    /** @return iterable<string, array{string}> The two steps of 872's case-only rename on a share that tells no letter case apart where a stop left a file at its temporary name. */
    public static function caseRenameStops(): iterable
    {
        yield 'step 15, the video at its temporary name and its subtitle at its old name' => ['video'];
        yield 'step 17, the video at its new name and its subtitle at its temporary name' => ['subtitle'];
    }

    /**
     * On a share that tells no letter case apart, a case-only rename goes through a temporary name in the
     * same folder, and a run stopped between the two renames leaves the file under that name, with the
     * library listing it by the old one. Finish Stopped Renames gives the file the new name the run's list
     * gives it, the subtitle follows the video, and the library lists both by their new names.
     */
    #[DataProvider('caseRenameStops')]
    public function testACaseOnlyRenameStoppedAtItsTemporaryNameGetsItsNewName(string $stoppedAt): void
    {
        $old = $this->folder . '/Case Clip (2020)';
        $new = $this->folder . '/CASE CLIP (2020)';
        $this->seedFile($old . '.mkv', 'case clip', 12);
        $this->seedFile($old . '.en.srt', 'case clip subtitle', 12);
        $this->runStarts(\App\Tasks\User\Manage\RenameFiles::class, [
            ['old_path' => $old . '.en.srt', 'new_path' => $new . '.en.srt', RenameMoveList::SIDECAR_OF_KEY => $new . '.mkv'],
            ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'],
        ]);
        $owed = OwedSidecarMovesFactory::repository();
        self::assertTrue($owed->write($old . '.mkv', $new . '.mkv', [new SidecarMove($old . '.en.srt', $new . '.en.srt')], new ProcessIdentity(0, ''), self::MTIME)->isSuccess());
        if ($stoppedAt === 'video') {
            rename($old . '.mkv', $new . '.mkv.89ee22b9.case-rename-in-progress');
        } else {
            rename($old . '.mkv', $new . '.mkv');
            rename($old . '.en.srt', $new . '.en.srt.515c6f8f.case-rename-in-progress');
        }
        $this->killed();
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValues')->willReturnCallback(fn(int $jobId, string $group): Result => Result::successWithArray($jobId === self::JOB && $group === RenameMoveList::GROUP_KEY ? $this->list : []));
        $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        $libraryRows = $this->libraryRows();

        self::stoppedRenames($owed, results: $results, libraryRows: $libraryRows, runLists: $this->runLists($results, $libraryRows))->finish(7, dueOnly: true);

        $names = array_values(array_diff(scandir($this->folder) ?: [], ['.', '..']));
        sort($names);
        self::assertSame(['CASE CLIP (2020).en.srt', 'CASE CLIP (2020).mkv'], $names, 'each file has its new name, and no temporary name is left');
        self::assertSame([$new . '.en.srt' => 12, $new . '.mkv' => 12], $this->liveRows());
    }

    /** @return iterable<string, array{class-string, bool}> Each task that renames a title folder, and whether it renames the files in it first. */
    public static function tasksThatRenameTitleFolders(): iterable
    {
        yield 'Rename from Template' => [\App\Tasks\User\Rename\RenameFromTemplate::class, true];
        yield 'Shorten Long Paths for Windows' => [\App\Tasks\User\Rename\ShortenFilenames::class, false];
    }

    /**
     * Rename from Template renames a title folder after the files in it, which the library lists by their new
     * names by then, and Shorten Long Paths for Windows has Sonarr or Radarr move the folder before it renames
     * a file in it. Either writes the folder's move down before the folder moves, so a run stopped after the
     * folder moved and before the library followed it leaves the title and its files listed in the old folder.
     * The title and every file follow the folder, and the closing line names the folder.
     *
     * @param class-string $task
     */
    #[DataProvider('tasksThatRenameTitleFolders')]
    public function testARunStoppedAfterItsTitleFolderMovedHasTheLibraryFollowTheFolder(string $task, bool $filesFirst): void
    {
        [$oldFolder, $newFolder] = $this->titleFolder();
        $one = $filesFirst ? 'Show - S01E01 New.mkv' : 'Show - S01E01 Old.mkv';
        $two = $filesFirst ? 'Show - S01E02 New.mkv' : 'Show - S01E02 Old.mkv';
        $this->seedFile($oldFolder . '/' . $one, 'video one', 20);
        $this->seedFile($oldFolder . '/' . $two, 'video two', 21);
        $this->runStarts($task, $filesFirst ? [
            ['old_path' => $oldFolder . '/Show - S01E01 Old.mkv', 'new_path' => $oldFolder . '/' . $one],
            ['old_path' => $oldFolder . '/Show - S01E02 Old.mkv', 'new_path' => $oldFolder . '/' . $two],
        ] : [], [['old_path' => $oldFolder, 'new_path' => $newFolder]]);
        rename($oldFolder, $newFolder);
        $this->killed();

        $renames = $this->finish();

        self::assertSame([$newFolder . '/' . $one => 20, $newFolder . '/' . $two => 21], $this->liveRows(), 'every file follows the folder and keeps its item');
        self::assertSame([['title_path' => $newFolder]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'), 'the title follows its folder');
        self::assertEquals([new StoppedRename(self::JOB, [], 0, null, true, false, [], true, [$oldFolder => $newFolder])], $renames);
        self::assertSame(['Rename Files #41 ended before the library had the new name of a title folder. The library has it now: Show (2020).'], \App\Tasks\System\StoppedRenameSentences::of('Rename Files #41', $renames));
        self::assertCount(0, $this->runRows(), 'the run is done with');
    }

    /**
     * A run of Rename from Template stopped after the folder moved, while the library still lists the files by
     * their old names in the old folder, has each row follow into the folder and take its new name.
     */
    public function testAFileTheLibraryListsByItsOldNameFollowsIntoTheRenamedFolder(): void
    {
        [$oldFolder, $newFolder] = $this->titleFolder();
        $this->seedFile($oldFolder . '/Show - S01E01 Old.mkv', 'video one', 20);
        $this->runStarts(\App\Tasks\User\Rename\RenameFromTemplate::class, [['old_path' => $oldFolder . '/Show - S01E01 Old.mkv', 'new_path' => $oldFolder . '/Show - S01E01 New.mkv']], [['old_path' => $oldFolder, 'new_path' => $newFolder]]);
        rename($oldFolder . '/Show - S01E01 Old.mkv', $oldFolder . '/Show - S01E01 New.mkv');
        rename($oldFolder, $newFolder);
        $this->killed();

        $renames = $this->finish();

        self::assertSame([$newFolder . '/Show - S01E01 New.mkv' => 20], $this->liveRows());
        self::assertEquals([new StoppedRename(self::JOB, [$newFolder . '/Show - S01E01 Old.mkv' => $newFolder . '/Show - S01E01 New.mkv'], 0, null, true, false, [], true, [$oldFolder => $newFolder])], $renames);
    }

    /**
     * A run stopped after it wrote the folder's move down and before the folder moved takes the move back out
     * of its list, so Undo looks for the files in the folder they are in, and the rows of the renames the
     * run made in the old folder follow them there.
     */
    public function testAFolderMoveTheDiskDoesNotShowMadeIsTakenBackOutOfTheList(): void
    {
        [$oldFolder, $newFolder] = $this->titleFolder();
        $this->seedFile($oldFolder . '/Show - S01E01 Old.mkv', 'video one', 20);
        $this->runStarts(\App\Tasks\User\Rename\RenameFromTemplate::class, [['old_path' => $oldFolder . '/Show - S01E01 Old.mkv', 'new_path' => $oldFolder . '/Show - S01E01 New.mkv']], [['old_path' => $oldFolder, 'new_path' => $newFolder]]);
        rename($oldFolder . '/Show - S01E01 Old.mkv', $oldFolder . '/Show - S01E01 New.mkv');
        $this->killed();
        $record = $this->createMock(StoppedRunRecord::class);
        $record->expects(self::once())->method('takeBackFolder')->with(self::JOB, $oldFolder, $newFolder);

        $renames = $this->finish($record);

        self::assertSame([$oldFolder . '/Show - S01E01 New.mkv' => 20], $this->liveRows());
        self::assertSame([['title_path' => $oldFolder]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'), 'the title stays with its folder');
        self::assertEquals([new StoppedRename(self::JOB, [$oldFolder . '/Show - S01E01 Old.mkv' => $oldFolder . '/Show - S01E01 New.mkv'], 0, null, true, false, [], true)], $renames);
    }

    /**
     * A library folder on a share that is not connected is an empty folder on the system disk. The run's
     * record keeps the volume each library folder was on when the run began, so the read sees the folder on
     * another volume, holding none of the run's files, and waits with the reason the Status page shows,
     * rather than reading the renames as not made. Once the share is connected again, the rows follow.
     */
    public function testARunWaitsWhileItsLibraryFolderIsTheEmptyMountPointOfAShare(): void
    {
        $mounts = $this->folder . '-mounts';
        $parent = dirname($this->folder);
        $share = $this->folder;
        $mount = static function (bool $isMounted) use ($mounts, $parent, $share): void {
            file_put_contents($mounts, 'rootdev ' . $parent . " ext4 rw 0 0\n" . ($isMounted ? 'nas:/media ' . $share . " nfs4 rw 0 0\n" : ''));
        };
        $mount(true);
        $volumes = new \App\Core\Files\VolumeIdentity(new \App\Core\Files\MountTable($mounts), $mounts . '-absent', \App\Core\Platform\HostPlatform::Linux);
        $this->runs = OwedRenameRunsFactory::over($this->main, $this->process, $volumes);
        $folders = self::foldersOf([$this->folder], $volumes);
        $old = $this->folder . '/Show - S01E01 Old.mkv';
        $new = $this->folder . '/Show - S01E01 New.mkv';
        $this->seedFile($old, 'video one', 10);
        $this->runStarts(\App\Tasks\User\Manage\RenameFiles::class, [['old_path' => $old, 'new_path' => $new]], folders: $folders);
        rename($old, $new);
        $this->killed();
        // The share is not connected now, and its mount point is an empty folder.
        rename($this->folder, $this->folder . '-share');
        mkdir($this->folder);
        $mount(false);

        try {
            $waiting = $this->finish(folders: $folders);
            $rows = $this->runRows();

            rmdir($this->folder);
            rename($this->folder . '-share', $this->folder);
            $mount(true);
            $back = $this->recovery(folders: $folders)->finish(7);
        } finally {
            @unlink($mounts);
            if (is_dir($this->folder . '-share')) {
                @rmdir($this->folder);
                rename($this->folder . '-share', $this->folder);
            }
        }

        $why = 'the folder ' . \App\Core\Logging\LogText::path($this->folder) . ' is on another disk than before and holds none of the files';
        self::assertEquals([new StoppedRename(self::JOB, [], 0, $why, true, false, [], true)], $waiting);
        self::assertCount(1, $rows, 'the run waits');
        self::assertSame($why, ($rows[0] ?? null)?->note->why);
        self::assertEquals([new StoppedRename(self::JOB, [$old => $new], 0, null, true, false, [], true)], $back);
        self::assertSame([$new => 10], $this->liveRows());
        self::assertCount(0, $this->runRows());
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
     * @param list<array{old_path: string, new_path: string}> $titleFolders The title folders the run renames, written down before each moves.
     */
    private function runStarts(string $task, array $moves, array $titleFolders = [], ?StoppedRenameFolders $folders = null): void
    {
        $this->list = [RenameMoveList::LIST_KEY => $moves] + ($titleFolders === [] ? [] : [RenameMoveList::FOLDERS_KEY => $titleFolders]);
        $this->process->beginRun(self::JOB, true);
        $this->recovery(folders: $folders)->beginRun(self::JOB, $task);
    }

    /**
     * A title folder of its own in the test's folder, with its title, which a run renames, and its items 20
     * and 21.
     *
     * @return array{string, string} The folder and its new name.
     */
    private function titleFolder(): array
    {
        $old = $this->folder . '/show';
        mkdir($old);
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (2, 'Show', '" . \SQLite3::escapeString($old) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        foreach ([20, 21] as $item) {
            $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ($item, 2, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        }

        return [$old, $this->folder . '/Show (2020)'];
    }

    /**
     * The library folders `$configured`, on the volumes `$volumes` reads, each answering.
     *
     * @param list<string> $configured
     */
    private static function foldersOf(array $configured, \App\Core\Files\VolumeIdentity $volumes): StoppedRenameFolders
    {
        $judgment = new \App\Library\Cleanup\TrashRootJudgment(volumes: $volumes);
        $locations = self::createStub(\App\Library\Cleanup\TrashLocations::class);
        $locations->method('configuredFolders')->willReturn($configured);
        $locations->method('answerOf')->willReturn(\App\Core\Files\PathAnswer::Answered);
        $locations->method('answeringFolders')->willReturnArgument(0);
        $locations->method('stateOfFolder')->willReturnCallback(static fn(string $folder, string $volume): string => $judgment->state($folder, false, $configured, $volume === '' ? null : $volume));

        return new StoppedRenameFolders($locations);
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
    private function finish(?StoppedRunRecord $record = null, ?StoppedRenameFolders $folders = null): array
    {
        return $this->recovery($record, $folders)->finish(7, dueOnly: true);
    }

    private function recovery(?StoppedRunRecord $record = null, ?StoppedRenameFolders $folders = null): StoppedSidecarMoves
    {
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValues')->willReturnCallback(fn(int $jobId, string $group): Result => Result::successWithArray($jobId === self::JOB && $group === RenameMoveList::GROUP_KEY ? $this->list : []));
        $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        $libraryRows = $this->libraryRows();

        return self::stoppedRenames(OwedSidecarMovesFactory::repository(), results: $results, libraryRows: $libraryRows, runLists: $this->runLists($results, $libraryRows, $record, $folders));
    }

    private function runLists(TaskResultRepository $results, ?StoppedMoveLibraryRows $libraryRows = null, ?StoppedRunRecord $record = null, ?StoppedRenameFolders $folders = null): StoppedRunLists
    {
        $logger = new SpyLogger();

        return new StoppedRunLists(
            $this->runs,
            $results,
            $libraryRows ?? $this->libraryRows(),
            $record ?? self::createStub(StoppedRunRecord::class),
            $folders ?? self::stoppedFolders(),
            new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler($logger), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository()),
            $this->titleFolderRows($logger),
            new ResultHandler($logger),
            $logger,
            FileTransferFactory::sameDevice(),
        );
    }

    /** Has the library follow a title folder, over the test's database. */
    private function titleFolderRows(SpyLogger $logger): \App\Tasks\User\Rename\MovedTitleFolder
    {
        return new \App\Tasks\User\Rename\MovedTitleFolder(
            new \App\Library\Libraries\Location\MediaLocationMoveRepository($this->main, $logger, $this->factory),
            $this->transaction,
            self::createStub(\App\Core\Files\RemoteRenameWait::class),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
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
