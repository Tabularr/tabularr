<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Core\Files\RemoteRenameWait;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\User\Rename\MovedTitleFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The library follows a title folder a task renamed, unless a scan that the folder watcher started
 * during the move was faster. See docs/TASK_ENGINE.md "Files that move along".
 */
#[CoversClass(MovedTitleFolder::class)]
final class MovedTitleFolderTest extends TestCase
{
    private const string OLD = '/media/Series/Show (2020)';
    private const string NEW = '/media/Series/Show (2020) {tvdb-1}';

    private SpyLogger $logger;

    /** @var list<string> What the library and the media servers were asked, in order. */
    private array $asked = [];

    /** @var array<string, int> How many titles the library holds at each folder. */
    private array $titlesAt = [self::OLD => 1, self::NEW => 0];

    /** @var array<string, int> How many live files the library holds at each folder. */
    private array $filesAt = [];

    /** Whether another task moves the title to the new folder while the write waits for the database. */
    private bool $movesWhenTheWriteStarts = false;

    /** Whether the database takes no write. */
    private bool $isBusy = false;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    public function testTheLibraryFollowsBeforeTheMediaServersAreTold(): void
    {
        self::assertTrue($this->settle(Result::success(), true)->isSuccess());
        self::assertSame(['library ' . self::OLD . ' > ' . self::NEW, 'servers'], $this->asked);
    }

    /**
     * The title folder Sonarr or Radarr renames for the run reaches the run's move notice as theirs, so a
     * stopped run writes it down as told to them and asks them to rescan nothing they moved themselves.
     */
    public function testTheFolderTheMediaManagerMovesIsAnnouncedAsItsOwn(): void
    {
        $notice = new class implements \App\Core\Files\MoveNotice {
            /** @var list<array{string, string, bool}> */
            public array $folders = [];

            public function beforeFileMove(?string $source, string $destination, bool $byMediaManager = false): void {}

            public function beforeFolderMove(string $source, string $destination, bool $byMediaManager = false): void
            {
                $this->folders[] = [$source, $destination, $byMediaManager];
            }

            public function beforeFileMovesAhead(array $moves): void {}
        };

        self::assertTrue($this->settle(Result::success(), true, notice: $notice)->isSuccess());
        self::assertSame([[self::OLD, self::NEW, true]], $notice->folders);
    }

    /**
     * A scan that has moved the title already leaves nothing to do, and no warning about two titles.
     * A file row it has not marked as gone yet can still be at the old folder, which the scan of that
     * folder settles.
     */
    #[TestWith([0])]
    #[TestWith([1])]
    public function testATitleAScanHasMovedAlreadyIsLeftWithoutAWarning(int $filesLeft): void
    {
        $this->titlesAt = [self::OLD => 0, self::NEW => 1];
        $this->filesAt = [self::OLD => $filesLeft];

        self::assertTrue($this->settle(Result::success(), true)->isSuccess());
        self::assertSame(['servers'], $this->asked);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** Two titles cannot share a folder, so a title at the new folder keeps the rows of the old one where they are. */
    public function testATitleAtTheNewFolderBesideTheOldOneIsSaid(): void
    {
        $this->titlesAt = [self::OLD => 1, self::NEW => 1];

        self::assertTrue($this->settle(Result::success(), false)->isSuccess());
        self::assertSame([], $this->asked);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Warning));
    }

    /**
     * A task that met the new folder and moved the title while this waited for the write is seen by
     * the write, so the stored paths are not moved a second time. A second move found nothing left at
     * the old folder and took the NFO and .plexmatch rows that the first had moved to the new one.
     */
    public function testATitleATaskMovedWhileTheWriteWaitedIsNotMovedOverAgain(): void
    {
        $this->movesWhenTheWriteStarts = true;

        self::assertTrue($this->settle(Result::success(), true)->isSuccess());
        self::assertSame(['servers'], $this->asked);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** A folder that is not at its new path is followed by nobody, and the answer says what kept it. */
    #[TestWith(['never finished', 'runtime'])]
    #[TestWith(['not asked', 'command'])]
    public function testAFolderThatDidNotMoveIsNotFollowed(string $what, string $kind): void
    {
        $settled = $this->settle($what === 'never finished' ? Result::runtimeFailure('still started') : Result::commandFailure('no answer'), true, false);

        self::assertTrue($kind === 'runtime' ? $settled->isRuntimeFailure() : $settled->isCommandFailure());
        self::assertSame([], $this->asked);
    }

    /** The folder moved, so the servers are told, and the value says that the library still has the old one, for the task to have it followed later. */
    public function testAWriteTheDatabaseDoesNotTakeSaysTheLibraryDidNotFollow(): void
    {
        self::assertTrue($this->settle(Result::success(), true)->getValue());
        $this->isBusy = true;
        $settled = $this->settle(Result::success(), true);

        self::assertTrue($settled->isSuccess());
        self::assertFalse($settled->getValue());
    }

    /**
     * @param Result<null> $await
     * @return Result<bool>|Result<null>
     */
    private function settle(Result $await, bool $askMediaServers, bool $seen = true, ?\App\Core\Files\MoveNotice $notice = null): Result
    {
        $locations = self::createStub(MediaLocationMoveRepository::class);
        $locations->method('conflictsUnder')->willReturnCallback(fn(string $path): Result => Result::successWithArray(['live_files' => $this->filesAt[$path] ?? 0, 'titles' => $this->titlesAt[$path] ?? 0, 'library_paths' => 0]));
        $locations->method('rewrite')->willReturnCallback(function (MediaLocationMove $move): Result {
            $this->asked[] = 'library ' . $move->oldPrefix . ' > ' . $move->newPrefix;

            return Result::successWithArray([]);
        });
        $writes = self::createStub(MediaWriteTransaction::class);
        $writes->method('run')->willReturnCallback(function (callable $operation): mixed {
            if ($this->movesWhenTheWriteStarts) {
                $this->titlesAt = [self::OLD => 0, self::NEW => 1];
            }

            return $this->isBusy ? null : $operation();
        });
        $wait = self::createStub(RemoteRenameWait::class);
        $wait->method('untilSeen')->willReturn($seen);
        $wait->method('seenNow')->willReturn($seen);
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->method('afterMediaManagerMovedFolder')->willReturnCallback(function (): void {
            $this->asked[] = 'servers';
        });
        $renamer = self::createStub(MediaManagerFolderRenamer::class);
        $renamer->method('awaitTitleFolderMove')->willReturn($await);

        return new MovedTitleFolder($locations, $writes, $wait, $broadcaster, new ResultHandler($this->logger), $this->logger, $notice)
            ->settle($renamer, new MediaManagerFolderRename(basename(self::NEW), MediaManagerFolderRenameState::Requested, newTitlePath: self::NEW, itemId: 5), self::OLD, self::NEW, $askMediaServers);
    }
}
