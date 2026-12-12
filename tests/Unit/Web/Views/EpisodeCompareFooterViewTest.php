<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeCompareServer;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReach;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Compare Episodes ends in a footer with Close, Set in Tabularr, and the button of each media
 * server that holds the series, as the series' Episode Matching card offers it: Set in Plex, Set in
 * Jellyfin, or Set in Emby, each in the state of the card's panel for its server (READ-THE-EIGHTY-
 * PAGES-WHOLE 3). A button that cannot be pressed has the card's reason in the sentence beside it.
 */
final class EpisodeCompareFooterViewTest extends TestCase
{
    public function testEachMediaServerThatHoldsTheSeriesGetsTheCardsSet(): void
    {
        $html = self::footer(self::line(), [
            self::server('Plex', 'Plex', 'plex-2', EpisodeOrderReach::ACTION, 'Plex would show all 2 files as the right episode.', 'order:tmdbAiring'),
            self::server('Den', 'Jellyfin', 'jellyfin-5', EpisodeOrderReach::ACTION, 'Den would show all 2 files as the right episode.', 'library'),
            self::server('Attic', 'Emby', 'emby-6', EpisodeOrderReach::ACTION, 'Attic would show all 2 files as the right episode.', 'library'),
        ]);

        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--ghost" data-action="modal.remove">Close</button>~', $html);
        self::assertMatchesRegularExpression('~hx-post="/ui/title/7/episode-orders/use"[^>]*hx-target="\#episode-compare-footer"[^>]*>Set in Tabularr</button>~s', $html);
        foreach ([['Plex', 'plex-2', 'order:tmdbAiring'], ['Jellyfin', 'jellyfin-5', 'library'], ['Emby', 'emby-6', 'library']] as [$type, $connection, $wish]) {
            self::assertMatchesRegularExpression('~data-action="episode-compare.set-in-server" data-set-order-titles="7"\s+data-set-order-wish="' . $wish . '" data-set-order-connection="' . $connection . '"\s+data-compare-back="/partials/title/7/episode-compare\?service=tmdb&amp;order=aired"[^>]*>Set in ' . $type . '…</button>~', $html);
        }
        self::assertStringContainsString('data-tooltip="Den would show all 2 files as the right episode."', $html);
        self::assertStringNotContainsString(' disabled', $html);
    }

    /** Of the ready Sets only the first is solid, as an action row has one solid button, and the others are secondary. */
    public function testOnlyTheFirstReadySetIsSolid(): void
    {
        $html = self::footer(self::line(), [
            self::server('Attic', 'Emby', 'emby-6', EpisodeOrderReach::NOT_POSSIBLE, 'Emby does not list this order.'),
            self::server('Den', 'Jellyfin', 'jellyfin-5', EpisodeOrderReach::ACTION, 'Den would show all 2 files as the right episode.', 'library'),
            self::server('Plex', 'Plex', 'plex-2', EpisodeOrderReach::ACTION, 'Plex would show all 2 files as the right episode.', 'order:tmdbAiring'),
        ]);

        self::assertSame(1, substr_count($html, 'btn--primary'));
        self::assertMatchesRegularExpression('~class="btn btn--primary" data-action="episode-compare.set-in-server"[^>]*>Set in Jellyfin…</button>~', $html);
        self::assertMatchesRegularExpression('~class="btn btn--secondary" data-action="episode-compare.set-in-server"[^>]*>Set in Plex…</button>~', $html);
        self::assertStringContainsString('class="btn btn--secondary" disabled data-tooltip="Emby does not list this order.">Set in Emby…</button>', $html);
    }

    /** A ready Set that the card warns about says the warning beside the buttons, as the card says it before its button. */
    public function testAReadySetSaysTheCardsWarningBesideTheButtons(): void
    {
        $plex = self::server('Plex', 'Plex', 'plex-2', EpisodeOrderReach::ACTION, 'Plex would show 1 of the 2 files as the right episode.', 'order:tmdbAiring');
        $html = self::footer(self::line(), [new EpisodeCompareServer($plex->panel->withWarn('Plex would show fewer files as the right episode in this order than it shows now.'))]);

        self::assertMatchesRegularExpression('~id="episode-compare-footer-status"[^>]*><span class="inline-status__text">Plex would show fewer files as the right episode in this order than it shows now\.~', $html);
        self::assertStringContainsString('data-action="episode-compare.set-in-server"', $html);
    }

    /**
     * An order the server does not list leaves its button off, with the card's reason in its
     * tooltip, so the line beside the buttons keeps to what the marks in the order's box cannot say.
     */
    public function testAnOrderTheServerDoesNotListDisablesItsSetAndSaysWhy(): void
    {
        $html = self::footer(self::line(label: 'Absolute', value: 'absolute'), [
            self::server('Den', 'Jellyfin', 'jellyfin-5', EpisodeOrderReach::NOT_POSSIBLE, 'Jellyfin does not list this order under Display order for this series.'),
        ]);

        self::assertStringContainsString('<button type="button" class="btn btn--secondary" disabled data-tooltip="Jellyfin does not list this order under Display order for this series.">Set in Jellyfin…</button>', $html);
        self::assertStringContainsString('<div class="inline-status" id="episode-compare-footer-status" role="status" data-compare-footer-status></div>', $html);
        self::assertStringNotContainsString('episode-compare.set-in-server', $html);
    }

