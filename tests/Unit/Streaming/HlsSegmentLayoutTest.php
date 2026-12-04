<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\HlsSegmentLayout;
use PHPUnit\Framework\TestCase;

final class HlsSegmentLayoutTest extends TestCase
{
    /**
     * ffmpeg opens segment 0 with the first keyframe rather than cutting there, even one
     * at 0.042 s behind an audio packet at 0, so the first keyframe is not a boundary.
     */
    public function testTheFirstKeyframeOpensSegmentZero(): void
    {
        $layout = HlsSegmentLayout::fromKeyframes([0.042, 10.511, 20.938], 30.0);

        self::assertNotNull($layout);
        self::assertSame([0.0, 10.511, 20.938], $layout->starts);
        self::assertSame(3, $layout->count());
    }

    public function testKeyframesAtOrPastTheEndAreDropped(): void
    {
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 4.5, 9.0, 12.0, 13.0], 12.0);

        self::assertNotNull($layout);
        self::assertSame([0.0, 4.5, 9.0], $layout->starts);
        self::assertEqualsWithDelta(3.0, $layout->durationOf(2), 1e-9);
    }

    public function testNoKeyframesOrNoDurationIsNoLayout(): void
    {
        self::assertNull(HlsSegmentLayout::fromKeyframes([], 30.0));
        self::assertNull(HlsSegmentLayout::fromKeyframes([0.0, 4.0], 0.0));
        self::assertNull(HlsSegmentLayout::grid(0.0));
    }

    public function testTheGridStepsByFourSecondsAndEndsWithTheRemainder(): void
    {
        $layout = HlsSegmentLayout::grid(10.5);

        self::assertNotNull($layout);
        self::assertSame([0.0, 4.0, 8.0], $layout->starts);
        self::assertEqualsWithDelta(2.5, $layout->durationOf(2), 1e-9);
    }

    /** A time on a boundary belongs to the segment that starts there. */
    public function testIndexAtFindsTheSegmentHoldingATime(): void
    {
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 6.632, 17.059, 25.692], 40.0);
        self::assertNotNull($layout);

        self::assertSame(0, $layout->indexAt(0.0));
        self::assertSame(0, $layout->indexAt(6.631));
        self::assertSame(1, $layout->indexAt(6.632));
        self::assertSame(2, $layout->indexAt(20.0));
        self::assertSame(3, $layout->indexAt(39.9));
        self::assertSame(3, $layout->indexAt(500.0));
        self::assertSame(0, $layout->indexAt(-1.0));
    }

    public function testStartAndDurationClampToTheLayout(): void
    {
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 5.0], 12.0);
        self::assertNotNull($layout);

        self::assertSame(0.0, $layout->startOf(-3));
        self::assertSame(5.0, $layout->startOf(99));
        self::assertSame(7.0, $layout->durationOf(99));
    }

    public function testParseReadsWhatSerializeWrote(): void
    {
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 1.001, 6.632, 17.059], 3237.472);
        self::assertNotNull($layout);

        $parsed = HlsSegmentLayout::parse($layout->serialize());

        self::assertNotNull($parsed);
        self::assertSame($layout->starts, $parsed->starts);
        self::assertSame($layout->duration, $parsed->duration);
    }

    /** A layout file the session did not write must not steer a restart. */
    public function testParseRefusesTextItDidNotWrite(): void
    {
        self::assertNull(HlsSegmentLayout::parse(''));
        self::assertNull(HlsSegmentLayout::parse("30.0\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\n1.0\n5.0\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\n0.0\n5.0\n5.0\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\n0.0\n31.0\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\n0.0\nabc\n"));
        self::assertNull(HlsSegmentLayout::parse("#EXTM3U\n0.0\n"));
    }
}
