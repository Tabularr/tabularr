<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTransfer;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\OwedSidecarMoves;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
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

    #[\Override]
    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->owed = new OwedSidecarMoveRepository($this->library, $this->logger, new SqliteRunnerFactory());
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

        $moved = (new StoppedSidecarMoves($this->owed, FileTransferFactory::sidecarFiles(), FileTransferFactory::sameDevice(), $this->results, self::createStub(StoppedMoveLibraryRows::class), new ResultHandler($this->logger), $this->logger))->finish();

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
        $rows->method('follow')->willReturnCallback(static function (string $from, string $to) use (&$followed): bool {
            $followed[] = [$from, $to];

            return true;
        });

        $this->recovery(libraryRows: $rows)->finish();

        self::assertSame([[$old . '.mkv', $new . '.mkv'], [$old . '.nfo', $new . '.nfo'], [$old . '.en.srt', $new . '.en.srt']], $followed);
    }

    public function testNoLibraryRowFollowsAVideoThatNeverMoved(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $this->writtenDown('Show - S01E01 Old', 'Show - S01E01 New', ['.en.srt']);
        $rows = $this->createMock(StoppedMoveLibraryRows::class);
        $rows->expects(self::never())->method('follow');

        $this->recovery(libraryRows: $rows)->finish();
    }

    /** The time the tests start at, as a Unix time. */
    private const int NOW = 1_800_000_000;

    private function recovery(?FileTransfer $transfer = null, ?StoppedMoveLibraryRows $libraryRows = null, int $now = self::NOW): StoppedSidecarMoves
    {
        return new StoppedSidecarMoves(
            $this->owed,
            new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler($this->logger), FixedLongNameConfig::policy(), $this->owed),
            $transfer ?? FileTransferFactory::sameDevice(),
            $this->results,
            $libraryRows ?? self::createStub(StoppedMoveLibraryRows::class),
            new ResultHandler($this->logger),
            $this->logger,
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
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_sidecar_moves');
    }
}
