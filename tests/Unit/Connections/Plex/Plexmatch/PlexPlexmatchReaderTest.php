<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Plexmatch;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Plexmatch\PlexPlexmatchReader;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient;
use App\Connections\Plex\Services\PlexFolderRefresh;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Plexmatch\PlexmatchEpisode;
use App\MediaServer\Plexmatch\PlexmatchLibrary;
use App\MediaServer\Plexmatch\PlexmatchShow;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/** What Plex is asked for, in the shapes measured on 1.43.3. */
final class PlexPlexmatchReaderTest extends TestCase
{
    use AssertsResults;

    /** @var list<string> */
    private array $asked = [];

    /** @var array<string, array<string, mixed>|int|\Closure(): array<string, mixed>> a container, a status, or what gives one, by the start of a path */
    private array $answers = [];

    public function testTheSeriesLibrariesAreReadWithTheirOrderTheirFoldersAndWhetherTheyReadNfoFiles(): void
    {
        $this->answers = [
            '/library/sections/2/prefs' => ['Setting' => [['id' => 'other', 'value' => 'x'], ['id' => 'showOrdering', 'value' => 'tmdbAiring']]],
            '/library/sections/3/prefs' => ['Setting' => []],
            '/library/sections'         => ['Directory' => [
                ['key' => '1', 'title' => 'Movies', 'type' => 'movie', 'agent' => 'tv.plex.agents.movie'],
                ['key' => '2', 'title' => 'TV', 'type' => 'show', 'agent' => 'tv.plex.agents.series', 'Location' => [['id' => 4, 'path' => '/data/tv'], ['id' => 5, 'path' => '/data/anime']]],
                ['key' => '3', 'title' => 'NFO', 'type' => 'show', 'agent' => 'tv.plex.agents.nfo.series'],
            ]],
        ];

        self::assertEquals(
            [2 => new PlexmatchLibrary('2', 'TV', false, 'tmdbAiring', ['/data/tv', '/data/anime']), 3 => new PlexmatchLibrary('3', 'NFO', true, '')],
            self::assertSucceeded($this->reader()->libraries(self::connection(), 'http://plex')),
        );
    }

    public function testASeriesIsReadWithItsOwnOrderAndTheOrdersPlexLists(): void
    {
        $this->answers = ['/library/metadata/900' => ['Metadata' => [['ratingKey' => '900', 'librarySectionID' => 2, 'Preferences' => ['Setting' => [
            ['id' => 'showOrdering', 'value' => 'tmdbGroup-g1', 'enumValues' => ':Library default|tmdbAiring:The Movie Database (Aired)|tmdbGroup-g1:The Movie Database (Seasons)|tvdbAiring:TheTVDB (Aired)'],
        ]]]]]];

        self::assertEquals(new PlexmatchShow('900', '2', 'tmdbGroup-g1', [
            ['id' => 'tmdbAiring', 'name' => 'The Movie Database (Aired)', 'tmdb' => 'aired'],
            ['id' => 'tmdbGroup-g1', 'name' => 'The Movie Database (Seasons)', 'tmdb' => 'g1'],
            ['id' => 'tvdbAiring', 'name' => 'TheTVDB (Aired)', 'tmdb' => ''],
        ]), self::assertSucceeded($this->reader()->show(self::connection(), 'http://plex', '900')));
        self::assertStringContainsString('includePreferences=1', $this->asked[0]);
        self::assertSame(['aired', 'g1', ''], array_map($this->reader()->tmdbOrder(...), ['tmdbAiring', 'tmdbGroup-g1', 'tvdbAiring']));
    }

    public function testASeriesThatFollowsItsLibrarySetsNoOrderAndOneThatIsGoneIsNull(): void
    {
        $this->answers = ['/library/metadata/900' => ['Metadata' => [['ratingKey' => '900', 'librarySectionID' => 2, 'Preferences' => ['Setting' => [['id' => 'showOrdering', 'value' => '', 'enumValues' => ':Library default']]]]]], '/identity' => ['machineIdentifier' => 'm']];
        self::assertEquals(new PlexmatchShow('900', '2', '', []), self::assertSucceeded($this->reader()->show(self::connection(), 'http://plex', '900')));

        $this->answers = ['/library/metadata/900' => 404, '/identity' => ['machineIdentifier' => 'm']];
        self::assertNull(self::assertSucceeded($this->reader()->show(self::connection(), 'http://plex', '900')));

        $this->answers = ['/library/metadata/900' => 500];
        self::assertTrue($this->reader()->show(self::connection(), 'http://plex', '900')->isFailure());
    }

