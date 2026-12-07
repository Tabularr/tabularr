<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\EpisodeOrderUser;
use PHPUnit\Framework\TestCase;

/**
 * Holds the icon of an app in the Used By column: the app's logo named by its tooltip, Tabularr's
 * mark for Tabularr, the spinner while the app is being moved to the order, and the failure's mark
 * when the move failed, each named by its tooltip for a screen reader.
 */
final class EpisodeOrderUserTest extends TestCase
{
    public function testEachAppIsItsLogoNamedByWhyItUsesTheOrder(): void
    {
        self::assertSame(
            '<span class="pm-users__logo pm-users__logo--tabularr" role="img" aria-label="Tabularr numbers this series by TMDB Aired."><span class="logo" aria-hidden="true"></span></span>',
            new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by TMDB Aired.', 1)->appIconHtml(),
        );
        $plex = new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series in TMDB Aired.', 1)->appIconHtml();
        self::assertStringStartsWith('<span class="pm-users__logo" role="img" aria-label="Plex shows this series in TMDB Aired."><span class="logo" data-logo="plex" aria-hidden="true"></span>', $plex, 'The logo fills the square of the icon, which the tooltip names.');
    }

    /**
     * OWNER-ORDER-MARKS-LAG-SET: while the app is being moved to the order, the spinner stands in
     * its icon's place and marks the table as waiting, which draws the page again when a
     * task ends, and a failed move is the failure's mark.
     */
    public function testAWaitIsTheSpinnerAndAFailureItsMark(): void
    {
        $waiting = new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr fetches the episodes.', 0, EpisodeOrderUser::WAITING)->appIconHtml();
        self::assertStringContainsString('<span class="pm-users__logo pm-users__logo--waiting" role="img" aria-label="Tabularr fetches the episodes." data-order-waiting>', $waiting);
        self::assertStringContainsString('fa-spin spinner', $waiting, 'The spinner is the app\'s own.');
        self::assertStringNotContainsString('data-logo', $waiting);

        $failed = new EpisodeOrderUser('plex', 'Plex', 'Plex could not be set.', 0, EpisodeOrderUser::FAILED)->appIconHtml();
        self::assertStringContainsString('<span class="pm-users__logo pm-users__logo--failed" role="img" aria-label="Plex could not be set.">', $failed);
        self::assertStringContainsString('fa-triangle-exclamation', $failed);
        self::assertStringNotContainsString('data-order-waiting', $failed);
    }
}
