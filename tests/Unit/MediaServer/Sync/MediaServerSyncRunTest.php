<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Connections\Registry\Connection;
use App\Core\Progress\NullWorkProgress;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerSyncRun;
use PHPUnit\Framework\TestCase;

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
            $namesConnection,
        );
    }
}
