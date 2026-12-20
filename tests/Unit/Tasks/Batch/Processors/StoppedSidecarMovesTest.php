<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTransfer;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\OwedSidecarMoves;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Processors\StoppedMoveUpdates;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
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

    /** No process has this pid, as the worker a person ended has none. */
    private const int GONE = 0;

    private string $folder;
    private OwedSidecarMoveRepository $owed;
    private TaskResultRepository $results;
    private ?OwedNameTradesFactory $trades = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->owed = new OwedSidecarMoveRepository($this->library, $this->logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->library, $this->logger, new SqliteRunnerFactory()));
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

        $moved = $this->recovery()->finish();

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

        $moved = (new StoppedSidecarMoves($this->owed, FileTransferFactory::sidecarFiles(), FileTransferFactory::sameDevice(), $this->results, self::createStub(StoppedMoveLibraryRows::class), new ResultHandler($this->logger), $this->logger, self::createStub(StoppedMoveUpdates::class), (new \Tests\Support\Library\OwedNameTradesFactory())->stopped(self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class))))->finish();

        self::assertSame(0, $moved);
        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt'], $this->names());
        self::assertSame(1, $this->rows());
    }

    public function testAVideoThatNeverMovedKeepsItsSidecarsAndTheRowGoes(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);

        self::assertSame(0, $this->recovery()->finish());

        self::assertSame(['Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    public function testASidecarWhoseNewNameIsTakenStaysAndNothingIsOverwritten(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E01 Old.nfo', 'Show - S01E01 New.en.srt']);
        file_put_contents($this->folder . '/Show - S01E01 New.en.srt', 'another subtitle');
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt', '.nfo']);

        self::assertSame(1, $this->recovery()->finish());

        self::assertSame(['Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt'], $this->names());
        self::assertSame('another subtitle', file_get_contents($this->folder . '/Show - S01E01 New.en.srt'));
        self::assertNotSame([], array_filter($this->logger->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'is taken')));
    }

    public function testSidecarsOfAVideoThatHasTheOldNameAgainStayWithThatVideo(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);

        self::assertSame(0, $this->recovery()->finish());

        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    public function testAFolderThatIsNotThereKeepsTheRowForALaterRun(): void
    {
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        rmdir($this->folder);

        self::assertSame(0, $this->recovery()->finish());

        self::assertSame(1, $this->rows(), 'a share that is not mounted now is asked again later');
    }

    /**
     * A person who reads the run log learns why the sidecars still have the old name and that a
     * later run moves them, once, so a share that is away for days does not fill every log.
     */
    public function testTheFirstRunThatCannotFinishARowSaysWhichSidecarsWaitAndWhy(): void
    {
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt', '.nfo']);
        rmdir($this->folder);

        $this->recovery()->finish();
        $this->recovery(now: self::NOW + 86_400)->finish();

        $waiting = array_values(array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'later run')));
        self::assertCount(1, $waiting);
        self::assertStringContainsString('because the folder ' . $this->folder . ' cannot be read now', $waiting[0]);
        self::assertStringContainsString($this->folder . '/Show - S01E01 Old.en.srt', $waiting[0]);
        self::assertStringContainsString($this->folder . '/Show - S01E01 Old.nfo', $waiting[0]);
    }

    public function testARunThatCouldNotMoveASidecarSaysItWaits(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);

        $this->recovery(FileTransferFactory::refusingToRenameFrom($this->folder . '/Show - S01E01 Old.en.srt'))->finish();

        $waiting = array_values(array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'later run')));
        self::assertCount(1, $waiting);
        self::assertStringContainsString('because a sidecar could not be moved now', $waiting[0]);
    }

    public function testAHandedOverRowThatWaitsForTheMediaManagerSaysNothingAtInfo(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt'], new ProcessIdentity(0, OwedSidecarMoves::HANDED_OVER));

        $this->recovery()->finish();

        self::assertSame([], array_values(array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'later run'))));
    }

    public function testTwoRunsThatStartAtOnceMakeTheMovesOnce(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);

        self::assertSame([1, 0], [$this->recovery()->finish(), $this->recovery()->finish()]);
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

        self::assertSame(1, $this->recovery()->finish());

        self::assertSame([], $this->names());
        self::assertFileExists($other . '/Show - S02E01.en.srt');
        self::assertSame(1_700_000_000, filemtime($other . '/Show - S02E01.en.srt'), 'a move keeps the time the subtitle was written');
    }

    public function testTheSidecarsAreRecordedForUndoInTheListOfTheRunThatMovedTheVideo(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        // The stopped run of job 1 wrote the video's move for Undo and moved the NFO file before it ended.
        self::assertTrue($this->results->appendToGroupList(1, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'])->isSuccess());
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.nfo', '.en.srt']);

        self::assertSame(1, $this->recovery()->finish());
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

        self::assertSame(1, $this->recovery($refusing)->finish());
        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt'], $this->names());
        self::assertSame(1, $this->rows(), 'the row stays for the subtitle that did not move');

        self::assertSame(1, $this->recovery()->finish());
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
            self::assertSame(0, $this->recovery()->finish());
        } finally {
            proc_terminate($holder);
            proc_close($holder);
        }
        self::assertSame(1, $this->rows());

        self::assertSame(1, $this->recovery()->finish());
        self::assertSame(['Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    /** A rename that changes only the case of the name carries its sidecars, also where names ignore case. */
    public function testASidecarOfACaseOnlyRenameFollowsTheVideo(): void
    {
        $this->files(['Show - S01E01 NEW.mkv', 'show - s01e01 new.en.srt']);
        $this->writtenDown('show - s01e01 new', 'Show - S01E01 NEW', ['.en.srt']);

        self::assertSame(1, $this->recovery()->finish());

        self::assertSame(['Show - S01E01 NEW.en.srt', 'Show - S01E01 NEW.mkv'], $this->names());
        self::assertSame(0, $this->rows());
    }

    public function testARowWhoseFolderIsMissingForThirtyDaysIsDroppedWithAWarningThatNamesItsSidecars(): void
    {
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt', '.nfo']);
        rmdir($this->folder);
        $day = 86_400;

        $this->recovery(now: self::NOW)->finish();
        $this->recovery(now: self::NOW + 29 * $day)->finish();
        self::assertSame(1, $this->rows(), 'a share that is away for 29 days keeps its sidecars');
        $this->recovery(now: self::NOW + 30 * $day)->finish();

        self::assertSame(0, $this->rows(), 'a folder that is gone for 30 days is gone for good');
        $warnings = array_values(array_filter($this->logger->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, '30 days')));
        self::assertCount(1, $warnings);
        self::assertStringContainsString($this->folder . '/Show - S01E01 Old.en.srt', $warnings[0]);
        self::assertStringContainsString($this->folder . '/Show - S01E01 Old.nfo', $warnings[0]);
    }

    public function testTheThirtyDaysCountFromTheFirstRunThatCouldNotFinishTheRow(): void
    {
        // Written long ago, and the first run since finds the share away.
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        rmdir($this->folder);

        $this->recovery(now: self::NOW + 90 * 86_400)->finish();

        self::assertSame(1, $this->rows());
    }

    /**
     * A media manager that did not answer may still rename the video after the run stopped waiting,
     * so a row the run handed over waits while the video has its old name, and the sidecars follow
     * once the video has its new one.
     */
    public function testAHandedOverRowWaitsForTheMediaManagerToRenameTheVideo(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt'], new ProcessIdentity(0, OwedSidecarMoves::HANDED_OVER));

        self::assertSame(0, $this->recovery()->finish());
        self::assertSame(1, $this->rows(), 'the media manager may still rename it');
        rename($this->folder . '/Show - S01E01 Old.mkv', $this->folder . '/Show - S01E01 New.mkv');

        self::assertSame(1, $this->recovery()->finish());
        self::assertSame(['Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv'], $this->names());
        self::assertSame(0, $this->rows());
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
        $updates->expects(self::once())->method('send')->willReturnCallback(static function (array $changes, array $facts, bool $askMediaServers, int $jobId) use (&$sent): void {
            $sent = [$changes, count($facts), $askMediaServers, $jobId];
        });

        $this->recovery(libraryRows: $rows, updates: $updates)->finish(askMediaServers: true, jobId: 42);

        self::assertSame([
            [
                ['kind' => 'file', 'oldPath' => $old . '.mkv', 'newPath' => $new . '.mkv'],
                ['kind' => 'file', 'oldPath' => $old . '.en.srt', 'newPath' => $new . '.en.srt'],
                ['kind' => 'folder', 'oldPath' => $old . '.trickplay', 'newPath' => $new . '.trickplay'],
            ],
            3,
            true,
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

        $this->recovery(updates: $updates)->finish(askMediaServers: true);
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

        self::assertSame(0, $recovery->finish());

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
        $stopped = null;
        try {
            // The first file and its subtitle are aside, the second has the first one's name, and the run ends.
            $this->trades->trades($transfer)->carryOut(
                [new NameTradeMember($path(1), $path(2), false), new NameTradeMember($path(2), $path(1), false)],
                static fn(): Result => $transfer->rename($path(2), $path(1)),
            )->getMessage();
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $e) {
            $stopped = $e->getMessage();
        }
        self::assertStringContainsString('The run stopped', (string) $stopped);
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

    /** The time the tests start at, as a Unix time. */
    private const int NOW = 1_800_000_000;

    private function recovery(?FileTransfer $transfer = null, ?StoppedMoveLibraryRows $libraryRows = null, int $now = self::NOW, ?StoppedMoveUpdates $updates = null): StoppedSidecarMoves
    {
        return new StoppedSidecarMoves(
            $this->owed,
            new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler($this->logger), FixedLongNameConfig::policy(), $this->owed),
            $transfer ?? FileTransferFactory::sameDevice(),
            $this->results,
            $libraryRows ?? self::createStub(StoppedMoveLibraryRows::class),
            new ResultHandler($this->logger),
            $this->logger,
            $updates ?? self::createStub(StoppedMoveUpdates::class),
            ($this->trades ??= new OwedNameTradesFactory())->stopped($libraryRows ?? self::createStub(StoppedMoveLibraryRows::class), $this->logger),
            static fn(ProcessIdentity $writer): ProcessPresence => $writer->pid === self::GONE ? ProcessPresence::Gone : ProcessPresence::Running,
            static fn(): int => $now,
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
    private function writtenDown(string $oldStem, string $newStem, array $suffixes, ?ProcessIdentity $writer = null): void
    {
        $moves = array_map(fn(string $suffix): SidecarMove => new SidecarMove($this->folder . '/' . $oldStem . $suffix, $this->folder . '/' . $newStem . $suffix), $suffixes);
        $written = $this->owed->write($this->folder . '/' . $oldStem . '.mkv', $this->folder . '/' . $newStem . '.mkv', $moves, $writer ?? new ProcessIdentity(self::GONE, ''), 1_800_000_000);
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
