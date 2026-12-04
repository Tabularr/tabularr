<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Connections\Registry\Connection;
use App\Connections\Tvdb\TvdbArtwork;
use App\Connections\Tvdb\TvdbModule;
use App\Library\Models\ArtworkKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/**
 * TheTVDB's images come from its artwork host by the path its answers name, with no key, and
 * nothing else is ever asked for.
 */
final class TvdbArtworkTest extends TestCase
{
    public function testEachImageComesFromTheArtworkHostWithNoKey(): void
    {
        $http = new ScriptedHttpClient([self::image(), self::image(), self::image(), self::image()]);
        $artwork = new TvdbArtwork($http);

        self::assertSame(TinyImages::jpeg(), $artwork->fetchTitleArt(self::connection(), '/banners/posters/121361-1.jpg', ArtworkKind::Poster)?->body);
        self::assertNotNull($artwork->fetchTitleArt(self::connection(), '/banners/graphical/121361-g.jpg', ArtworkKind::Banner));
        self::assertNotNull($artwork->fetchEpisodeStill(self::connection(), '/banners/episodes/121361/3254641.jpg'));
        self::assertNotNull($artwork->fetchPersonPhoto(self::connection(), 'https://artworks.thetvdb.com/banners/person/252519/primary.jpg'));

        self::assertSame([
            'https://artworks.thetvdb.com/banners/posters/121361-1.jpg',
            'https://artworks.thetvdb.com/banners/graphical/121361-g.jpg',
            'https://artworks.thetvdb.com/banners/episodes/121361/3254641.jpg',
            'https://artworks.thetvdb.com/banners/person/252519/primary.jpg',
        ], array_column($http->sent, 'url'));
        foreach ($http->sent as $request) {
            self::assertSame(['Accept: image/*'], $request['headers']);
        }
    }

    public function testAClearLogoIsNeverAsked(): void
    {
        $http = new ScriptedHttpClient([]);

        self::assertNull((new TvdbArtwork($http))->fetchTitleArt(self::connection(), '/banners/posters/1.jpg', ArtworkKind::ClearLogo));
        self::assertSame([], $http->sent);
    }

    /** An answer names an image by a full address or by a path, and the app keeps the path. */
    public function testAPathIsReadFromAFullAddressOrAPath(): void
    {
        self::assertSame('/banners/v4/series/121361/posters/1.jpg', TvdbArtwork::path('https://artworks.thetvdb.com/banners/v4/series/121361/posters/1.jpg'));
        self::assertSame('/banners/v4/series/121361/posters/1.jpg', TvdbArtwork::path('http://artworks.thetvdb.com/banners/v4/series/121361/posters/1.jpg'));
        self::assertSame('/banners/episodes/121361/3254641.jpg', TvdbArtwork::path('/banners/episodes/121361/3254641.jpg'));
        self::assertSame('', TvdbArtwork::path(null));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedPaths(): iterable
    {
        yield 'another host' => ['https://evil.example/banners/x.jpg'];
        yield 'a protocol-relative host' => ['//evil.example/banners/x.jpg'];
        yield 'a traversal' => ['/banners/../x.jpg'];
        yield 'outside the banners folder' => ['/x.jpg'];
        yield 'a query' => ['/banners/x.jpg?size=original'];
        yield 'not an image' => ['/banners/x.svg'];
        yield 'empty' => [''];
    }

    #[DataProvider('refusedPaths')]
    public function testAPathTheArtworkHostWouldNotServeIsNeverAsked(string $path): void
    {
        $http = new ScriptedHttpClient([]);

        self::assertSame('', TvdbArtwork::path($path));
        self::assertNull((new TvdbArtwork($http))->fetchPersonPhoto(self::connection(), $path));
        self::assertSame([], $http->sent);
    }

    public function testAnAnswerThatIsNoImageIsNoImage(): void
    {
        $http = new ScriptedHttpClient([
            ['ok' => true, 'status' => 200, 'body' => '<html>', 'error' => null, 'errno' => 0, 'content_type' => 'text/html'],
            ['ok' => true, 'status' => 302, 'body' => 'moved', 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'],
            ['ok' => true, 'status' => 200, 'body' => '<html>a page</html>', 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'],
        ]);
        $artwork = new TvdbArtwork($http);

        self::assertNull($artwork->fetchTitleArt(self::connection(), '/banners/a.jpg', ArtworkKind::Poster));
        self::assertNull($artwork->fetchTitleArt(self::connection(), '/banners/b.jpg', ArtworkKind::Poster));
        self::assertNull($artwork->fetchTitleArt(self::connection(), '/banners/c.jpg', ArtworkKind::Poster));
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string} */
    private static function image(): array
    {
        return ['ok' => true, 'status' => 200, 'body' => TinyImages::jpeg(), 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'];
    }

    private static function connection(): Connection
    {
        return new Connection('tvdb', 'TheTVDB', TvdbModule::TYPE, true, '', 443, true, '', 'key', '');
    }
}