    /**
     * A server that shows the series in the order already is shown as set, as Set in Tabularr is,
     * and each says so in its tooltip, because the order's box carries their marks.
     */
    public function testAServerThatShowsTheOrderIsShownAsSetAndSaysSo(): void
    {
        $html = self::footer(self::line(inUse: true), [self::server('Attic', 'Emby', 'emby-6', EpisodeOrderReach::DONE)]);

        self::assertStringContainsString('<button type="button" class="btn btn--ghost" disabled aria-pressed="true" data-tooltip="Tabularr numbers this series by TMDB Aired already.">Set in Tabularr</button>', $html);
        self::assertStringContainsString('<button type="button" class="btn btn--secondary" disabled aria-pressed="true" data-tooltip="Attic shows this series in TMDB Aired already.">Set in Emby…</button>', $html);
        self::assertStringContainsString('<div class="inline-status" id="episode-compare-footer-status" role="status" data-compare-footer-status></div>', $html);
    }

    /** While Tabularr sets the order on a server, its button is busy and its tooltip says so. */
    public function testASetUnderWayLeavesTheButtonBusy(): void
    {
        $html = self::footer(self::line(), [self::server('Den', 'Jellyfin', 'jellyfin-5', EpisodeOrderReach::WORKING, 'Tabularr sets this order in Jellyfin.')]);

        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--secondary" disabled aria-busy="true" data-tooltip="Tabularr sets this order in Jellyfin\."><[^>]*spinner[^>]*>.*Set in Jellyfin…</button>~s', $html);
        self::assertStringContainsString('<div class="inline-status" id="episode-compare-footer-status" role="status" data-compare-footer-status></div>', $html);
    }

    /** A Set that failed says why in the error tone, and the button stays ready to try again, as on the card. */
    public function testASetThatFailedSaysWhyAndCanBePressedAgain(): void
    {
        $html = self::footer(self::line(), [self::server('Den', 'Jellyfin', 'jellyfin-5', EpisodeOrderReach::ACTION, 'Jellyfin did not answer.', 'library', failed: true)]);

        self::assertStringContainsString('data-action="episode-compare.set-in-server"', $html);
        self::assertStringContainsString('Jellyfin did not answer.', $html);
        self::assertStringContainsString('<div class="inline-status inline-status--error" id="episode-compare-footer-status"', $html);
    }

    public function testWithoutAMediaServerThereIsOnlySetInTabularr(): void
    {
        $html = self::footer(self::line(), []);

        self::assertStringNotContainsString('Set in Plex', $html);
        self::assertStringNotContainsString('Set in Jellyfin', $html);
        self::assertStringContainsString('>Set in Tabularr</button>', $html);
    }

    public function testTheToolbarHasNoSetInAServerAndABodyDrawnAgainCarriesItsFooterOutOfBand(): void
    {
        $compared = self::compared(self::line(), [self::server('Plex', 'Plex', 'plex-2', EpisodeOrderReach::ACTION, 'Plex would show all 2 files as the right episode.', 'order:tmdbAiring')]);
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $body = $renderer->render('partials/episode-compare-body.php', ['titleId' => 7, 'compared' => $compared, 'bodyOnly' => true]);
        $modal = $renderer->render('partials/episode-compare-modal.php', ['titleId' => 7, 'compared' => $compared, 'art' => null]);

        self::assertSame(1, substr_count($body, 'Set in Plex…'), 'Only the footer holds the Set.');
        self::assertStringContainsString('<div class="modal-footer" id="episode-compare-footer" hx-swap-oob="true">', $body);
        self::assertStringContainsString('<div class="modal-footer" id="episode-compare-footer">', $modal);
        self::assertSame(1, substr_count($modal, 'id="episode-compare-footer"'));
    }

    private static function line(bool $inUse = false, string $label = 'Aired', string $value = 'aired'): EpisodeOrderLine
    {
        return new EpisodeOrderLine('tmdb', 'TMDB', $label, $value, [], new EpisodeOrderScore(10, 0, 0, 0, true), $inUse, '');
    }

    private static function server(string $name, string $type, string $connection, string $state, string $why = '', string $wish = '', bool $failed = false): EpisodeCompareServer
    {
        $action = $state === EpisodeOrderReach::ACTION ? EpisodeOrderPanelAction::SetInPlex : null;

        return new EpisodeCompareServer(new EpisodeOrderReach(EpisodeOrderReach::SERVER, $name, $state, $why, $action, strtolower($type), $wish, connection: $connection, typeLabel: $type), $failed);
    }

    /**
     * @param list<EpisodeCompareServer> $servers
     * @return array<string, mixed>
     */
    private static function compared(EpisodeOrderLine $line, array $servers): array
    {
        return ['title' => 'Show', 'service' => 'tmdb', 'provider' => 'TMDB', 'value' => $line->value, 'lines' => [$line], 'rows' => [], 'free' => [], 'held' => [], 'answered' => false, 'usedInTabularr' => $line->inUse, 'servers' => $servers];
    }

    /** @param list<EpisodeCompareServer> $servers */
    private static function footer(EpisodeOrderLine $line, array $servers): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-footer.php', [
            'titleId'  => 7,
            'compared' => self::compared($line, $servers),
        ]);
    }
}
