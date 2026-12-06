<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderSettler;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScriptedShowOrders;

/**
 * The wait after a series' order changed ends as soon as the server has applied it. A server that
 * says when it is updating metadata, as Plex does under its activities, is asked every half second,
 * its episodes are read only once it is done, and two equal reads half a second apart with nothing
 * still waiting end the wait. A server that cannot say keeps two equal reads three seconds apart.
 */
final class OrderSettlerTest extends TestCase
{
    /** @var list<int> */
    private array $slept = [];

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

    private function settler(): OrderSettler
    {
        return new OrderSettler(function (int $milliseconds): void {
            $this->slept[] = $milliseconds;
        });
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
