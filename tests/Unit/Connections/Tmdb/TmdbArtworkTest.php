<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbArtwork;
use App\Connections\Tmdb\TmdbModule;
use App\Library\Models\ArtworkKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/**
 * TMDB's images come from its image host at the size each kind needs, with no key, and nothing
 * else is ever asked for.
 */
final class TmdbArtworkTest extends TestCase
{
    public function testAPosterABackdropAndAPhotoEachTakeTheirSize(): void
    {
        $http = new ScriptedHttpClient([self::image(), self::image(), self::image()]);
        $artwork = new TmdbArtwork($http);

        self::assertSame(TinyImages::jpeg(), $artwork->fetchTitleArt(self::connection(), '/poster.jpg', ArtworkKind::Poster)?->body);
        self::assertSame('image/jpeg', $artwork->fetchTitleArt(self::connection(), '/backdrop.jpg', ArtworkKind::Fanart)?->contentType);
        self::assertNotNull($artwork->fetchPersonPhoto(self::connection(), '/person.jpg'));

        self::assertSame([
            'https://image.tmdb.org/t/p/w500/poster.jpg',
            'https://image.tmdb.org/t/p/w1280/backdrop.jpg',
            'https://image.tmdb.org/t/p/w185/person.jpg',
        ], array_column($http->sent, 'url'));
        foreach ($http->sent as $request) {
            self::assertSame(['Accept: image/*'], $request['headers']);
        }
    }

    /** Write Artwork Files saves a poster and a backdrop at the size TMDB keeps them. */
    public function testAnOriginalIsTheImageAtTheSizeTmdbKeepsIt(): void
    {
        $http = new ScriptedHttpClient([self::image(), self::image()]);
        $artwork = new TmdbArtwork($http);

        self::assertNotNull($artwork->fetchTitleArt(self::connection(), '/poster.jpg', ArtworkKind::Poster, true));
        self::assertNotNull($artwork->fetchTitleArt(self::connection(), '/backdrop.jpg', ArtworkKind::Fanart, true));

        self::assertSame(['https://image.tmdb.org/t/p/original/poster.jpg', 'https://image.tmdb.org/t/p/original/backdrop.jpg'], array_column($http->sent, 'url'));
    }

    /**
     * An original may be as large as a media server's original, because TMDB keeps backdrops up to
     * 3840 pixels wide, while an image a page shows keeps the smaller limit of its size.
     */
    public function testAnOriginalMayBeAsLargeAsAMediaServersOriginal(): void
    {
        $http = new ScriptedHttpClient([self::image(), self::image(), self::image()]);
        $artwork = new TmdbArtwork($http);

        $artwork->fetchTitleArt(self::connection(), '/poster.jpg', ArtworkKind::Poster, true);
        $artwork->fetchTitleArt(self::connection(), '/backdrop.jpg', ArtworkKind::Fanart, true);
        $artwork->fetchTitleArt(self::connection(), '/poster.jpg', ArtworkKind::Poster);

        self::assertSame(
            [SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES, SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES, SettingsRegistry::METADATA_PROVIDER_IMAGE_MAX_BYTES],
            array_column($http->options, 'max_bytes'),
        );
    }

    public function testABannerIsNeverAsked(): void
    {
        $http = new ScriptedHttpClient([]);

        self::assertNull((new TmdbArtwork($http))->fetchTitleArt(self::connection(), '/poster.jpg', ArtworkKind::Banner));
        self::assertSame([], $http->sent);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedPaths(): iterable
    {
        yield 'another host' => ['//evil.example/x.jpg'];
        yield 'a traversal' => ['/../x.jpg'];
        yield 'no leading slash' => ['x.jpg'];
        yield 'a query' => ['/x.jpg?size=original'];
        yield 'not an image' => ['/x.svg'];
        yield 'empty' => [''];
    }

    #[DataProvider('refusedPaths')]
    public function testAPathTheImageHostWouldNotServeIsNeverAsked(string $path): void
    {
        $http = new ScriptedHttpClient([]);

        self::assertNull((new TmdbArtwork($http))->fetchPersonPhoto(self::connection(), $path));
        self::assertSame([], $http->sent);
    }

    public function testAnAnswerThatIsNoImageIsNoImage(): void
    {
        $http = new ScriptedHttpClient([
            ['ok' => true, 'status' => 200, 'body' => '<html>', 'error' => null, 'errno' => 0, 'content_type' => 'text/html'],
            ['ok' => true, 'status' => 404, 'body' => 'missing', 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'],
            ['ok' => true, 'status' => 200, 'body' => '<html>a page</html>', 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'],
        ]);
        $artwork = new TmdbArtwork($http);

        self::assertNull($artwork->fetchTitleArt(self::connection(), '/a.jpg', ArtworkKind::Poster));
        self::assertNull($artwork->fetchTitleArt(self::connection(), '/b.jpg', ArtworkKind::Poster));
        self::assertNull($artwork->fetchTitleArt(self::connection(), '/c.jpg', ArtworkKind::Poster));
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string} */
    private static function image(): array
    {
        return ['ok' => true, 'status' => 200, 'body' => TinyImages::jpeg(), 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'];
    }

    private static function connection(): Connection
    {
        return new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
    }
}
