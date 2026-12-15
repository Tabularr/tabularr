<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\ResultHandler;
use App\Web\Config\Icon;
use App\Web\Presenters\MediaDetailTitlePanel;
use App\Web\Repositories\AlbumArtistTexts;
use App\Web\Repositories\ArtistText;
use App\Web\Services\MediaDetailTextLists;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** An album's artist beside its overview, and every artist's whole text in the title's details. */
final class AlbumArtistBlockTest extends TestCase
{
    public function testTheArtistStandsBesideTheOverviewWithoutTheNameTheBandShows(): void
    {
        $block = $this->block(new AlbumArtistTexts(self::artist('Lanternfish', 'An ambient trio.', ['Ambient', 'Drone'], formed: '1998-04-05', disbanded: '2010')));

        self::assertStringContainsString('<span class="media-detail__eyebrow">Artist</span>', $block);
        self::assertStringNotContainsString('Lanternfish', $block);
        self::assertStringContainsString('<div class="media-detail__meta"><span class="parts"><span>Formed 1998-04-05</span> <span>Disbanded 2010</span></span></div>', $block);
        self::assertStringContainsString('media-detail__summary--clamped media-detail__summary--lines">An ambient trio.</p>', $block);
        self::assertStringContainsString('<div class="media-detail__genres" data-fold-lines="2">', $block);
        self::assertSame(1, preg_match('/<span class="badge[^>]*data-fold-more[^>]*hidden/', $block));
    }

    public function testTheArtistIsNamedWhereSeveralAreCredited(): void
    {
        $block = $this->block(new AlbumArtistTexts(self::artist('Kelp & Co', 'A duo.'), [self::artist('Lanternfish', 'A trio.')], true));

        self::assertStringContainsString('<h4 class="media-detail__block-title"><bdi>Kelp &amp; Co</bdi></h4>', $block);
        self::assertStringNotContainsString('Lanternfish', $block);
        self::assertStringNotContainsString('A trio.', $block);
    }

    /** A missing date, text, or genre leaves no element behind it. */
    public function testWhatTheFileLeavesOutLeavesNoGap(): void
    {
        $parts = ['media-detail__meta', 'media-detail__summary', 'media-detail__genres'];
        foreach ([
            [self::artist('A', died: '2001'), 'media-detail__meta'],
            [self::artist('A', 'Text.'), 'media-detail__summary'],
            [self::artist('A', genres: ['Ambient']), 'media-detail__genres'],
        ] as [$artist, $only]) {
            $block = $this->block(new AlbumArtistTexts($artist));
            self::assertSame([$only], array_values(array_filter($parts, static fn(string $part): bool => str_contains($block, $part))));
        }
    }

    public function testNoArtistShowsNoBlockAndLeavesTheColumnsAsTheyAre(): void
    {
        foreach ([null, new AlbumArtistTexts()] as $artists) {
            $html = $this->panel($artists);
            self::assertStringNotContainsString('media-detail__block--artist', $html);
            self::assertStringNotContainsString('media-detail__columns--artist', $html);
            self::assertStringNotContainsString('media-detail__pane--artist', $html);
        }
        $html = $this->panel(new AlbumArtistTexts(self::artist('A', 'Text.')));
        self::assertStringContainsString('media-detail__columns media-detail__columns--artist media-detail__page', $html);
        self::assertStringContainsString('media-detail__pane media-detail__pane--pages media-detail__pane--artist', $html);
    }

    /** The text is plain. Its markup shows, its lines stay, and an address in it is no link. */
    public function testTheTextIsEscapedAndItsLinesAreKept(): void
    {
        $artists = new AlbumArtistTexts(self::artist('A', "One <b>bold</b>\nhttps://example.invalid/x", ['<i>Drone</i>']));

        foreach ([$this->block($artists), $this->details($artists)] as $html) {
            self::assertStringContainsString("One &lt;b&gt;bold&lt;/b&gt;\nhttps://example.invalid/x</p>", $html);
            self::assertStringContainsString('&lt;i&gt;Drone&lt;/i&gt;', $html);
            self::assertStringNotContainsString('<a ', $html);
        }
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/media-detail-panel.css');
        self::assertSame(1, preg_match('/\.media-detail__summary--lines,\s*\.media-detail__summary--whole \{[^}]*white-space: pre-line;/', $css));
    }

