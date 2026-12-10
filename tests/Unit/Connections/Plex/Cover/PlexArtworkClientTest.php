<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Cover;

use App\Connections\Plex\Cover\PlexArtworkClient;
use App\Core\Http\HttpClient;
use App\ImageCache\CoverImage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/**
 * Drives fetchArt() over a mocked HttpClient. The private art-type validation,
 * URL assembly and content-type gate all land through this one public method, so
 * feeding inputs and observing the requested URL / returned CoverImage pins them
 * without reflection. Only the HTTP boundary is injected.
 */
final class PlexArtworkClientTest extends TestCase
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

    public function testFetchArtBuildsMetadataArtUrlAndSendsTokenHeader(): void
    {
        $sut = new PlexArtworkClient($this->client(['content_type' => 'image/png', 'body' => TinyImages::png()]), new \Tests\Support\Logging\SpyLogger());

        $cover = $sut->fetchArt('http://plex:32400/', 'secret', 55, 'thumb');

        self::assertInstanceOf(CoverImage::class, $cover);
        self::assertSame(TinyImages::png(), $cover->body);
        self::assertSame('image/png', $cover->contentType);
        // Trailing slash trimmed; ratingKey + validated art type appended.
        self::assertSame('http://plex:32400/library/metadata/55/thumb', $this->requestedUrl);
        // Token travels as a header, never in the URL (guardrail 4).
        self::assertContains('X-Plex-Token: secret', $this->requestedHeaders);
        self::assertStringNotContainsString('secret', (string) $this->requestedUrl);
    }

    /** Artwork accepts rating key one and normalizes padded artwork and content types. */
    public function testFirstRatingKeyAcceptsPaddedArtAndImageTypes(): void
    {
        $sut = new PlexArtworkClient($this->client(['content_type' => ' Image/PNG ', 'body' => TinyImages::png()]), new \Tests\Support\Logging\SpyLogger());
        $cover = $sut->fetchArt('https://plex.invalid/', 'tok', 1, ' THUMB ');
        self::assertNotNull($cover);
        self::assertSame('https://plex.invalid/library/metadata/1/thumb', $this->requestedUrl);
        self::assertSame(TinyImages::png(), $cover->body);
    }

    /** A redirect response does not expose its body as artwork. */
    public function testRedirectStatusDoesNotReturnArtwork(): void
    {
        self::assertNull((new PlexArtworkClient($this->client(['status' => 300]), new \Tests\Support\Logging\SpyLogger()))->fetchArt('https://plex.invalid', 'tok', 1, 'thumb'));
    }

    public function testFetchArtRejectsUnknownArtTypeWithoutHttp(): void
    {
        $sut = new PlexArtworkClient($this->neverClient(), new \Tests\Support\Logging\SpyLogger());

        self::assertNull($sut->fetchArt('http://plex:32400', 'secret', 55, 'poster'));
    }

    public function testFetchArtRejectsEmptyBaseUrlTokenOrRatingKeyWithoutHttp(): void
    {
        $sut = new PlexArtworkClient($this->neverClient(), new \Tests\Support\Logging\SpyLogger());

        self::assertNull($sut->fetchArt('  ', 'secret', 55, 'thumb'));
        self::assertNull($sut->fetchArt('http://plex:32400', '', 55, 'thumb'));
        self::assertNull($sut->fetchArt('http://plex:32400', 'secret', 0, 'thumb'));
    }

    public function testFetchArtNormalizesArtTypeCase(): void
    {
        $sut = new PlexArtworkClient($this->client([]), new \Tests\Support\Logging\SpyLogger());

        $cover = $sut->fetchArt('http://plex:32400', 'secret', 7, 'ART');

        self::assertNotNull($cover);
        self::assertSame('http://plex:32400/library/metadata/7/art', $this->requestedUrl);
    }

    public function testFetchArtReturnsNullOnNon2xxStatus(): void
    {
        $sut = new PlexArtworkClient($this->client(['status' => 404]), new \Tests\Support\Logging\SpyLogger());

        self::assertNull($sut->fetchArt('http://plex:32400', 'secret', 7, 'thumb'));
    }

    public function testFetchArtReturnsNullOnEmptyBody(): void
    {
        $sut = new PlexArtworkClient($this->client(['body' => '']), new \Tests\Support\Logging\SpyLogger());

        self::assertNull($sut->fetchArt('http://plex:32400', 'secret', 7, 'thumb'));
    }

    public function testFetchArtRejectsAPageWhateverItsType(): void
    {
        foreach (['text/html', 'image/jpeg', ''] as $type) {
            $sut = new PlexArtworkClient($this->client(['content_type' => $type, 'body' => '<html>Sign in</html>']), new \Tests\Support\Logging\SpyLogger());

            self::assertNull($sut->fetchArt('http://plex:32400', 'secret', 7, 'thumb'), $type);
        }
    }

    public function testAnUntypedImageIsKeptAndTypedByItsBytes(): void
    {
        $sut = new PlexArtworkClient($this->client(['content_type' => '', 'body' => TinyImages::jpeg()]), new \Tests\Support\Logging\SpyLogger());

        $cover = $sut->fetchArt('http://plex:32400', 'secret', 7, 'banner');

        self::assertNotNull($cover);
        self::assertSame(TinyImages::jpeg(), $cover->body);
        self::assertSame('image/jpeg', $cover->contentType);
    }
}
