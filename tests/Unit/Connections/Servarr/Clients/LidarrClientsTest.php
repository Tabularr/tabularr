<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Pins the Lidarr client wire calls to the v1 API and their keying (docs/MEDIA_MANAGERS.md
 * "API versions"). The v1 prefix is the pin. Lidarr is v1, not v3.
 */
final class LidarrClientsTest extends TestCase
{
    /**
     * Albums are requested by id, in the repeated-parameter form. `albumIds=1,2` is not the
     * same request, Lidarr answers it with an error object, not a list, and `artistId=`
     * would drag in the artist's whole known discography (33 MB for J. S. Bach).
     */
    public function testAlbumClientRequestsTheGivenIdsInTheRepeatedParameterForm(): void
    {
        $payload = [
            ['id' => 100, 'title' => 'The Big Room', 'foreignAlbumId' => 'rg-1', 'albumType' => 'Album'],
            ['id' => 101, 'title' => 'Shades of Purple', 'foreignAlbumId' => 'rg-2', 'albumType' => 'Album'],
        ];
        $client = new LidarrAlbumClient(
            self::createStub(LoggerInterface::class),
            $this->httpReturning('http://lidarr/api/v1/album?albumIds=100&albumIds=101', $payload),
            new ServarrFetchFailureTracker(),
        );

        $albums = $client->getAlbumsByIds($this->context(), [100, 101]);

        self::assertCount(2, $albums);
        self::assertSame('The Big Room', $albums[100]['title']);
        self::assertSame('rg-2', $albums[101]['foreignAlbumId']);
    }

    /** A second ask for an already-fetched id is served from memory, not re-requested. */
    public function testAlbumClientServesRepeatIdsFromCache(): void
    {
        $payload = [['id' => 100, 'title' => 'The Big Room']];
        // httpReturning() asserts exactly one HTTP call across BOTH getAlbumsByIds() calls.
        $client = new LidarrAlbumClient(
            self::createStub(LoggerInterface::class),
            $this->httpReturning('http://lidarr/api/v1/album?albumIds=100', $payload),
            new ServarrFetchFailureTracker(),
        );

        $client->getAlbumsByIds($this->context(), [100]);
        $second = $client->getAlbumsByIds($this->context(), [100]);

        self::assertSame('The Big Room', $second[100]['title']);
    }

    public function testTrackClientCallsV1AndKeysByTrackId(): void
    {
        $payload = [
            ['id' => 900, 'title' => 'Everything', 'trackNumber' => '5', 'mediumNumber' => 1, 'foreignRecordingId' => 'rec-1', 'foreignTrackId' => 'trk-1', 'explicit' => false],
        ];
        $client = new LidarrTrackClient(self::createStub(LoggerInterface::class), $this->httpReturning('http://lidarr/api/v1/track?albumId=100', $payload), new ServarrFetchFailureTracker());

        $tracks = $client->getTracks($this->context(), 100);

        self::assertCount(1, $tracks);
        self::assertSame('rec-1', $tracks[900]['foreignRecordingId']);
        self::assertSame('trk-1', $tracks[900]['foreignTrackId']);
    }

    /**
     * The artist-wide warm files each track under its own `albumId`, so the caller's later
     * per-album {@see LidarrTrackClient::getTracks()} calls are cache hits and issue no HTTP at
     * all. A requested album the response carries no track for is seeded empty rather than left
     * to fall back to a redundant per-album request.
     */
    public function testWarmArtistCacheGroupsByAlbumAndSuppressesPerAlbumRequests(): void
    {
        $payload = [
            ['id' => 900, 'albumId' => 100, 'title' => 'Everything'],
            ['id' => 901, 'albumId' => 100, 'title' => 'Mirror Mirror'],
            ['id' => 902, 'albumId' => 101, 'title' => 'Don\'t Say You Love Me'],
        ];
        // Exactly one HTTP call for the whole artist, asserted by httpReturning().
        $client = new LidarrTrackClient(
            self::createStub(LoggerInterface::class),
            $this->httpReturning('http://lidarr/api/v1/track?artistId=7', $payload),
            new ServarrFetchFailureTracker(),
        );

        self::assertTrue($client->warmArtistCache($this->context(), 7, [100, 101, 102]));

        self::assertCount(2, $client->getTracks($this->context(), 100));
        self::assertSame('Don\'t Say You Love Me', $client->getTracks($this->context(), 101)[902]['title']);
        self::assertSame([], $client->getTracks($this->context(), 102), 'a trackless requested album is seeded, not re-fetched');
    }

    /** clear() drops the warmed albums so a 3,000-artist walk does not accumulate them. */
    public function testClearDropsWarmedAlbums(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects($this->exactly(2))->method('get')->willReturn(
            ['ok' => true, 'status' => 200, 'body' => json_encode([['id' => 900, 'albumId' => 100]], JSON_THROW_ON_ERROR), 'error' => null],
        );
        $client = new LidarrTrackClient(self::createStub(LoggerInterface::class), $http, new ServarrFetchFailureTracker());

        $client->warmArtistCache($this->context(), 7, [100]);
        $client->clear();
        // Cache empty again ⇒ a second request goes out.
        $client->getTracks($this->context(), 100);
    }

    public function testTrackFileClientCallsV1AndKeysByFileId(): void
    {
        $payload = [
            ['id' => 555, 'artistId' => 7, 'albumId' => 100, 'path' => '/media/Music/M2M/The Big Room/05 - Everything.flac', 'size' => 12345],
        ];
        $client = new LidarrTrackFileClient(self::createStub(LoggerInterface::class), $this->httpReturning('http://lidarr/api/v1/trackfile?artistId=7', $payload), new ServarrFetchFailureTracker());

        $files = $client->getTrackFiles($this->context(), 7);

        self::assertCount(1, $files);
        self::assertSame('/media/Music/M2M/The Big Room/05 - Everything.flac', $files[555]['path']);
        self::assertSame(100, $files[555]['albumId']);
    }

    /**
     * @param list<array<string, mixed>> $payload
     */
    private function httpReturning(string $expectedUrl, array $payload): HttpClient
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects($this->once())
            ->method('get')
            ->with($expectedUrl, ['X-Api-Key: api-key'])
            ->willReturn(['ok' => true, 'status' => 200, 'body' => json_encode($payload, JSON_THROW_ON_ERROR), 'error' => null]);

        return $http;
    }

    private function context(): ServarrContext
    {
        /* @phpstan-ignore argument.type */
        return new ServarrContext(ServarrTypeMeta::forType('lidarr'), '/media/Music/M2M', 'http://lidarr', 'api-key');
    }
}
