<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\HlsMp4Run;
use App\Streaming\HlsSegmentLayout;
use App\Streaming\Mp4Keyframes;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testAnMp4IsCutAtEachOfItsKeyframes(): void
    {
        $layout = HlsSegmentLayout::fromMp4(new Mp4Keyframes([0.0, 2.5, 22.0, 22.2, 61.0], [0.05, 2.6, 22.1, 22.3, 61.1], 0.0, null, 24000), 60.0);

        self::assertNotNull($layout);
        self::assertSame([0.0, 2.5, 22.0, 22.2], $layout->starts);
        self::assertEquals(new HlsMp4Run(null, 0.0, '0.01', true, 0.0), $layout->mp4Run(0));
        // An output seek stops halfway back to the keyframe before, and a second back at most.
        self::assertEquals(new HlsMp4Run(22.1, 22.0, '0.01', false, 0.0, 21.0), $layout->mp4Run(2));
        self::assertEqualsWithDelta(22.1, $layout->mp4Run(3)?->decode, 1e-9);
        self::assertEquals($layout->mp4Run(3), $layout->mp4Run(99));
        self::assertEquals($layout->mp4Run(2), HlsSegmentLayout::parse($layout->serialize())?->mp4Run(2));
        // A layout a session kept before it knew of the stops reads as one without them.
        self::assertNull(HlsSegmentLayout::parse(preg_replace('/^(\S+ \S+) \S+$/m', '$1', $layout->serialize()) ?? '')?->mp4Run(2)?->decode);
    }

    /** Only a run from the start of the file holds the pictures before 0. */
    public function testAFirstKeyframeBelowZeroIsTheLeadInOfTheFirstRun(): void
    {
        $layout = HlsSegmentLayout::fromMp4(new Mp4Keyframes([-3.879, 2.0, 14.0], [-3.8, 2.1, 14.1], 0.0, null, 24000), 60.0);

        self::assertNotNull($layout);
        self::assertSame([0.0, 2.0, 14.0], $layout->starts);
        self::assertSame(3.879, $layout->mp4Run(0)?->leadIn);
        self::assertSame(0.0, $layout->mp4Run(1)?->leadIn);
    }

    /**
     * A video of keyframes alone is cut in whole frames of at least 4 seconds. At 23.976 frames a
     * second that is 96 frames, whose 4.004 s is a whole number of microseconds.
     */
    public function testEvenKeyframesLessThanASecondApartAreCutInGroups(): void
    {
        $times = array_map(static fn(int $frame): float => $frame * 1001 / 24000, range(0, 479));
        $layout = HlsSegmentLayout::fromMp4(new Mp4Keyframes($times, $times, 0.0, 1001, 24000), 20.02);

        self::assertNotNull($layout);
        self::assertEqualsWithDelta([0.0, 4.004, 8.008, 12.012, 16.016], $layout->starts, 1e-9);
        self::assertSame('4.004000', $layout->mp4Run(1)?->cutSeconds);
    }

    /** A cut that is no whole number of microseconds drifts away from the keyframes it names. */
    public function testEvenKeyframesWithNoWholeCutHaveNoLayout(): void
    {
        $times = array_map(static fn(int $frame): float => $frame * 1001 / 30001, range(0, 479));

        self::assertNull(HlsSegmentLayout::fromMp4(new Mp4Keyframes($times, $times, 0.0, 1001, 30001), 16.0));
    }

    /** The muxer counts its cuts from the first packet, which is sound at 0 when the video starts later. */
    public function testEvenKeyframesThatDoNotStartAtZeroAreNotCutInGroups(): void
    {
        $dense = [0.1, 0.2, 0.3, 0.4];
        $close = [0.1, 0.8, 1.5, 2.2];

        self::assertNull(HlsSegmentLayout::fromMp4(new Mp4Keyframes($dense, $dense, 0.0, 100, 1000), 16.0));
        self::assertSame([0.0, 0.8, 1.5, 2.2], HlsSegmentLayout::fromMp4(new Mp4Keyframes($close, $close, 0.0, 700, 1000), 16.0)?->starts);
    }

    /** @return iterable<string, array{list<float>, bool}> */
    public static function unevenKeyframes(): iterable
    {
        yield 'half a second apart on average' => [[0.0, 0.2, 1.0], true];
        yield 'closer than that' => [[0.0, 0.2, 0.9], false];
        yield 'a single one' => [[0.0], true];
    }

    /** @param non-empty-list<float> $times */
    #[DataProvider('unevenKeyframes')]
    public function testUnevenKeyframesHaveALayoutUnlessTheyAreDense(array $times, bool $hasLayout): void
    {
        $layout = HlsSegmentLayout::fromMp4(new Mp4Keyframes($times, $times, 0.0, null, 24000), 60.0);

        self::assertSame($hasLayout ? $times : null, $layout?->starts);
    }

    public function testAnMp4WithoutALengthHasNoLayout(): void
    {
        self::assertNull(HlsSegmentLayout::fromMp4(new Mp4Keyframes([0.0, 4.0], [0.0, 4.0], 0.0, null, 24000), 0.0));
    }

    /** A slow video can have a second keyframe decoded before 0, and its run needs the first filter too. */
    public function testEveryStartDecodedBeforeZeroSaysSo(): void
    {
        $layout = HlsSegmentLayout::fromMp4(new Mp4Keyframes([0.0, 1.0, 3.0], [0.1, 1.1, 3.1], 1.0, null, 24000), 60.0);

        self::assertSame([true, true, false], array_map(static fn(int $index): ?bool => $layout?->mp4Run($index)?->startsEarly, [0, 1, 2]));
    }

    public function testParseReadsWhatSerializeWroteForAnMp4(): void
    {
        $layout = HlsSegmentLayout::fromMp4(new Mp4Keyframes([-1.5, 2.5, 22.0], [-1.4, 2.6, 22.1], 2.5, null, 24000), 60.0);
        self::assertNotNull($layout);

        self::assertEquals($layout, HlsSegmentLayout::parse($layout->serialize()));
        self::assertNull(HlsSegmentLayout::fromKeyframes([0.0, 2.5], 60.0)?->mp4Run(1));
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
        self::assertNull(HlsSegmentLayout::parse("30.0\nmp4 0.01 0.0 0.0\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\nmp4 0.01 0.0\n0.0 0.1\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\nmp4 x 0.0 0.0\n0.0 0.1\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\nmp4 0.01 0.0 0.0\n0.0\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\nmp4 0.01 0.0 0.0\n0.0 x\n"));
        self::assertNull(HlsSegmentLayout::parse("30.0\n0.0 0.1\n"));
    }
}
