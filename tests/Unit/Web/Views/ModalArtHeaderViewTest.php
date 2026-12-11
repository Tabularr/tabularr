<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\ModalArt;
use App\Web\Presenters\TitleBackdrop;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins the art header's markup, which keeps it a `.modal-header` the drag and help hooks find. */
final class ModalArtHeaderViewTest extends TestCase
{
    public function testTheHeaderKeepsTheDialogsNameHelpAndCloseOnTheTopRow(): void
    {
        $html = $this->render(
            ['fanart' => '/media/7/artwork?type=fanart', 'poster' => '/media/7/artwork?type=poster', 'release_year' => 2007],
            'Show',
            ['3 files'],
        );

        self::assertStringContainsString('<div class="modal-header modal-art">', $html);
        self::assertStringContainsString('style="background-image:url(/media/7/artwork?type=fanart)"', $html);
        self::assertStringContainsString('<div class="modal-header__main"><h2 class="modal-title">Delete</h2></div>', $html);
        self::assertStringContainsString('<div class="modal-header__actions"><button class="modal-close"></button></div>', $html);
        self::assertMatchesRegularExpression('~<span class="media-panel-poster modal-art__poster" aria-hidden="true">\\s*<span class="media-panel-poster__placeholder">.+?</span>\\s*<img src="/media/7/artwork\\?type=poster" alt="" data-action-error="modal-art.poster-fallback">\\s*</span>~s', $html);
        self::assertStringContainsString('<p class="modal-art__name"><bdi>Show</bdi></p>', $html);
        self::assertStringContainsString('<p class="modal-art__meta parts parts--cut"><span>2007</span> <span>3 files</span></p>', $html);
    }

    /**
     * The backdrop's picture is loaded by a probe, so one the server was too busy to send is
     * asked for again, and one that fails hands over to the title's next artwork and at last to
     * the placeholder, whose URL carries its file's stamp.
     */
    public function testTheBackdropHasAProbeThatEndsOnThePlaceholder(): void
    {
        $html = $this->render(['fanart' => '/media/7/artwork?type=fanart', 'poster' => '/media/7/artwork?type=poster'], 'Show', []);

        self::assertMatchesRegularExpression('~<img src="/media/7/artwork\?type=fanart" data-action-error="detail-panel.header-fallback" data-backdrop-next="([^"]*)" hidden alt="">~', $html);
        preg_match('~data-backdrop-next="([^"]*)"~', $html, $match);
        $next = json_decode(html_entity_decode($match[1] ?? ''), true);
        self::assertIsArray($next);
        self::assertCount(2, $next);
        self::assertSame(['url' => '/media/7/artwork?type=poster', 'look' => 'art'], $next[0] ?? null);
        $placeholder = $next[1] ?? null;
        self::assertIsArray($placeholder);
        self::assertSame('placeholder', $placeholder['look'] ?? null);
        self::assertIsString($placeholder['url'] ?? null);
        self::assertStringStartsWith(TitleBackdrop::PLACEHOLDER, $placeholder['url']);
    }

    /**
     * The poster's frame gives the header its height and holds the name's place, so a title with
     * no poster draws the empty frame a poster that fails to load turns into, and every art
     * header has one height whether its pictures load or not.
     */
    public function testATitleWithNoPosterDrawsTheEmptyPosterFrameAndTheNameIsEscaped(): void
    {
        $html = $this->render(['banner' => '/b'], '<b>Show</b>', []);

        self::assertMatchesRegularExpression('~<span class="media-panel-poster media-panel-poster--empty modal-art__poster" aria-hidden="true">\\s*<i [^>]*></i>\\s*</span>~', $html);
        self::assertStringNotContainsString('modal-art.poster-fallback', $html);
        self::assertStringNotContainsString('modal-art__meta', $html);
        self::assertStringContainsString('<p class="modal-art__name"><bdi>&lt;b&gt;Show&lt;/b&gt;</bdi></p>', $html);
    }

    /**
     * @param array<string, mixed> $artwork
     * @param list<string> $facts
     */
    private function render(array $artwork, string $name, array $facts): string
    {
        $art = ModalArt::fromArtwork($artwork, $name, $facts);
        self::assertNotNull($art);

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/modal-art-header.php', [
            'art' => $art,
            'artTitleHtml' => '<h2 class="modal-title">Delete</h2>',
            'artActionsHtml' => '<button class="modal-close"></button>',
        ]);
    }
}
