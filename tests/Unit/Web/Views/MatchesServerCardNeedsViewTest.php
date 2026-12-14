<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * With no media server, the Media Server Matching card of the Metadata Matches overview says once
 * that it needs one, in the place of "Nothing waiting", and offers no Open button for an area that
 * can hold nothing. No note asks the person to connect one. With a server, the card reads as before.
 */
final class MatchesServerCardNeedsViewTest extends TestCase
{
    public function testTheCardSaysWhatItNeedsAndOffersNoButton(): void
    {
        $card = self::serverCard(new MatchesFigures(serversOn: false, serversNeeded: 'Needs a media server'));

        self::assertSame(1, substr_count($card, 'Needs a media server'));
        self::assertStringContainsString('<p class="pm-nothing">Needs a media server</p>', $card);
        self::assertStringNotContainsString('Nothing waiting', $card);
        self::assertStringNotContainsString('Open Media Server Matching', $card);
        self::assertStringNotContainsString('/settings/connections', $card);
    }

    public function testWithAServerTheCardOffersItsButton(): void
    {
        $card = self::serverCard(new MatchesFigures(serversOn: true, servers: [['name' => 'Plex', 'shown' => 10, 'wrong' => 0]]));

        self::assertStringContainsString('Nothing waiting', $card);
        self::assertStringContainsString('Open Media Server Matching', $card);
        self::assertStringNotContainsString('Needs a media server', $card);
    }

    private static function serverCard(MatchesFigures $figures): string
    {
        $overview = MatchesOverviewModel::of($figures);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-overview.php', [
            'matches' => ['figures' => $figures, 'overview' => $overview, 'menu' => MatchesMenu::of($figures, $overview, null)],
        ]);
        self::assertSame(1, preg_match('~<article[^>]*aria-labelledby="matches-step-servers">(.*?)</article>~s', $html, $card), 'The overview draws the Media Server Matching card.');

        return $card[1] ?? '';
    }
}
