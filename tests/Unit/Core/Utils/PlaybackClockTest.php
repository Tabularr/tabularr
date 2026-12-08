<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\PlaybackClock;
use PHPUnit\Framework\TestCase;

/** A position reads as a player's scrubber shows it, with the seconds floored. */
final class PlaybackClockTest extends TestCase
{
    public function testAPositionReadsAsAPlayerShowsIt(): void
    {
        self::assertSame('0:00', PlaybackClock::format(0.0));
        self::assertSame('22:31', PlaybackClock::format(1351.9));
        self::assertSame('1:02:03', PlaybackClock::format(3723.9));
        self::assertSame('0:00', PlaybackClock::format(-4.0));
    }

    /** A position to the tenth of a second keeps the tenth a whole-second clock floors away. */
    public function testAPositionToTheTenthKeepsTheTenth(): void
    {
        self::assertSame('1:09.4', PlaybackClock::formatTenths(69.45));
        self::assertSame('2:09.4', PlaybackClock::formatTenths(129.41));
        self::assertSame('1:09.4', PlaybackClock::formatTenths(69.4));
        self::assertSame('1:02:03.9', PlaybackClock::formatTenths(3723.95));
        self::assertSame('0:00.0', PlaybackClock::formatTenths(-1.0));
    }
}
