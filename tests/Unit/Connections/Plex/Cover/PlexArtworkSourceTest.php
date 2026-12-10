<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Cover;

use App\Connections\Plex\Cover\PlexArtworkClient;
use App\Connections\Plex\Cover\PlexArtworkSource;
use App\Core\Http\HttpClient;
use App\Library\Models\ArtworkKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/** Covers {@see PlexArtworkSource}: the kind map and the rating key read from a remote id. */
final class PlexArtworkSourceTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    private function source(): PlexArtworkSource
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url): array {
            $this->requestedUrls[] = $url;
            return ['ok' => true, 'status' => 200, 'body' => TinyImages::jpeg(), 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'];
        });

        return new PlexArtworkSource(new PlexArtworkClient($http, new \Tests\Support\Logging\SpyLogger()));
    }

    public function testEachKindMapsToItsPlexRoute(): void
    {
        $source = $this->source();
        self::assertSame(['plex'], $source->types());

        foreach (['poster' => 'thumb', 'fanart' => 'art', 'banner' => 'banner'] as $kind => $route) {
            self::assertSame(TinyImages::jpeg(), $source->fetchArt('http://plex', 'token', '500', ArtworkKind::from($kind), null, true)?->body);
        }
        self::assertSame([
            'http://plex/library/metadata/500/thumb',
            'http://plex/library/metadata/500/art',
            'http://plex/library/metadata/500/banner',
        ], $this->requestedUrls);
    }

    /** A remote id that is no positive integer rating key serves nothing and asks nothing. */
    public function testARemoteIdThatIsNoRatingKeyMakesNoRequest(): void
    {
        $source = $this->source();

        foreach (['', '0', 'abc', '12abc', '-5'] as $remoteId) {
            self::assertNull($source->fetchArt('http://plex', 'token', $remoteId, ArtworkKind::Poster));
        }
        self::assertSame([], $this->requestedUrls);
    }
}
