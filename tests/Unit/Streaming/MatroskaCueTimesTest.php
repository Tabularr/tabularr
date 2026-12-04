<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\MatroskaCueTimes;
use PHPUnit\Framework\TestCase;

/**
 * MatroskaCueTimes packs cue times ascending with one entry per time.
 */
final class MatroskaCueTimesTest extends TestCase
{
    public function testAscendingTimesKeepTheirOrderAndDropRepeats(): void
    {
        $times = MatroskaCueTimes::collect([0, 1000, 1000, 2000]);

        self::assertCount(3, $times);
        self::assertSame([0, 1000, 2000], $times->all());
        self::assertSame(1000, $times->ticks(1));
    }

    public function testTimesOutOfOrderAreSortedAndRepeatsAnywhereDropped(): void
    {
        $times = MatroskaCueTimes::collect([17059, 0, 6632, 0, 6632]);

        self::assertSame([0, 6632, 17059], $times->all());
        self::assertCount(3, $times);
    }

    public function testAGeneratorIsReadOnce(): void
    {
        $generator = (static function (): \Generator {
            yield 5;
            yield 9;
        })();

        self::assertSame([5, 9], MatroskaCueTimes::collect($generator)->all());
    }

    public function testNoTimesIsEmpty(): void
    {
        self::assertCount(0, MatroskaCueTimes::collect([]));
        self::assertSame([], MatroskaCueTimes::collect([])->all());
    }

    public function testNegativeAndLargeTimesRoundTrip(): void
    {
        self::assertSame([-5, PHP_INT_MAX], MatroskaCueTimes::collect([PHP_INT_MAX, -5])->all());
    }
}
