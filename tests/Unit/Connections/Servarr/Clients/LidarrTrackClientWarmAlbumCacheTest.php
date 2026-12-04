<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * {@see LidarrTrackClient::warmAlbumCache()}. The per-album track fetches overlapped.
 *
 * The music walk is this app's documented cost center, and the half of it that the
 * artist-wide bulk pull does not cover is N small `?albumId=` round trips. Overlapping
 * them is a pure latency win, same requests, same responses, so the risk is not in the
 * fetching but in what the cache is left holding afterwards.
 *
 * The case that matters is the failed album. Seeded empty it is
 * indistinguishable from an album that has no tracks, and every later read is
 * a cache hit, so the retry that would have fixed it never happens and the entries are
 * missing until someone runs a manual Force Update. Left absent it costs one ordinary
 * request. That asymmetry is why the tests below care far more about what is *not*
 * cached than about what is.
 */
#[AllowMockObjectsWithoutExpectations]
final class LidarrTrackClientWarmAlbumCacheTest extends TestCase
{
    private HttpClient&MockObject $httpClient;
    private ServarrFetchFailureTracker $fetchFailures;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->httpClient = $this->createMock(HttpClient::class);
        $this->fetchFailures = new ServarrFetchFailureTracker();
        $this->logger = new SpyLogger();
    }

    public function testAPrefetchedAlbumIsServedFromTheCacheWithoutASecondRequest(): void
    {
        $this->httpClient->expects(self::once())
            ->method('getConcurrent')
            ->willReturn([
                41 => $this->response('[{"id":100,"trackNumber":"1"},{"id":101,"trackNumber":"2"}]'),
                42 => $this->response('[{"id":200,"trackNumber":"1"}]'),
            ]);
        // The whole point: no single fetch follows.
        $this->httpClient->expects(self::never())->method('get');

        $client = $this->client();
        self::assertSame(2, $client->warmAlbumCache($this->context(), [41, 42]));

        self::assertSame([100, 101], array_keys($client->getTracks($this->context(), 41)));
        self::assertSame([200], array_keys($client->getTracks($this->context(), 42)));
    }

    public function testAFailedAlbumIsLeftUncachedSoTheOrdinaryFetchStillRuns(): void
    {
        // Absent, not empty. An empty seed is a permanent silent gap; an absent one is
        // one extra request.
        $this->httpClient->method('getConcurrent')->willReturn([
            41 => $this->response('[{"id":100,"trackNumber":"1"}]'),
            42 => $this->response('', ok: false, status: 500),
        ]);
        $this->httpClient->expects(self::once())
            ->method('get')
            ->willReturn($this->response('[{"id":200,"trackNumber":"1"}]'));

        $client = $this->client();
        self::assertSame(1, $client->warmAlbumCache($this->context(), [41, 42]), 'Only the album that answered is seeded.');

        self::assertSame([200], array_keys($client->getTracks($this->context(), 42)));
    }

    public function testASpeculativeFailureDoesNotMoveTheStampBracket(): void
    {
        // The prefetch is an optimization with a fallback, so it must not be what
        // withholds a title's freshness stamp. The authoritative fetch does that.
        $this->httpClient->method('getConcurrent')->willReturn([41 => $this->response('', ok: false, status: 500)]);

        $this->client()->warmAlbumCache($this->context(), [41]);

        self::assertSame(0, $this->fetchFailures->count());
    }

    public function testAnAlbumAlreadyInTheCacheIsNotRefetched(): void
    {
        $this->httpClient->expects(self::once())
            ->method('get')
            ->willReturn($this->response('[{"id":100,"trackNumber":"1"}]'));
        $this->httpClient->expects(self::once())
            ->method('getConcurrent')
            ->with(self::callback(static fn(array $urls): bool => array_keys($urls) === [42]))
            ->willReturn([42 => $this->response('[]')]);

        $client = $this->client();
        $client->getTracks($this->context(), 41);

        self::assertSame(1, $client->warmAlbumCache($this->context(), [41, 42]));
    }

    public function testTheBatchIsKeyedByAlbumIdSoResponsesCannotLandOnTheWrongAlbum(): void
    {
        // Two albums, one of which has no tracks. If the keys were positional and the
        // transport reordered, album 41 would inherit 42's tracks. Wrong data that no
        // later scan corrects, since both look successfully synced.
        $this->httpClient->expects(self::atLeastOnce())->method('getConcurrent')
            ->with(self::callback(static function (array $requested): bool {
                if (array_keys($requested) !== [41, 42]) {
                    return false;
                }
                $first = $requested[41];
                $second = $requested[42];

                return is_string($first) && is_string($second)
                    && str_contains($first, 'albumId=41')
                    && str_contains($second, 'albumId=42');
            }))
            ->willReturn([
                42 => $this->response('[{"id":200,"trackNumber":"1"}]'),
                41 => $this->response('[]'),
            ]);

        $client = $this->client();
        $client->warmAlbumCache($this->context(), [41, 42]);

        self::assertSame([], $client->getTracks($this->context(), 41));
        self::assertSame([200], array_keys($client->getTracks($this->context(), 42)));
    }

    public function testNothingToPrefetchMakesNoRequest(): void
    {
        $this->httpClient->expects(self::never())->method('getConcurrent');

        self::assertSame(0, $this->client()->warmAlbumCache($this->context(), []));
        self::assertSame(0, $this->client()->warmAlbumCache($this->context(), [0, -3]));
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, content_type: string} */
    private function response(string $body, bool $ok = true, int $status = 200): array
    {
        return ['ok' => $ok, 'status' => $status, 'body' => $body, 'error' => null, 'content_type' => 'application/json'];
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/Music', 'http://lidarr', 'api-key');
    }

    private function client(): LidarrTrackClient
    {
        return new LidarrTrackClient($this->logger, $this->httpClient, $this->fetchFailures);
    }
}
