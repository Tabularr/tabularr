<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer;

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\MediaServer\MediaServerFolderIds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which media servers showing a library match a title folder by an ID tag in its name. The cases
 * are what Jellyfin 10.11, Emby 4.9, and Plex 1.43, signed in, did on a fresh library scan in the
 * lab on 2026-12-05, with each folder named for one work and tagged with another work's ID: a server
 * that reads the tag matched the tagged work, and one that passes it over matched the named work.
 */
final class MediaServerFolderIdsTest extends TestCase
{
    /** @return iterable<string, array{string, MediaKind, string, bool}> */
    public static function measured(): iterable
    {
        $series = ['{tvdb-114921}', '{tmdb-30977}', '{imdb-tt1515996}', '[tvdbid-114921]', '[tvdbid=114921]', '[tmdbid-30977]', '[tmdbid=30977]', '[imdbid-tt1515996]', '[imdbid=tt1515996]'];
        $jellyfinSeries = ['[tvdbid-114921]', '[tvdbid=114921]', '[tmdbid-30977]', '[tmdbid=30977]', '[imdbid-tt1515996]', '[imdbid=tt1515996]', '{imdb-tt1515996}'];
        $embySeries = ['{tvdb-114921}', '[tvdbid-114921]', '[tvdbid=114921]'];
        $plexSeries = ['{tvdb-114921}', '{tmdb-30977}', '{imdb-tt1515996}', '[imdbid-tt1515996]', '[imdbid=tt1515996]'];
        foreach ($series as $tag) {
            yield 'jellyfin series ' . $tag => ['jellyfin', MediaKind::Series, $tag, in_array($tag, $jellyfinSeries, true)];
            yield 'emby series ' . $tag => ['emby', MediaKind::Series, $tag, in_array($tag, $embySeries, true)];
            yield 'plex series ' . $tag => ['plex', MediaKind::Series, $tag, in_array($tag, $plexSeries, true)];
        }
        $movies = ['{tmdb-1028547}', '{imdb-tt22307338}', '[tmdbid-1028547]', '[tmdbid=1028547]', '[imdbid-tt22307338]', '[imdbid=tt22307338]'];
        foreach ($movies as $tag) {
            yield 'jellyfin movie ' . $tag => ['jellyfin', MediaKind::Movie, $tag, $tag !== '{tmdb-1028547}'];
            yield 'emby movie ' . $tag => ['emby', MediaKind::Movie, $tag, true];
            yield 'plex movie ' . $tag => ['plex', MediaKind::Movie, $tag, !in_array($tag, ['[tmdbid-1028547]', '[tmdbid=1028547]'], true)];
        }
    }

    #[DataProvider('measured')]
    public function testAServerMatchesAFolderByTheTagsItReads(string $type, MediaKind $kind, string $tag, bool $reads): void
    {
        $missing = $this->folderIds([[$type, 'Den']])->serversWithoutAnId('/media/Library/Title (2019) ' . $tag, $kind);

        self::assertSame($reads ? [] : ['Den'], array_column($missing, 'name'));
    }

    /** A folder with no ID is matched by no server, and each is named with the tags it reads. */
    public function testAFolderWithNoIdNamesEveryServerThatShowsTheLibrary(): void
    {
        $missing = $this->folderIds([['plex', 'Living Room'], ['emby', 'Den']])->serversWithoutAnId('/media/Library/Title (2019)', MediaKind::Series);

        self::assertSame(['Living Room', 'Den'], array_column($missing, 'name'));
        self::assertSame(['{tvdb-', '[tvdbid-', '[tvdbid='], $missing[1]['tags']);
    }

    /** A library no media server shows has no server to name, whatever its folder holds. */
    public function testALibraryNoServerShowsNamesNone(): void
    {
        self::assertSame([], $this->folderIds([])->serversWithoutAnId('/media/Library/Title (2019)', MediaKind::Movie));
    }

    /** A connection of another role, or one the library does not list, is never named. */
    public function testOnlyTheMediaServersTheLibraryListsCount(): void
    {
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturn(new LibraryPath('/media/Library', 'series', 1, null, false, ['listed']));
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([
            new Connection('listed', 'Den', 'emby', true, 'localhost', 8096, false, '', 'key', ''),
            new Connection('unlisted', 'Attic', 'jellyfin', true, 'localhost', 8096, false, '', 'key', ''),
            new Connection('manager', 'Main', 'sonarr', true, 'localhost', 8989, false, '', 'key', ''),
        ]);

        $missing = (new MediaServerFolderIds($libraries, $registry))->serversWithoutAnId('/media/Library/Title (2019)', MediaKind::Series);

        self::assertSame(['Den'], array_column($missing, 'name'));
    }

    /** @param list<array{string, string}> $servers type and name of each media server the library lists */
    private function folderIds(array $servers): MediaServerFolderIds
    {
        $connections = [];
        foreach ($servers as $index => [$type, $name]) {
            $connections[] = new Connection('server' . $index, $name, $type, true, 'localhost', 8096, false, '', 'key', '');
        }
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturn(new LibraryPath('/media/Library', 'series', 1, null, false, array_map(static fn(Connection $connection): string => $connection->id, $connections)));
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);

        return new MediaServerFolderIds($libraries, $registry);
    }
}
