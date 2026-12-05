<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Library\Libraries\LibraryConnectionServing;
use App\MediaManager\MediaManagerLibraryFills;
use App\MediaServer\Sync\MediaServerLibraryFills;
use PHPUnit\Framework\TestCase;

/**
 * A save that makes a connection serve a library forgets that pair's fill record, and names
 * each connection that served no library before.
 */
final class LibraryConnectionServingTest extends TestCase
{
    public function testANewlyServedLibraryIsForgottenAndAConnectionThatServedNothingIsNamed(): void
    {
        $servers = $this->createMock(MediaServerLibraryFills::class);
        $servers->method('served')->willReturnOnConsecutiveCalls(
            [1 => ['key' => 'plex', 'type' => 'plex', 'libraries' => [7 => 'movies']]],
            [
                1 => ['key' => 'plex', 'type' => 'plex', 'libraries' => [7 => 'movies', 8 => 'shows']],
                2 => ['key' => 'jellyfin', 'type' => 'jellyfin', 'libraries' => [7 => 'movies']],
            ],
        );
        $servers->expects(self::once())->method('forget')->with([1 => [8], 2 => [7]]);
        $managers = $this->createMock(MediaManagerLibraryFills::class);
        $managers->method('served')->willReturnOnConsecutiveCalls([], [3 => ['key' => 'sonarr', 'type' => 'sonarr', 'libraries' => [8 => 'shows']]]);
        $managers->expects(self::once())->method('forget')->with([3 => [8]]);
        $serving = new LibraryConnectionServing($servers, $managers);

        $started = $serving->startServing($serving->snapshot());

        self::assertSame([
            ['connection_id' => 2, 'type' => 'jellyfin', 'library_ids' => [7]],
            ['connection_id' => 3, 'type' => 'sonarr', 'library_ids' => [8]],
        ], $started, 'Plex served a library before, so checking it for another path starts no Update');
    }

    /**
     * A restore onto a database built anew gives each row id to another connection or library.
     * Plex goes on serving what it served, so it starts no Update, and the fill records under
     * the ids are forgotten, because they are of other pairs. Jellyfin has Plex's old id and
     * served nothing.
     */
    public function testAnIdTwoConnectionsShareAcrossARestoreConfusesNeither(): void
    {
        $servers = $this->createMock(MediaServerLibraryFills::class);
        $servers->method('served')->willReturnOnConsecutiveCalls(
            [1 => ['key' => 'plex', 'type' => 'plex', 'libraries' => [7 => 'movies', 8 => 'shows']], 4 => ['key' => 'emby', 'type' => 'emby', 'libraries' => [9 => 'kids']]],
            [
                1 => ['key' => 'jellyfin', 'type' => 'jellyfin', 'libraries' => [7 => 'shows']],
                2 => ['key' => 'plex', 'type' => 'plex', 'libraries' => [7 => 'shows', 8 => 'movies']],
                4 => ['key' => 'emby', 'type' => 'emby', 'libraries' => [9 => 'kids', 8 => 'movies']],
            ],
        );
        $servers->expects(self::once())->method('forget')->with([1 => [7], 2 => [7, 8], 4 => [8]]);
        $managers = self::createStub(MediaManagerLibraryFills::class);
        $managers->method('served')->willReturn([]);
        $serving = new LibraryConnectionServing($servers, $managers);

        $started = $serving->startServing($serving->snapshot());

        self::assertSame([['connection_id' => 1, 'type' => 'jellyfin', 'library_ids' => [7]]], $started);
    }

