<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Cover;

use App\Connections\Servarr\Cover\ServarrCoverClient;
use App\Connections\Servarr\Cover\ServarrCoverScope;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/**
 * These tests drive the PUBLIC surface (fetchCover / coverExists) and observe the
 * exact URLs the client hands to its HttpClient. That is where the private
 * buildFilenameCandidates / buildUpstreamPaths / appendApiKeyToUrl builders actually
 * land, so asserting the request sequence pins all three behaviors. The poster-size
 * fallback ORDER, the upstream path expansion, and the api-key retry. As the real
 * integration produces them, without reaching into private methods by reflection (a
 * refactor that renamed or inlined a helper would silently orphan a reflection test).
 *
 * The request COUNT is as much the subject as the URLs: this walk runs on every
 * artwork miss, and each wasted variant is a request and a warning line on the
 * user's Sonarr/Radarr/Lidarr instance.
 */
final class ServarrCoverClientTest extends TestCase
{
    /** @var list<string> URLs the client requested, in order. */
    private array $requestedUrls = [];

    /**
     * An HttpClient whose get()/head() record the requested URL and return a fixed
     * response. Default: a 404 with no body, so every candidate/path is exhausted and
     * the full request sequence is observable.
     *
     * @param array{ok?: bool, status?: int, body?: string, error?: ?string, content_type?: string} $response
     * @return HttpClient&MockObject
     */
    private function recordingClient(array $response = ['status' => 404]): HttpClient
    {
        $full = [
            'ok'           => $response['ok'] ?? false,
            'status'       => $response['status'] ?? 404,
            'body'         => $response['body'] ?? '',
            'error'        => $response['error'] ?? null,
            'content_type' => $response['content_type'] ?? '',
        ];

        return $this->scriptedClient(static fn(string $url): array => $full);
    }

    /**
     * An HttpClient whose response depends on the URL. For the cases where the
     * second request must differ from the first (auth retry, api route down).
     *
     * @param callable(string): array{ok?: bool, status?: int, body?: string, error?: ?string, content_type?: string} $responder
     * @return HttpClient&MockObject
     */
    private function scriptedClient(callable $responder): HttpClient
    {
        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $record = function (string $url) use ($responder): array {
            $this->requestedUrls[] = $url;
            $response = $responder($url);

            return [
                'ok'           => $response['ok'] ?? false,
                'status'       => $response['status'] ?? 404,
                'body'         => $response['body'] ?? '',
                'error'        => $response['error'] ?? null,
                'content_type' => $response['content_type'] ?? '',
            ];
        };
        $client->method('get')->willReturnCallback(
            fn(string $url, array $headers = [], array $options = []): array => $record($url),
        );
        $client->method('head')->willReturnCallback(
            fn(string $url, array $headers = [], array $options = []): array => $record($url),
        );

        return $client;
    }

    // Route order: the API route serves images, the static route serves the SPA

    public function testFetchCoverAsksTheApiRouteFirstAndSkipsTheStaticRouteOnceItAnswers(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host:7878', 'radarr', '42', 'poster.jpg', '');

        self::assertNull($cover);
        // A 404 from /api/v3/MediaCover is authoritative. That route reads the same
        // MediaCover directory the static route serves from. So the static variants
        // are never asked, and 'poster.jpg' costs three requests, not nine.
        self::assertSame([
            'http://host:7878/api/v3/MediaCover/42/poster-500.jpg',
            'http://host:7878/api/v3/MediaCover/42/poster-250.jpg',
            'http://host:7878/api/v3/MediaCover/42/poster.jpg',
        ], $this->requestedUrls);
    }

