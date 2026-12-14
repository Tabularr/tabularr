<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DurationFormatter;
use PHPUnit\Framework\TestCase;

/** Every duration a scan shows or logs is written in whole words, as these. */
final class DurationFormatterWordsTest extends TestCase
{
    public function testWholeSecondsAreWrittenInHoursMinutesAndSeconds(): void
    {
        self::assertSame('0 seconds', DurationFormatter::words(0));
        self::assertSame('1 second', DurationFormatter::words(1));
        self::assertSame('1 minute 10 seconds', DurationFormatter::words(70));
        self::assertSame('2 minutes', DurationFormatter::words(120));
        self::assertSame('1 hour 1 second', DurationFormatter::words(3601));
    }

    /** A measured time under 10 seconds keeps a tenth, which a time that short needs. */
    public function testAMeasuredTimeKeepsATenthUnderTenSeconds(): void
    {
        self::assertSame('0.5 seconds', DurationFormatter::measuredWords(0.5));
        self::assertSame('0 seconds', DurationFormatter::measuredWords(0.04));
        self::assertSame('1 second', DurationFormatter::measuredWords(1.02));
        self::assertSame('4.2 seconds', DurationFormatter::measuredWords(4.24));
        self::assertSame('12 seconds', DurationFormatter::measuredWords(11.6));
        self::assertSame('1 minute 10 seconds', DurationFormatter::measuredWords(70.4));
    }

    /** A wait that is shown while it lasts reads in seconds for its first minute and in whole minutes after. */
    public function testAWaitReadsInWholeMinutesAfterItsFirstMinute(): void
    {
        self::assertSame('59 seconds', DurationFormatter::waitingWords(59.9));
        self::assertSame('1 minute', DurationFormatter::waitingWords(75.0));
        self::assertSame('3 minutes', DurationFormatter::waitingWords(239.0));
    }

    /**
     * How far a subtitle's lines are off or moved reads to a tenth of a second under a minute and in
     * words after, whichever way it moved. The New Subtitles comparison and Sync to Audio both say
     * it, and they read the same offset alike.
     */
    public function testAnOffsetReadsToATenthOfASecondUnderAMinute(): void
    {
        self::assertSame('0 seconds', DurationFormatter::offsetWords(0));
        self::assertSame('0.1 seconds', DurationFormatter::offsetWords(140));
        self::assertSame('1 second', DurationFormatter::offsetWords(950));
        self::assertSame('1 second', DurationFormatter::offsetWords(-1000));
        self::assertSame('1.5 seconds', DurationFormatter::offsetWords(1460));
        self::assertSame('12 seconds', DurationFormatter::offsetWords(-12_000));
        self::assertSame('59.9 seconds', DurationFormatter::offsetWords(59_940));
        self::assertSame('1 minute', DurationFormatter::offsetWords(59_960));
        self::assertSame('1 minute 1 second', DurationFormatter::offsetWords(61_400));
        self::assertSame('1 hour 1 minute 1 second', DurationFormatter::offsetWords(3_661_000));
    }
}
