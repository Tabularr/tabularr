<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrRefreshPassGuard;
use App\Connections\Servarr\Updates\ServarrRescanReads;
use App\Connections\Servarr\Updates\ServarrSyncCoordinator;
use App\Core\Logging\LoggerInterface;
use App\MediaManager\TitleMoveWatch;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\RecordingFileRecords;

final class ServarrSyncCoordinatorTest extends TestCase
{
    /**
     * A call outside a run is a run of its own, so the rescans of a whole Lidarr root folder it held
     * are sent once when it ends, and a call inside an open run leaves them for that run's end.
     */
    public function testACallOutsideARunIsARunOfItsOwn(): void
    {
        $outside = $this->createMock(ServarrProcessor::class);
        $outside->method('runIsOpen')->willReturn(false);
        $outside->expects(self::once())->method('beginRun');
        $outside->expects(self::once())->method('endRun');
        $outside->method('rescanScope')->willReturn('');
        $outside->expects(self::exactly(2))->method('rescan')->willReturn(true);
        (new ServarrSyncCoordinator($outside, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()))
            ->afterCopy(['/music/one.flac', '/music/two.flac']);

        $inside = $this->createMock(ServarrProcessor::class);
        $inside->method('runIsOpen')->willReturn(true);
        $inside->expects(self::never())->method('beginRun');
        $inside->expects(self::never())->method('endRun');
        (new ServarrSyncCoordinator($inside, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()))
            ->afterDelete(['/music/three.flac']);
    }

