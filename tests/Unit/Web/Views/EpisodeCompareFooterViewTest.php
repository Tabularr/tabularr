<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeOrderLine;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * OWNER-COMPARE-THEN-SET: Compare Episodes ends in a footer with Close, Set in Tabularr, and Set in
 * Plex for the order compared, and Set in Plex leaves the toolbar. Where Plex cannot be set to the
 * order its button is disabled and a sentence beside it says why and names another way, so Set
 * Episode Order in Plex never opens on Choose.
 */
final class EpisodeCompareFooterViewTest extends TestCase
{
    public function testAnOrderPlexOffersCanBeSetInTabularrAndInPlex(): void
    {
        $html = self::footer(self::line(offered: EpisodeOrderLine::OFFERED), 'order:tmdbAiring');

        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--ghost" data-action="modal.remove">Close</button>~', $html);
        self::assertMatchesRegularExpression('~hx-post="/ui/title/7/episode-orders/use"[^>]*hx-target="\#episode-compare-footer"[^>]*>Set in Tabularr</button>~s', $html);
        self::assertMatchesRegularExpression('~data-action="episode-compare.set-in-plex" data-compare-title="7" data-compare-wish="order:tmdbAiring"~', $html);
        self::assertStringContainsString('data-compare-back="/partials/title/7/episode-compare?service=tmdb&amp;order=aired"', $html);
        self::assertStringNotContainsString(' disabled', $html);
    }

    public function testAnOrderPlexDoesNotOfferDisablesSetInPlexAndSaysWhyAndAnotherWay(): void
    {
        $html = self::footer(self::line(offered: EpisodeOrderLine::NOT_OFFERED, label: 'Absolute', value: 'absolute'), '');

        self::assertStringContainsString('<button type="button" class="btn btn--primary" disabled aria-describedby="episode-compare-footer-status">Set in Plex</button>', $html);
        self::assertStringContainsString('Plex does not offer <span class="order-name">TMDB Absolute</span> for this series. Write .plexmatch Files has Plex show each file as the right episode in the order Plex uses.', $html);
        self::assertStringNotContainsString('episode-compare.set-in-plex', $html);
    }

    public function testAnOrderTabularrUsesIsShownAsSetAndOnePlexShowsSaysSo(): void
    {
        $html = self::footer(self::line(offered: EpisodeOrderLine::OFFERED, inUse: true, inPlexNow: EpisodeOrderLine::PLEX_CURRENT), 'order:tmdbAiring');

        self::assertStringContainsString('<button type="button" class="btn btn--ghost" disabled aria-pressed="true" data-tooltip="Tabularr numbers this series by TMDB Aired already.">Set in Tabularr</button>', $html);
        self::assertStringContainsString('Tabularr numbers this series by <span class="order-name">TMDB Aired</span> already. Plex shows this series in <span class="order-name">TMDB Aired</span> already.', $html);
    }

    public function testWithoutAMediaServerThatSetsOrdersThereIsNoSetInPlex(): void
    {
        $html = self::footer(self::line(), '', setInPlex: false);

        self::assertStringNotContainsString('Set in Plex', $html);
        self::assertStringContainsString('>Set in Tabularr</button>', $html);
    }

    public function testTheToolbarHasNoSetInPlexAndABodyDrawnAgainCarriesItsFooterOutOfBand(): void
    {
        $compared = self::compared(self::line(offered: EpisodeOrderLine::OFFERED), 'order:tmdbAiring', true);
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $body = $renderer->render('partials/episode-compare-body.php', ['titleId' => 7, 'compared' => $compared, 'bodyOnly' => true]);
        $modal = $renderer->render('partials/episode-compare-modal.php', ['titleId' => 7, 'compared' => $compared, 'art' => null]);

        self::assertStringNotContainsString('Set in Plex…', $body);
        self::assertStringContainsString('<div class="modal-footer" id="episode-compare-footer" hx-swap-oob="true">', $body);
        self::assertStringContainsString('<div class="modal-footer" id="episode-compare-footer">', $modal);
        self::assertSame(1, substr_count($modal, 'id="episode-compare-footer"'));
    }

    private static function line(string $offered = '', bool $inUse = false, string $inPlexNow = '', string $label = 'Aired', string $value = 'aired'): EpisodeOrderLine
    {
        return new EpisodeOrderLine('tmdb', 'TMDB', $label, $value, [], new EpisodeOrderScore(10, 0, 0, 0, true), $inUse, $offered, inPlexNow: $inPlexNow);
    }

    /** @return array<string, mixed> */
    private static function compared(EpisodeOrderLine $line, string $wish, bool $setInPlex): array
    {
        return ['title' => 'Show', 'service' => 'tmdb', 'provider' => 'TMDB', 'value' => $line->value, 'lines' => [$line], 'rows' => [], 'free' => [], 'held' => [], 'answered' => false, 'setInPlex' => $setInPlex, 'wish' => $wish];
    }

    private static function footer(EpisodeOrderLine $line, string $wish, bool $setInPlex = true): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-footer.php', [
            'titleId'  => 7,
            'compared' => self::compared($line, $wish, $setInPlex),
        ]);
    }
}