    public function testTheTitlesDetailsHoldEachArtistsWholeTextUnderTheirName(): void
    {
        $html = $this->details(new AlbumArtistTexts(
            self::artist('Kelp & Co', 'A duo.', formed: '2011'),
            [self::artist('Nan Tucket', genres: ['Folk'], born: '1971-05-06 in Halifax')],
            true,
        ));

        self::assertSame(2, substr_count($html, '<section class="media-detail__artist-text">'));
        self::assertSame(1, preg_match('/Kelp &amp; Co<.*Formed 2011<.*media-detail__summary--whole">A duo\.<.*Nan Tucket<.*Born 1971-05-06 in Halifax<.*Folk/s', $html));
        self::assertSame(1, substr_count($html, 'media-detail__summary--whole'));
        self::assertStringNotContainsString('media-detail__artist-text', $this->details(new AlbumArtistTexts()));
    }

    /** Under both the overview and the artist, the ratings would stand below the sheet's edge. */
    public function testTheRatingsGoOverTheArtistInANarrowWindow(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/media-detail-panel.css');

        self::assertSame(1, preg_match('/@media \(width < 1400px\) \{\s*\.media-detail__pane\.media-detail__pane--artist \{\s*scroll-snap-type: none;.*?\.media-detail__columns--artist > \.media-detail__block--ratings \{\s*order: -1;/s', $css));
    }

    public function testAnAlbumWithNoCoverShowsADiscAndAnyOtherTitleItsOwnIcon(): void
    {
        foreach (['album' => Icon::AlbumType, 'movie' => Icon::Title] as $kind => $icon) {
            foreach (['', '/art/poster.jpg'] as $poster) {
                $html = $this->panel(null, $kind, $poster);
                self::assertStringContainsString($icon->html(), (string) strstr((string) strstr($html, 'media-detail__poster"'), '</div>', true));
            }
        }
    }

    /** Metadata Matches lists movies and series alone, so its poster frame draws the title icon. */
    public function testNoPosterFrameDrawsTheTitleIconForEveryKind(): void
    {
        foreach (['media-detail/band', 'library-peek-card', 'library-stats-panel'] as $view) {
            $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/' . $view . '.php');
            self::assertStringContainsString('media-panel-poster', $source);
            self::assertStringContainsString('Icon::ofNoPoster(', $source);
            self::assertSame(0, substr_count($source, 'Icon::Title->html()'), $view);
        }
        $matches = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/review-matches-content.php');
        self::assertStringContainsString('media-panel-poster', $matches);
        self::assertSame(1, substr_count($matches, 'Icon::Title->html()'));
    }

    /** @param list<string> $genres */
    private static function artist(string $name, string $biography = '', array $genres = [], string $born = '', string $formed = '', string $died = '', string $disbanded = ''): ArtistText
    {
        return new ArtistText($name, $biography, $genres, $born, $formed, $died, $disbanded);
    }

    private function block(AlbumArtistTexts $artists): string
    {
        $html = (string) strstr($this->panel($artists), 'media-detail__block--artist"');
        self::assertNotSame('', $html);

        return (string) strstr($html, 'media-detail__fold', true);
    }

    private function panel(?AlbumArtistTexts $albumArtists, string $kind = 'album', string $poster = ''): string
    {
        $detail = ['id' => 9, 'title' => 'First Light', 'kind' => $kind, 'media_type' => $kind === 'album' ? 'music' : 'movie', 'artist' => 'Band', 'poster' => $poster];
        $prepared = MediaDetailTextLists::fromDetail($detail)->log(new ResultHandler(new SpyLogger()), __METHOD__);
        self::assertTrue($prepared->isSuccess());
        $detailTextLists = $prepared->getValue();
        $showPoster = true;

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/media-detail-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    private function details(AlbumArtistTexts $albumArtists): string
    {
        $panel = new MediaDetailTitlePanel([], [], []);

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/media-detail-title-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
