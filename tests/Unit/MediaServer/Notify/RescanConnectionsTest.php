<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\MediaServer\Notify\RescanConnections;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

/** The connections a rescan asks: those the library paths over and under a folder name, and no others. */
final class RescanConnectionsTest extends TestCase
{
    public function testAFolderIsCoveredByTheConnectionsOfTheLibraryPathOverIt(): void
    {
        self::assertSame(['Sonarr Main', 'Plex'], $this->connections()->namesCovering(['/media/tv/Show (2020)/Season 01']));
        self::assertSame(['Radarr'], $this->connections()->namesCovering(['/media/movies']));
        self::assertSame([], $this->connections()->namesCovering(['/media/tvextra/Show']));
        self::assertSame([], $this->connections()->namesCovering(['/elsewhere']));
    }

    public function testAFolderOverSeveralLibraryPathsIsCoveredByAllOfThem(): void
    {
        self::assertSame(['Sonarr Main', 'Radarr', 'Plex'], $this->connections()->namesCovering(['/media']));
        self::assertSame(['/media/tv', '/media/movies', '/media/music'], array_column($this->connections()->pathsUnder('/media'), 'path'));
        self::assertSame([], $this->connections()->pathsUnder('/media/tv/Show (2020)'));
    }

    public function testEachKindIsLeftOutWhenItIsNotAsked(): void
    {
        self::assertSame(['Plex'], $this->connections()->namesCovering(['/media/tv'], mediaManagers: false));
        self::assertSame(['Sonarr Main'], $this->connections()->namesCovering(['/media/tv'], mediaServers: false));
    }

    /** A disabled connection, one of another kind, and one that no longer exists are never asked. */
    public function testOnlyUsableConnectionsOfTheirKindAreAsked(): void
    {
        self::assertSame([], $this->connections()->namesCovering(['/media/music']));
    }

    /** A connection saved without a name is named by its product. */
    public function testAConnectionWithNoNameTakesItsProducts(): void
    {
        self::assertSame('Plex', RescanConnections::nameOf($this->connection('p', 'plex', ' ')));
    }

    private function connections(): RescanConnections
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $known = [
            'sonarr' => $this->connection('sonarr', 'sonarr', 'Sonarr Main'),
            'radarr' => $this->connection('radarr', 'radarr', ''),
            'plex'   => $this->connection('plex', 'plex', 'Plex'),
            'off'    => $this->connection('off', 'lidarr', 'Lidarr', false),
            'tmdb'   => $this->connection('tmdb', 'themoviedb', 'TMDB'),
        ];
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => $known[$key] ?? null);

        return new RescanConnections(FixedLibraryRegistry::of([
            new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'series', 1, 'sonarr', false, ['plex'])]),
            new Library('films', 'Films', '', [
                new LibraryPath('/media/movies', 'movie', 1, 'radarr', false, []),
                new LibraryPath('/media/music', 'music', 2, 'off', false, ['tmdb', 'gone']),
            ]),
        ]), $registry);
    }

    private function connection(string $id, string $type, string $name, bool $enabled = true): Connection
    {
        return new Connection($id, $name, $type, $enabled, 'host', 1, false, '', 'key', '');
    }
}
