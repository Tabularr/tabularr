<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTransfer;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\WaitingFolders;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\OwedSidecarMoves;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\StoppedRename;
use App\MediaManager\UnfinishedManagerRenames;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Processors\StoppedMoveUpdates;
use App\Tasks\Batch\Processors\StoppedRunRecord;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\FinishesStoppedRenames;
use Tests\Support\Library\OwedNameTradesFactory;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run that was stopped after a video moved and before its sidecars followed leaves the sidecars
 * written down, and the next run of a task that writes files moves them to the video's new name,
 * against a migrated database and real files.
 */
final class StoppedSidecarMovesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use CreatesMigratedJobDatabase;
    use FinishesStoppedRenames;

    /** No process has this pid, as the worker a person ended has none. */
    private const int GONE = 0;

    private string $folder;
    private OwedSidecarMoveRepository $owed;
    private TaskResultRepository $results;
    private RuntimeProcessContext $process;
    private ?OwedNameTradesFactory $trades = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->owed = new OwedSidecarMoveRepository($this->library, $this->logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->library, $this->logger, new SqliteRunnerFactory()), new \App\Library\Rename\OwedRenameRows($this->library, $this->logger, new SqliteRunnerFactory(), $this->process = new RuntimeProcessContext(), new \App\Core\Files\VolumeIdentity()));
        $this->results = new TaskResultRepository($this->library, new SqliteRunnerFactory(), $this->logger, new JobListedFileRepository($this->library, new SqliteRunnerFactory(), $this->logger));
        $this->folder = $this->createTemporaryDirectory('stopped-sidecars') . '/Season 01';
        mkdir($this->folder);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    public function testTheSidecarsAStoppedRunLeftAtTheOldNameFollowTheVideo(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E01 Old.nfo', 'Show - S01E01 Old-thumb.jpg']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt', '.nfo', '-thumb.jpg']);

        $moved = self::followed($this->recovery()->finish());

        self::assertSame(3, $moved);
        self::assertSame(['Show - S01E01 New-thumb.jpg', 'Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv', 'Show - S01E01 New.nfo'], $this->names());
        self::assertSame('Show - S01E01 Old.en.srt', file_get_contents($this->folder . '/Show - S01E01 New.en.srt'), 'each sidecar keeps its bytes');
        self::assertSame(0, $this->rows(), 'the row goes once its sidecars followed');
    }

    public function testARunThatIsStillAtWorkKeepsItsSidecarsAndItsRow(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        // This process wrote it and runs, as a run between its video and its sidecars does.
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt'], ProcessIdentity::current());

        $moved = self::followed($this->recovery()->finish());

        self::assertSame(0, $moved);
        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt'], $this->names());
        self::assertSame(1, $this->rows());
    }

    public function testAVideoThatNeverMovedKeepsItsSidecarsAndTheRowGoes(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);

        self::assertSame(0, self::followed($this->recovery()->finish()));

        self::assertSame(['Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    public function testASidecarWhoseNewNameIsTakenStaysAndNothingIsOverwritten(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E01 Old.nfo', 'Show - S01E01 New.en.srt']);
        file_put_contents($this->folder . '/Show - S01E01 New.en.srt', 'another subtitle');
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt', '.nfo']);

        self::assertSame(1, self::followed($this->recovery()->finish()));

        self::assertSame(['Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt'], $this->names());
        self::assertSame('another subtitle', file_get_contents($this->folder . '/Show - S01E01 New.en.srt'));
        self::assertNotSame([], array_filter($this->logger->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'is taken')));
    }

    public function testSidecarsOfAVideoThatHasTheOldNameAgainStayWithThatVideo(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);

        self::assertSame(0, self::followed($this->recovery()->finish()));

        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    public function testAFolderThatIsNotThereKeepsTheRowForALaterRun(): void
    {
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        $this->diskIsAway();

        self::assertSame(0, self::followed($this->recovery()->finish()));
        self::assertSame(0, self::followed($this->recovery(now: self::NOW + 400 * 86_400)->finish()));

        self::assertSame(1, $this->rows(), 'a share that is not mounted now is asked again for as long as it takes');
    }

    /** A person who deletes the title's folder leaves nothing to finish, and the disk it was on says so. */
    public function testAFolderThatIsGoneForGoodEndsTheRow(): void
    {
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        file_put_contents(dirname($this->folder) . '/another title', '');
        rmdir($this->folder);

        self::assertSame([], $this->recovery()->finish());

        self::assertSame(0, $this->rows());
    }

    /** A row whose next attempt is not due stays as it is for the task that looks every few seconds, and a run of a task tries it. */
    public function testTheNextAttemptBeginsWhenItIsDue(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        $held = FileTransferFactory::refusingToRenameFrom($this->folder . '/Show - S01E01 Old.en.srt');

        $first = $this->recovery($held)->finish(dueOnly: true);
        $early = $this->recovery($held, now: self::NOW + 29)->finish(dueOnly: true);
        $second = $this->recovery($held, now: self::NOW + 30)->finish(dueOnly: true);

        self::assertSame([[true], [], [false]], array_map(static fn(array $renames): array => array_map(static fn(StoppedRename $rename): bool => $rename->isNews, $renames), [$first, $early, $second]), 'the same reason is told once');
        self::assertSame([], $this->recovery(now: self::NOW + 89)->finish(dueOnly: true));
        self::assertSame(1, self::followed($this->recovery(now: self::NOW + 89)->finish()));
    }

    /**
     * A person who reads the run log learns why the sidecars still have the old name and that a
     * later run moves them, once, so a share that is away for days does not fill every log.
     */
    public function testTheFirstRunThatCannotFinishARowSaysWhichSidecarsWaitAndWhy(): void
    {
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt', '.nfo']);
        $this->diskIsAway();

        $this->recovery()->finish();
        $this->recovery(now: self::NOW + 86_400)->finish();

        $waiting = array_values(array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'tries again by itself')));
        self::assertCount(1, $waiting);
        self::assertStringContainsString('because the folder ' . PathNormalizer::forDisplay($this->folder) . ' is not there now', $waiting[0]);
        self::assertStringContainsString($this->folder . '/Show - S01E01 Old.en.srt', $waiting[0]);
        self::assertStringContainsString($this->folder . '/Show - S01E01 Old.nfo', $waiting[0]);
    }

    public function testARunThatCouldNotMoveASidecarSaysItWaits(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);

        $this->recovery(FileTransferFactory::refusingToRenameFrom($this->folder . '/Show - S01E01 Old.en.srt'))->finish();

        $waiting = array_values(array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'tries again by itself')));
        self::assertCount(1, $waiting);
        self::assertStringContainsString('because another program holds ' . PathNormalizer::forDisplay($this->folder . '/Show - S01E01 Old.en.srt') . ' open. ', $waiting[0]);
    }

    public function testTwoRunsThatStartAtOnceMakeTheMovesOnce(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);

        self::assertSame([1, 0], [self::followed($this->recovery()->finish()), self::followed($this->recovery()->finish())]);
        self::assertSame(['Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv'], $this->names());
    }

    public function testASidecarThatAMoveToAnotherFolderLeftFollowsTheVideoThere(): void
    {
        $other = dirname($this->folder) . '/Season 02';
        mkdir($other);
        file_put_contents($other . '/Show - S02E01.mkv', 'video');
        $this->files(['Show - S01E09.en.srt']);
        touch($this->folder . '/Show - S01E09.en.srt', 1_700_000_000);
        $written = $this->owed->write($this->folder . '/Show - S01E09.mkv', $other . '/Show - S02E01.mkv', [new SidecarMove($this->folder . '/Show - S01E09.en.srt', $other . '/Show - S02E01.en.srt')], new ProcessIdentity(self::GONE, ''), 1_800_000_000);
        self::assertTrue($written->isSuccess());

        self::assertSame(1, self::followed($this->recovery()->finish()));

        self::assertSame([], $this->names());
        self::assertFileExists($other . '/Show - S02E01.en.srt');
        self::assertSame(1_700_000_000, filemtime($other . '/Show - S02E01.en.srt'), 'a move keeps the time the subtitle was written');
    }

    public function testTheSidecarsAreRecordedForUndoInTheListOfTheRunThatMovedTheVideo(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        $this->db->exec("UPDATE jobs SET task_key = 'ee3206ea', status = 'canceled' WHERE id = 1");
        // The stopped run of job 1 wrote the video's move for Undo and moved the NFO file before it ended.
        self::assertTrue($this->results->appendToGroupList(1, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'])->isSuccess());
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.nfo', '.en.srt']);

        self::assertSame(2, self::followed($this->recovery()->finish()));
        $this->recovery()->finish();

        $list = $this->results->findGroupValues(1, RenameMoveList::GROUP_KEY);
        self::assertTrue($list->isSuccess());
        self::assertSame([
            ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'],
            ['old_path' => $old . '.nfo', 'new_path' => $new . '.nfo', 'sidecar_of' => $new . '.mkv'],
            ['old_path' => $old . '.en.srt', 'new_path' => $new . '.en.srt', 'sidecar_of' => $new . '.mkv'],
        ], RenameMoveList::fromGroupValues($list->getValue()), 'Undo moves both back with the video, and each is recorded once');
    }

    public function testASidecarWhoseMoveFailsKeepsTheRowSoTheNextRunMovesIt(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E01 Old.nfo']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt', '.nfo']);
        // The subtitle is held by another program, so its rename fails this time.
        $held = $this->folder . '/Show - S01E01 Old.en.srt';
        $refusing = $this->createStub(FileTransfer::class);
        $refusing->method('rename')->willReturnCallback(static fn(string $from, string $to): Result => $from === $held
            ? Result::fileSystemFailure('The file is in use by another program.')
            : FileTransferFactory::sameDevice()->rename($from, $to));

        self::assertSame(1, self::followed($this->recovery($refusing)->finish()));
        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt'], $this->names());
        self::assertSame(1, $this->rows(), 'the row stays for the subtitle that did not move');

        self::assertSame(2, self::followed($this->recovery()->finish()));
        self::assertSame(['Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv', 'Show - S01E01 New.nfo'], $this->names());
        self::assertSame(0, $this->rows());
    }

    /**
     * On Windows a file another program holds open without sharing its deletion, as a media server
     * or an editor holds a subtitle it reads, cannot be renamed, and it moves once it is let go.
     * PHP's own handles share their deletion, so another process holds the file here.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testASidecarHeldOpenOnWindowsMovesAtTheNextRun(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        $held = str_replace("'", "''", str_replace('/', '\\', $this->folder . '/Show - S01E01 Old.en.srt'));
        $holder = proc_open(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', "\$f = [System.IO.File]::Open('{$held}', 'Open', 'Read', 'Read'); 'ready'; Start-Sleep 120"],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($holder);

        try {
            self::assertSame('ready', trim((string) fgets($pipes[1])));
            self::assertSame(0, self::followed($this->recovery()->finish()));
        } finally {
            proc_terminate($holder);
            proc_close($holder);
        }
        self::assertSame(1, $this->rows());

        self::assertSame(1, self::followed($this->recovery()->finish()));
        self::assertSame(['Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    /** A rename that changes only the case of the name carries its sidecars, also where names ignore case. */
    public function testASidecarOfACaseOnlyRenameFollowsTheVideo(): void
    {
        $this->files(['Show - S01E01 NEW.mkv', 'show - s01e01 new.en.srt']);
        $this->writtenDown('show - s01e01 new', 'Show - S01E01 NEW', ['.en.srt']);

        self::assertSame(1, self::followed($this->recovery()->finish()));

        self::assertSame(['Show - S01E01 NEW.en.srt', 'Show - S01E01 NEW.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    /**
     * A command that a run sent before it was stopped stays with Sonarr or Radarr, so the sidecars wait
     * while it is left, whether the run handed the row over or its process ended, and once none is left
     * the video decides: it has its new name, or it keeps the old one and its sidecars stay.
     */
    #[TestWith([0, OwedSidecarMoves::HANDED_OVER, false, true])]
    #[TestWith([0, '', true, true])]
    #[TestWith([0, '', true, false])]
    public function testTheSidecarsWaitWhileTheMediaManagerMayStillRenameTheVideo(int $pid, string $mark, bool $byMediaManager, bool $isRenamed): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt'], new ProcessIdentity($pid, $mark), $byMediaManager);
        $why = 'Lab Sonarr has not finished the rename of the files yet';
        $manager = self::createStub(UnfinishedManagerRenames::class);
        $manager->method('whyWait')->willReturnOnConsecutiveCalls($why, null);

        $waits = $this->recovery(managerRenames: $manager)->finish();
        self::assertSame([$why], array_map(static fn(StoppedRename $rename): ?string => $rename->why, $waits));
        self::assertSame(1, $this->rows());

        if ($isRenamed) {
            rename($this->folder . '/Show - S01E01 Old.mkv', $this->folder . '/Show - S01E01 New.mkv');
        }
        self::assertSame($isRenamed ? 1 : 0, self::followed($this->recovery(managerRenames: $manager)->finish()));
        $name = $isRenamed ? 'New' : 'Old';
        self::assertSame(['Show - S01E01 ' . $name . '.en.srt', 'Show - S01E01 ' . $name . '.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    /** A rename that Tabularr makes itself is no media manager's, so nobody is asked. */
    public function testNoMediaManagerIsAskedAboutARenameTabularrMakes(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        $manager = $this->createMock(UnfinishedManagerRenames::class);
        $manager->expects(self::never())->method('whyWait');

        $this->recovery(managerRenames: $manager)->finish();

        self::assertSame(0, $this->rows());
    }

    /** A run stopped while it copied a subtitle to another folder leaves it at both paths, and it ends at the new one alone. */
    public function testASidecarThatIsAtBothPathsEndsAtTheNewOne(): void
    {
        $other = dirname($this->folder) . '/Season 02';
        mkdir($other);
        file_put_contents($other . '/Show - S02E01.mkv', 'video');
        $this->files(['Show - S01E09.en.srt']);
        $from = $this->folder . '/Show - S01E09.en.srt';
        copy($from, $other . '/Show - S02E01.en.srt');
        touch($from, 1_700_000_000);
        touch($other . '/Show - S02E01.en.srt', 1_700_000_000);
        self::assertTrue($this->owed->write($this->folder . '/Show - S01E09.mkv', $other . '/Show - S02E01.mkv', [new SidecarMove($from, $other . '/Show - S02E01.en.srt')], new ProcessIdentity(self::GONE, ''), self::NOW)->isSuccess());

        self::assertSame(1, self::followed($this->recovery(FileTransferFactory::crossDevice())->finish()));

        self::assertSame([], $this->names());
        self::assertSame('Show - S01E09.en.srt', file_get_contents($other . '/Show - S02E01.en.srt'));
    }

    public function testTheLibraryRowsOfTheVideoAndEachSidecarFollowTheirFiles(): void
    {
        // The stopped run moved the video and the NFO file before it ended.
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.nfo', '.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        $followed = [];
        $rows = $this->createStub(StoppedMoveLibraryRows::class);
        $rows->method('follow')->willReturnCallback(static function (string $from, string $to) use (&$followed): ?MediaMutationFact {
            $followed[] = [$from, $to];

            return null;
        });

        $this->recovery(libraryRows: $rows)->finish();

        self::assertSame([[$old . '.mkv', $new . '.mkv'], [$old . '.nfo', $new . '.nfo'], [$old . '.en.srt', $new . '.en.srt']], $followed);
    }

    /**
     * The recovery tells the media servers of the video and of every sidecar and folder that
     * reached it, as a finished rename does, and an open Media Table gets the rows that followed,
     * so neither shows the old names until its own scan.
     */
    public function testTheRecoverySendsTheMediaServerRefreshAndTheRowUpdatesAFinishedRenameSends(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        mkdir($this->folder . '/Show - S01E01 Old.trickplay');
        file_put_contents($this->folder . '/Show - S01E01 Old.trickplay/0.jpg', 'tile');
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        $written = $this->owed->write($old . '.mkv', $new . '.mkv', [
            new SidecarMove($old . '.en.srt', $new . '.en.srt'),
            new SidecarMove($old . '.trickplay', $new . '.trickplay', true),
        ], new ProcessIdentity(self::GONE, ''), self::NOW);
        self::assertTrue($written->isSuccess());
        $rows = $this->createStub(StoppedMoveLibraryRows::class);
        $ids = 0;
        $rows->method('follow')->willReturnCallback(static function (string $from, string $to) use (&$ids): MediaMutationFact {
            $ids++;

            return MediaMutationFact::relocated($ids, 100 + $ids, $from, $to);
        });
        $sent = [];
        $updates = $this->createMock(StoppedMoveUpdates::class);
        $updates->expects(self::once())->method('send')->willReturnCallback(static function (array $changes, array $facts, int $jobId) use (&$sent): void {
            $sent = [$changes, count($facts), $jobId];
        });

        $this->recovery(libraryRows: $rows, updates: $updates)->finish(jobId: 42);

        self::assertSame([
            [
                ['kind' => 'file', 'oldPath' => $old . '.mkv', 'newPath' => $new . '.mkv'],
                ['kind' => 'file', 'oldPath' => $old . '.en.srt', 'newPath' => $new . '.en.srt'],
                ['kind' => 'folder', 'oldPath' => $old . '.trickplay', 'newPath' => $new . '.trickplay'],
            ],
            3,
            42,
        ], $sent, 'The video, the subtitle, and the picture in the folder each had their library row follow.');
        self::assertFileExists($new . '.trickplay/0.jpg');
    }

    public function testARecoveryThatMovedNothingSendsNothing(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        $updates = $this->createMock(StoppedMoveUpdates::class);
        $updates->expects(self::never())->method('send');

        $this->recovery(updates: $updates)->finish();
    }

    /** A person who turned Ask Connections to Rescan off for the run that was stopped has no connection asked for it later. */
    public function testAStoppedRunThatAsksNoConnectionsHasNoneAsked(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E02 New.mkv', 'Show - S01E02 Old.en.srt']);
        $this->process->beginRun(1, false);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        $this->process->beginRun(2, true);
        $this->writtenDown('Show - S01E02 Old', 'Show - S01E02 New', ['.en.srt']);
        $sent = [];
        $updates = $this->createMock(StoppedMoveUpdates::class);
        $updates->expects(self::once())->method('send')->willReturnCallback(static function (array $changes) use (&$sent): void {
            $sent = array_column($changes, 'oldPath');
        });

        self::assertSame(2, self::followed($this->recovery(updates: $updates)->finish()));

        self::assertSame([$this->folder . '/Show - S01E02 Old.mkv', $this->folder . '/Show - S01E02 Old.en.srt'], $sent);
    }

    /**
     * A run that finds a row another live run holds leaves every file the row names out of its own
     * files, so of two runs that start at once after a stop, the one that did not take the row
     * never takes the sidecars that run moves as files of its own under the old name. A row that
     * waits leaves out the sidecars it still owes a move.
     */
    public function testTheFilesOfARowAnotherLiveRunHoldsAreLeftOutOfThisRun(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E02 New.mkv', 'Show - S01E02 Old.nfo']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt'], new ProcessIdentity(7, 'live'));
        $this->writtenDown('Show - S01E02 Old', 'Show - S01E02 New', ['.nfo']);
        $recovery = $this->recovery(FileTransferFactory::refusingToRenameFrom($this->folder . '/Show - S01E02 Old.nfo'));

        self::assertSame(0, self::followed($recovery->finish()));

        $one = $this->folder . '/Show - S01E01 ';
        self::assertSame([$one . 'Old.mkv', $one . 'New.mkv', $one . 'Old.en.srt', $one . 'New.en.srt', $this->folder . '/Show - S01E02 Old.nfo'], $recovery->leftOut());
        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E02 New.mkv', 'Show - S01E02 Old.nfo'], $this->names());
        self::assertSame(
            ['Another run is moving the sidecars of ' . PathNormalizer::forDisplay($one) . 'New.mkv that a stopped run left at ' . PathNormalizer::forDisplay($one) . 'Old.mkv, so this run leaves the video and those sidecars out of its own files.'],
            array_values(array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_starts_with($line, 'Another run'))),
        );
    }

    /**
     * A dry run while a row waits names the moves the row owes as moves the run would make first,
     * and leaves those sidecars out of its own files, because the real run moves them beside their
     * video before it lists its files. Nothing moves and the row stays as it was.
     */
    public function testADryRunNamesTheMovesARowOwesAndLeavesTheirFilesOut(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E01 Old-thumb.jpg']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt', '-thumb.jpg']);
        $before = $this->owed->all()->getValue();

        $recovery = $this->recovery();
        $recovery->wouldFinish();

        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 Old-thumb.jpg', 'Show - S01E01 Old.en.srt'], $this->names());
        self::assertEquals($before, $this->owed->all()->getValue());
        $old = $this->folder . '/Show - S01E01 Old';
        self::assertSame([$old . '.en.srt', $old . '-thumb.jpg'], $recovery->leftOut());
        $would = array_values(array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_starts_with($line, 'Would move')));
        self::assertSame([
            'Would move ' . PathNormalizer::forDisplay($old) . '.en.srt, which a stopped run left at the old name of its video, to ' . PathNormalizer::forDisplay($this->folder . '/Show - S01E01 New.en.srt') . ' beside the video, before this run\'s own files.',
            'Would move ' . PathNormalizer::forDisplay($old) . '-thumb.jpg, which a stopped run left at the old name of its video, to ' . PathNormalizer::forDisplay($this->folder . '/Show - S01E01 New-thumb.jpg') . ' beside the video, before this run\'s own files.',
        ], $would);
    }

    public function testNoLibraryRowFollowsAVideoThatNeverMoved(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        $rows = $this->createMock(StoppedMoveLibraryRows::class);
        $rows->expects(self::never())->method('follow');

        $this->recovery(libraryRows: $rows)->finish();
    }

    /**
     * A run stopped while two files trade names leaves one under a name no app reads. The next run gives
     * each file a name, and the library rows and the media servers hear of each move once.
     */
    public function testTheNextRunFinishesATradeOfNamesAStoppedRunLeft(): void
    {
        $this->files(['Show - S01E01.mkv', 'Show - S01E01.en.srt', 'Show - S01E02.mkv']);
        $path = fn(int $number): string => $this->folder . '/Show - S01E0' . $number . '.mkv';
        $this->trades = new OwedNameTradesFactory();
        $transfer = FileTransferFactory::stoppingAfterMoves(3);
        try {
            // The first file and its subtitle are aside, the second has the first one's name, and the run ends.
            $stopped = $this->trades->trades($transfer)->carryOut(
                [new NameTradeMember($path(1), $path(2), false), new NameTradeMember($path(2), $path(1), false)],
                static fn(): Result => $transfer->rename($path(2), $path(1)),
            )->getMessage();
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $e) {
            $stopped = $e->getMessage();
        }
        self::assertStringContainsString('The run stopped', $stopped);
        self::assertSame(1, $this->trades->count());
        self::assertTrue($this->trades->db->exec("UPDATE scan_owed_work_items SET detail = json_set(detail, '$.worker_pid', 0) WHERE reason = 'name-trade'"));
        $rows = self::createMock(StoppedMoveLibraryRows::class);
        $rows->expects(self::once())->method('followAll')->with([
            $path(1) => $path(2),
            $path(2) => $path(1),
            $this->folder . '/Show - S01E01.en.srt' => $this->folder . '/Show - S01E02.en.srt',
        ])->willReturn([]);
        $updates = self::createMock(StoppedMoveUpdates::class);
        $updates->expects(self::once())->method('send');

        $this->recovery(libraryRows: $rows, updates: $updates)->finish();

        self::assertSame(['Show - S01E01.mkv', 'Show - S01E02.en.srt', 'Show - S01E02.mkv'], $this->names());
        self::assertSame('Show - S01E01.mkv', file_get_contents($path(2)));
        self::assertSame(0, $this->trades->count());
    }

    /**
     * A run can be stopped after Sonarr renamed one video of a trade and before its subtitle followed, which
     * leaves a row of the subtitle beside the trade's. The subtitle is moved first, so the name it has is free
     * for the other video's, and no library row follows until the trade has ended, because the library still
     * lists the other video at the new path.
     */
    public function testTheSubtitleOfAVideoInAStoppedTradeMovesFirstAndTheLibraryFollowsTheTrade(): void
    {
        $stem = fn(int $number): string => $this->folder . '/Show - S01E0' . $number;
        $this->files(['Show - S01E01.mkv', 'Show - S01E01.en.srt', 'Show - S01E02.mkv', 'Show - S01E02.en.srt']);
        $subtitle = static fn(int $from, int $to): SidecarMove => new SidecarMove($stem($from) . '.en.srt', $stem($to) . '.en.srt');
        $this->trades = new OwedNameTradesFactory();
        $transfer = FileTransferFactory::stoppingAfterMoves(3);
        try {
            $carried = $this->trades->trades($transfer)->carryOut(
                [new NameTradeMember($stem(1) . '.mkv', $stem(2) . '.mkv', false, expected: [$subtitle(1, 2)]), new NameTradeMember($stem(2) . '.mkv', $stem(1) . '.mkv', false, expected: [$subtitle(2, 1)])],
                static fn(): Result => $transfer->rename($stem(2) . '.mkv', $stem(1) . '.mkv'),
            );
            self::assertTrue($carried->isFailure(), 'The run goes on.');
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $stop) {
            self::assertStringContainsString('The run stopped', $stop->getMessage());
        }
        $this->tradeHasNoProcess();
        $this->writtenDown('Show - S01E02', 'Show - S01E01', ['.en.srt'], byMediaManager: true);
        $rows = self::createMock(StoppedMoveLibraryRows::class);
        $rows->expects(self::never())->method('follow');
        $rows->expects(self::once())->method('followAll')->with([
            $stem(1) . '.mkv' => $stem(2) . '.mkv',
            $stem(2) . '.mkv' => $stem(1) . '.mkv',
            $stem(1) . '.en.srt' => $stem(2) . '.en.srt',
            $stem(2) . '.en.srt' => $stem(1) . '.en.srt',
        ])->willReturn([]);

        $this->recovery(libraryRows: $rows)->finish();

        foreach ([1 => 2, 2 => 1] as $from => $to) {
            self::assertSame('Show - S01E0' . $from . '.mkv', file_get_contents($stem($to) . '.mkv'));
            self::assertSame('Show - S01E0' . $from . '.en.srt', file_get_contents($stem($to) . '.en.srt'));
        }
        self::assertSame(0, $this->trades?->count());
    }

    /**
     * A run of a trade that ended in error left its rows, a pass that finished it was stopped before its
     * row went, and the next pass moves no library row a second time while it still tells the connections.
     */
    public function testAPassThatIsStoppedBeforeItToldTheConnectionsLeavesThatToTheNextOne(): void
    {
        $path = fn(int $number): string => $this->folder . '/Show - S01E0' . $number . '.mkv';
        $this->stoppedTrade([1 => 2, 2 => 1], 2);
        $rows = self::createMock(StoppedMoveLibraryRows::class);
        $rows->expects(self::once())->method('followAll')->willReturn([]);
        $updates = self::createStub(StoppedMoveUpdates::class);
        $sent = 0;
        $updates->method('send')->willReturnCallback(static function () use (&$sent): void {
            if (++$sent === 1) {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this step)
                throw new \RuntimeException('The pass stopped');
            }
        });
        try {
            $this->recovery(libraryRows: $rows, updates: $updates)->finish();
            self::fail('The pass goes on');
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException) {
            self::assertSame(1, $this->trades?->count());
        }
        $this->tradeHasNoProcess();

        $this->recovery(libraryRows: $rows, updates: $updates)->finish();

        self::assertSame([2, 0], [$sent, $this->trades?->count()]);
        self::assertSame(['Show - S01E02.mkv', 'Show - S01E01.mkv'], [file_get_contents($path(1)), file_get_contents($path(2))]);
    }

    /** Undo of a stopped run puts back what happened: the names that were traded, and what went along with them. */
    public function testTheListForUndoOfTheStoppedRunSaysWhatHappened(): void
    {
        $path = fn(int $number, string $ending = '.mkv'): string => $this->folder . '/Show - S01E0' . $number . $ending;
        $this->db->exec("UPDATE jobs SET task_key = 'ee3206ea', status = 'canceled' WHERE id = 1");
        foreach ([1 => 2, 2 => 1] as $from => $to) {
            self::assertTrue($this->results->appendToGroupList(1, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $path($from), 'new_path' => $path($to), 'item_id' => 70 + $from])->isSuccess());
        }
        $this->files(['Show - S01E01.en.srt']);
        $this->stoppedTrade([1 => 2, 2 => 1], 3, 1);

        $renames = $this->recovery()->finish();

        self::assertSame([[1, [$path(1) => $path(2), $path(2) => $path(1)], 1, null]], array_map(static fn(StoppedRename $rename): array => [$rename->jobId, $rename->videos, $rename->besideCount, $rename->why], $renames));
        $list = $this->results->findGroupValues(1, RenameMoveList::GROUP_KEY)->getValue();
        self::assertSame([
            ['old_path' => $path(1), 'new_path' => $path(2), 'item_id' => 71],
            ['old_path' => $path(2), 'new_path' => $path(1), 'item_id' => 72],
            ['old_path' => $path(1, '.en.srt'), 'new_path' => $path(2, '.en.srt'), 'sidecar_of' => $path(2)],
        ], RenameMoveList::fromGroupValues($list));
        self::assertSame(
            [['old_path' => $path(1), 'new_path' => $path(2)], ['old_path' => $path(2), 'new_path' => $path(1)], ['old_path' => $path(1, '.en.srt'), 'new_path' => $path(2, '.en.srt')]],
            $this->results->findGroupValues(1, StoppedRunRecord::GROUP_KEY)->getValue()[StoppedRunRecord::LIST_KEY] ?? null,
        );
    }

    /** A trade that was stopped before any file was renamed gives each its name back, and Undo has nothing to put back. */
    public function testATradeThatWentBackIsTakenOffTheListForUndo(): void
    {
        $path = fn(int $number): string => $this->folder . '/Show - S01E0' . $number . '.mkv';
        $this->db->exec("UPDATE jobs SET task_key = 'ee3206ea', status = 'canceled' WHERE id = 1");
        foreach ([1 => 2, 2 => 1] as $from => $to) {
            self::assertTrue($this->results->appendToGroupList(1, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $path($from), 'new_path' => $path($to)])->isSuccess());
        }
        $this->stoppedTrade([1 => 2, 2 => 1], 1, 1);

        $renames = $this->recovery()->finish();

        self::assertTrue($renames[0]->wentBack());
        self::assertSame(['Show - S01E01.mkv', 'Show - S01E02.mkv'], [file_get_contents($path(1)), file_get_contents($path(2))]);
        self::assertSame([], RenameMoveList::fromGroupValues($this->results->findGroupValues(1, RenameMoveList::GROUP_KEY)->getValue()));
    }

    /** The hidden folder is on a disk that is away, so the trade waits and says so, and goes on once the disk is back. */
    public function testATradeWaitsForItsDisk(): void
    {
        $this->stoppedTrade([1 => 2, 2 => 1], 2);
        $away = $this->folder . ' away';
        rename($this->folder, $away);
        $this->volumesAre('serial:of a disk that is away');

        $waits = $this->recovery()->finish();
        self::assertSame(['the folder ' . PathNormalizer::forDisplay($this->folder) . ' is not there now'], array_map(static fn(StoppedRename $rename): ?string => $rename->why, $waits));
        self::assertSame(1, $this->trades?->count());
        // The place of a share that is not connected is an empty folder, or holds one of the same name.
        mkdir($this->folder);
        self::assertStringContainsString('is on another disk than before and holds none of the files', (string) $this->recovery()->finish()[0]->why);
        rmdir($this->folder);

        // A library that a person moved to a new disk holds the files at the same path.
        rename($away, $this->folder);
        self::assertNull($this->recovery(now: self::NOW + 60)->finish()[0]->why);
        self::assertSame(['Show - S01E01.mkv', 'Show - S01E02.mkv'], $this->names());
        self::assertSame(0, $this->trades->count());
    }

    /**
     * A person who empties the hidden folder, or who puts its file at a name by hand, ends the trade, and
     * no file is renamed or overwritten.
     */
    #[TestWith([null, 'S01E01'])]
    #[TestWith(['Show - S01E02.mkv', ''])]
    #[TestWith(['By Hand.mkv', 'S01E01'])]
    public function testAHiddenFolderAPersonPutRightEndsTheTrade(?string $name, string $gone): void
    {
        $this->stoppedTrade([1 => 2, 2 => 1], 2);
        $hidden = (glob($this->folder . '/.*trading-names', GLOB_ONLYDIR) ?: [])[0] ?? '';
        self::assertNotSame('', $hidden);
        $waiting = $hidden . '/' . TempDirectoryNames::waitingNameOf('Show - S01E01.mkv');
        $name === null ? unlink($waiting) : rename($waiting, $this->folder . '/' . $name);
        unlink($hidden . '/' . WaitingFolders::IGNORE_FILE);
        rmdir($hidden);
        $before = $this->names();

        $renames = $this->recovery()->finish();

        self::assertSame($before, $this->names());
        self::assertSame(0, $this->trades?->count());
        // A file that is not where the trade put it is never said to have its new file name.
        self::assertSame($gone === '' ? [] : ['Show - ' . $gone . '.mkv'], array_map(basename(...), $renames[0]->gone ?? ['no rename']));
        self::assertCount($gone === '' ? 2 : 1, $renames[0]->videos ?? []);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Error));
    }

    /**
     * A person who takes the file out of the hidden folder and leaves the folder ends the trade too, and
     * the folder, which holds only its `.ignore` file then, goes.
     */
    public function testAHiddenFolderAPersonLeftWithOnlyItsIgnoreFileGoes(): void
    {
        $this->stoppedTrade([1 => 2, 2 => 1], 2);
        $hidden = (glob($this->folder . '/.*trading-names', GLOB_ONLYDIR) ?: [])[0] ?? '';
        self::assertFileExists($hidden . '/' . WaitingFolders::IGNORE_FILE);
        rename($hidden . '/' . TempDirectoryNames::waitingNameOf('Show - S01E01.mkv'), $this->folder . '/By Hand.mkv');

        $this->recovery()->finish();

        self::assertDirectoryDoesNotExist($hidden);
        self::assertSame(0, $this->trades?->count());
    }

    /**
     * A trade of `$targets`, the number each file takes by the one it has, whose run was stopped after
     * `$moves` moves.
     *
     * @param non-empty-array<int, int> $targets
     */
    private function stoppedTrade(array $targets, int $moves, int $jobId = 0): void
    {
        $path = fn(int $number): string => $this->folder . '/Show - S01E0' . $number . '.mkv';
        $this->files(array_map(static fn(int $number): string => 'Show - S01E0' . $number . '.mkv', array_keys($targets)));
        $this->trades = new OwedNameTradesFactory();
        $this->trades->process->beginRun($jobId, true);
        $transfer = FileTransferFactory::stoppingAfterMoves($moves);
        $members = array_map(static fn(int $from, int $to): NameTradeMember => new NameTradeMember($path($from), $path($to), true), array_keys($targets), $targets);
        try {
            $carried = $this->trades->trades($transfer)->carryOut($members, static fn(int $place): Result => $transfer->rename($members[$place]->oldPath, $members[$place]->newPath));
            self::assertTrue($carried->isFailure(), 'The run goes on.');
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $stop) {
            self::assertStringContainsString('The run stopped', $stop->getMessage());
        }
        $this->tradeHasNoProcess();
    }

    /** The process that holds the trade is gone, and the run did not end it itself. */
    private function tradeHasNoProcess(): void
    {
        self::assertTrue($this->trades?->db->exec("UPDATE scan_owed_work_items SET detail = json_set(json_remove(detail, '$.why', '$.tries', '$.retry_at', '$.unfinished_since'), '$.worker_pid', 0, '$.worker_start_mark', '') WHERE reason = 'name-trade'"));
    }

    /** The folder is gone with the disk it was on, whose place another volume has. */
    private function diskIsAway(): void
    {
        rmdir($this->folder);
        $this->volumesAre('serial:of a disk that is away');
    }

    private function volumesAre(string $volume): void
    {
        $volumes = "detail = json_set(detail, '$.volumes', json_object('" . $this->folder . "', '" . $volume . "'))";
        $this->db->exec('UPDATE scan_owed_work_items SET ' . $volumes . " WHERE reason = 'sidecar-move'");
        $this->trades?->db->exec('UPDATE scan_owed_work_items SET ' . $volumes . " WHERE reason = 'name-trade'");
    }

    /** The time the tests start at, as a Unix time. */
    private const int NOW = 1_800_000_000;

    private function recovery(?FileTransfer $transfer = null, ?StoppedMoveLibraryRows $libraryRows = null, int $now = self::NOW, ?StoppedMoveUpdates $updates = null, ?UnfinishedManagerRenames $managerRenames = null): StoppedSidecarMoves
    {
        return self::stoppedRenames(
            $this->owed,
            $this->trades ??= new OwedNameTradesFactory(),
            $transfer,
            $this->results,
            $libraryRows,
            $updates,
            new StoppedRunRecord($this->results, new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), new TaskRegistry()), new TaskRegistry(), new ResultHandler($this->logger)),
            $managerRenames,
            logger: $this->logger,
            now: $now,
        );
    }

    /** @param list<string> $names */
    private function files(array $names): void
    {
        foreach ($names as $name) {
            file_put_contents($this->folder . '/' . $name, $name);
        }
    }

    /** @param list<string> $suffixes */
    private function writtenDown(string $oldStem, string $newStem, array $suffixes, ?ProcessIdentity $writer = null, bool $byMediaManager = false): void
    {
        $moves = array_map(fn(string $suffix): SidecarMove => new SidecarMove($this->folder . '/' . $oldStem . $suffix, $this->folder . '/' . $newStem . $suffix), $suffixes);
        $written = $this->owed->write($this->folder . '/' . $oldStem . '.mkv', $this->folder . '/' . $newStem . '.mkv', $moves, $writer ?? new ProcessIdentity(self::GONE, ''), 1_800_000_000, $byMediaManager);
        self::assertTrue($written->isSuccess());
    }

    /** @return list<string> */
    private function names(): array
    {
        $names = array_values(array_diff(scandir($this->folder) ?: [], ['.', '..']));
        sort($names);

        return $names;
    }

    private function rows(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = \'sidecar-move\'');
    }
}
