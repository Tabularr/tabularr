<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Cover;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Cover\ServarrCoverClient;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/** Verifies cover response boundaries and transport options through fake HTTP. */
final class ServarrCoverClientBoundaryTest extends TestCase
{
    public function testFailedAuthRetryStillSuppressesTheStaticRoute(): void
    {
        foreach ([0, 404] as $retryStatus) {
            $http = $this->createMock(HttpClient::class);
            $http->expects(self::exactly(2))->method('get')->willReturnCallback(
                function (string $url) use ($retryStatus): array {
                    self::assertStringContainsString('/api/v3/MediaCover/', $url);
                    return $this->response(str_contains($url, 'apikey=') ? $retryStatus : 401, '', '');
                },
            );
            self::assertNull((new ServarrCoverClient($http))->fetchCover('http://fake.invalid', 'radarr', '42', 'art.png', 'key'));
        }
    }

    public function testLidarrUnknownFilenameAndMixedCaseFanartKeepTheirRoutes(): void
    {
        foreach ([
            ['lidarr', 'art.png', 'http://fake.invalid/api/v1/MediaCover/Album/42/art.png'],
            ['sonarr', 'FANART.JPG', 'http://fake.invalid/api/v3/MediaCover/42/fanart.jpg'],
        ] as [$service, $filename, $url]) {
            $http = $this->createMock(HttpClient::class);
            $http->expects(self::once())->method('get')->with($url)->willReturn($this->response(200, 'image/png', TinyImages::png()));
            self::assertNotNull((new ServarrCoverClient($http))->fetchCover('http://fake.invalid', $service, '42', $filename, ''));
        }
    }

    #[DataProvider('responseCases')]
    public function testFetchAcceptsOnlySuccessfulImageBytes(int $status, string $contentType, string $body, bool $accepted): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn($this->response($status, $contentType, $body));
        $http->method('head')->willReturn($this->response(0, '', ''));
        $image = (new ServarrCoverClient($http))->fetchCover('http://fake.invalid', 'sonarr', '42', 'art.png', '');
        self::assertSame($accepted, $image !== null);
        if ($image !== null) {
            self::assertSame($body, $image->body);
            self::assertSame('image/png', $image->contentType);
        }
    }

    /** @return iterable<string, array{int, string, string, bool}> */
    public static function responseCases(): iterable
    {
        $png = TinyImages::png();
        yield 'below success' => [199, 'image/png', $png, false];
        yield 'first success' => [200, 'image/png', $png, true];
        yield 'last success' => [299, 'image/png', $png, true];
        yield 'redirect' => [300, 'image/png', $png, false];
        yield 'empty body' => [200, 'image/png', '', false];
        yield 'a page typed as an image' => [200, 'image/png', '<html>login</html>', false];
        yield 'an untyped answer that is no image' => [200, '', 'F71-READBACK-meta', false];
        yield 'an untyped image' => [200, '', $png, true];
        yield 'an image typed as a page' => [200, 'text/html', $png, true];
    }

    public function testFetchUsesHeaderAuthenticationAndFetchTimeouts(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with(
            'http://fake.invalid/api/v3/MediaCover/12/art.png',
            ['Accept: image/*', 'X-Api-Key: secret'],
            ['connect_timeout' => SettingsRegistry::SERVARR_COVER_CONNECT_TIMEOUT_SECONDS,
                'timeout' => SettingsRegistry::SERVARR_COVER_FETCH_TIMEOUT_SECONDS, 'follow_location' => true,
                'max_bytes' => SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES],
        )->willReturn($this->response(200, 'image/png', TinyImages::png()));
        $http->expects(self::never())->method('head');
        self::assertNotNull((new ServarrCoverClient($http))->fetchCover('http://fake.invalid', 'unknown', '12', 'art.png', 'secret'));
    }

    public function testAuthRetryPreservesTheQueryAndDropsTheHeaderKey(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(2))->method('get')->willReturnCallback(
            function (string $url, array $headers, array $options): array {
                self::assertTrue($options['follow_location']);
                if (str_contains($url, 'apikey=')) {
                    self::assertSame('http://fake.invalid/api/v3/MediaCover/42/art.png?size=250&apikey=a%20b', $url);
                    self::assertSame(['Accept: image/*'], $headers);
                    return $this->response(200, 'image/png', TinyImages::png(0x010203));
                }
                self::assertSame('http://fake.invalid/api/v3/MediaCover/42/art.png?size=250', $url);
                self::assertSame(['Accept: image/*', 'X-Api-Key: a b'], $headers);
                return $this->response(401, '', '');
            },
        );
        $image = (new ServarrCoverClient($http))->fetchCover('http://fake.invalid', 'radarr', '42', 'art.png', 'a b', ['size' => 250]);
        self::assertNotNull($image);
        self::assertSame(TinyImages::png(0x010203), $image->body);
    }

    public function testExistingQueryKeyAndEmptyCredentialPreventAuthRetry(): void
    {
        foreach ([['', []], ['header key', ['apikey' => 'existing']]] as [$key, $query]) {
            $http = $this->createMock(HttpClient::class);
            $http->expects(self::once())->method('get')->willReturn($this->response(403, '', ''));
            self::assertNull((new ServarrCoverClient($http))->fetchCover('http://fake.invalid', 'radarr', '42', 'art.png', $key, $query));
        }
    }

    /** Builds a fake transport response.
     * @return array{ok: bool, status: int, body: string, error: ?string, content_type: string}
     */
    private function response(int $status, string $contentType, string $body): array
    {
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => $body,
            'error' => null, 'content_type' => $contentType];
    }
}
