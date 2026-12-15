<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DateFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\TitleBackdrop;
use App\Web\Templating\AssetVersionStamp;
use PHPUnit\Framework\TestCase;

/** Verifies the library band's header artwork and its shelf of the newest titles. */
final class LibraryStatsPanelArtworkTest extends TestCase
{
    /**
     * @param array<string, mixed> $stats
     * @param list<string> $enabled_provider_services the metadata sources the install reaches
     */
    private function renderPanel(
        array $stats,
        string $libraryMediaType = 'unknown',
        string $headerBackground = 'banner',
        array $enabled_provider_services = ['servarr', 'mediainfo'],
    ): string {
        $libraryId = 7;
        $libraryName = 'Test Library';
        $isAllLibraries = false;
        $isStale = false;
        $statsRunActive = false;
        $dateFormatter = new DateFormatter();

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/library-stats-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * A banner URL can exist for a title its source holds no banner for, so the header
     * carries the fanart for the probe to put in its place when the banner answers 404.
     */
    public function testABannerBackdropFallsBackToTheFanart(): void
    {
        $html = $this->renderPanel(['backdrop_titles' => [self::title(42)]]);

        self::assertSame(['/media/42/artwork?type=banner', '/media/42/artwork?type=fanart'], self::backdrop($html));
    }

    public function testAFanartBackdropFallsBackToTheBanner(): void
    {
        $html = $this->renderPanel(['backdrop_titles' => [self::title(42)]], headerBackground: 'fanart');

        self::assertSame(['/media/42/artwork?type=fanart', '/media/42/artwork?type=banner'], self::backdrop($html));
    }

    public function testATitleWithNoBannerStartsOnItsFanart(): void
    {
        $title = self::title(42);
        $title['banner'] = '';
        $html = $this->renderPanel(['backdrop_titles' => [$title]]);

        self::assertSame(['/media/42/artwork?type=fanart', '/media/42/artwork?type=poster'], self::backdrop($html));
    }

    /** A music library draws an album's artist background, whichever Panel Background is chosen. */
    public function testAMusicLibraryDrawsTheArtistBackground(): void
    {
        foreach (['banner', 'fanart', 'none'] as $setting) {
            $html = $this->renderPanel(['backdrop_titles' => [self::title(42)]], 'music', $setting);

            self::assertStringContainsString('class="library-stats-panel library-stats-panel--music"', $html);
            self::assertSame('/media/42/artwork?type=fanart', self::backdrop($html)[0], $setting);
            self::assertStringNotContainsString('data-backdrop="poster"', $html);
        }
    }

    /**
     * A music library with no wide image draws an album's cover blurred, because the cover stands in
     * for the wide image it lacks, as a movie library's poster does.
     */
    public function testAMusicLibraryWithNoWideImageDrawsACoverBlurred(): void
    {
        $title = ['banner' => '', 'fanart' => ''] + self::title(42);
        $html = $this->renderPanel(['backdrop_titles' => [$title]], 'music');

        self::assertSame(['/media/42/artwork?type=poster', self::placeholder()], self::backdrop($html));
        self::assertStringContainsString('data-backdrop="poster"', $html);
    }

    /** A band with no background shows the placeholder, so the None setting draws it in place of the artwork. */
    public function testTheNoneSettingDrawsThePlaceholder(): void
    {
        $html = $this->renderPanel(['backdrop_titles' => [self::title(42)]], headerBackground: 'none');

        self::assertSame([self::placeholder(), ''], self::backdrop($html));
        self::assertStringContainsString('data-backdrop="placeholder"', $html);
    }

    /** A library whose titles have no artwork draws the placeholder rather than the logo's grid. */
    public function testAHeaderWithNoArtworkDrawsThePlaceholder(): void
    {
        foreach ([[], ['backdrop_titles' => [['banner' => '', 'fanart' => '', 'poster' => '']]]] as $stats) {
            $html = $this->renderPanel($stats);

            self::assertSame([self::placeholder(), ''], self::backdrop($html));
            self::assertStringContainsString('data-backdrop="placeholder"', $html);
            self::assertStringNotContainsString('library-stats-mark', $html);
        }
    }

    /** A title with artwork is chosen over one without, however the pool is shuffled. */
    public function testATitleWithArtworkWinsOverOneWithout(): void
    {
        $html = $this->renderPanel(['backdrop_titles' => [['banner' => '', 'fanart' => '', 'poster' => ''], self::title(42)]]);

        self::assertSame('/media/42/artwork?type=banner', self::backdrop($html)[0]);
    }

    /** The backdrop comes from its own pool, never from the shelf. */
    public function testTheBackdropIsDrawnFromThePoolRatherThanTheShelf(): void
    {
        $html = $this->renderPanel([
            'recently_added_titles' => [self::shelfTitle(5, 'series')],
            'backdrop_titles'       => [self::title(42)],
        ]);

        self::assertSame('/media/42/artwork?type=banner', self::backdrop($html)[0]);
    }

    public function testTheShelfListsTheNewestTitlesWithTheirAgeAndPath(): void
    {
        $html = $this->renderPanel(['recently_added_titles' => [
            self::shelfTitle(5, 'series', time() - 2 * 86400),
            self::shelfTitle(6, 'album', time() - 14 * 86400),
        ]]);

        self::assertSame(['5', '6'], self::captured('/data-title-id="(\d+)"/', $html));
        self::assertStringContainsString('data-title-path="/media/Title 5"', $html);
        self::assertStringContainsString('src="/media/5/artwork?type=poster"', $html);
        self::assertStringContainsString('library-stats-shelf__item library-stats-shelf__item--album', $html);
        self::assertStringContainsString('media-panel-poster media-panel-poster--square', $html);
        self::assertSame(['2d', '2w'], self::captured('/library-stats-shelf__age[^>]*>([^<]+)</', $html));
    }

    public function testAnAlbumWithNoCoverShowsADiscOnTheShelf(): void
    {
        foreach (['album' => Icon::AlbumType, 'series' => Icon::Title] as $kind => $icon) {
            foreach ([['title' => '', 'poster' => ''], []] as $without) {
                $html = $this->renderPanel(['recently_added_titles' => [[...self::shelfTitle(5, $kind), ...$without]]]);
                self::assertStringContainsString($icon->html(), (string) strstr($html, 'library-stats-shelf__item'));
            }
        }
    }

    /** A metadata provider's poster shows on the shelf with no credit of its own. */
    public function testAProvidersPosterOnTheShelfCarriesNoCredit(): void
    {
        $provided = ['poster' => '/media/5/artwork?type=poster&source=provider'] + self::shelfTitle(5, 'series');
        $html = $this->renderPanel(['recently_added_titles' => [$provided, self::shelfTitle(7, 'series')]]);

        self::assertStringContainsString('src="/media/5/artwork?type=poster&amp;source=provider"', $html);
        self::assertStringNotContainsString('provider-credit', $html);
    }

    /** A metadata provider's banner behind the band carries no credit, as its shelf posters do not. */
    public function testAProvidersBackdropCarriesNoCredit(): void
    {
        $title = [
            'banner' => '/media/42/artwork?type=banner&source=provider',
            'fanart' => '/media/42/artwork?type=fanart&source=provider',
            'poster' => '/media/42/artwork?type=poster&source=provider',
        ];
        $html = $this->renderPanel(['backdrop_titles' => [$title]]);

        self::assertSame(['/media/42/artwork?type=banner&source=provider', '/media/42/artwork?type=fanart&source=provider'], self::backdrop($html));
        self::assertStringNotContainsString('provider-credit', $html);
    }

    public function testAShelfTitleWithNoPosterShowsItsInitialsOnItsOwnHue(): void
    {
        $title = self::shelfTitle(5, 'movie');
        $title['poster'] = '';
        $title['title'] = 'The Night Manager';
        $html = $this->renderPanel(['recently_added_titles' => [$title]]);

        self::assertStringContainsString('media-panel-poster media-panel-poster--empty', $html);
        self::assertMatchesRegularExpression('/class="media-panel-poster__initials" style="--poster-hue: \d+">NM</', $html);
    }

    public function testAPosterStandingInForWideArtworkIsMarkedForTheBlur(): void
    {
        $title = self::title(42);
        $title['banner'] = '';
        $title['fanart'] = '';
        $html = $this->renderPanel(['backdrop_titles' => [$title]]);

        self::assertSame(['/media/42/artwork?type=poster', self::placeholder()], self::backdrop($html));
        self::assertStringContainsString('data-backdrop="poster"', $html);
    }

    public function testAPosterFallbackIsMarkedForTheBlur(): void
    {
        $title = self::title(42);
        $title['banner'] = '';
        $html = $this->renderPanel(['backdrop_titles' => [$title]]);

        self::assertSame([
            ['url' => '/media/42/artwork?type=poster', 'look' => 'poster'],
            ['url' => self::placeholder(), 'look' => 'placeholder'],
        ], self::backdropNext($html));
        self::assertStringNotContainsString('data-backdrop="poster"', $html);
    }

    /**
     * A failed image hands over to every other candidate in turn, the poster and then the
     * placeholder last, so a band whose every image fails still draws the placeholder rather
     * than the bare shade.
     */
    public function testTheProbeHoldsEveryImageAfterTheFirst(): void
    {
        $html = $this->renderPanel(['backdrop_titles' => [self::title(42)]]);

        self::assertSame([
            ['url' => '/media/42/artwork?type=fanart', 'look' => 'art'],
            ['url' => '/media/42/artwork?type=poster', 'look' => 'poster'],
            ['url' => self::placeholder(), 'look' => 'placeholder'],
        ], self::backdropNext($html));
    }

    /**
     * An artist background that fails to load hands over to the banner, then to the album's cover,
     * marked for the blur, and then to the placeholder.
     */
    public function testAnArtistBackgroundThatFailsHandsOverToTheBannerAndTheBlurredCover(): void
    {
        $html = $this->renderPanel(['backdrop_titles' => [self::title(42)]], 'music');

        self::assertSame([
            ['url' => '/media/42/artwork?type=banner', 'look' => 'art'],
            ['url' => '/media/42/artwork?type=poster', 'look' => 'poster'],
            ['url' => self::placeholder(), 'look' => 'placeholder'],
        ], self::backdropNext($html));
    }

    public function testWithNoArtworkAndNoConnectionTheShelfSaysWherePostersComeFrom(): void
    {
        $title = self::shelfTitle(5, 'movie');
        $title['poster'] = '';
        $html = $this->renderPanel(['recently_added_titles' => [$title]], enabled_provider_services: ['mediainfo']);

        self::assertStringContainsString('class="library-stats-shelf__hint"', $html);
        self::assertStringContainsString('href="/settings/connections"', $html);
        self::assertStringNotContainsString('library-stats-shelf__strip', $html);
    }

    public function testAConnectionThatCouldBringArtworkKeepsTheShelf(): void
    {
        $title = self::shelfTitle(5, 'movie');
        $title['poster'] = '';
        $html = $this->renderPanel(['recently_added_titles' => [$title]]);

        self::assertStringNotContainsString('library-stats-shelf__hint', $html);
        self::assertStringContainsString('library-stats-shelf__strip', $html);
    }

    /** The placeholder's URL with its file's stamp, as the band draws it. */
    private static function placeholder(): string
    {
        return AssetVersionStamp::fromServer()->url(TitleBackdrop::PLACEHOLDER);
    }

    /** @return array{banner: string, fanart: string, poster: string} */
    private static function title(int $id): array
    {
        return [
            'banner' => '/media/' . $id . '/artwork?type=banner',
            'fanart' => '/media/' . $id . '/artwork?type=fanart',
            'poster' => '/media/' . $id . '/artwork?type=poster',
        ];
    }

    /** @return array<string, int|string> */
    private static function shelfTitle(int $id, string $kind, ?int $addedAt = null): array
    {
        return [
            'id'         => $id,
            'title'      => 'Title ' . $id,
            'title_path' => '/media/Title ' . $id,
            'kind'       => $kind,
            'added_at'   => $addedAt ?? time() - 86400,
            'poster'     => '/media/' . $id . '/artwork?type=poster',
        ];
    }

    /** @return array{0: string, 1: string} the header's image and the one its probe falls back to */
    private static function backdrop(string $html): array
    {
        $image = preg_match('/class="library-stats-backdrop" style="background-image:url\(([^)]*)\)"/', $html, $imageMatch) === 1 ? $imageMatch[1] : '';

        return [html_entity_decode($image, ENT_QUOTES, 'UTF-8'), self::backdropNext($html)[0]['url'] ?? ''];
    }

    /** @return list<array{url: string, look: string}> the images the header's probe tries after the first */
    private static function backdropNext(string $html): array
    {
        if (preg_match('/data-backdrop-next="([^"]*)"/', $html, $match) !== 1) {
            return [];
        }
        $decoded = json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true);
        self::assertIsArray($decoded);

        /** @var list<array{url: string, look: string}> $decoded */
        return $decoded;
    }

    /** @return list<string> */
    private static function captured(string $pattern, string $html): array
    {
        preg_match_all($pattern, $html, $found);

        return array_map(static fn(string $value): string => trim($value), $found[1]);
    }
}
