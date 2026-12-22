<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrSyncCoordinator;
use App\Core\Logging\LoggerInterface;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaManager\TitleMoveWatch;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Notify\MediaServerNotifier;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\RecordingFileRecords;

final class LibraryChangeBroadcasterTest extends TestCase
{
    /**
     * A run's closing line leads with the media managers it could not tell about its changes, and
     * the next run starts with every one asked again.
     */
    public function testTheRunNamesTheMediaManagersItCouldNotTell(): void
    {
        $connection = new \App\Connections\Registry\Connection('sonarr_lab', 'Lab Sonarr', 'sonarr', true, '192.168.1.201', 8989, false, '', 'k', '');
        $registry = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn($connection);
        $watch = new \App\Connections\Registry\ConnectionRunWatch(
            \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class)),
            $registry,
        );
        $broadcaster = new LibraryChangeBroadcaster(self::createStub(MediaManagerChangeSink::class), self::createStub(MediaServerNotifier::class), self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class), $watch);

        $broadcaster->beginRun();
        $watch->failed('sonarr_lab', \App\Connections\Registry\ConnectionFailure::TimedOut);
        $told = $broadcaster->connectionsNotTold();
        $broadcaster->endRun();

        self::assertStringStartsWith('Lab Sonarr did not answer, so it was not told about the changes.', $told);
        $broadcaster->beginRun();
        self::assertSame('', $broadcaster->connectionsNotTold());
        self::assertTrue($watch->mayAsk('sonarr_lab'));
    }

    /** A run opens and closes the media managers' run with the media servers', so a run's end sends what each held. */
    public function testARunOpensAndClosesTheMediaManagersRun(): void
    {
        $mediaManagers = $this->createMock(MediaManagerChangeSink::class);
        $mediaManagers->expects(self::once())->method('beginRun');
        $mediaManagers->expects(self::once())->method('endRun');
        $broadcaster = new LibraryChangeBroadcaster($mediaManagers, self::createStub(MediaServerNotifier::class), self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class));

        $broadcaster->beginRun();
        $broadcaster->endRun();
    }

    /** The media manager half goes through the port, with the flag the caller gave. */
    public function testAMoveReachesTheMediaManagerPortWithItsFlag(): void
    {
        $changes = [['kind' => 'file', 'oldPath' => '/lib/a.mkv', 'newPath' => '/lib/b.mkv']];
        $mediaManagers = $this->createMock(MediaManagerChangeSink::class);
        $mediaManagers->expects(self::once())->method('afterMoveOrRename')->with($changes, false);
        $mediaManagers->expects(self::never())->method('afterCopy');

        (new LibraryChangeBroadcaster($mediaManagers, self::createStub(MediaServerNotifier::class), self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class)))
            ->afterMoveOrRename($changes, false, ['/lib/b.mkv']);
    }

    /**
     * Sonarr and Radarr are written down as told of a move before the media servers are sent its
     * requests, and the caller hears of it then, so a run stopped while the servers' requests wait
     * for their gap asks Sonarr and Radarr nothing again.
     */
    public function testAMoveIsWrittenDownAsToldToTheMediaManagersBeforeTheMediaServersHearOfIt(): void
    {
        $changes = [['kind' => 'file', 'oldPath' => '/tv/One/a.mkv', 'newPath' => '/foreign/One/a.mkv']];
        $order = [];
        $mediaManagers = self::createStub(MediaManagerChangeSink::class);
        $mediaManagers->method('afterMoveOrRename')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'media managers';
        });
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->expects(self::once())->method('mediaManagersTold')->with(['/tv/One', '/foreign/One'])->willReturnCallback(static function () use (&$order): void {
            $order[] = 'written down';
        });
        $mediaServers->method('afterMoveOrRename')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'media servers';
        });

        (new LibraryChangeBroadcaster($mediaManagers, $mediaServers, self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class)))
            ->afterMoveOrRename($changes, true, ['/foreign/One/a.mkv'], null, static function () use (&$order): void {
                $order[] = 'caller';
            });

        self::assertSame(['media managers', 'written down', 'caller', 'media servers'], $order);
    }

    /**
     * A move whose end stops between two pages of its changes, as a run stopped or killed there
     * does, writes nothing down as told and sends the media servers nothing, so the moves stay owed
     * to Sonarr, Radarr, and the servers alike and the next run, Finish Stopped Renames or the
     * runner's owed requests, sends them. Sonarr and Radarr have heard of the first page's titles
     * once, and hear of them once more then, which is a rescan of a title they hold already.
     */
    public function testAMoveThatStopsBetweenTwoPagesWritesNothingDownAsToldAndSendsTheServersNothing(): void
    {
        $asked = [];
        // The run stops as the second page is read, which a stub that throws stands for.
        $stop = self::createStub(\Countable::class);
        $stop->method('count')->willThrowException(new \RuntimeException('the run stopped between two pages'));
        $changes = \App\MediaManager\PathChanges::inPages(
            [],
            static function () use ($stop, &$asked): \Generator {
                yield [['kind' => 'file', 'oldPath' => '/tv/One/a.mkv', 'newPath' => '/foreign/One/a.mkv']];
                self::assertSame(['/foreign/One/a.mkv'], $asked, 'the first page reached Sonarr and Radarr');
                $stop->count();
            },
            static fn(string $path): bool => true,
        );
        $mediaManagers = self::createStub(MediaManagerChangeSink::class);
        $mediaManagers->method('afterMoveOrRename')->willReturnCallback(static function (\App\MediaManager\PathChanges $changes) use (&$asked): void {
            foreach ($changes->filePages() as $page) {
                foreach ($page as $change) {
                    $asked[] = $change['newPath'];
                }
            }
        });
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->expects(self::never())->method('mediaManagersTold');
        $mediaServers->expects(self::never())->method('afterMoveOrRename');

        $this->expectExceptionMessage('the run stopped between two pages');
        (new LibraryChangeBroadcaster($mediaManagers, $mediaServers, self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class)))
            ->afterMoveOrRename($changes, true, []);
    }

    /** The wait before a title folder move shows as a media manager update and hands its watch on. */
    public function testTheTitleFolderWaitGoesThroughThePortUnderTheObserver(): void
    {
        $watch = new TitleMoveWatch([3 => 55]);
        $mediaManagers = $this->createMock(MediaManagerChangeSink::class);
        $mediaManagers->expects(self::once())->method('beforeTitleFolderMove')->with(['/lib/Show'], true)->willReturn($watch);
        $mediaManagers->expects(self::once())->method('afterMoveOrRename')->with(self::anything(), true, $watch);
        $broadcaster = new LibraryChangeBroadcaster($mediaManagers, self::createStub(MediaServerNotifier::class), self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class));
        $events = [];
        $broadcaster->setUpdateObserver(static function (bool $starting, string $path) use (&$events): void {
            $events[] = [$starting, $path];
        });

        self::assertSame($watch, $broadcaster->beforeTitleFolderMove(['/lib/Show'], true));
        $broadcaster->afterMoveOrRename([['kind' => 'folder', 'oldPath' => '/lib/Show', 'newPath' => '/new/Show']], true, [], $watch);

        self::assertSame([
            [true, '/lib/Show'], [false, '/lib/Show'],
            [true, '/new/Show'], [false, '/new/Show'], [true, '/new/Show'], [false, '/new/Show'],
        ], $events, 'The wait, then the media managers, then the media servers.');
    }

    /** The media manager made this move, so the media servers alone are told of it. */
    public function testAFolderTheMediaManagerMovedReachesTheMediaServersAlone(): void
    {
        $mediaManagers = $this->createMock(MediaManagerChangeSink::class);
        $mediaManagers->expects(self::never())->method(self::anything());
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->expects(self::once())->method('afterMoveOrRename')->with([['kind' => 'folder', 'oldPath' => '/lib/Old', 'newPath' => '/lib/New']], true);
        $mediaServers->method('takesAppChanges')->willReturnCallback(static fn(string $path): bool => $path === '/lib/Old');
        $broadcaster = new LibraryChangeBroadcaster($mediaManagers, $mediaServers, self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class));
        $events = [];
        $broadcaster->setUpdateObserver(static function (bool $starting, string $path) use (&$events): void {
            $events[] = [$starting, $path];
        });

        self::assertTrue($broadcaster->mediaServerTakesChanges('/lib/Old'));
        self::assertFalse($broadcaster->mediaServerTakesChanges('/lib/Other'));
        $broadcaster->afterMediaManagerMovedFolder('/lib/Old', '/lib/New');

        self::assertSame([[true, '/lib/New'], [false, '/lib/New']], $events);
    }

    /** No media manager holds a renumbered title, so the media servers alone are told, when the run asks. */
    public function testRenumberedTitlesReachTheMediaServersAlone(): void
    {
        $mediaManagers = $this->createMock(MediaManagerChangeSink::class);
        $mediaManagers->expects(self::never())->method(self::anything());
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->expects(self::once())->method('afterRenumber')->with(['/lib/Show']);
        $reads = $this->createMock(\App\MediaServer\Sync\MediaServerAppChangeReads::class);
        $reads->expects(self::once())->method('record')->with(['/lib/Show/a.mkv']);
        $broadcaster = new LibraryChangeBroadcaster($mediaManagers, $mediaServers, $reads);

        $broadcaster->afterRenumber(['/lib/Show'], true, ['/lib/Show/a.mkv']);
        $broadcaster->afterRenumber(['/lib/Show'], false, ['/lib/Show/a.mkv']);
        $broadcaster->afterRenumber([], true, []);
    }

    public function testObserverCoversBothDestinationsAndCanBeCleared(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::exactly(2))->method('rescan');
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->expects(self::exactly(2))->method('afterInPlaceChange');
        $broadcaster = new LibraryChangeBroadcaster(
            new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()),
            $mediaServers,
            self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class),
        );

        $events = [];
        $broadcaster->setUpdateObserver(static function (bool $starting, string $path) use (&$events): void {
            $events[] = [$starting, $path];
        });
        $broadcaster->afterInPlaceChange(['/lib/Show A'], true, true, ['/lib/Show A/a.mkv']);
        $broadcaster->setUpdateObserver(null);
        $broadcaster->afterInPlaceChange(['/lib/Show B'], true, true, ['/lib/Show B/b.mkv']);

        self::assertSame([
            [true, '/lib/Show A'],
            [false, '/lib/Show A'],
            [true, '/lib/Show A'],
            [false, '/lib/Show A'],
        ], $events);
    }

    public function testCopyAndDeleteReportOnlyWhatTheyAsk(): void
    {
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->expects(self::once())->method('afterCopy');
        $mediaServers->expects(self::never())->method('afterDelete');
        $broadcaster = new LibraryChangeBroadcaster(
            new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()),
            $mediaServers,
            self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class),
        );

        $events = [];
        $broadcaster->setUpdateObserver(static function (bool $starting, string $path) use (&$events): void {
            $events[] = [$starting, $path];
        });
        $broadcaster->afterCopy(['/lib/copy.mkv'], true);
        $broadcaster->afterCopy(['/lib/unchecked.mkv'], false);
        $broadcaster->afterDelete(['/lib/deleted.mkv'], false, false, ['/lib/deleted.mkv']);

        self::assertSame([
            [true, '/lib/copy.mkv'],
            [false, '/lib/copy.mkv'],
            [true, '/lib/copy.mkv'],
            [false, '/lib/copy.mkv'],
        ], $events);
    }

    /** The end of a run is an update of its own, and only when the run owes a media server something. */
    public function testTheEndOfARunReportsAnUpdateOnlyWhenItOwesOne(): void
    {
        $owes = null;
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->expects(self::once())->method('beginRun');
        $mediaServers->method('pathOwedAtRunEnd')->willReturnCallback(static function () use (&$owes): ?string {
            return $owes;
        });
        $mediaServers->expects(self::exactly(2))->method('endRun');
        $broadcaster = new LibraryChangeBroadcaster(
            new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()),
            $mediaServers,
            self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class),
        );
        $events = [];
        $broadcaster->setUpdateObserver(static function (bool $starting, string $path) use (&$events): void {
            $events[] = [$starting, $path];
        });

        $broadcaster->beginRun();
        $broadcaster->endRun();
        self::assertSame([], $events);
        $owes = '/lib/Film';
        $broadcaster->endRun();
        self::assertSame([[true, '/lib/Film'], [false, '/lib/Film']], $events);
    }

    /**
     * While the end of a run waits for a server to list moved titles before their metadata
     * refreshes, the observer is told how many titles wait and for which app, inside the update.
     */
    public function testTheEndOfARunTellsTheObserverHowManyMovedTitlesWait(): void
    {
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->method('pathOwedAtRunEnd')->willReturn('/lib/Film');
        $mediaServers->expects(self::once())->method('endRun')->willReturnCallback(static function (?\Closure $beforeWaits = null): void {
            self::assertNotNull($beforeWaits);
            $beforeWaits(40, 'Plex');
        });
        $broadcaster = new LibraryChangeBroadcaster(self::createStub(MediaManagerChangeSink::class), $mediaServers, self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class));
        $events = [];
        $broadcaster->setUpdateObserver(
            static function (bool $starting, string $path) use (&$events): void {
                $events[] = [$starting, $path];
            },
            static function (int $titles, string $app) use (&$events): void {
                $events[] = ['waits', $titles, $app];
            },
        );

        $broadcaster->beginRun();
        $broadcaster->endRun();

        self::assertSame([[true, '/lib/Film'], ['waits', 40, 'Plex'], [false, '/lib/Film']], $events);
    }

    /** Observer intervals close when the update fails so progress cannot remain active. */
    public function testAThrownUpdateStillClosesItsObserverInterval(): void
    {
        $failure = new \RuntimeException('fake update refusal');
        $mediaServers = $this->createMock(MediaServerNotifier::class);
        $mediaServers->expects(self::once())->method('afterInPlaceChange')->willThrowException($failure);
        $broadcaster = new LibraryChangeBroadcaster(
            new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()),
            $mediaServers,
            self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class),
        );
        $events = [];
        $broadcaster->setUpdateObserver(static function (bool $starting, string $path) use (&$events): void {
            $events[] = [$starting, $path];
        });
        $this->expectExceptionObject($failure);
        try {
            $broadcaster->afterInPlaceChange(['/media/Film'], false, true, ['/media/Film/a.mkv']);
        } finally {
            self::assertSame([
                [true, '/media/Film'],
                [false, '/media/Film'],
            ], $events);
        }
    }
}