    /** A library whose row id another one has now is unfilled, though both are served before and after. */
    public function testALibraryWithAnotherRowIdIsUnfilled(): void
    {
        $servers = self::createStub(MediaServerLibraryFills::class);
        $servers->method('served')->willReturn([]);
        $managers = $this->createMock(MediaManagerLibraryFills::class);
        $managers->method('served')->willReturnOnConsecutiveCalls(
            [3 => ['key' => '3', 'type' => 'sonarr', 'libraries' => [7 => 'a', 8 => 'b', 9 => '']]],
            [3 => ['key' => '3', 'type' => 'sonarr', 'libraries' => [7 => 'b', 8 => 'a', 9 => '']]],
        );
        $managers->expects(self::once())->method('forget')->with([3 => [7, 8]]);
        $serving = new LibraryConnectionServing($servers, $managers);

        self::assertSame([], $serving->startServing($serving->snapshot()));
    }

    /**
     * A path added to a library a media server already serves, and a path of it that newly names
     * the server, each forget the server's fill record of that library, so the next scan reads
     * the library on that server as a first fill. Neither starts an Update, because the server
     * served the library before.
     *
     * @param array<int, list<string>> $before the paths of each library that named the server
     * @param array<int, list<string>> $after
     * @param list<int> $forgotten
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pathsThatNameAServer')]
    public function testAPathThatNewlyNamesAServerForgetsTheRecordOfItsLibrary(array $before, array $after, array $forgotten): void
    {
        $served = [1 => ['key' => 'jellyfin', 'type' => 'jellyfin', 'libraries' => [7 => 'movies', 8 => 'shows']]];
        $servers = $this->createMock(MediaServerLibraryFills::class);
        $servers->method('served')->willReturn($served);
        $servers->method('servedPaths')->willReturnOnConsecutiveCalls([1 => $before], [1 => $after]);
        $servers->expects(self::once())->method('forget')->with($forgotten === [] ? [] : [1 => $forgotten]);
        $managers = self::createStub(MediaManagerLibraryFills::class);
        $managers->method('served')->willReturn([]);
        $serving = new LibraryConnectionServing($servers, $managers);

        self::assertSame([], $serving->startServing($serving->snapshot()));
    }

    /** @return iterable<string, array{array<int, list<string>>, array<int, list<string>>, list<int>}> */
    public static function pathsThatNameAServer(): iterable
    {
        yield 'a path added to one library' => [[7 => ['/m/Movies'], 8 => ['/m/Shows']], [7 => ['/m/Movies', '/m/Movies 2'], 8 => ['/m/Shows']], [7]];
        yield 'a path replaced by another' => [[7 => ['/m/Movies'], 8 => ['/m/Shows']], [7 => ['/m/Movies'], 8 => ['/n/Shows']], [8]];
        yield 'the same paths in another order' => [[7 => ['/m/A', '/m/B'], 8 => ['/m/Shows']], [7 => ['/m/B', '/m/A'], 8 => ['/m/Shows']], []];
        yield 'a path that no longer names the server' => [[7 => ['/m/A', '/m/B'], 8 => ['/m/Shows']], [7 => ['/m/A'], 8 => ['/m/Shows']], []];
    }

    /** Paths that cannot be read on either side compare by library alone, as a parked record without them does. */
    public function testPathsThatCannotBeReadCompareByLibraryAlone(): void
    {
        $served = [1 => ['key' => 'jellyfin', 'type' => 'jellyfin', 'libraries' => [7 => 'movies']]];
        $servers = $this->createMock(MediaServerLibraryFills::class);
        $servers->method('served')->willReturn($served);
        $servers->method('servedPaths')->willReturnOnConsecutiveCalls(null, [1 => [7 => ['/m/Movies']]]);
        $servers->expects(self::once())->method('forget')->with([]);
        $managers = self::createStub(MediaManagerLibraryFills::class);
        $managers->method('served')->willReturn([]);
        $serving = new LibraryConnectionServing($servers, $managers);

        self::assertSame([], $serving->startServing($serving->snapshot()));
    }

