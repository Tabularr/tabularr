<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderSettler;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerActivity;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ScriptedShowOrders;

/**
 * The wait after a series' order changed ends as soon as the server has applied it. A server that
 * says what it updates, as Plex does under its activities, is asked every half second, an update of
 * the series holds the wait, its episodes are read only once that update is done, and two equal
 * reads half a second apart with nothing still waiting end the wait. An update of another item never
 * holds it, and while one is listed, as while the server cannot say, two equal reads three seconds
 * apart do.
 */
final class OrderSettlerTest extends TestCase
{
    /** @var list<int> */
    private array $slept = [];

    private SettableMonotonicClock $clock;

    #[\Override]
    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
    }

    /**
     * A server can list updates of other items for minutes, and a wait that took any of them for the
     * series' own would last the whole 180 s after setting a series. The series' own update may wait behind the others, so
     * the episodes are read three seconds apart until the planned episode moved and two reads agree.
     */
    public function testAnUpdateOfAnotherItemNeverHoldsTheWaitAndTheEpisodesAreReadUntilTheyMove(): void
    {
        $other = [new ServerActivity('u-9', 'Updating Metadata', 'Firefly S01', false)];
        $orders = new ScriptedShowOrders(array_fill(0, 400, $other), [[self::shown('A')], [self::shown('A')], [self::shown('B')], [self::shown('B')]]);

        $differing = $this->settler()->wait($this->server($orders), self::show(), [self::planned()]);

        self::assertTrue($differing->isSuccess());
        self::assertSame(0, $differing->getValue());
        self::assertSame(4, $orders->reads, 'The episodes are read until the planned one moved and two reads agree.');
        self::assertSame([500, 3000, 3000, 3000], $this->slept, 'The wait takes 9.5 s, not the 180 s the update of another item held it.');
    }

    public function testAnUpdateOfTheSeriesThatStartsBehindAnotherHoldsTheWaitOnceItIsListed(): void
    {
        $other = new ServerActivity('u-9', 'Updating Metadata', 'Firefly S01', false);
        $own = new ServerActivity('u-1', 'Updating Metadata', 'Firefly S01', true);
        $orders = new ScriptedShowOrders([[$other], [$own], [$own], [], []], [[self::shown('A')], [self::shown('B')], [self::shown('B')]]);

        $differing = $this->settler()->wait($this->server($orders), self::show(), [self::planned()]);

        self::assertTrue($differing->isSuccess());
        self::assertSame(0, $differing->getValue());
        self::assertSame(3, $orders->reads, 'No episode is read while the series\' own update is listed.');
        self::assertSame([500, 3000, 500, 500, 500], $this->slept);
    }

    public function testWhileTheServerUpdatesItReadsNoEpisodesAndEndsHalfASecondAfterTwoEqualReads(): void
    {
        $orders = new ScriptedShowOrders([true, true, true, false, false], [[self::shown('B')], [self::shown('B')]]);

        $differing = $this->settler()->wait($this->server($orders), self::show(), [self::planned()]);

        self::assertTrue($differing->isSuccess());
        self::assertSame(0, $differing->getValue());
        self::assertSame(2, $orders->reads, 'No episode is read while the server updates.');
        self::assertSame([500, 500, 500, 500, 500], $this->slept);
    }

    public function testAPlannedEpisodeTheServerStillShowsAsBeforeKeepsTheWaitGoing(): void
    {
        $orders = new ScriptedShowOrders([false, false, false, false], [[self::shown('A')], [self::shown('A')], [self::shown('B')], [self::shown('B')]]);

        self::assertTrue($this->settler()->wait($this->server($orders), self::show(), [self::planned()])->isSuccess());
        self::assertSame(4, $orders->reads);
        self::assertSame([500, 500, 500, 500], $this->slept);
    }

    public function testAServerThatCannotSayWhetherItUpdatesKeepsTwoEqualReadsThreeSecondsApart(): void
    {
        $orders = new ScriptedShowOrders([null, null], [[self::shown('B')], [self::shown('B')]]);

        self::assertTrue($this->settler()->wait($this->server($orders), self::show(), [self::planned()])->isSuccess());
        self::assertSame(2, $orders->reads);
        self::assertSame([500, SettingsRegistry::EPISODE_ORDER_SETTLE_POLL_SECONDS * 1000], $this->slept);
    }

    public function testAServerThatNeverStopsUpdatingIsReadOnceWhenTheTimeIsUpAndReportedAsItShows(): void
    {
        $orders = new ScriptedShowOrders(array_fill(0, 400, true), [[self::shown('A')]]);

        $differing = $this->settler()->wait($this->server($orders), self::show(), [self::planned()]);

        self::assertTrue($differing->isSuccess());
        self::assertSame(1, $differing->getValue(), 'The file Plex still shows as before is reported.');
        self::assertSame(1, $orders->reads);
        self::assertSame(SettingsRegistry::EPISODE_ORDER_SETTLE_MAX_SECONDS * 1000, array_sum($this->slept));
    }

    /**
     * A server that takes two seconds to answer each question while it lists an update of the series
     * would hold a wait that counted only its pauses for 360 questions, 15 minutes, so the time its
     * answers take counts toward the 180 s too, and the wait ends near 180 s of the clock.
     */
    public function testTheTimeTheServerTakesToAnswerCountsTowardTheCap(): void
    {
        $orders = new ScriptedShowOrders(array_fill(0, 400, true), [[self::shown('A')]], function (): void {
            $this->clock->advance(2.0);
        });

        $differing = $this->settler()->wait($this->server($orders), self::show(), [self::planned()]);

        self::assertTrue($differing->isSuccess());
        self::assertSame(1, $differing->getValue());
        self::assertSame(1, $orders->reads, 'The episodes are read once, when the time is up.');
        self::assertSame(72, $orders->asks, 'Each question takes 2.5 s with its pause, so 72 fill the 180 s.');
        self::assertLessThanOrEqual(SettingsRegistry::EPISODE_ORDER_SETTLE_MAX_SECONDS + 2.5, $this->clock->now - 1_000.0);
    }

    /** A server that never answers within its timeout is asked a few times, not 360 times of 30 s each. */
    public function testAServerWhoseEveryQuestionTimesOutIsAskedOnlyUntilTheTimeIsUp(): void
    {
        $orders = new ScriptedShowOrders(array_fill(0, 400, null), array_fill(0, 400, [self::shown('A')]), function (): void {
            $this->clock->advance(30.0);
        });

        self::assertTrue($this->settler()->wait($this->server($orders), self::show(), [self::planned()])->isSuccess());
        self::assertLessThanOrEqual(4, $orders->asks, 'Each round asks and reads, 63 s of the clock, so the third round passes 180 s.');
        self::assertLessThanOrEqual(SettingsRegistry::EPISODE_ORDER_SETTLE_MAX_SECONDS + 63, $this->clock->now - 1_000.0);
    }

    private function settler(): OrderSettler
    {
        return new OrderSettler(new ResultHandler(new SpyLogger()), function (int $milliseconds): void {
            $this->slept[] = $milliseconds;
            $this->clock->advance($milliseconds / 1000);
        }, $this->clock);
    }

    private function server(MediaServerShowOrders $orders): OrderServer
    {
        return new OrderServer($orders, new Connection('plex_main', 'Attic', 'plex', true, 'localhost', 32400, false, '', 'key', ''), 'http://localhost:32400');
    }

    private static function show(): ServerShow
    {
        return new ServerShow('900', 'plex://show/1', 'Firefly', 2002, '1', 'TV Shows', 'tmdbAiring', [], 'tvdbAiring', null, 1);
    }

    /** The one episode, which the order moves from the episode A to the episode B. */
    private static function planned(): PlannedEpisode
    {
        return new PlannedEpisode(self::shown('A'), null, self::shown('B'), []);
    }

    private static function shown(string $episode): ServerEpisode
    {
        return new ServerEpisode('1', 1, 1, 'plex://episode/' . $episode, $episode);
    }
}
