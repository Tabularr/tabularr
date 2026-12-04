<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Progress\NullWorkProgress;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerSyncRun;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

final class MediaServerSyncRunTest extends TestCase
{
    public function testALibraryOfAServiceWithOneConnectionGoesByItsOwnName(): void
    {
        $run = $this->syncRun(namesConnection: false);

        self::assertSame(['Music', 'Plex'], [$run->progressName('Music'), $run->serverName()]);
    }

    /** One lane walks both Plex connections, so each line says which one it is reading. */
    public function testALibraryOfAServiceWithSeveralConnectionsNamesItsConnection(): void
    {
        $run = $this->syncRun(namesConnection: true);

        self::assertSame(
            ['Music on Plex Music', 'Plex Music', 'Plex Music'],
            [$run->progressName('Music'), $run->progressName(''), $run->serverName()],
        );
    }

    /**
     * Every Plex, Jellyfin, and Emby sync maps the server's paths through the run's mapper, so a
     * path the server sends with a NUL byte is logged once at Warning through the handler the
     * pipeline gives the run, however many steps of the sync ask about it.
     */
    public function testTheRunsMapperLogsAServerPathWithANulByteOnce(): void
    {
        $refusals = new SpyLogger();
        $run = MediaServerSyncRun::start(
            new Connection('plex', 'Plex', 'plex', true, 'host', 32400, false, '', 'key', ''),
            1,
            MediaServerService::from('plex'),
            'http://host:32400',
            'key',
            new MediaServerSyncStats(),
            new NullWorkProgress(),
            null,
            false,
            false,
            MusicSectionMode::Include,
            ['/media'],
            new ResultHandler($refusals),
        );

        self::assertSame([], $run->pathMapper->toLocalCandidates("/media/a\0b.mkv"));
        self::assertNull($run->pathMapper->toLocal("/media/a\0b.mkv"));
        self::assertSame(['/media/a.mkv'], $run->pathMapper->toLocalCandidates('/media/a.mkv'));
        $warnings = $refusals->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('/media/a\0b.mkv, holds a NUL byte', $warnings[0]);
    }

    private function syncRun(bool $namesConnection): MediaServerSyncRun
    {
        $connection = new Connection('plex_music', 'Plex Music', 'plex', true, 'host', 32400, false, '', 'key', '');

        return MediaServerSyncRun::start(
            $connection,
            6,
            MediaServerService::from('plex'),
            'http://host:32400',
            'key',
            new MediaServerSyncStats(),
            new NullWorkProgress(),
            null,
            false,
            false,
            MusicSectionMode::Include,
            ['/media/Music'],
            new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
            $namesConnection,
        );
    }
}
