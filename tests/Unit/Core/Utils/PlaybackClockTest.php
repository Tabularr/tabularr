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
}
