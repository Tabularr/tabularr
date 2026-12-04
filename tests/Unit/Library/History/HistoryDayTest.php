<?php

declare(strict_types=1);

namespace Tests\Unit\Library\History;

use App\Library\History\HistoryDay;
use PHPUnit\Framework\TestCase;

/** A chosen day ends on its last second in the app's time zone, and a malformed day is no day. */
final class HistoryDayTest extends TestCase
{
    public function testTheDayEndsOneSecondBeforeTheNextMidnightInItsZone(): void
    {
        $zone = new \DateTimeZone('America/New_York');

        self::assertSame((new \DateTimeImmutable('2026-10-16 03:59:59', new \DateTimeZone('UTC')))->getTimestamp(), HistoryDay::endOf('2026-10-15', $zone));
        self::assertSame((new \DateTimeImmutable('2026-11-01 23:59:59', $zone))->getTimestamp(), HistoryDay::endOf('2026-11-01', $zone), 'The day the clocks go back is 25 hours long.');
    }

    public function testAValueThatIsNoDayHasNoEnd(): void
    {
        $zone = new \DateTimeZone('UTC');

        self::assertNull(HistoryDay::endOf('', $zone));
        self::assertNull(HistoryDay::endOf('2026-02-30', $zone), 'A day past the month end does not roll over.');
        self::assertNull(HistoryDay::endOf('15/10/2026', $zone));
    }
}