    /** The paths survive the record a restore parks beside the database, and a record without them reads as before. */
    public function testTheServedPathsSurviveTheParkedRecord(): void
    {
        $withPaths = new \App\Library\Libraries\ServedConnection('jellyfin', 1, 'jellyfin', ['key:movies' => 7], true, ['key:movies' => ['/m/Movies']]);
        $without = new \App\Library\Libraries\ServedConnection('plex', 2, 'plex', ['key:movies' => 7], true);

        self::assertEquals($withPaths, \App\Library\Libraries\ServedConnection::fromArray(json_decode((string) json_encode($withPaths->toArray()), true)));
        self::assertEquals($without, \App\Library\Libraries\ServedConnection::fromArray(json_decode((string) json_encode($without->toArray()), true)));
        self::assertNull(\App\Library\Libraries\ServedConnection::fromArray(['paths' => ['key:movies' => '/m/Movies']] + $withPaths->toArray()));
    }

    /**
     * A path moved from one library to another, where it names the same media server, carries the
     * server's record of the library it left to the library it joined, with that library's own
     * record when the server served it before. A path new to the server alongside it forgets the
     * record, as any new path does. None starts an Update.
     *
     * @param array<int, string> $servedAfter
     * @param array<int, list<string>> $after
     * @param list<array{connection_id: int, library_id: int, from: list<int>, own: bool}> $carried
     * @param array<int, list<int>> $forgotten
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('movedPaths')]
    public function testAPathMovedToAnotherLibraryCarriesTheServersRecord(array $servedAfter, array $after, array $carried, array $forgotten): void
    {
        $servers = $this->createMock(MediaServerLibraryFills::class);
        $servers->method('served')->willReturnOnConsecutiveCalls(
            [1 => ['key' => 'plex', 'type' => 'plex', 'libraries' => [7 => 'movies', 8 => 'films']]],
            [1 => ['key' => 'plex', 'type' => 'plex', 'libraries' => $servedAfter]],
        );
        $servers->method('servedPaths')->willReturnOnConsecutiveCalls([1 => [7 => ['/m/4K', '/m/Movies'], 8 => ['/m/Films']]], [1 => $after]);
        $servers->expects(self::once())->method('forget')->with($forgotten);
        $servers->expects(self::once())->method('carry')->with($carried);
        $managers = self::createStub(MediaManagerLibraryFills::class);
        $managers->method('served')->willReturn([]);
        $serving = new LibraryConnectionServing($servers, $managers);

        self::assertSame([], $serving->startServing($serving->snapshot()));
    }

    /** @return iterable<string, array{array<int, string>, array<int, list<string>>, list<array{connection_id: int, library_id: int, from: list<int>, own: bool}>, array<int, list<int>>}> */
    public static function movedPaths(): iterable
    {
        yield 'to a library the server served' => [
            [7 => 'movies', 8 => 'films'], [7 => ['/m/Movies'], 8 => ['/m/4K', '/m/Films']],
            [['connection_id' => 1, 'library_id' => 8, 'from' => [7], 'own' => true]], [],
        ];
        yield 'the only path, to a library the server did not serve' => [
            [9 => 'uhd'], [9 => ['/m/4K']],
            [['connection_id' => 1, 'library_id' => 9, 'from' => [7], 'own' => false]], [],
        ];
        yield 'with a path new to the server' => [
            [7 => 'movies', 8 => 'films'], [7 => ['/m/Movies'], 8 => ['/m/4K', '/m/Films', '/m/New']],
            [], [1 => [8]],
        ];
    }

    /** A record that cannot be read before the save forgets nothing and names nobody. */
    public function testAnUnreadableSnapshotChangesNothing(): void
    {
        $servers = $this->createMock(MediaServerLibraryFills::class);
        $servers->method('served')->willReturn(null);
        $servers->expects(self::never())->method('forget');
        $managers = self::createStub(MediaManagerLibraryFills::class);
        $managers->method('served')->willReturn([]);
        $serving = new LibraryConnectionServing($servers, $managers);

        self::assertNull($serving->snapshot());
        self::assertSame([], $serving->startServing(null));
    }
}