    public function testFetchCoverFallsBackToTheStaticRouteWhenTheApiRouteNeverAnswers(): void
    {
        // Status 0 = connectivity failure: the API route proved nothing, so the
        // static route is still worth asking.
        $client = $this->recordingClient(['status' => 0]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/radarr', 'radarr', '42', 'banner.jpg', '');

        self::assertNull($cover);
        self::assertSame([
            'http://host/radarr/api/v3/MediaCover/42/banner.jpg',
            'http://host/radarr/MediaCover/42/banner.jpg',
            'http://host/radarr/api/v3/MediaCover/42/banner-360.jpg',
            'http://host/radarr/MediaCover/42/banner-360.jpg',
        ], $this->requestedUrls);
    }

    /**
     * A read that no candidate answered writes the one line every connection's failed request
     * writes, once, naming the connection at the address, and a read that one candidate answered,
     * even with a cover it does not hold, writes none.
     */
    public function testAReadNothingAnsweredWritesOneLineThatNamesTheConnection(): void
    {
        $registry = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([new \App\Connections\Registry\Connection('radarr_lab', 'Lab Radarr', 'radarr', true, 'host', 7878, false, '', 'k', '')]);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $refused = ['status' => 0, 'error' => 'Failed to connect to host port 7878: Connection refused'];
        $sut = new ServarrCoverClient($this->recordingClient($refused), $logger, new \App\Connections\Registry\ConnectionNameAt($registry));

        self::assertNull($sut->fetchCover('http://host:7878', 'radarr', '42', 'banner.jpg', 'k'));

        $lines = $logger->messagesAt(\App\Core\Models\LogLevel::Notice);
        self::assertCount(1, $lines);
        self::assertStringStartsWith('Lab Radarr did not answer at host:7878', $lines[0]);

        $missing = new \Tests\Support\Logging\SpyLogger();
        (new ServarrCoverClient($this->recordingClient(['status' => 404]), $missing, new \App\Connections\Registry\ConnectionNameAt($registry)))
            ->fetchCover('http://host:7878', 'radarr', '42', 'banner.jpg', 'k');
        self::assertSame([], $missing->messagesAt(\App\Core\Models\LogLevel::Notice), 'A cover the address does not hold is an answer.');
    }

    public function testFetchCoverAddsNoGuessedReverseProxyPrefixToABareHost(): void
    {
        $client = $this->recordingClient(['status' => 0]);
        $sut = new ServarrCoverClient($client);

        $sut->fetchCover('http://host:7878', 'radarr', '42', 'landscape.jpg', '');

        // A connection that lives behind a path prefix carries it in its own base URL;
        // guessing '/radarr' here only produced 404s upstream.
        self::assertSame([
            'http://host:7878/api/v3/MediaCover/42/landscape.jpg',
            'http://host:7878/MediaCover/42/landscape.jpg',
        ], $this->requestedUrls);
    }

    public function testFetchCoverUsesTheServiceApiVersion(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $sut->fetchCover('http://host:8686', 'lidarr', '636', 'poster.jpg', '', ServarrCoverScope::Artist);

        // Lidarr's wire API is v1. /api/v3 on it is a guaranteed 404.
        self::assertSame([
            'http://host:8686/api/v1/MediaCover/Artist/636/poster-500.jpg',
            'http://host:8686/api/v1/MediaCover/Artist/636/poster-250.jpg',
            'http://host:8686/api/v1/MediaCover/Artist/636/poster.jpg',
        ], $this->requestedUrls);
    }

    // Lidarr album art lives in a different space, under a different name

    public function testFetchCoverPutsLidarrAlbumArtInTheAlbumsSpaceAsCoverJpg(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host:8686', 'lidarr', '4703', 'poster.jpg', '');

        self::assertNull($cover);
        // Lidarr's API route names the album, and its art is a cover.jpg, never a poster.jpg.
        self::assertSame([
            'http://host:8686/api/v1/MediaCover/Album/4703/cover-500.jpg',
            'http://host:8686/api/v1/MediaCover/Album/4703/cover-250.jpg',
            'http://host:8686/api/v1/MediaCover/Album/4703/cover.jpg',
        ], $this->requestedUrls);
    }

    public function testFetchCoverMakesNoRequestForBannerOrFanartOnALidarrAlbum(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        self::assertNull($sut->fetchCover('http://host:8686', 'lidarr', '4703', 'banner.jpg', ''));
        self::assertNull($sut->fetchCover('http://host:8686', 'lidarr', '4703', 'fanart.jpg', ''));

        // Albums have neither upstream: those are artist-scoped. Walking for them was
        // pure upstream log noise.
        self::assertSame([], $this->requestedUrls);
    }

    public function testFetchCoverKeepsTheArtistSpaceForArtistScopedArt(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $sut->fetchCover('http://host:8686', 'lidarr', '636', 'fanart.jpg', '', ServarrCoverScope::Artist);

        self::assertSame(['http://host:8686/api/v1/MediaCover/Artist/636/fanart.jpg'], $this->requestedUrls);
    }

    /**
     * Lidarr's static route follows its folders on disk, where an album sits under `Albums/` and
     * an artist under its bare id. A bare id there is an artist, so an album asked for by its own
     * id would be another artist's poster.
     */
    public function testLidarrsStaticRouteKeepsTheFolderSpellings(): void
    {
        $client = $this->recordingClient(['status' => 0]);
        $sut = new ServarrCoverClient($client);

        $sut->fetchCover('http://host:8686', 'lidarr', '4703', 'cover.jpg', '', ServarrCoverScope::Title, true);
        $sut->fetchCover('http://host:8686', 'lidarr', '636', 'fanart.jpg', '', ServarrCoverScope::Artist);

        self::assertSame([
            'http://host:8686/api/v1/MediaCover/Album/4703/cover.jpg',
            'http://host:8686/MediaCover/Albums/4703/cover.jpg',
            'http://host:8686/api/v1/MediaCover/Album/4703/cover-500.jpg',
            'http://host:8686/MediaCover/Albums/4703/cover-500.jpg',
            'http://host:8686/api/v1/MediaCover/Album/4703/cover-250.jpg',
            'http://host:8686/MediaCover/Albums/4703/cover-250.jpg',
            'http://host:8686/api/v1/MediaCover/Artist/636/fanart.jpg',
            'http://host:8686/MediaCover/636/fanart.jpg',
        ], $this->requestedUrls);
    }

    // fetchCover() → buildFilenameCandidates

    public function testFetchCoverTriesPosterSizeFallbacksInOrder(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/radarr', 'radarr', '42', 'poster.jpg', '');

        self::assertNull($cover);
        self::assertSame([
            'http://host/radarr/api/v3/MediaCover/42/poster-500.jpg',
            'http://host/radarr/api/v3/MediaCover/42/poster-250.jpg',
            'http://host/radarr/api/v3/MediaCover/42/poster.jpg',
        ], $this->requestedUrls);
    }

    public function testFetchCoverLeavesUnknownFilenameUnexpanded(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/radarr', 'radarr', '42', 'landscape.jpg', '');

        self::assertNull($cover);
        self::assertSame(['http://host/radarr/api/v3/MediaCover/42/landscape.jpg'], $this->requestedUrls);
    }

    /**
     * The filename decides the fallback list, and it arrives from a URL. The cover
     * proxy's own route, and before that whatever wrote the `<img src>`. `Poster.jpg` is
     * the same file as `poster.jpg` to every one of these servers, but a case-sensitive
     * comparison here silently drops the sized variants and asks only for the generic name,
     * which on a Servarr that has only ever generated `poster-500.jpg` is a total miss.
     */
    public function testTheFilenameFallbacksAreChosenCaseInsensitively(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/radarr', 'radarr', '42', 'Poster.JPG', '');

        self::assertNull($cover);
        self::assertSame([
            'http://host/radarr/api/v3/MediaCover/42/poster-500.jpg',
            'http://host/radarr/api/v3/MediaCover/42/poster-250.jpg',
            'http://host/radarr/api/v3/MediaCover/42/poster.jpg',
        ], $this->requestedUrls);
    }

    /**
     * A Lidarr album's art is a `cover.jpg`, and it is asked for by that name as often as by
     * `poster.jpg`. Both must resolve to the sized variants. Only `poster.jpg` being
     * expanded leaves a caller that asks for `cover.jpg` making one request for the one
     * filename Lidarr is least likely to have written.
     */
    public function testALidarrAlbumAskedForCoverJpgGetsTheSameSizedVariantsAsPosterJpg(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/lidarr', 'lidarr', '9', 'cover.jpg', '', ServarrCoverScope::Title);

        self::assertNull($cover);
        self::assertSame([
            'http://host/lidarr/api/v1/MediaCover/Album/9/cover-500.jpg',
            'http://host/lidarr/api/v1/MediaCover/Album/9/cover-250.jpg',
            'http://host/lidarr/api/v1/MediaCover/Album/9/cover.jpg',
        ], $this->requestedUrls);
    }

    /**
     * The service name is stored per connection and shown back capitalized in places; both
     * decisions it drives, the `Albums/` space and the API version, are made from it, and
     * getting either wrong for `Lidarr` asks the ARTIST id space (a different artist's
     * poster) on a `v3` route Lidarr does not serve.
     */
    public function testTheServiceNameIsMatchedCaseInsensitively(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/lidarr', 'Lidarr', '9', 'poster.jpg', '', ServarrCoverScope::Title);

        self::assertNull($cover);
        self::assertSame([
            'http://host/lidarr/api/v1/MediaCover/Album/9/cover-500.jpg',
            'http://host/lidarr/api/v1/MediaCover/Album/9/cover-250.jpg',
            'http://host/lidarr/api/v1/MediaCover/Album/9/cover.jpg',
        ], $this->requestedUrls);
    }

    // fetchCover() → attemptFetch / appendApiKeyToUrl

    public function testFetchCoverDoesNotRetryWithTheApiKeyQueryParamOnAPlainMiss(): void
    {
        $client = $this->recordingClient(['status' => 404]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/radarr', 'radarr', '42', 'landscape.jpg', 'secret');

        self::assertNull($cover);
        // 404 means "no such image", not "your key was refused". Re-asking with the key
        // in the query string doubled every walk for nothing.
        self::assertSame(['http://host/radarr/api/v3/MediaCover/42/landscape.jpg'], $this->requestedUrls);
    }

    public function testFetchCoverRetriesWithTheApiKeyQueryParamWhenTheHeaderCredentialIsRejected(): void
    {
        $client = $this->scriptedClient(static fn(string $url): array => str_contains($url, 'apikey=')
            ? ['status' => 200, 'body' => TinyImages::jpeg(), 'content_type' => 'image/jpeg']
            : ['status' => 401]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/radarr', 'radarr', '42', 'landscape.jpg', 'secret');

        self::assertNotNull($cover);
        self::assertSame(TinyImages::jpeg(), $cover->body);
        self::assertSame([
            'http://host/radarr/api/v3/MediaCover/42/landscape.jpg',
            'http://host/radarr/api/v3/MediaCover/42/landscape.jpg?apikey=secret',
        ], $this->requestedUrls);
    }

    /**
     * 403 is the other half of "your credential was not accepted". What a reverse proxy in
     * front of Servarr answers rather than 401, and it earns the same query-parameter
     * retry. Reading only 401 as a rejection turns every proxied install's artwork into a
     * silent miss.
     */
    public function testAForbiddenIsAlsoACredentialRejectionAndEarnsTheRetry(): void
    {
        $client = $this->scriptedClient(static fn(string $url): array => str_contains($url, 'apikey=')
            ? ['status' => 200, 'body' => TinyImages::jpeg(), 'content_type' => 'image/jpeg']
            : ['status' => 403]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/radarr', 'radarr', '42', 'landscape.jpg', 'secret');

        self::assertNotNull($cover);
        self::assertSame([
            'http://host/radarr/api/v3/MediaCover/42/landscape.jpg',
            'http://host/radarr/api/v3/MediaCover/42/landscape.jpg?apikey=secret',
        ], $this->requestedUrls);
    }

    public function testFetchCoverReturnsImageBytesAndStopsOnFirstHit(): void
    {
        $client = $this->recordingClient([
            'status'       => 200,
            'body'         => TinyImages::jpeg(),
            'content_type' => 'image/jpeg',
        ]);
        $sut = new ServarrCoverClient($client);

        $cover = $sut->fetchCover('http://host/radarr', 'radarr', '42', 'poster.jpg', '');

        self::assertNotNull($cover);
        self::assertSame(TinyImages::jpeg(), $cover->body);
        self::assertSame('image/jpeg', $cover->contentType);
        self::assertSame(['http://host/radarr/api/v3/MediaCover/42/poster-500.jpg'], $this->requestedUrls);
    }

    // coverExists() → buildUpstreamPaths
}
