<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\Web\Presenters\DirectOrderSet;
use App\Web\Presenters\OrderPreview;
use PHPUnit\Framework\TestCase;

/**
 * OWNER-COMPARE-THEN-SET: Set in Plex in Compare Episodes sets the order at once only when Plex's
 * own read shows nothing Compare Episodes cannot, and otherwise says why it opens Set Episode Order
 * in Plex on the order.
 */
final class DirectOrderSetTest extends TestCase
{
    public function testAChangeWhereEveryFileStaysOrBecomesRightIsSetAtOnce(): void
    {
        $decided = DirectOrderSet::of(self::preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'X', 'B')]), 'TMDB Aired');

        self::assertSame(DirectOrderSet::SET, $decided->kind);
        self::assertSame('', $decided->sentence);
    }

    public function testAFileNotShownAsTheRightEpisodeOpensTheDialogAndSaysHowMany(): void
    {
        $decided = DirectOrderSet::of(self::preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'B', null), self::planned('3', 'C', 'C', null)]), 'TMDB Aired');

        self::assertSame(DirectOrderSet::REVIEW, $decided->kind);
        self::assertSame('Plex would not show 2 files as the right episode in TMDB Aired, so Set Episode Order in Plex lists the files that change before you set it.', $decided->sentence);
    }

    public function testWatchMarksThatCanMoveOpenTheDialog(): void
    {
        // A series in a second library has its marks on the wrong episodes there until Plex refreshes it.
        $plan = new EpisodeOrderPlan(1, [self::show(), self::show('901', '2')], 'tvdbDvd', ['900' => [self::planned('1', 'A', 'A', 'A')], '901' => []]);
        $decided = DirectOrderSet::of(new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan), 'TMDB Aired');

        self::assertSame(DirectOrderSet::REVIEW, $decided->kind);
        self::assertSame('Setting TMDB Aired can move watch marks, so Set Episode Order in Plex lists the files that change and saves the watch history before you set it.', $decided->sentence);
    }

    public function testAFileWhoseEpisodeIsNotKnownOpensTheDialog(): void
    {
        $decided = DirectOrderSet::of(self::preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'A', 'A', 'B')]), 'TMDB Aired');

        self::assertSame(DirectOrderSet::REVIEW, $decided->kind);
        self::assertSame('Tabularr cannot tell how Plex would show 1 file in TMDB Aired, so Set Episode Order in Plex lists the files that change before you set it.', $decided->sentence);
    }

    /** OWNER-ORDER-NAMES-WEIGHT: the sentence keeps the order's name apart, so the page draws it as its own element. */
    public function testTheSentenceKeepsTheOrdersNameApartForThePage(): void
    {
        $decided = DirectOrderSet::of(self::preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'B', null)]), 'TMDB <Aired>');

        self::assertSame('Plex would not show 1 file as the right episode in <span class="order-name">TMDB &lt;Aired&gt;</span>, so Set Episode Order in Plex lists the files that change before you set it.', $decided->text->namedHtml());
    }

    public function testNothingIsSetWhenPlexShowsTheOrderAlreadyOrCannotBeRead(): void
    {
        $same = new EpisodeOrderPlan(1, [self::show(order: 'tvdbDvd')], 'tvdbDvd', []);
        $decided = DirectOrderSet::of(new OrderPreview(1, 'Some Show', $same->shows, 'tvdbDvd', '', $same), 'TVDB DVD');
        self::assertSame([DirectOrderSet::NOTHING, 'Plex shows this series in TVDB DVD already.'], [$decided->kind, $decided->sentence]);

        $failed = DirectOrderSet::of(new OrderPreview(1, 'Some Show', [], null, 'Plex did not answer.', null), 'TVDB DVD');
        self::assertSame([DirectOrderSet::NOTHING, 'Plex did not answer.'], [$failed->kind, $failed->sentence]);
    }

    /** @param list<PlannedEpisode> $episodes */
    private static function preview(array $episodes): OrderPreview
    {
        $plan = new EpisodeOrderPlan(1, [self::show()], 'tvdbDvd', ['900' => $episodes]);

        return new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan);
    }

    private static function planned(string $id, string $holds, string $now, ?string $then, int $season = 1): PlannedEpisode
    {
        $names = ['A' => 'Deep Water', 'B' => 'Home Port', 'C' => 'Landfall', 'X' => 'Something Else'];

        return new PlannedEpisode(
            new ServerEpisode($id, 1, (int) $id, 'plex://' . $now, $names[$now], '2019-01-0' . $id, ['tmdb' => [$now]]),
            new HeldEpisode($names[$holds], [$names[$holds]], ['2021-06-01'], ['tmdb' => [$holds]]),
            $then === null ? null : new ServerEpisode('', $season, (int) $id, 'plex://' . $then, $names[$then], null, ['tmdb' => [$then]]),
            [$id],
        );
    }

    private static function show(string $remoteId = '900', string $library = '1', string $order = ''): ServerShow
    {
        return new ServerShow($remoteId, 'plex://show/5d9c', 'Some Show', 2019, $library, 'Library ' . $library, $order, [new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 3);
    }
}
