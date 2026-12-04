<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrRefreshPassGuard;
use App\Connections\Servarr\Updates\ServarrSyncCoordinator;
use App\Core\Logging\LoggerInterface;
use App\MediaManager\TitleMoveWatch;
use PHPUnit\Framework\TestCase;

final class ServarrSyncCoordinatorTest extends TestCase
{
    public function testFolderChangeThatIsATitleRootSyncsPathWithoutExtraRescan(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())
            ->method('syncTitleFolderPath')
            ->with('/media/Show (2024) {tvdb-1}', '/media/moved/Show (2024) {tvdb-1}')
            ->willReturn(true);
        $servarrProcessor->expects(self::never())->method('rescan');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class));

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

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class));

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

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class));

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

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class));

        $coordinator->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => '/old/ep1.mkv', 'newPath' => '/media/Show (2024) {tvdb-1}/Season 01/ep1.mkv'],
            ['kind' => 'file', 'oldPath' => '/old/ep2.mkv', 'newPath' => '/media/Show (2024) {tvdb-1}/Season 01/ep2.mkv'],
        ]);
    }

    public function testAServarrExceptionDuringOneChangeDoesNotStopTheRest(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->method('syncTitleFolderPath')->willThrowException(new \RuntimeException('hub down'));
        $servarrProcessor->expects(self::once())
            ->method('rescan')
            ->with('/media/Other Show (2024) {tvdb-2}/ep1.mkv');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class));

        $coordinator->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => '/media/Show (2024) {tvdb-1}', 'newPath' => '/media/moved/Show (2024) {tvdb-1}'],
            ['kind' => 'file', 'oldPath' => '/old/ep1.mkv', 'newPath' => '/media/Other Show (2024) {tvdb-2}/ep1.mkv'],
        ]);
    }

    public function testAfterCopyRescansEveryDestinationPath(): void
    {
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::exactly(2))->method('rescan');

        $coordinator = new ServarrSyncCoordinator($servarrProcessor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class));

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
        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), self::createStub(ServarrRefreshPassGuard::class)))->afterMoveOrRename([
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

        $coordinator = new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), $guard);

        self::assertSame($watch, $coordinator->beforeTitleFolderMove(['/media/Show'], true));
    }

    public function testBeforeTitleFolderMoveWaitsForNothingWithoutExternalUpdates(): void
    {
        $guard = $this->createMock(ServarrRefreshPassGuard::class);
        $guard->expects(self::never())->method('waitBeforeMove');

        $coordinator = new ServarrSyncCoordinator(self::createStub(ServarrProcessor::class), self::createStub(LoggerInterface::class), $guard);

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

        (new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), $guard))->afterMoveOrRename([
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

        $coordinator = new ServarrSyncCoordinator($processor, self::createStub(LoggerInterface::class), $guard);
        $coordinator->afterMoveOrRename([['kind' => 'folder', 'oldPath' => '/src/Show', 'newPath' => '/dest/Show']]);
        $coordinator->afterMoveOrRename([['kind' => 'folder', 'oldPath' => '/src/Show', 'newPath' => '/dest/Show']], false, new TitleMoveWatch([3 => 1]));
    }
}