    public function testFolderChangeThatIsATitleRootSyncsPathWithoutExtraRescan(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())
            ->method('syncTitleFolderPath')
            ->with('/media/Show (2024) {tvdb-1}', '/media/moved/Show (2024) {tvdb-1}')
            ->willReturn(true);
        $servarrProcessor->expects(self::never())->method('rescan');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        $coordinator->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => '/media/Show (2024) {tvdb-1}', 'newPath' => '/media/moved/Show (2024) {tvdb-1}'],
        ]);
    }

    public function testFolderChangeThatIsNotATitleRootFallsBackToRescan(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())
            ->method('syncTitleFolderPath')
            ->willReturn(false);
        $servarrProcessor->expects(self::once())
            ->method('rescan')
            ->with('/media/Show (2024) {tvdb-1}/Season 02');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        $coordinator->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => '/media/Show (2024) {tvdb-1}/Season 01', 'newPath' => '/media/Show (2024) {tvdb-1}/Season 02'],
        ]);
    }

    public function testDisabledExternalUpdateStillMovesLocalTitlePathWithoutRescan(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())
            ->method('syncTitleFolderPath')
            ->with('/media/Show (2024) {tvdb-1}', '/media/moved/Show (2024) {tvdb-1}', false)
            ->willReturn(true);
        $servarrProcessor->expects(self::never())->method('rescan');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        $coordinator->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => '/media/Show (2024) {tvdb-1}', 'newPath' => '/media/moved/Show (2024) {tvdb-1}'],
        ], updateMediaManager: false);
    }

    public function testFileChangesInTheSameDirectoryAreRescannedOnlyOnce(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())
            ->method('rescan')
            ->with('/media/Show (2024) {tvdb-1}/Season 01/ep1.mkv');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        $coordinator->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => '/old/ep1.mkv', 'newPath' => '/media/Show (2024) {tvdb-1}/Season 01/ep1.mkv'],
            ['kind' => 'file', 'oldPath' => '/old/ep2.mkv', 'newPath' => '/media/Show (2024) {tvdb-1}/Season 01/ep2.mkv'],
        ]);
    }

    /**
     * The end of a large move gives its file changes a page at a time, and each title is still rescanned
     * once for all of them, after the folders that moved whole, and the titles are read again once.
     */
    public function testFileChangesThatComeInPagesRescanEachTitleOnceForTheWholeMove(): void
    {
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('runIsOpen')->willReturn(true);
        $processor->method('rescanScope')->willReturnCallback(static fn(string $path): string => preg_match('#^/media/[^/]+#', $path, $m) === 1 ? $m[0] : '');
        $order = [];
        $processor->method('syncTitleFolderPath')->willReturnCallback(static function (string $old, string $new) use (&$order): bool {
            $order[] = 'folder ' . $new;

            return true;
        });
        $processor->method('rescan')->willReturnCallback(static function (string $path, ?ServarrRescanReads $reads = null) use (&$order): bool {
            $order[] = 'rescan ' . $path;
            $reads?->add('sonarr', $path);

            return true;
        });
        $reads = $this->createMock(ServarrSyncService::class);
        $reads->expects(self::once())->method('syncChangedTitles')->with('sonarr', ['/media/Show A', '/media/Show B']);
        $coordinator = new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), $reads, new RecordingFileRecords());

        $coordinator->afterMoveOrRename(\App\MediaManager\PathChanges::inPages(
            [['kind' => 'folder', 'oldPath' => '/old/Show C', 'newPath' => '/media/Show C']],
            static fn(): \Generator => yield from [
                [['kind' => 'file', 'oldPath' => '/old/a1.mkv', 'newPath' => '/media/Show A/Season 01/a1.mkv']],
                [
                    ['kind' => 'file', 'oldPath' => '/old/a2.mkv', 'newPath' => '/media/Show A/Season 01/a2.mkv'],
                    ['kind' => 'file', 'oldPath' => '/old/b1.mkv', 'newPath' => '/media/Show B/b1.mkv'],
                    ['kind' => 'file', 'oldPath' => '/old/c1.mkv', 'newPath' => '/media/Show C/c1.mkv'],
                ],
            ],
            static fn(string $path): bool => true,
        ));

        self::assertSame(['folder /media/Show C', 'rescan /media/Show A', 'rescan /media/Show B'], $order);
    }

    public function testAServarrExceptionDuringOneChangeDoesNotStopTheRest(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->method('syncTitleFolderPath')->willThrowException(new \RuntimeException('hub down'));
        $servarrProcessor->expects(self::once())
            ->method('rescan')
            ->with('/media/Other Show (2024) {tvdb-2}/ep1.mkv');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        $coordinator->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => '/media/Show (2024) {tvdb-1}', 'newPath' => '/media/moved/Show (2024) {tvdb-1}'],
            ['kind' => 'file', 'oldPath' => '/old/ep1.mkv', 'newPath' => '/media/Other Show (2024) {tvdb-2}/ep1.mkv'],
        ]);
    }

    public function testAfterCopyRescansEveryDestinationPath(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::exactly(2))->method('rescan');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        $coordinator->afterCopy(['/media/Show A (2024) {tvdb-1}', '/media/Show B (2024) {tvdb-2}']);
    }

    /** A skipped file and a handled folder do not suppress later changes. */
    public function testDuplicateFilesAndFoldersDoNotEndTheBatch(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->expects(self::once())->method('syncTitleFolderPath')->with('/old', '/title', true)->willReturn(true);
        $paths = [];
        $processor->expects(self::exactly(2))->method('rescan')->willReturnCallback(static function (string $path) use (&$paths): void {
            $paths[] = $path;
        });
        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()))->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => '/a', 'newPath' => '/one/a.mkv'],
            ['kind' => 'file', 'oldPath' => '/b', 'newPath' => '/one/b.mkv'],
            ['kind' => 'folder', 'oldPath' => '/old', 'newPath' => '/title'],
            ['kind' => 'file', 'oldPath' => '/c', 'newPath' => '/two/c.mkv'],
        ]);
        self::assertSame(['/one/a.mkv', '/two/c.mkv'], $paths);
    }

    public function testBeforeTitleFolderMoveWaitsThroughTheGuard(): void
    {
        $watch = new TitleMoveWatch([3 => 120]);
        $guard = $this->createMock(ServarrRefreshPassGuard::class);
        $guard->expects(self::once())->method('waitBeforeMove')->with(['/media/Show'])->willReturn($watch);

        $coordinator = new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), $guard, self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        self::assertSame($watch, $coordinator->beforeTitleFolderMove(['/media/Show'], true));
    }

    public function testBeforeTitleFolderMoveWaitsForNothingWithoutExternalUpdates(): void
    {
        $guard = $this->createMock(ServarrRefreshPassGuard::class);
        $guard->expects(self::never())->method('waitBeforeMove');

        $coordinator = new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), $guard, self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());

        self::assertSame([], $coordinator->beforeTitleFolderMove(['/media/Show'], false)->sinceCommandIds);
        self::assertSame([], $coordinator->beforeTitleFolderMove([], true)->sinceCommandIds);
    }

    /** Only a title whose path reached Servarr is repaired; a folder that fell back to a rescan is not. */
    public function testAfterMoveHandsTheSyncedTitlesToTheGuard(): void
    {
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('syncTitleFolderPath')->willReturnCallback(static fn(string $old, string $new): bool => $new === '/dest/Show');
        $watch = new TitleMoveWatch([3 => 120]);
        $guard = $this->createMock(ServarrRefreshPassGuard::class);
        $guard->expects(self::once())->method('repairAfterMove')->with($watch, ['/dest/Show']);

        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), $guard, self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()))->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => '/src/Show', 'newPath' => '/dest/Show'],
            ['kind' => 'folder', 'oldPath' => '/src/Extras', 'newPath' => '/dest/Extras'],
        ], true, $watch);
    }

    public function testAfterMoveWithoutAWatchRepairsNothing(): void
    {
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('syncTitleFolderPath')->willReturn(true);
        $guard = $this->createMock(ServarrRefreshPassGuard::class);
        $guard->expects(self::never())->method('repairAfterMove');

        $coordinator = new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), $guard, self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords());
        $coordinator->afterMoveOrRename([['kind' => 'folder', 'oldPath' => '/src/Show', 'newPath' => '/dest/Show']]);
        $coordinator->afterMoveOrRename([['kind' => 'folder', 'oldPath' => '/src/Show', 'newPath' => '/dest/Show']], false, new TitleMoveWatch([3 => 1]));
    }

    /**
     * A renamed file Sonarr reads again gets a new file id, and its quality is read from the new
     * name, so each title the waited rescans read is read again, once, in one pass per type.
     */
    public function testTheTitlesARenameRescannedAreReadAgainOnceTheRescanEnds(): void
    {
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('rescan')->willReturnCallback(static function (string $path, ?ServarrRescanReads $reads = null): bool {
            $reads?->add(str_contains($path, 'Movie') ? 'radarr' : 'sonarr', str_contains($path, 'Movie') ? '/movies/Movie (2020)' : '/tv/Show');

            return true;
        });
        $reads = [];
        $titleReads = $this->createMock(ServarrSyncService::class);
        $titleReads->expects(self::exactly(2))->method('syncChangedTitles')->willReturnCallback(static function (string $type, array $paths) use (&$reads): \App\MediaManager\MediaManagerSyncStats {
            $reads[$type] = $paths;

            return new \App\MediaManager\MediaManagerSyncStats();
        });

        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), $titleReads, new RecordingFileRecords()))->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => '/tv/Show/Season 01/a.mkv', 'newPath' => '/tv/Show/Season 01/b.mkv'],
            ['kind' => 'file', 'oldPath' => '/tv/Show/Season 02/c.mkv', 'newPath' => '/tv/Show/Season 02/d.mkv'],
            ['kind' => 'file', 'oldPath' => '/movies/Movie (2020)/m.mkv', 'newPath' => '/movies/Movie (2020)/n.mkv'],
        ]);

        self::assertSame(['sonarr' => ['/tv/Show'], 'radarr' => ['/movies/Movie (2020)']], $reads);
    }

    /** A batch task's renames reach the coordinator as an in-place change of the title. */
    public function testATitleChangedInPlaceIsReadAgainOnceItsRescanEnds(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->expects(self::once())->method('rescan')
            ->with('/tv/Show', self::isInstanceOf(ServarrRescanReads::class))
            ->willReturnCallback(static function (string $path, ?ServarrRescanReads $reads = null): bool {
                $reads?->add('sonarr', $path);

                return true;
            });
        $titleReads = $this->createMock(ServarrSyncService::class);
        $titleReads->expects(self::once())->method('syncChangedTitles')->with('sonarr', ['/tv/Show'])->willReturn(new \App\MediaManager\MediaManagerSyncStats());

        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), $titleReads, new RecordingFileRecords()))->afterInPlaceChange(['/tv/Show']);
    }

    /** A delete and a copy read nothing again, because neither renamed a file Sonarr held. */
    public function testADeleteReadsNothingAgain(): void
    {
        $titleReads = $this->createMock(ServarrSyncService::class);
        $titleReads->expects(self::never())->method('syncChangedTitles');

        (new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), $titleReads, new RecordingFileRecords()))->afterDelete(['/tv/Show']);
    }

    /**
     * A rename across three season folders of one series asks Sonarr to rescan the series once, at
     * its folder, because Sonarr rescans a whole series for each request and three requests read the
     * series three times.
     */
    public function testFileChangesInSeveralFoldersOfOneTitleRescanTheTitleOnce(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('rescanScope')->willReturn('/tv/Show (2020) {tvdb-1}');
        $processor->expects(self::once())->method('rescan')->with('/tv/Show (2020) {tvdb-1}');

        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(ServarrSyncService::class), new RecordingFileRecords()))->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => '/tv/Show (2020) {tvdb-1}/Season 01/a.mkv', 'newPath' => '/tv/Show (2020) {tvdb-1}/Season 01/A.mkv'],
            ['kind' => 'file', 'oldPath' => '/tv/Show (2020) {tvdb-1}/Season 02/b.mkv', 'newPath' => '/tv/Show (2020) {tvdb-1}/Season 02/B.mkv'],
            ['kind' => 'file', 'oldPath' => '/tv/Show (2020) {tvdb-1}/Season 03/c.mkv', 'newPath' => '/tv/Show (2020) {tvdb-1}/Season 03/C.mkv'],
        ]);
    }

    /** A title whose folder moved is rescanned by the move alone, and its files that moved with it send nothing more. */
    public function testFilesOfATitleWhoseFolderMovedSendNoSecondRescan(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('rescanScope')->willReturn('/tv/New (2020) {tvdb-1}');
        $processor->expects(self::once())->method('syncTitleFolderPath')->willReturn(true);
        $processor->expects(self::never())->method('rescan');

        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(ServarrSyncService::class), new RecordingFileRecords()))->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => '/tv/Old (2020) {tvdb-1}/Season 01/a.mkv', 'newPath' => '/tv/New (2020) {tvdb-1}/Season 01/a.mkv'],
            ['kind' => 'folder', 'oldPath' => '/tv/Old (2020) {tvdb-1}', 'newPath' => '/tv/New (2020) {tvdb-1}'],
        ]);
    }

    /** Files copied into two folders of one movie ask Radarr once, and files of two titles once each. */
    public function testACopyAsksEachTitleOnce(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('rescanScope')->willReturnCallback(static fn(string $path): string => str_starts_with($path, '/movies/A') ? '/movies/A (2020)' : '/movies/B (2021)');
        $paths = [];
        $processor->expects(self::exactly(2))->method('rescan')->willReturnCallback(static function (string $path) use (&$paths): bool {
            $paths[] = $path;

            return true;
        });

        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(ServarrSyncService::class), new RecordingFileRecords()))
            ->afterCopy(['/movies/A (2020)/A.mkv', '/movies/A (2020)/Extras/x.mkv', '/movies/A (2020)/A.en.srt', '/movies/B (2021)/B.mkv']);
        self::assertSame(['/movies/A (2020)', '/movies/B (2021)'], $paths);
    }

    /** Season folders a trash run emptied ask Sonarr to rescan their series once. */
    public function testDeletedFoldersOfOneSeriesRescanItOnce(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('rescanScope')->willReturn('/tv/Show (2020) {tvdb-1}');
        $processor->expects(self::once())->method('rescan')->with('/tv/Show (2020) {tvdb-1}', null);

        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(ServarrSyncService::class), new RecordingFileRecords()))
            ->afterDelete(['/tv/Show (2020) {tvdb-1}/Season 01', '/tv/Show (2020) {tvdb-1}/Season 02']);
    }

    /**
     * The renamed files of a title get their records again after its library scan and before Tabularr reads the
     * title, so what it reads is right, and whatever is left gets them when the run ends.
     */
    public function testRenamedFilesGetTheirRecordsBetweenTheLibraryScanAndTheRead(): void
    {
        $title = '/media/Show (2024) {tvdb-1}';
        $records = new RecordingFileRecords(waiting: [$title]);
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('runIsOpen')->willReturn(true);
        $processor->method('rescanScope')->willReturn($title);
        $processor->method('rescan')->willReturnCallback(static function (string $path, ?ServarrRescanReads $reads, bool $waits) use ($records): bool {
            $records->calls[] = 'library scan of ' . $path . ($waits ? ', waited for' : '');
            $reads?->add('sonarr', $path);

            return true;
        });
        $sync = self::createStub(ServarrSyncService::class);
        $sync->method('syncChangedTitles')->willReturnCallback(static function () use ($records): \App\Core\Models\Result {
            $records->calls[] = 'read';

            return \App\Core\Models\Result::success();
        });
        $coordinator = new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), $sync, $records);

        $coordinator->beginRun();
        $coordinator->afterMoveOrRename([['kind' => 'file', 'oldPath' => $title . '/a.mkv', 'newPath' => $title . '/b.mkv'], ['kind' => 'file', 'oldPath' => $title . '/c.mkv', 'newPath' => $title . '/d.mkv']]);
        $coordinator->endRun();

        self::assertSame(['begin', 'library scan of ' . $title . ', waited for', 'settle ' . $title, 'read', 'end'], $records->calls);
    }

    /** A title with no renamed file is asked for no more than before. */
    public function testATitleWithNoRecordToGiveBackIsNotSettled(): void
    {
        $records = new RecordingFileRecords();
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->method('rescanScope')->willReturn('/media/Show');
        $processor->expects(self::once())->method('rescan')->with('/media/Show', self::isInstanceOf(ServarrRescanReads::class), false)->willReturn(true);
        $coordinator = new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(ServarrSyncService::class), $records);

        $coordinator->afterInPlaceChange(['/media/Show/a.mkv']);

        self::assertNotContains('settle /media/Show', $records->calls);
    }

    public function testWhatIsWrittenDownFollowsARenamedFolderAlsoWithScanRequestsOff(): void
    {
        $records = new RecordingFileRecords();
        $coordinator = new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(ServarrSyncService::class), $records);

        $coordinator->afterMoveOrRename([['kind' => 'folder', 'oldPath' => '/media/Show', 'newPath' => '/media/New Show']], updateMediaManager: false);

        self::assertContains('folder /media/Show > /media/New Show', $records->calls);
    }

    /**
     * A run keeps what Sonarr answered about each title only while it is open, so the next run asks
     * again and never takes a series a person changed between the two.
     */
    public function testARunKeepsItsReadsOnlyWhileItIsOpen(): void
    {
        $reads = new ServarrRunTitleReads();
        $coordinator = new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(ServarrSyncService::class), new RecordingFileRecords(), $reads);

        $coordinator->beginRun();
        $reads->remember(self::sonarr(), '/tv/Show', ['id' => 4]);
        self::assertSame(['id' => 4], $reads->recall(self::sonarr(), '/tv/Show'), 'the run keeps what it read');
        $coordinator->endRun();

        self::assertNull($reads->recall(self::sonarr(), '/tv/Show'), 'the end of the run forgets it');
        $reads->remember(self::sonarr(), '/tv/Show', ['id' => 4]);
        self::assertNull($reads->recall(self::sonarr(), '/tv/Show'), 'nothing is kept outside a run');
    }

    /**
     * A library scan gives renamed files new IDs, so the read after the scan asks Sonarr again
     * rather than take what the run read before the files moved.
     */
    public function testALibraryScanOfATitleForgetsWhatTheRunReadOfIt(): void
    {
        $reads = new ServarrRunTitleReads();
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('rescan')->willReturn(true);
        $processor->method('runIsOpen')->willReturn(true);
        $processor->method('rescanScope')->willReturnArgument(0);
        $coordinator = new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class), self::createStub(ServarrSyncService::class), new RecordingFileRecords(), $reads);
        $coordinator->beginRun();
        $reads->remember(self::sonarr(), '/tv/Show', ['id' => 4]);
        $reads->remember(self::sonarr(), '/tv/Other', ['id' => 5]);

        $coordinator->afterInPlaceChange(['/tv/Show']);

        self::assertNull($reads->recall(self::sonarr(), '/tv/Show'));
        self::assertSame(['id' => 5], $reads->recall(self::sonarr(), '/tv/Other'), 'a title the run did not scan keeps its read');
        $coordinator->endRun();
    }

    private static function sonarr(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/tv', 'http://sonarr', 'key', 3, 'Sonarr');
    }
}
