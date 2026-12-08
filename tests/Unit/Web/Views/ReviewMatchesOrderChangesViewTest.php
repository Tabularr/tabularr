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
        $change = new OrderChange(1, 1, 'plex://show/1', '2 Broke Girls (2011)', 'tmdbAiring', 'The Movie Database (Aired)', 'tvdbDvd', 'TheTVDB (DVD)', '2026-12-08 15:59:00', "Plex's list of this order puts 2 files at another episode or leaves them out: S06E06 And the Rom-Commie and S06E07 And the Sophie Doll", '', 213, 'tvdbDvd', 'Lab Plex');

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-changes.php', ['changes' => [$change]]);

        self::assertStringContainsString('<th>Changed</th><th>Result</th>', $html);
        self::assertStringContainsString('data-so-label="Result"', $html);
        self::assertStringNotContainsString('Watch History', $html);
    }

    /**
     * A badge holds a short word, so the Result cell shows the outcome's tone as one word in a badge
     * and the sentence as ordinary text beside it, which wraps at whole words. The owner found the
     * whole sentence in a wrapped pill a misshapen bubble (shot 36 of REVIEW-EVERY-ORDER-AND-JELLYFIN-EMBY).
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function outcomes(): iterable
    {
        yield 'files named' => ["Plex's list of this order puts 2 files at another episode or leaves them out: S06E06 And the Rom-Commie and S06E07 And the Sophie Doll", 'warning', 'badge--warning', 'Warning'];
        yield 'all as saved' => ['All as saved', 'good', 'badge--success', 'Set'];
        yield 'no marks compared' => ['Plex does not show 3 files in the new order yet, so Tabularr reads the series again 1, 5, and 15 minutes after the change', '', 'badge--success', 'Set'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outcomes')]
    public function testTheResultIsAShortBadgeAndTheSentenceIsText(string $outcome, string $kind, string $tone, string $word): void
    {
        $change = new OrderChange(1, 1, 'plex://show/1', '2 Broke Girls (2011)', 'tmdbAiring', 'The Movie Database (Aired)', 'tvdbDvd', 'TheTVDB (DVD)', '2026-12-08 15:59:00', $outcome, $kind, 213, 'tvdbDvd', 'Lab Plex');

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-changes.php', ['changes' => [$change]]);

        self::assertStringNotContainsString('badge--wrap', $html, 'No badge in the list wraps a sentence.');
        self::assertMatchesRegularExpression('~<span class="badge badge--sm ' . $tone . '[^"]*">' . $word . '</span>~', $html);
        self::assertStringContainsString('<span class="so-result__text">' . htmlspecialchars($outcome, ENT_QUOTES) . '.</span>', $html, 'The sentence is text that ends with its period.');
    }
}
