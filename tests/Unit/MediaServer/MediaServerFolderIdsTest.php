<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer;

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\OwedRefreshes\ConnectionVersion;
use App\Library\OwedRefreshes\ConnectionVersionRepository;
use App\MediaServer\MediaServerFolderIds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which media servers showing a library match a title folder by an ID tag in its name. The cases
 * are what Jellyfin 12.4 and 10.11 and Emby 4.10 and 4.9 read from a folder's name in the lab on
 * 2026-12-15, on a scan with no metadata provider in reach, and what Plex 1.43, signed in, matched on
 * 2026-12-05. Emby takes a show's TMDB or IMDb ID from the name too, and 4.9 matched the show by its
 * name all the same, so neither counts. Plex was asked only about its own and Jellyfin's spellings,
 * and a spelling it was not asked about counts as one it passes over.
 */
final class MediaServerFolderIdsTest extends TestCase
{
    /** @return iterable<string, array{string, string, MediaKind, string, bool}> */
    public static function measured(): iterable
    {
        $plex = ['{tvdb-', '{tmdb-', '{imdb-', '[imdbid-', '[imdbid='];
        foreach (['series' => ['tvdb' => '114921', 'tmdb' => '30977', 'imdb' => 'tt1515996'], 'movie' => ['tmdb' => '1028547', 'imdb' => 'tt22307338']] as $kind => $ids) {
            foreach ($ids as $site => $id) {
                foreach (['{' => '}', '[' => ']', '(' => ')'] as $open => $close) {
                    foreach ([$site . '-', $site . '=', $site . 'id-', $site . 'id='] as $inside) {
                        $tag = $open . $inside . $id . $close;
                        yield 'jellyfin 12 ' . $kind . ' ' . $tag => ['jellyfin', '12.4.0', MediaKind::from($kind), $tag, true];
                        yield 'jellyfin 10.11 ' . $kind . ' ' . $tag => ['jellyfin', '10.11.11', MediaKind::from($kind), $tag, $site === 'imdb' || ($open === '[' && str_contains($inside, 'id'))];
                        yield 'emby ' . $kind . ' ' . $tag => ['emby', '4.10.3.0', MediaKind::from($kind), $tag, $kind === 'series' ? $site === 'tvdb' && $open !== '(' : $site === 'imdb' || $open !== '('];
                        yield 'plex ' . $kind . ' ' . $tag => ['plex', '1.43.6.11212', MediaKind::from($kind), $tag, in_array($open . $inside, $plex, true)];
                    }
                }
            }
        }
    }

    #[DataProvider('measured')]
    public function testAServerMatchesAFolderByTheTagsItReads(string $type, string $version, MediaKind $kind, string $tag, bool $reads): void
    {
        $missing = $this->folderIds([[$type, 'Den']], $version)->serversWithoutAnId('/media/Library/Title (2019) ' . $tag, $kind);

        self::assertSame($reads ? [] : ['Den'], array_column($missing, 'name'));
    }

    /** A folder with no ID is matched by no server, and each is named with the tags it reads. */
    public function testAFolderWithNoIdNamesEveryServerThatShowsTheLibrary(): void
    {
        $missing = $this->folderIds([['plex', 'Living Room'], ['emby', 'Den']])->serversWithoutAnId('/media/Library/Title (2019)', MediaKind::Series);

        self::assertSame(['Living Room', 'Den'], array_column($missing, 'name'));
        self::assertSame(['{tvdb-', '{tvdb=', '{tvdbid-', '{tvdbid=', '[tvdb-', '[tvdb=', '[tvdbid-', '[tvdbid='], $missing[1]['tags']);
    }

    /** A version that could not be read, or that no probe has seen yet, counts as the newest Jellyfin. */
    public function testAnUnknownVersionCountsAsTheNewest(): void
    {
        self::assertSame([], $this->folderIds([['jellyfin', 'Den']])->serversWithoutAnId('/media/Library/Title (2019) {tvdb-114921}', MediaKind::Series));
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

        $missing = (new MediaServerFolderIds($libraries, $registry, self::createStub(ConnectionVersionRepository::class), self::createStub(ResultHandler::class)))->serversWithoutAnId('/media/Library/Title (2019)', MediaKind::Series);

        self::assertSame(['Den'], array_column($missing, 'name'));
    }

    /** @param list<array{string, string}> $servers type and name of each media server the library lists */
    private function folderIds(array $servers, string $version = ''): MediaServerFolderIds
    {
        $connections = [];
        foreach ($servers as $index => [$type, $name]) {
            $connections[] = new Connection('server' . $index, $name, $type, true, 'localhost', 8096, false, '', 'key', '');
        }
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturn(new LibraryPath('/media/Library', 'series', 1, null, false, array_map(static fn(Connection $connection): string => $connection->id, $connections)));
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);

        $versions = self::createStub(ConnectionVersionRepository::class);
        $versions->method('find')->willReturn(Result::successWithNullableObject($version === '' ? null : new ConnectionVersion($version, []), ConnectionVersion::class));

        return new MediaServerFolderIds($libraries, $registry, $versions, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
