<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\Web\Presenters\OrderPrediction;
use App\Web\Presenters\OrderPreview;
use PHPUnit\Framework\TestCase;

/**
 * OWNER-SET-ORDER-NO-WAIT: the Set panel of an Episode Matching card counts what the server would
 * show from the server's own list of the order, and names each file that list would still show as
 * another episode, so a person learns of them before the press.
 */
final class OrderPredictionTest extends TestCase
{
    public function testTheCountComesFromTheServersListAndNamesTheFilesItWouldStillShowWrong(): void
    {
        $preview = self::preview([
            self::planned(10, 'Christmas Wishlist', 'Christmas Wishlist'),
            self::planned(11, 'Secrets and Lies', 'The Day Before…'),
            self::planned(12, 'The Day Before…', 'Secrets and Lies'),
            self::planned(13, 'Twelve Seconds', 'Twelve Seconds'),
        ]);

        self::assertSame(
            'Plex would show 2 of the 4 files as the right episode in its own list of this order. It would show 2 files as another episode or as none: S01E11 Secrets and Lies and S01E12 The Day Before….',
            OrderPrediction::sentences($preview, 'Plex'),
        );
    }

    public function testEveryFileRightSaysSoAndNamesNone(): void
    {
        self::assertSame(
            'Living Room would show all 2 files as the right episode in its own list of this order.',
            OrderPrediction::sentences(self::preview([self::planned(1, 'Pilot', 'Pilot'), self::planned(2, 'Two', 'Two')]), 'Living Room'),
        );
    }

    public function testAListThatCouldNotBeReadSaysWhy(): void
    {
        self::assertSame(
            'Tabularr could not read what Plex lists in this order. Plex did not answer.',
            OrderPrediction::sentences(new OrderPreview(1, 'Star Harbor', [], null, 'Plex did not answer.', null), 'Plex'),
        );
    }

    /** @param list<PlannedEpisode> $episodes */
    private static function preview(array $episodes): OrderPreview
    {
        $show = new ServerShow('900', 'plex://show/1', 'A Million Little Things', 2018, '1', 'TV Shows', 'tvdbAiring', [], 'tvdbAiring', null, count($episodes));

        return new OrderPreview(1, 'A Million Little Things', [$show], 'tmdbAiring', '', new EpisodeOrderPlan(1, [$show], 'tmdbAiring', ['900' => $episodes]));
    }

    /**
     * A file at episode `$number` of season one, which holds `$holds`, and the episode the list gives
     * it, `$listed`, each known to TMDB by the ID of its name.
     */
    private static function planned(int $number, string $holds, string $listed): PlannedEpisode
    {
        $now = new ServerEpisode((string) $number, 1, $number, 'plex://episode/' . $number, $holds, '2019-01-01', ['tmdb' => [md5($holds)]]);
        $then = new ServerEpisode('', 1, $number, 'plex://episode/' . md5($listed), $listed, $holds === $listed ? '2019-01-01' : '2019-02-02', ['tmdb' => [md5($listed)]]);

        return new PlannedEpisode($now, new HeldEpisode($holds, [$holds], ['2019-01-01'], ['tmdb' => [md5($holds)]]), $then, [(string) $number]);
    }
}
