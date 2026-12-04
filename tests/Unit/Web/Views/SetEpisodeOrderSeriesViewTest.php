<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Presenters\OrderPreview;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** One series of the Set Episode Order in Plex dialog, and the names its texts send a person to. */
final class SetEpisodeOrderSeriesViewTest extends TestCase
{
    /**
     * When Plex does not offer the order that fits best, the dialog sends the person to the place
     * where Tabularr can still follow that order, under the name that place has on the page, which
     * is the Episode Matching area of Metadata Matches. Episode Orders was the area's name before.
     */
    public function testAnOrderPlexDoesNotOfferPointsAtTheEpisodesAreaOfReviewMatches(): void
    {
        $preview = new OrderPreview(7, 'Show', [], null, '', null, null, best: 'TMDB DVD Order');

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);
        // The callout keeps its first words on one line with no-break spaces, which read as spaces here.
        $text = trim((string) preg_replace('~\s+~u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5))));

        self::assertStringContainsString(
            'TMDB DVD Order has every file at its own number, but Plex does not offer it, so it cannot be set. Use in the Episode Matching area of Metadata Matches still has Tabularr follow it.',
            $text,
        );
        self::assertStringNotContainsString('Episode Orders', $text);
    }
}
