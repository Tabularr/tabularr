<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class ServarrBulkClientTest extends TestCase
{
    /**
     * Every field {@see \App\Connections\Servarr\Services\ServarrSyncService}'s `ServarrApiItem` shape
     * declares. I.e. everything the title mappers read off a catalog item. Dropping one of
     * these in the projection would not fail loudly; it would write a NULL over a real value
     * for every title matched through the bulk map.
     *
     * @return list<string>
     */
    private function mappedItemFields(): array
    {
        return [
            'id', 'tags', 'genres', 'title', 'year', 'originalLanguage', 'status', 'runtime',
            'tvdbId', 'tmdbId', 'imdbId', 'titleSlug', 'sortTitle', 'certification', 'studio',
            'network', 'overview', 'monitored', 'added', 'qualityProfileId', 'ratings',
        ];
    }

    public function testRadarrItemsKeepEveryMappedFieldAndDropTheUnreadBulkOfTheRecord(): void
    {
        $movie = array_merge(
            array_fill_keys($this->mappedItemFields(), 'x'),
            [
                // A record without an ID of Radarr's own is no movie Radarr holds, so the list leaves it out.
                'id'              => 7,
                'path'            => '/media/Movies/Example (2026)',
                'releaseDate'     => '2026-01-01',
                // The unread 80% of a /movie record. `movieFile` alone carries a full
                // mediaInfo block, and there is one of these per movie in the catalog.
                'movieFile'       => ['mediaInfo' => ['videoCodec' => 'x265'], 'size' => 123],
                'originalTitle'   => 'Ejemplo',
                // Radarr wraps each variant in {sourceType, movieMetadataId, title, id};
                // only the title is read, and holding the wrapper for the whole run costs
                // ~4x what the bare strings do.
                'alternateTitles' => [
                    ['sourceType' => 'tmdb', 'movieMetadataId' => 7, 'title' => 'Another Title', 'id' => 9],
                ],
                'images'          => [['coverType' => 'poster', 'remoteUrl' => 'https://example.test/p.jpg']],
                'collection'      => ['title' => 'A Collection', 'tmdbId' => 8],
                'statistics'      => ['sizeOnDisk' => 123],
                'cleanTitle'      => 'example',
                'folderName'      => '/media/Movies/Example (2026)',
                'popularity'      => 12.3,
            ],
        );

        $map = $this->loadMap('radarr', [$movie]);
        $item = $map['/media/Movies/Example (2026)'] ?? null;
        self::assertIsArray($item);

        foreach ([...$this->mappedItemFields(), 'path', 'releaseDate', 'originalTitle'] as $kept) {
            self::assertArrayHasKey($kept, $item, sprintf('The mapper reads %s off the bulk item.', $kept));
        }
        self::assertSame([['coverType' => 'poster']], $item['images']);
        self::assertSame(['Another Title'], $item['alternateTitles'], 'Alternate titles are flattened to bare strings at ingest.');
        self::assertSame(['A Collection'], $item['collection'], 'The collection is held as its title alone.');
        foreach (['movieFile', 'statistics', 'cleanTitle', 'folderName', 'popularity'] as $dropped) {
            self::assertArrayNotHasKey($dropped, $item, sprintf('%s is never read and must not be held for the run.', $dropped));
        }
    }

    /** A record without an ID of the service's own is no item it holds, as a record it only looked up is none. */
    public function testARecordWithoutTheServicesOwnIdIsLeftOut(): void
    {
        $map = $this->loadMap('radarr', [
            ['id' => 7, 'path' => '/media/Movies/Held (2026)', 'title' => 'Held'],
            ['path' => '/media/Movies/Looked Up (2026)', 'title' => 'Looked Up'],
            ['id' => 0, 'path' => '/media/Movies/Zero (2026)', 'title' => 'Zero'],
        ]);

        self::assertSame(['/media/Movies/Held (2026)'], array_keys($map));
    }

    public function testSonarrSeasonsSurviveWithOnlyTheFieldsThatAreRead(): void
    {
        $series = array_merge(
            array_fill_keys($this->mappedItemFields(), 'x'),
            [
                'id'         => 7,
                'path'       => '/media/Series/Example (2026)',
                'firstAired' => '2026-01-01T00:00:00Z',
                'seasons'    => [
                    [
                        'seasonNumber' => 1,
                        'monitored'    => true,
                        // Three of these figures are read, and the rest are not.
                        'statistics'   => ['episodeCount' => 12, 'episodeFileCount' => 11, 'totalEpisodeCount' => 13, 'sizeOnDisk' => 123, 'releaseGroups' => ['GRP']],
                    ],
                    ['seasonNumber' => 2, 'monitored' => false, 'statistics' => ['episodeCount' => 10]],
                ],
                'images'     => [['coverType' => 'poster']],
                // Sonarr's variant shape differs from Radarr's, and it repeats a title once
                // per scene-mapping row. Six identical entries is a real answer from the
                // production server. The projection keeps titles only; deduplication is the
                // reader's job ({@see \App\Connections\Servarr\Models\ServarrTitleNames}).
                'alternateTitles' => [
                    ['title' => 'Ejemplo', 'seasonNumber' => -1],
                    ['title' => 'Ejemplo', 'seasonNumber' => -1, 'sceneOrigin' => 'tvdb', 'comment' => 'Scene'],
                ],
            ],
        );

        $map = $this->loadMap('sonarr', [$series]);
        $item = $map['/media/Series/Example (2026)'] ?? null;
        self::assertIsArray($item);
        self::assertArrayHasKey('firstAired', $item, 'Sonarr maps release_date from firstAired.');
        self::assertSame([['coverType' => 'poster']], $item['images']);

        self::assertSame(
            [
                ['seasonNumber' => 1, 'monitored' => true, 'statistics' => ['episodeFileCount' => 11, 'totalEpisodeCount' => 13, 'sizeOnDisk' => 123]],
                ['seasonNumber' => 2, 'monitored' => false],
            ],
            $item['seasons'],
            'syncSeasons() reads the number, the monitored flag, and three figures, and nothing else.',
        );
        self::assertSame(
            ['Ejemplo', 'Ejemplo'],
            $item['alternateTitles'],
            'The projection flattens to titles and leaves the repeats for the reader to dedupe.',
        );
    }

    public function testLidarrArtistsKeepTheStatisticsThatDecideTheTrackFetchStrategy(): void
    {
        $artist = [
            'id' => 5, 'path' => '/media/Music/An Artist', 'artistName' => 'An Artist',
            'foreignArtistId' => 'mbid-1', 'genres' => ['Jazz'], 'tags' => [2], 'status' => 'continuing',
            'qualityProfileId' => 3, 'added' => '2020-01-01T00:00:00Z',
            'statistics' => ['totalTrackCount' => 1200, 'albumCount' => 40],
            'images' => [['coverType' => 'poster']], 'links' => [['url' => 'https://example.test']],
            'overview' => 'not read for artists',
        ];

        $map = $this->loadMap('lidarr', [$artist]);
        $item = $map['/media/Music/An Artist'] ?? null;
        self::assertIsArray($item);

        self::assertSame(['totalTrackCount' => 1200, 'albumCount' => 40], $item['statistics'], 'warmLidarrTracks() reads statistics.totalTrackCount.');
        self::assertSame('An Artist', $item['artistName']);
        self::assertSame([['coverType' => 'poster']], $item['images']);
        self::assertArrayNotHasKey('links', $item);
    }

    public function testItemsWithoutAPathAreSkippedAndTheEndpointIsCalledOncePerConnection(): void
    {
        $httpClient = $this->streamingHttpClient(
            json_encode([
                ['id' => 1, 'path' => '/media/Movies/Kept (2026)'],
                ['id' => 2],
                'not-an-object',
            ], JSON_THROW_ON_ERROR),
            expectedCalls: 1,
        );

        $client = new ServarrBulkClient(self::createStub(LoggerInterface::class), $httpClient, new ServarrFetchFailureTracker());
        $context = $this->createContext('radarr');

        $first = $client->getAllItemsByPath($context);
        $second = $client->getAllItemsByPath($context);

        self::assertSame(['/media/Movies/Kept (2026)'], $first->pathKeys());
        self::assertSame($first, $second, 'The catalog is pulled once per (type, baseUrl) per run.');
    }

    /**
     * A Windows service holds a folder under any casing, so its paths are keyed folded and a
     * caller asking in another casing finds the item. A POSIX path keeps its case.
     */
    public function testAWindowsPathIsKeyedFoldedAndAPosixPathKeepsItsCase(): void
    {
        $map = $this->loadMap('sonarr', [
            ['id' => 1, 'path' => 'D:\\Media\\TV\\Show (2020)'],
            ['id' => 2, 'path' => '/media/TV/Other (2021)'],
        ]);

        self::assertSame(['d:/media/tv/show (2020)', '/media/TV/Other (2021)'], array_keys($map));
        self::assertArrayHasKey(PathNormalizer::servicePathKey('d:/Media/TV/Show (2020)'), $map);
        self::assertArrayNotHasKey(PathNormalizer::servicePathKey('/media/tv/other (2021)'), $map);
    }

    public function testAnErrorObjectResponseIsAFailureNotAnEmptyCatalog(): void
    {
        // Servarr answers some failures with a JSON object ({"message": "..."}). That must
        // count as a fetch failure. The tracker is what makes the sync withdraw freshness
        // stamps, not decode to a quietly empty catalog that "syncs" every title to nothing.
        $httpClient = $this->streamingHttpClient('{"message": "Database is locked"}');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $tracker = new ServarrFetchFailureTracker();
        $client = new ServarrBulkClient($logger, $httpClient, $tracker);

        self::assertCount(0, $client->getAllItemsByPath($this->createContext('radarr')));
        self::assertSame(1, $tracker->count());
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, array<string, mixed>>
     */
    private function loadMap(string $type, array $items): array
    {
        $httpClient = $this->streamingHttpClient(json_encode($items, JSON_THROW_ON_ERROR));

        $client = new ServarrBulkClient(self::createStub(LoggerInterface::class), $httpClient, new ServarrFetchFailureTracker());

        return iterator_to_array($client->getAllItemsByPath($this->createContext($type))->items());
    }

    /**
     * The catalog body never comes back as a string. It is written into the caller's sink as
     * it arrives, so the 165.9 MB a production Radarr answers with is never a heap allocation.
     * Stubbing `getToStream` (rather than `get`) is what keeps this test on the real path.
     *
     * @param int|null $expectedCalls Asserted call count, or null to leave it unconstrained.
     */
    private function streamingHttpClient(string $body, ?int $expectedCalls = null): HttpClient
    {
        $httpClient = $this->createMock(HttpClient::class);
        $expectation = $expectedCalls === null
            ? $httpClient->method('getToStream')
            : $httpClient->expects(self::exactly($expectedCalls))->method('getToStream');

        $expectation->willReturnCallback(
            function (string $url, mixed $sink) use ($body): array {
                self::assertIsResource($sink, 'The bulk client must hand the transport a real stream to write into.');
                fwrite($sink, $body);

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'content_type' => 'application/json'];
            },
        );

        return $httpClient;
    }

    private function createContext(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/title', 'http://' . $type . '.test', 'api-key', 1, ucfirst($type));
    }
}
