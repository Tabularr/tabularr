<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Models\LogLevel;
use App\Library\Scanner\MediaManagerQuickSyncRunner;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaManager\MediaManagerSyncStats;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

final class MediaManagerQuickSyncRunnerTest extends TestCase
{
    public function testRunDelegatesToSyncQuick(): void
    {
        $stats = self::createStub(MediaManagerSyncStats::class);
        $stats->method('getUpdated')->willReturn(3);
        $stats->method('getUnchanged')->willReturn(42);
        $stats->method('getSkipped')->willReturn(0);
        $stats->method('getFailed')->willReturn(0);

        $syncService = $this->createMock(ServarrSyncService::class);
        $syncService->expects($this->once())
            ->method('syncQuick')
            ->with('sonarr', null)
            ->willReturn($stats);

        $logger = new SpyLogger();

        $task = new MediaManagerQuickSyncRunner(new MediaManagerScanSyncs(['sonarr' => $syncService]), $logger);
        $task->run();
        self::assertSame(['Media manager quick sync complete.'], $logger->messagesAt(LogLevel::Verbose));
        self::assertSame(['run: directoryPrefix=ALL', 'Updated=3 Unchanged=42 Skipped=0 Failed=0'], $logger->messagesAt(LogLevel::Debug));
        self::assertSame([], $logger->messagesAt(LogLevel::Info));
    }

    public function testRunPassesDirectoryPrefix(): void
    {
        $stats = self::createStub(MediaManagerSyncStats::class);
        $stats->method('getUpdated')->willReturn(1);
        $stats->method('getUnchanged')->willReturn(50);
        $stats->method('getSkipped')->willReturn(2);
        $stats->method('getFailed')->willReturn(1);

        $syncService = $this->createMock(ServarrSyncService::class);
        $syncService->expects($this->once())
            ->method('syncQuick')
            ->with('sonarr', '/media/movies')
            ->willReturn($stats);

        $logger = new SpyLogger();

        $task = new MediaManagerQuickSyncRunner(new MediaManagerScanSyncs(['sonarr' => $syncService]), $logger);
        $task->run('/media/movies');
        self::assertSame(['Media manager quick sync complete.'], $logger->messagesAt(LogLevel::Verbose));
        self::assertSame(['run: directoryPrefix=/media/movies', 'Updated=1 Unchanged=50 Skipped=2 Failed=1'], $logger->messagesAt(LogLevel::Debug));
        self::assertSame([], $logger->messagesAt(LogLevel::Info));
    }

    public function testEachTypeGetsItsOwnPassAndTheCountsAreSummed(): void
    {
        $stats = self::createStub(MediaManagerSyncStats::class);
        $stats->method('getUpdated')->willReturn(2);
        $stats->method('getUnchanged')->willReturn(5);
        $stats->method('getSkipped')->willReturn(1);
        $stats->method('getFailed')->willReturn(0);

        $asked = [];
        $syncService = self::createStub(ServarrSyncService::class);
        $syncService->method('syncQuick')->willReturnCallback(
            static function (string $type, ?string $prefix) use (&$asked, $stats): MediaManagerSyncStats {
                $asked[] = [$type, $prefix];
                return $stats;
            },
        );

        $logger = new SpyLogger();

        $task = new MediaManagerQuickSyncRunner(
            new MediaManagerScanSyncs(['radarr' => $syncService, 'sonarr' => $syncService]),
            $logger,
        );
        $task->run('/media');

        self::assertSame([['radarr', '/media'], ['sonarr', '/media']], $asked);
        self::assertSame(['Media manager quick sync complete.'], $logger->messagesAt(LogLevel::Verbose));
        self::assertSame(['run: directoryPrefix=/media', 'Updated=4 Unchanged=10 Skipped=2 Failed=0'], $logger->messagesAt(LogLevel::Debug));
        self::assertSame([], $logger->messagesAt(LogLevel::Info));
    }
}
