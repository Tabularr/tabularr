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
 * show from the server's own list of the order, before the press.
 */
final class OrderPredictionTest extends TestCase
{
    public function testTheCountComesFromTheServersList(): void
    {
        $preview = self::preview([
            self::planned(10, 'Christmas Wishlist', 'Christmas Wishlist'),
            self::planned(11, 'Secrets and Lies', 'The Day Before…'),
            self::planned(12, 'The Day Before…', 'Secrets and Lies'),
            self::planned(13, 'Twelve Seconds', 'Twelve Seconds'),
        ]);

        self::assertSame(
            'Plex would show 2 of the 4 files as the right episode.',
            OrderPrediction::sentences($preview, 'Plex'),
        );
    }

    public function testEveryFileRightSaysSo(): void
    {
        self::assertSame(
            'Living Room would show all 2 files as the right episode.',
            OrderPrediction::sentences(self::preview([self::planned(1, 'Pilot', 'Pilot'), self::planned(2, 'Two', 'Two')]), 'Living Room'),
        );
    }

    /**
     * Review 542: where Tabularr can check no file in the order, because it knows the files only by
     * the numbers in their file names, the sentence says it cannot tell, rather than that the server
     * would show none of them right.
     */
    public function testNoFileTabularrCanCheckSaysItCannotTell(): void
    {
        $byNumber = static function (int $number, string $holds): PlannedEpisode {
            $episode = new ServerEpisode((string) $number, 1, $number, 'plex://episode/' . $number, $holds, '2019-01-01', ['tmdb' => [md5($holds)]]);

            return new PlannedEpisode($episode, new HeldEpisode($holds, [$holds], ['2019-01-01'], ['tmdb' => [md5($holds)]], unproved: HeldEpisode::BY_NUMBER), $episode, [(string) $number]);
        };

        self::assertSame(
            'Tabularr cannot tell whether Plex would show the 2 files as the right episode.',
            OrderPrediction::sentences(self::preview([$byNumber(1, 'Pilot'), $byNumber(2, 'Two')]), 'Plex'),
        );
    }

    public function testAListThatCouldNotBeReadSaysWhy(): void
    {
        self::assertSame(
            'Tabularr could not read what Plex lists in this order. Plex did not answer.',
            OrderPrediction::sentences(new OrderPreview(1, 'Star Harbor', [], null, 'Plex did not answer.', null), 'Plex'),
        );
    }

    /**
     * Review 544: where Set Episode Order read the list and refused the order, because the list is
     * another show's, the panel says only why, because saying Tabularr could not read the list
     * would be false.
     */
    public function testARefusalSaysOnlyWhyTheOrderIsNotSet(): void
    {
        $refusal = 'Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.';

        self::assertSame($refusal, OrderPrediction::sentences(new OrderPreview(1, 'Star Harbor', [], 'tmdbAiring', $refusal, null, refused: true), 'Plex'));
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

        return new PlannedEpisode($now, new HeldEpisode($holds, [$holds], ['2019-01-01'], ['tmdb' => [md5($holds)]], provedIds: ['tmdb' => [md5($holds)]]), $then, [(string) $number]);
    }
}