    /**
     * A library scan of the series folder puts a .plexmatch line to use (Plex 1.43.6.11212), so it is
     * never forced, because Plex turns force=1 into a metadata refresh of every item in the library.
     */
    public function testTheFolderIsSentALibraryScanThatIsNeverForced(): void
    {
        $this->answers = ['/library/sections/2/refresh' => [], '/library/sections' => ['Directory' => [['key' => '2', 'Location' => [['path' => '/data']]]]]];

        self::assertTrue(self::assertSucceeded($this->reader()->scanFolder(self::connection(), 'http://plex', '2', '/data/Some Show')));

        self::assertSame(['/library/sections', '/library/sections/2/refresh?path=/data/Some Show'], $this->asked);
    }

    /**
     * A library whose own folder is the series folder is not sent a library scan of it, because it
     * would walk that whole library, while another library that holds the series is.
     */
    public function testASeriesFolderThatIsALibrarysFolderIsScannedInTheOtherLibraryAlone(): void
    {
        $this->answers = ['/library/sections/3/refresh' => [], '/library/sections' => ['Directory' => [
            ['key' => '2', 'Location' => [['path' => '/data/Some Show/']]],
            ['key' => '3', 'Location' => [['path' => '/data']]],
        ]]];

        self::assertFalse(self::assertSucceeded($this->reader()->scanFolder(self::connection(), 'http://plex', '2', '/data/Some Show')));
        self::assertTrue(self::assertSucceeded($this->reader()->scanFolder(self::connection(), 'http://plex', '3', '/data/Some Show')));

        self::assertSame(['/library/sections/3/refresh?path=/data/Some Show'], array_values(array_filter($this->asked, static fn(string $path): bool => str_contains($path, 'refresh'))));
    }

    public function testEveryFileIsReadWithItsNumberPageAfterPage(): void
    {
        $leaf = static fn(int $season, int $episode, string $guid, string ...$files): array => ['parentIndex' => $season, 'index' => $episode, 'guid' => $guid, 'Media' => array_map(static fn(string $file): array => ['Part' => [['file' => $file]]], $files)];
        $pages = [
            ['totalSize' => 3, 'Metadata' => [$leaf(1, 1, 'plex://episode/1', '/d/a.mkv', '/d/a 4K.mkv'), $leaf(1, 2, 'local://2', '/d/b.mkv')]],
            ['totalSize' => 3, 'Metadata' => [$leaf(0, 3, 'plex://episode/3', '/d/c.mkv')]],
        ];
        $this->answers = ['/library/metadata/900/allLeaves' => static function () use (&$pages): array {
            return array_shift($pages) ?? [];
        }];

        self::assertEquals([
            '/d/a.mkv' => new PlexmatchEpisode(1, 1, true), '/d/a 4K.mkv' => new PlexmatchEpisode(1, 1, true),
            '/d/b.mkv' => new PlexmatchEpisode(1, 2, false), '/d/c.mkv' => new PlexmatchEpisode(0, 3, true),
        ], self::assertSucceeded($this->reader()->episodes(self::connection(), 'http://plex', '900')));
        self::assertStringContainsString('X-Plex-Container-Start=2', $this->asked[1]);
    }

    private function reader(): PlexPlexmatchReader
    {
        $http = self::createStub(HttpClient::class);
        $answer = function (string $url): array {
            $this->asked[] = urldecode(substr($url, strlen('http://plex')));
            foreach ($this->answers as $start => $given) {
                if (str_starts_with(substr($url, strlen('http://plex')), $start)) {
                    $given = $given instanceof \Closure ? $given() : $given;

                    return is_int($given)
                        ? ['status' => $given, 'body' => 'no', 'headers' => [], 'error' => '']
                        : ['status' => 200, 'body' => json_encode(['MediaContainer' => $given], JSON_THROW_ON_ERROR), 'headers' => [], 'error' => ''];
                }
            }

            return ['status' => 404, 'body' => 'no', 'headers' => [], 'error' => ''];
        };
        $http->method('get')->willReturnCallback(static fn(string $url): array => $answer($url));
        $http->method('request')->willReturnCallback(static fn(string $method, string $url): array => $answer($url));

        $api = new PlexApiClient(new SpyLogger(), $http);

        return new PlexPlexmatchReader($api, new PlexMetadataAgentClient($http), new PlexFolderRefresh($api, new PlexSectionIndex($api, self::createStub(ResultHandler::class), new SettableMonotonicClock()), new SpyLogger()));
    }

    private static function connection(): Connection
    {
        return new Connection('plex-1', 'Plex', 'plex', true, '127.0.0.1', 32400, false, '', 'owner-token', '', []);
    }
}
