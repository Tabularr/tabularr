<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\MediaServer\Support\MediaServerPathPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The rule that a connection serves only the library paths that name it.
 *
 * An empty list is None. A row without the key names no server, so it serves no connection,
 * and a fixture that forgets to name its servers syncs nothing.
 */
final class MediaServerPathPolicyTest extends TestCase
{
    /**
     * @param list<int>|null $allowed null omits the key entirely
     * @return array{path: string, media_type: string, title_depth: int, media_server_connection_ids?: list<int>}
     */
    private static function row(string $path, ?array $allowed = []): array
    {
        $row = ['path' => $path, 'media_type' => 'series', 'title_depth' => 1];
        if ($allowed !== null) {
            $row['media_server_connection_ids'] = $allowed;
        }

        return $row;
    }

    public function testARowWithoutTheKeyServesNoConnection(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([self::row('/media/Series/ANIME', null)]);

        self::assertSame([], $policy->pathsFor(1));
        self::assertSame([], $policy->filterScope(1, ['/media/Series/ANIME/Some Show']));
    }

    public function testAnEmptyListServesNoConnection(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([self::row('/media/Series/ANIME', [])]);

        self::assertSame([], $policy->pathsFor(1));
        self::assertSame([], $policy->pathsFor(2));
        self::assertSame([], $policy->filterScope(2, ['/media/Series/ANIME/Some Show']));
    }

    public function testABoundPathIsHiddenFromEveryOtherConnection(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([
            self::row('/media/Series/ANIME', [1]),
            self::row('/media/Series/KIDS', [1, 2]),
            self::row('/media/Series/TV'),
        ]);

        self::assertSame(['/media/Series/ANIME', '/media/Series/KIDS'], $policy->pathsFor(1));
        self::assertSame(['/media/Series/KIDS'], $policy->pathsFor(2), 'a connection the path does not name must not see it');
        self::assertSame([], $policy->pathsFor(3));
    }

    /** The list is a set, not a single owner. A path can serve Plex and Emby. */
    public function testAPathCanBeBoundToSeveralConnections(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([self::row('/media/Series/ANIME', [1, 2])]);

        self::assertSame(['/media/Series/ANIME'], $policy->pathsFor(1));
        self::assertSame(['/media/Series/ANIME'], $policy->pathsFor(2));
        self::assertSame([], $policy->pathsFor(3));
    }

    /**
     * The scope filter covers the targeted sync path, which never opens a library listing
     * and so never reaches the overlap gate.
     */
    public function testScopeFilterDropsTitleDirsUnderAnExcludedPath(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([
            self::row('/media/Series/ANIME', [1]),
            self::row('/media/Series/KIDS', [1, 2]),
        ]);
        $scope = ['/media/Series/ANIME/Some Show', '/media/Series/KIDS/Other Show'];

        self::assertSame($scope, $policy->filterScope(1, $scope));
        self::assertSame(['/media/Series/KIDS/Other Show'], $policy->filterScope(2, $scope));
    }

    /** A broad scope that contains a named path is kept. The match is bidirectional. */
    public function testScopeFilterKeepsAScopeThatContainsAnAllowedPath(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([self::row('/media/Series/ANIME', [1])]);

        self::assertSame(['/media/Series'], $policy->filterScope(1, ['/media/Series']));
    }

    public function testScopeFilterDropsPathsOutsideEveryLibraryPath(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([self::row('/media/Series/ANIME', [1])]);

        self::assertSame([], $policy->filterScope(1, ['/somewhere/else']));
    }

    /** A connection bound to nothing gets an empty scope rather than the whole library. */
    public function testScopeFilterIsEmptyForAConnectionBoundToNoPath(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([self::row('/media/Series/ANIME', [1])]);

        self::assertSame([], $policy->filterScope(2, ['/media/Series/ANIME/Some Show']));
    }

    /** Trailing slashes and backslashes must not defeat the match. */
    public function testPathsAreNormalizedBeforeMatching(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([self::row('D:/media/Series/ANIME/', [1])]);

        self::assertSame(['D:/media/Series/ANIME'], $policy->pathsFor(1));
        self::assertSame(
            ['D:\\media\\Series\\ANIME\\Some Show'],
            $policy->filterScope(1, ['D:\\media\\Series\\ANIME\\Some Show']),
        );
    }

    /** Overlapping library roots do not duplicate the work a scoped pass receives. */
    public function testOverlappingAllowedRootsKeepEachScopePathOnce(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([
            ['path' => '/media', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [1]],
            ['path' => '/media/movies', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [1]],
        ]);
        self::assertSame(['/media/movies/Film', '/media/Other'], $policy->filterScope(1, ['/media/movies/Film', '/media/Other']));
    }

    /** A path lies over a folder that is it, inside it, or around it, in any letter case. */
    public function testConnectionsOverNamesTheServersOfThePathsOverTheFolders(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([
            self::row('/media/Movies', [1, 2]),
            self::row('/media/Music', [3]),
        ]);

        self::assertSame([1, 2], $policy->connectionsOver(['/media/Movies/Film (2020)/Film.mkv', '/media/movies']));
        self::assertSame([3], $policy->connectionsOver(['/media/Music/']));
        self::assertSame([1, 2, 3], $policy->connectionsOver(['/media']));
        self::assertSame([], $policy->connectionsOver([]));
    }

    /** A folder no path holds, and one whose path names no server, say nothing about any server. */
    public function testConnectionsOverIsNullForAFolderNoServerIsNamedFor(): void
    {
        $policy = MediaServerPathPolicy::fromLibraryPathRows([
            self::row('/media/Movies', [1]),
            self::row('/media/Home Videos', []),
        ]);

        self::assertNull($policy->connectionsOver(['/media/Movies/Film', '/elsewhere']));
        self::assertNull($policy->connectionsOver(['/media/Movies/Film', '/media/Home Videos/2020']));
        self::assertNull($policy->connectionsOver(['/media']));
    }
}
