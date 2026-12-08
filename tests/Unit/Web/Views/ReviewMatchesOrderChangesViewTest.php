<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaServer\EpisodeOrders\OrderChange;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The list of the series whose order Tabularr set in a media server, under Episode: Set in Media
 * Servers.
 */
final class ReviewMatchesOrderChangesViewTest extends TestCase
{
    /**
     * What a Set recorded of a series names the files the server's list gives another episode and the
     * files that wait for the server as well as the watch marks, so its column is named Result and not
     * Watch History (lab guest 1085, 2026-12-08).
     */
    public function testTheOutcomeStandsUnderResult(): void
    {
        $change = new OrderChange(1, 1, 'plex://show/1', '2 Broke Girls (2011)', 'tmdbAiring', 'The Movie Database (Aired)', 'tvdbDvd', 'TheTVDB (DVD)', '2026-12-08 15:59:00', "Plex's list of the order gives 2 files another episode or none: S06E06 And the Rom-Commie and S06E07 And the Sophie Doll", '', 213, 'tvdbDvd', 'Lab Plex');

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-changes.php', ['changes' => [$change]]);

        self::assertStringContainsString('<th>Changed</th><th>Result</th>', $html);
        self::assertStringContainsString('data-so-label="Result"', $html);
        self::assertStringNotContainsString('Watch History', $html);
    }
}
