<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DurationWords;
use PHPUnit\Framework\TestCase;

/** Every duration a scan shows or logs is written in whole words, as these. */
final class DurationWordsTest extends TestCase
{
    public function testWholeSecondsAreWrittenInHoursMinutesAndSeconds(): void
    {
        self::assertSame('0 seconds', DurationWords::format(0));
        self::assertSame('1 second', DurationWords::format(1));
        self::assertSame('1 minute 10 seconds', DurationWords::format(70));
        self::assertSame('2 minutes', DurationWords::format(120));
        self::assertSame('1 hour 1 second', DurationWords::format(3601));
    }

    /** A measured time under 10 seconds keeps a tenth, which a time that short needs. */
    public function testAMeasuredTimeKeepsATenthUnderTenSeconds(): void
    {
        self::assertSame('0.5 seconds', DurationWords::measured(0.5));
        self::assertSame('0 seconds', DurationWords::measured(0.04));
        self::assertSame('1 second', DurationWords::measured(1.02));
        self::assertSame('4.2 seconds', DurationWords::measured(4.24));
        self::assertSame('12 seconds', DurationWords::measured(11.6));
        self::assertSame('1 minute 10 seconds', DurationWords::measured(70.4));
    }

    /** A wait that is shown while it lasts reads in seconds for its first minute and in whole minutes after. */
    public function testAWaitReadsInWholeMinutesAfterItsFirstMinute(): void
    {
        self::assertSame('59 seconds', DurationWords::whileWaiting(59.9));
        self::assertSame('1 minute', DurationWords::whileWaiting(75.0));
        self::assertSame('3 minutes', DurationWords::whileWaiting(239.0));
    }
}
