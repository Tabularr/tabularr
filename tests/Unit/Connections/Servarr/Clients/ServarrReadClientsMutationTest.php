<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrRenamePreviewClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** Exercises list filtering, request identity, and cache invalidation with fake HTTP. */
final class ServarrReadClientsMutationTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function indexedClients(): iterable
    {
        yield 'episodes' => ['episodes', 'sonarr', '/episode?seriesId=1'];
        yield 'tracks' => ['tracks', 'lidarr', '/track?albumId=1'];
        yield 'track files' => ['trackFiles', 'lidarr', '/trackfile?artistId=1'];
    }

    #[DataProvider('indexedClients')]
    public function testIndexedListsKeepEveryRecordAndRefetchOnlyTheInvalidatedOwner(string $kind, string $type, string $suffix): void
    {
        $rows = [['id' => 11], 'invalid', ['title' => 'missing id'], ['id' => 12]];
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response(json_encode($rows, JSON_THROW_ON_ERROR))]);
        $tracker = new ServarrFetchFailureTracker();
        $client = match ($kind) {
            'episodes' => new SonarrEpisodeClient($fixture->logger, $fixture->http, $tracker),
            'tracks' => new LidarrTrackClient($fixture->logger, $fixture->http, $tracker),
            default => new LidarrTrackFileClient($fixture->logger, $fixture->http, $tracker),
        };
        $context = self::context($type);
        $read = static fn(ServarrContext $ctx, int $id): array => match (true) {
            $client instanceof SonarrEpisodeClient => $client->getEpisodes($ctx, $id),
            $client instanceof LidarrTrackClient => $client->getTracks($ctx, $id),
            default => $client->getTrackFiles($ctx, $id),
        };
        $expected = [11 => ['id' => 11], 12 => ['id' => 12]];
        self::assertSame($expected, $read($context, 1));
        self::assertSame($expected, $read($context, 1));
        self::assertSame($expected, $read(self::context($type, 'https://second.invalid'), 1));
        self::assertSame($expected, $read($context, 2));
        $client->invalidate($context, 1);
        self::assertSame($expected, $read($context, 2));
        self::assertSame($expected, $read($context, 1));
        self::assertCount(4, $fixture->requests);
        self::assertSame(['get', $context->getApiPrefix() . $suffix, ['X-Api-Key: fixture-key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]], $fixture->requests[0]);
        self::assertSame(0, $tracker->count());
    }

    public function testAlbumRequestsFilterIdsReusePartialCacheAndInvalidateOneAlbum(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":1},{"id":2},"bad",{}]')]);
        $client = new LidarrAlbumClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $context = self::context('lidarr');
        self::assertSame([], $client->getAlbumsByIds($context, [0, -1]));
        self::assertSame([1 => ['id' => 1], 2 => ['id' => 2]], $client->getAlbumsByIds($context, [0, 1, 1, -2, 2]));
        self::assertSame([1 => ['id' => 1], 2 => ['id' => 2]], $client->getAlbumsByIds($context, [1, 2]));
        $client->invalidate($context, [1]);
        $client->getAlbumsByIds($context, [2, 1]);
        $client->getAlbumsByIds(self::context('lidarr', 'https://second.invalid'), [1]);
        self::assertSame([
            ['get', 'https://fixture.invalid/api/v1/album?albumIds=1&albumIds=2', ['X-Api-Key: fixture-key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]],
            ['get', 'https://fixture.invalid/api/v1/album?albumIds=1', ['X-Api-Key: fixture-key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]],
            ['get', 'https://second.invalid/api/v1/album?albumIds=1', ['X-Api-Key: fixture-key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]],
        ], $fixture->requests);
    }

    public function testAlbumDeleteInvalidatesAPreviouslyReadAlbum(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":1}]'), Fixture::response(), Fixture::response('[{"id":1,"title":"fresh"}]')]);
        $client = new LidarrAlbumClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $context = self::context('lidarr');
        $client->getAlbumsByIds($context, [1]);
        self::assertTrue($client->deleteAlbum($context, 1, null, false)->isSuccess());
        self::assertSame([1 => ['id' => 1, 'title' => 'fresh']], $client->getAlbumsByIds($context, [1]));
        self::assertCount(3, $fixture->requests);
    }

    public function testArtistWarmupSkipsInvalidRowsAndKeepsAlbumOne(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('["bad",{}, {"id":7}, {"id":8,"albumId":0}, {"id":11,"albumId":1}, {"id":12,"albumId":1}]')]);
        $client = new LidarrTrackClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $context = self::context('lidarr');
        self::assertTrue($client->warmArtistCache($context, 9, [1, 2]));
        self::assertSame([11 => ['id' => 11, 'albumId' => 1], 12 => ['id' => 12, 'albumId' => 1]], $client->getTracks($context, 1));
        self::assertSame([], $client->getTracks($context, 2));
        self::assertCount(1, $fixture->requests);
    }

    public function testAlbumWarmupContinuesAfterAFailedAlbumAndAcceptsAlbumOne(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('getConcurrent')
            ->with([1 => 'https://fixture.invalid/api/v1/track?albumId=1', 2 => 'https://fixture.invalid/api/v1/track?albumId=2'], ['X-Api-Key: fixture-key'])
            ->willReturn([1 => Fixture::response('', 503), 2 => Fixture::response('[{"id":22}]')]);
        $client = new LidarrTrackClient(new \Tests\Support\Logging\SpyLogger(), $http, new ServarrFetchFailureTracker());
        self::assertSame(1, $client->warmAlbumCache(self::context('lidarr'), [0, -1, 1, 1, 2]));
        self::assertSame([22 => ['id' => 22]], $client->getTracks(self::context('lidarr'), 2));
    }

    public function testLookupRequestsUseTheProductEndpointAndReturnASingleRecord(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":11,"title":"first"}]')]);
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($fixture->logger, $fixture->http, $failures, new ServarrItemClient($fixture->logger, $fixture->http, $failures));
        self::assertSame(['id' => 11, 'title' => 'first'], $client->getLookupItem(self::context('sonarr'), '123'));
        self::assertSame(11, $client->lookupItemId(self::context('sonarr'), '123'));
        $found = $client->findItemId(self::context('radarr'), '456');
        self::assertTrue($found->isSuccess());
        self::assertSame(11, $found->getValue());
        self::assertSame([
            ['get', 'https://fixture.invalid/api/v3/series/lookup?term=tvdb:123', ['X-Api-Key: fixture-key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::HTTP_TIMEOUT_SECONDS, 'log_failure' => false]],
            ['get', 'https://fixture.invalid/api/v3/movie/lookup?term=tmdb:456', ['X-Api-Key: fixture-key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::HTTP_TIMEOUT_SECONDS, 'log_failure' => false]],
        ], $fixture->requests);
    }

    public function testItemInvalidationIsPublicAndPreservesOtherCachedItems(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"id":11}')]);
        $client = new ServarrItemClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $context = self::context('radarr');
        $client->getItem($context, 1);
        $client->getItem($context, 2);
        $client->invalidate($context, 1);
        $client->getItem($context, 2);
        $client->getItem($context, 1);
        self::assertCount(3, $fixture->requests);
    }

    public function testFilesSkipInvalidRowsKeepMultiplePathsAndDeduplicateDriftSets(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[null,{"id":1,"path":"/one","newA":1,"newB":2},{"id":2,"path":"/two","newB":2,"newA":1}]')]);
        $client = new ServarrFilesClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        self::assertSame(['/one', '/two'], $client->getPaths(self::context('radarr'), 1));
        self::assertSame([1, 2], array_column($client->getFiles(self::context('radarr'), 1), 'id'));
        self::assertCount(1, $fixture->requests);
        self::assertCount(1, $fixture->logger->messagesAt(\App\Core\Models\LogLevel::Warning));
    }

    public function testSelectedFilesChunkUniqueIdsAtOneHundredAndRejectObjectBodies(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[]')]);
        $client = new ServarrFilesClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        self::assertTrue($client->getFilesByIds(self::context('radarr'), [...range(1, 101), 1])->isSuccess());
        self::assertCount(2, $fixture->requests);
        self::assertSame('https://fixture.invalid/api/v3/moviefile?' . implode('&', array_map(static fn(int $id): string => 'movieFileIds=' . $id, range(1, 100))), $fixture->requests[0][1]);
        self::assertSame('https://fixture.invalid/api/v3/moviefile?movieFileIds=101', $fixture->requests[1][1]);
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"error":"invalid"}')]);
        $client = new ServarrFilesClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        self::assertTrue($client->getFilesByIds(self::context('radarr'), [1])->isCommandFailure());
    }

    public function testRenameFailureIsRetriedWithoutCachingNull(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 503), Fixture::response('[{"id":1}]')]);
        $client = new ServarrRenamePreviewClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        self::assertNull($client->getPreview(self::context('sonarr'), 1));
        self::assertSame([['id' => 1]], $client->getPreview(self::context('sonarr'), 1));
        self::assertCount(2, $fixture->requests);
    }

    private static function context(string $type, string $url = 'https://fixture.invalid'): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        return new ServarrContext($meta, '/media/title', $url, 'fixture-key', 1, 'Fixture');
    }
}
