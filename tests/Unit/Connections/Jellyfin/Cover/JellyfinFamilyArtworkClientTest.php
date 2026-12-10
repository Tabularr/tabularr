<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Cover;

use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkClient;
use App\Core\Http\HttpClient;
use App\ImageCache\CoverImage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/**
 * Drives fetchArt() over a mocked HttpClient. The Jellyfin-family mirror of
 * {@see \Tests\Unit\Connections\Plex\Cover\PlexArtworkClientTest}, which existed while this class
 * had no test at all. That asymmetry mattered on 2026-08-08: Jellyfin 12.0 removed the
 * `X-Emby-Token` header this client sent, and no test could have caught the credential
 * going stale. Artwork only survived because the route happens to be unauthenticated.
 * The auth assertions here pin the {@see \App\Connections\Jellyfin\Support\JellyfinFamilyAuth}
 * wiring so a dropped or renamed header fails a unit test instead of a live probe.
 */
final class JellyfinFamilyArtworkClientTest extends TestCase
{
    private ?string $requestedUrl = null;
    /** @var array<array-key, mixed> Headers of the last request. */
    private array $requestedHeaders = [];

    /**
     * @param array{status?: int, body?: string, content_type?: string} $response
     * @return HttpClient&MockObject
     */
    private function client(array $response): HttpClient
    {
        $full = [
            'ok'           => true,
            'status'       => $response['status'] ?? 200,
            'body'         => $response['body'] ?? TinyImages::jpeg(),
            'error'        => null,
            'content_type' => $response['content_type'] ?? 'image/jpeg',
        ];

        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(
            function (string $url, array $headers = []) use ($full): array {
                $this->requestedUrl = $url;
                $this->requestedHeaders = $headers;
                return $full;
            },
        );

        return $client;
    }

    private function neverClient(): HttpClient
    {
        /** @var HttpClient&MockObject $client */
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->never())->method('get');
        return $client;
    }

    public function testFetchArtBuildsItemsImageUrlAndSendsBothAuthHeaders(): void
    {
        $sut = new JellyfinFamilyArtworkClient($this->client(['content_type' => 'image/png', 'body' => TinyImages::png()]), new \Tests\Support\Logging\SpyLogger());

        $cover = $sut->fetchArt('http://jf:8096/', 'secret', 'abcd1234', 'Primary');

        self::assertInstanceOf(CoverImage::class, $cover);
        self::assertSame(TinyImages::png(), $cover->body);
        self::assertSame('image/png', $cover->contentType);
        // Trailing slash trimmed; encoded item id + validated art type appended.
        self::assertSame('http://jf:8096/Items/abcd1234/Images/Primary', $this->requestedUrl);
        // Jellyfin 12+ reads only the Authorization scheme; pre-12 and Emby read the
        // legacy header. Both must reach the wire, and the token never the URL
        // (guardrail 4).
        self::assertContains('Authorization: MediaBrowser Token="secret"', $this->requestedHeaders);
        self::assertContains('X-Emby-Token: secret', $this->requestedHeaders);
        self::assertStringNotContainsString('secret', (string) $this->requestedUrl);
    }

    public function testFetchArtRejectsUnknownArtTypeWithoutHttp(): void
    {
        $sut = new JellyfinFamilyArtworkClient($this->neverClient(), new \Tests\Support\Logging\SpyLogger());

        // Valid Plex name, not a Jellyfin-family route, and the list is case-sensitive
        // here (the routes are `Primary`, not `primary`).
        self::assertNull($sut->fetchArt('http://jf:8096', 'secret', 'abcd1234', 'poster'));
        self::assertNull($sut->fetchArt('http://jf:8096', 'secret', 'abcd1234', 'primary'));
    }

    public function testFetchArtRejectsBlankBaseUrlTokenOrItemIdWithoutHttp(): void
    {
        $sut = new JellyfinFamilyArtworkClient($this->neverClient(), new \Tests\Support\Logging\SpyLogger());

        self::assertNull($sut->fetchArt('  ', 'secret', 'abcd1234', 'Primary'));
        self::assertNull($sut->fetchArt('http://jf:8096', '', 'abcd1234', 'Primary'));
        self::assertNull($sut->fetchArt('http://jf:8096', 'secret', '  ', 'Primary'));
    }

    public function testFetchArtReturnsNullOnNon2xxStatus(): void
    {
        // A 404 means "server holds no image of this type". A clean null, not a
        // placeholder.
        $sut = new JellyfinFamilyArtworkClient($this->client(['status' => 404]), new \Tests\Support\Logging\SpyLogger());

        self::assertNull($sut->fetchArt('http://jf:8096', 'secret', 'abcd1234', 'Backdrop'));
    }

    public function testFetchArtRejectsAPageWhateverItsType(): void
    {
        foreach (['text/html', 'image/png', ''] as $type) {
            $sut = new JellyfinFamilyArtworkClient($this->client(['content_type' => $type, 'body' => '{"error":"unauthorized"}']), new \Tests\Support\Logging\SpyLogger());

            self::assertNull($sut->fetchArt('http://jf:8096', 'secret', 'abcd1234', 'Primary'), $type);
        }
    }

    public function testAnUntypedImageIsKeptAndTypedByItsBytes(): void
    {
        $sut = new JellyfinFamilyArtworkClient($this->client(['content_type' => '', 'body' => TinyImages::png()]), new \Tests\Support\Logging\SpyLogger());

        $cover = $sut->fetchArt('http://jf:8096', 'secret', 'abcd1234', 'Thumb');

        self::assertNotNull($cover);
        self::assertSame(TinyImages::png(), $cover->body);
        self::assertSame('image/png', $cover->contentType);
    }

    /** Empty bodies and redirects cannot become usable cover images. */
    public function testArtworkResponseBoundariesAndContentTypeNormalization(): void
    {
        foreach ([['body' => '', 'status' => 200], ['status' => 300], ['status' => 199]] as $response) {
            self::assertNull((new JellyfinFamilyArtworkClient($this->client($response), new \Tests\Support\Logging\SpyLogger()))->fetchArt('http://host', 'token', '42', 'Primary'));
        }
        $cover = (new JellyfinFamilyArtworkClient($this->client(['content_type' => ' IMAGE/JPEG ']), new \Tests\Support\Logging\SpyLogger()))->fetchArt('http://host', 'token', '42', 'Primary');
        self::assertNotNull($cover);
        self::assertSame(TinyImages::jpeg(), $cover->body);
    }

    /** Artwork fetches preserve the image request policy. */
    public function testArtworkTransportOptionsReachHttp(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with(
            'http://host/Items/42/Images/Primary',
            self::callback(static fn(array $headers): bool => in_array('Accept: image/*', $headers, true)),
            [
                'connect_timeout' => \App\Config\SettingsRegistry::PLEX_ARTWORK_CONNECT_TIMEOUT_SECONDS,
                'timeout' => \App\Config\SettingsRegistry::PLEX_ARTWORK_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'max_bytes' => \App\Config\SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES,
                'log_failure' => false,
            ],
        )->willReturn(['body' => TinyImages::jpeg(), 'status' => 200, 'content_type' => 'image/jpeg']);
        self::assertNotNull((new JellyfinFamilyArtworkClient($http, new \Tests\Support\Logging\SpyLogger()))->fetchArt('http://host', 'token', '42', 'Primary'));
    }
}
