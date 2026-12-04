<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Worker;

use App\MediaInfo\Worker\StoppableWorkHold;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\MediaInfo\PrefixWorkHold;

/**
 * The hold a stop closes holds what its inner hold holds until the run is asked to stop, then
 * every file, and asks about the stop at most once a second unless it is asked outright.
 */
final class StoppableWorkHoldTest extends TestCase
{
    public function testItHoldsTheInnerHoldsFilesUntilTheStopAndThenEveryFile(): void
    {
        $stop = false;
        $clock = new SettableMonotonicClock();
        $inner = new PrefixWorkHold();
        $hold = StoppableWorkHold::over($inner, static function () use (&$stop): bool {
            return $stop;
        }, $clock);

        $before = $hold->version();
        $inner->holdUnder('/silent/');
        self::assertTrue($hold->holds('/silent/a.mkv'));
        self::assertFalse($hold->holds('/films/a.mkv'));
        self::assertNotSame($before, $hold->version(), 'The inner hold grew.');

        $grown = $hold->version();
        $stop = true;
        self::assertFalse($hold->holds('/films/a.mkv'), 'The stop is asked at most once a second.');
        $clock->advance(StoppableWorkHold::ASK_EVERY_SECONDS);
        self::assertTrue($hold->holds('/films/a.mkv'));
        self::assertNotSame($grown, $hold->version(), 'The stop grew the hold.');
    }

    public function testAQuestionOutrightAsksAboutTheStopNowAndTheStopStays(): void
    {
        $stop = false;
        $asked = 0;
        $hold = StoppableWorkHold::over(new PrefixWorkHold(), static function () use (&$stop, &$asked): bool {
            $asked++;

            return $stop;
        }, new SettableMonotonicClock());

        self::assertFalse($hold->stopsNow());
        $stop = true;
        self::assertTrue($hold->stopsNow());
        $stop = false;
        self::assertTrue($hold->stopsNow(), 'A stop, once asked, stays.');
        self::assertTrue($hold->holds('/films/a.mkv'));
        self::assertSame(2, $asked);
    }
}
