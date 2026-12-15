<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TitleBackdrop;
use App\Web\Templating\AssetVersionStamp;
use PHPUnit\Framework\TestCase;

/**
 * The band's images come in the order the browser tries them. Every band ends on the bundled
 * placeholder, so a band whose artwork fails, or that the None setting leaves without artwork,
 * still draws an image.
 */
final class TitleBackdropTest extends TestCase
{
    private const array WIDE_AND_POSTER = [
        'banner' => '/art/banner.jpg',
        'fanart' => '/art/fanart.jpg',
        'poster' => '/art/poster.jpg',
    ];

    public function testAMovieTriesBothWideImagesThenThePosterThenThePlaceholder(): void
    {
        self::assertSame([
            ['url' => '/art/banner.jpg', 'look' => TitleBackdrop::LOOK_ART],
            ['url' => '/art/fanart.jpg', 'look' => TitleBackdrop::LOOK_ART],
            ['url' => '/art/poster.jpg', 'look' => TitleBackdrop::LOOK_POSTER],
            ['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER],
        ], TitleBackdrop::fromDetail(['kind' => 'movie'] + self::WIDE_AND_POSTER, 'banner')->candidates);
    }

    public function testTheFanartSettingPutsFanartFirst(): void
    {
        self::assertSame(
            ['/art/fanart.jpg', '/art/banner.jpg', '/art/poster.jpg', TitleBackdrop::PLACEHOLDER],
            self::urls(['kind' => 'series'] + self::WIDE_AND_POSTER, 'fanart'),
        );
    }

    /** An album's artist fanart suits the band better than a banner, whatever the setting says. */
    public function testAnAlbumPrefersFanartUnderTheBannerSetting(): void
    {
        self::assertSame(
            ['/art/fanart.jpg', '/art/banner.jpg', '/art/poster.jpg', TitleBackdrop::PLACEHOLDER],
            self::urls(['kind' => 'album'] + self::WIDE_AND_POSTER, 'banner'),
        );
    }

    /**
     * Both wide images failing used to leave the band empty while the title had a poster. The
     * poster now follows them.
     */
    public function testThePosterFollowsBothWideImages(): void
    {
        $backdrop = TitleBackdrop::fromDetail(['kind' => 'album'] + self::WIDE_AND_POSTER, 'banner');

        self::assertSame(['url' => '/art/fanart.jpg', 'look' => TitleBackdrop::LOOK_ART], $backdrop->first());
        self::assertSame(['url' => '/art/poster.jpg', 'look' => TitleBackdrop::LOOK_POSTER], $backdrop->rest()[1]);
    }

    public function testAnEpisodesStillLeads(): void
    {
        self::assertSame(
            ['/art/still.jpg', '/art/banner.jpg', '/art/fanart.jpg', '/art/poster.jpg', TitleBackdrop::PLACEHOLDER],
            self::urls(['kind' => 'series', 'still' => '/art/still.jpg'] + self::WIDE_AND_POSTER, 'banner'),
        );
    }

    /** A season's own poster comes before the series poster it falls back to. */
    public function testThePosterFallbackFollowsThePoster(): void
    {
        $backdrop = TitleBackdrop::fromDetail(['kind' => 'series', 'poster' => '/art/season.jpg', 'poster_fallback' => '/art/series.jpg'], 'banner');

        self::assertSame([
            ['url' => '/art/season.jpg', 'look' => TitleBackdrop::LOOK_POSTER],
            ['url' => '/art/series.jpg', 'look' => TitleBackdrop::LOOK_POSTER],
            ['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER],
        ], $backdrop->candidates);
    }

    public function testATitleWithNoArtworkDrawsThePlaceholder(): void
    {
        $backdrop = TitleBackdrop::fromDetail(['kind' => 'movie', 'banner' => '', 'fanart' => ' ', 'poster' => ''], 'banner');

        self::assertSame(['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER], $backdrop->first());
        self::assertSame([], $backdrop->rest());
    }

    public function testARepeatedImageIsTriedOnce(): void
    {
        self::assertSame(
            ['/art/same.jpg', TitleBackdrop::PLACEHOLDER],
            self::urls(['kind' => 'movie', 'banner' => '/art/same.jpg', 'fanart' => '/art/same.jpg', 'poster' => '/art/same.jpg'], 'banner'),
        );
    }

    /** A band with no background shows the placeholder, so the None setting draws it for a movie or a series. */
    public function testTheNoneSettingDrawsThePlaceholderForAMovieOrASeries(): void
    {
        foreach (['movie', 'series'] as $kind) {
            $backdrop = TitleBackdrop::fromDetail(['kind' => $kind] + self::WIDE_AND_POSTER, 'none');

            self::assertSame([['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER]], $backdrop->candidates, $kind);
            self::assertFalse($backdrop->hasArtwork(), $kind);
        }
    }

    public function testALibraryTitleTriesTheSettingsWideImageThenTheOtherThenThePosterThenThePlaceholder(): void
    {
        self::assertSame([
            ['url' => '/art/fanart.jpg', 'look' => TitleBackdrop::LOOK_ART],
            ['url' => '/art/banner.jpg', 'look' => TitleBackdrop::LOOK_ART],
            ['url' => '/art/poster.jpg', 'look' => TitleBackdrop::LOOK_POSTER],
            ['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER],
        ], TitleBackdrop::fromLibraryTitle(self::WIDE_AND_POSTER, false, 'fanart')->candidates);
    }

    /**
     * A music library's band tries an album's images as the album's own band does: the artist's
     * fanart, the banner, and the cover, drawn blurred, whatever the setting says.
     */
    public function testAMusicLibraryTitleTriesTheImagesAnAlbumsOwnBandTries(): void
    {
        foreach (['banner', 'fanart', 'none'] as $preference) {
            $band = TitleBackdrop::fromLibraryTitle(self::WIDE_AND_POSTER, true, $preference)->candidates;

            self::assertSame([
                ['url' => '/art/fanart.jpg', 'look' => TitleBackdrop::LOOK_ART],
                ['url' => '/art/banner.jpg', 'look' => TitleBackdrop::LOOK_ART],
                ['url' => '/art/poster.jpg', 'look' => TitleBackdrop::LOOK_POSTER],
                ['url' => TitleBackdrop::PLACEHOLDER, 'look' => TitleBackdrop::LOOK_PLACEHOLDER],
            ], $band, $preference);
            self::assertSame(TitleBackdrop::fromDetail(['kind' => 'album'] + self::WIDE_AND_POSTER, $preference)->candidates, $band, $preference);
        }
    }

    public function testALibraryTitleUnderTheNoneSettingDrawsOnlyThePlaceholder(): void
    {
        $backdrop = TitleBackdrop::fromLibraryTitle(self::WIDE_AND_POSTER, false, 'none');

        self::assertSame([TitleBackdrop::PLACEHOLDER], array_column($backdrop->candidates, 'url'));
        self::assertFalse($backdrop->hasArtwork());
    }

    public function testATitleWithArtworkSaysSo(): void
    {
        self::assertTrue(TitleBackdrop::fromLibraryTitle(['poster' => '/art/poster.jpg'], false, 'banner')->hasArtwork());
        self::assertFalse(TitleBackdrop::fromLibraryTitle([], false, 'banner')->hasArtwork());
    }

    /** The placeholder carries its file's stamp, so a replaced file reaches every browser, and artwork keeps its own URL. */
    public function testTheStampedImagesStampOnlyThePlaceholder(): void
    {
        $stamp = new AssetVersionStamp(dirname(__DIR__, 4) . '/web');
        $images = TitleBackdrop::fromDetail(['kind' => 'movie', 'banner' => '/art/banner.jpg'], 'banner')->stamped($stamp);

        self::assertSame(['url' => '/art/banner.jpg', 'look' => TitleBackdrop::LOOK_ART], $images[0]);
        self::assertMatchesRegularExpression('~^' . preg_quote(TitleBackdrop::PLACEHOLDER, '~') . '\?v=[0-9a-f]{16}$~', $images[1]['url']);
        self::assertSame(TitleBackdrop::LOOK_PLACEHOLDER, $images[1]['look']);
    }

    /**
     * No stylesheet, view, or script names the placeholder's file, because TitleBackdrop owns its
     * path and every band draws it through TitleBackdrop with the file's stamp.
     */
    public function testOnlyTitleBackdropNamesThePlaceholderFile(): void
    {
        $root = dirname(__DIR__, 4);
        $file = basename(TitleBackdrop::PLACEHOLDER);
        $naming = [];
        foreach (['src', 'web/assets/css', 'web/assets/js'] as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $path) {
                if ($path instanceof \SplFileInfo && $path->isFile() && str_contains((string) file_get_contents($path->getPathname()), $file)) {
                    $naming[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($path->getPathname(), strlen($root) + 1));
                }
            }
        }

        self::assertSame(['src/Web/Presenters/TitleBackdrop.php'], $naming);
    }

    /** An album's band is its artist's art, which the None setting leaves in place. */
    public function testAnAlbumDrawsItsArtUnderTheNoneSetting(): void
    {
        self::assertSame(
            ['/art/fanart.jpg', '/art/banner.jpg', '/art/poster.jpg', TitleBackdrop::PLACEHOLDER],
            self::urls(['kind' => 'album'] + self::WIDE_AND_POSTER, 'none'),
        );
    }

    /**
     * @param array<string, mixed> $detail
     * @return list<string>
     */
    private static function urls(array $detail, string $preference): array
    {
        return array_column(TitleBackdrop::fromDetail($detail, $preference)->candidates, 'url');
    }
}
