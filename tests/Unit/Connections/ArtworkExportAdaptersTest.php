<?php

declare(strict_types=1);

namespace Tests\Unit\Connections;

use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkClient;
use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkSource;
use App\Connections\Plex\Cover\PlexArtworkClient;
use App\Connections\Plex\Cover\PlexArtworkSource;
use App\Connections\Servarr\Cover\ServarrArtworkSource;
use App\Connections\Servarr\Cover\ServarrCoverClient;
use App\Core\Http\HttpClient;
use App\Library\Models\ArtworkKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/** Pins every adapter kind mapping and both Servarr filename preference orders. */
final class ArtworkExportAdaptersTest extends TestCase
{
    /** @var list<string> */
    private array $requests = [];

    /** @return iterable<string, array{string, ArtworkKind, string|null}> */
    public static function kinds(): iterable
    {
        foreach ([
            'plex' => ['thumb', 'art', 'banner', 'clearLogo', 'squareArt'],
            'jellyfin' => ['Primary', 'Backdrop', 'Banner', 'Logo', null],
            'emby' => ['Primary', 'Backdrop', 'Banner', 'Logo', null],
            'sonarr' => ['poster.jpg', 'fanart.jpg', 'banner.jpg', 'clearlogo.png', null],
            'radarr' => ['poster.jpg', 'fanart.jpg', 'banner.jpg', 'clearlogo.png', null],
            'lidarr' => ['cover.jpg', null, null, null, null],
        ] as $type => $routes) {
            foreach (ArtworkKind::cases() as $index => $kind) {
                yield $type . '-' . $kind->value => [$type, $kind, $routes[$index]];
            }
        }
    }

    #[DataProvider('kinds')]
    public function testKindMappingsAndUnsupportedKindsMakeNoRequest(string $type, ArtworkKind $kind, ?string $route): void
    {
        $http = $this->http(200);
        if ($type === 'plex') {
            $image = new PlexArtworkSource(new PlexArtworkClient($http, new \Tests\Support\Logging\SpyLogger()))->fetchArt('http://source', 'token', '50', $kind, null, true);
        } elseif (in_array($type, ['jellyfin', 'emby'], true)) {
            $image = new JellyfinFamilyArtworkSource(new JellyfinFamilyArtworkClient($http, new \Tests\Support\Logging\SpyLogger()))->fetchArt('http://source', 'token', '50', $kind, null, true);
        } else {
            $image = new ServarrArtworkSource(new ServarrCoverClient($http))->fetchArt($type, 'http://source', 'token', 50, null, $kind, true);
        }
        if ($route === null) {
            self::assertNull($image);
            self::assertSame([], $this->requests);
            return;
        }
        self::assertSame(TinyImages::jpeg(), $image?->body);
        self::assertCount(1, $this->requests);
        self::assertStringEndsWith('/' . $route, $this->requests[0]);
        if ($type === 'lidarr') {
            self::assertStringContainsString('/Album/50/', $this->requests[0]);
        }
    }

    /** @return iterable<string, array{string, bool, list<string>}> */
    public static function candidateOrders(): iterable
    {
        yield 'original poster' => ['sonarr', true, ['poster.jpg', 'poster-500.jpg', 'poster-250.jpg']];
        yield 'proxy poster' => ['radarr', false, ['poster-500.jpg', 'poster-250.jpg', 'poster.jpg']];
        yield 'original album' => ['lidarr', true, ['cover.jpg', 'cover-500.jpg', 'cover-250.jpg']];
        yield 'proxy album' => ['lidarr', false, ['cover-500.jpg', 'cover-250.jpg', 'cover.jpg']];
    }

    /** @param list<string> $expected */
    #[DataProvider('candidateOrders')]
    public function testServarrCandidateOrderAndFallbacks(string $type, bool $original, array $expected): void
    {
        $source = new ServarrArtworkSource(new ServarrCoverClient($this->http(404)));
        self::assertNull($source->fetchArt($type, 'http://source', 'token', 50, null, ArtworkKind::Poster, $original));
        self::assertSame($expected, array_map(static fn(string $url): string => basename($url), $this->requests));
    }

    private function http(int $status): HttpClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url) use ($status): array {
            $this->requests[] = $url;
            return ['ok' => $status === 200, 'status' => $status, 'body' => $status === 200 ? TinyImages::jpeg() : '', 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'];
        });
        return $http;
    }
}
