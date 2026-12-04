<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\BitrateFormatter;
use PHPUnit\Framework\TestCase;

final class BitrateFormatterTest extends TestCase
{
    public function testFormatSwitchesToMegabitsAtOneMegabit(): void
    {
        self::assertSame('', BitrateFormatter::format(null));
        self::assertSame('', BitrateFormatter::format(0));
        self::assertSame('640 kb/s', BitrateFormatter::format(640_000));
        self::assertSame('1 Mb/s', BitrateFormatter::format(1_000_000));
        self::assertSame('2.41 Mb/s', BitrateFormatter::format(2_410_000));
    }

    public function testSubKilobitRatesKeepTheKilobitUnit(): void
    {
        self::assertSame('0 kb/s', BitrateFormatter::formatKilobits(0));
        self::assertSame('0 kb/s', BitrateFormatter::formatKilobits(500));
        self::assertSame('1 kb/s', BitrateFormatter::formatKilobits(999));
    }

    public function testKilobitsUseWholeNumbers(): void
    {
        self::assertSame('1 kb/s', BitrateFormatter::formatKilobits(1000));
        self::assertSame('2 kb/s', BitrateFormatter::formatKilobits(1500));
        self::assertSame('129 kb/s', BitrateFormatter::formatKilobits(129_000));
    }

    public function testMegabitRatesStayInKilobits(): void
    {
        self::assertSame('1000 kb/s', BitrateFormatter::formatKilobits(1_000_000));
        self::assertSame('5000 kb/s', BitrateFormatter::formatKilobits(5_000_000));
    }

    public function testFractionalKilobitsRoundAtTheColumnBoundary(): void
    {
        self::assertSame('1 kb/s', BitrateFormatter::formatKilobits(1499));
        self::assertSame('2 kb/s', BitrateFormatter::formatKilobits(1500));
        self::assertSame('2 kb/s', BitrateFormatter::formatKilobits(1501));
        self::assertSame('2 kb/s', BitrateFormatter::formatKilobits(2500));
    }

    public function testGigabitRatesStayInKilobits(): void
    {
        self::assertSame('1000000 kb/s', BitrateFormatter::formatKilobits(1_000_000_000));
    }

    public function testNegativeRatesRetainTheirSign(): void
    {
        self::assertSame('-2 kb/s', BitrateFormatter::formatKilobits(-1500));
    }

    /** The largest representable bitrate keeps the column's kilobit unit and whole-number precision. */
    public function testTheLargestRepresentableBitrateStaysInKilobits(): void
    {
        self::assertSame('9223372036854776 kb/s', BitrateFormatter::formatKilobits(PHP_INT_MAX));
    }
}
