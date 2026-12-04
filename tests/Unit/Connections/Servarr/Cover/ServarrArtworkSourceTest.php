<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Cover;

use App\Connections\Servarr\Cover\ServarrArtworkSource;
use App\Connections\Servarr\Cover\ServarrCoverClient;
use App\Core\Http\HttpClient;
use App\Library\Models\ArtworkKind;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see ServarrArtworkSource}, observed through the URLs its cover client requests.
 *
 * Every response is a 404, so the client walks each candidate and the whole request
 * sequence is visible.
 */
final class ServarrArtworkSourceTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    /** The first URL requested, read through a call, which an earlier reset cannot narrow. */
    private function firstRequest(): string
    {
        return $this->requestedUrls[0] ?? '';
    }

    private function source(): ServarrArtworkSource
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url): array {
            $this->requestedUrls[] = $url;
            return ['ok' => false, 'status' => 404, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => ''];
        });

        return new ServarrArtworkSource(new ServarrCoverClient($http));
    }

    public function testItServesEveryServarrType(): void
    {
        self::assertSame(['radarr', 'sonarr', 'lidarr'], $this->source()->types());
    }

    /**
     * The scope travels with the id: upstream, an artist id and an album id name different
     * MediaCover spaces, so sending one under the other's scope can resolve to a different
     * entity's image rather than simply missing.
     */
    public function testLidarrFanartUsesTheArtistCoverIdWhilePostersKeepTheAlbumId(): void
    {
        $source = $this->source();

        self::assertNull($source->fetchArt('lidarr', 'http://lidarr', 'key', 4707, 3166, ArtworkKind::Fanart));
        self::assertSame('http://lidarr/api/v1/MediaCover/Artist/3166/fanart.jpg', $this->firstRequest());

        $this->requestedUrls = [];
        self::assertNull($source->fetchArt('lidarr', 'http://lidarr', 'key', 4707, 3166, ArtworkKind::Poster));
        self::assertSame('http://lidarr/api/v1/MediaCover/Album/4707/cover-500.jpg', $this->firstRequest());
    }

    /** A kind is the MediaCover file of its own name, and a title without an artist keeps its own id. */
    public function testEachKindIsTheFileOfItsName(): void
    {
        $source = $this->source();

        foreach (['poster' => 'poster-500.jpg', 'fanart' => 'fanart.jpg', 'banner' => 'banner.jpg'] as $kind => $file) {
            $this->requestedUrls = [];
            self::assertNull($source->fetchArt('sonarr', 'http://sonarr', 'key', 81, null, ArtworkKind::from($kind)));
            self::assertSame('http://sonarr/api/v3/MediaCover/81/' . $file, $this->firstRequest());
        }
    }

    /** The cover route's file name and query reach the upstream as given. */
    public function testACoverFileKeepsItsNameAndQuery(): void
    {
        self::assertNull($this->source()->fetchCoverFile('radarr', 'http://radarr', 'key', '12', 'custom.jpg', ['lastWrite' => '5']));
        self::assertSame('http://radarr/api/v3/MediaCover/12/custom.jpg?lastWrite=5', $this->firstRequest());
    }
}
