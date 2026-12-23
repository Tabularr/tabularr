<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\ExactCutPlan;
use App\MediaProcessing\Splitting\ExactCutPoint;
use PHPUnit\Framework\TestCase;

/** The room an exact cut needs beside its output, read from where its cuts stand in the file. */
final class ExactCutPlanTest extends TestCase
{
    /** @param list<int>|null $places */
    private static function plan(?array $places): ExactCutPlan
    {
        $points = [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6), new ExactCutPoint(120.2, 122.4, 55, 120.2, 0, 117.6)];

        return new ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, $points, places: $places);
    }

    public function testTheLargestPartIsReadFromTheBytesBetweenTheCuts(): void
    {
        self::assertSame(500, self::plan([300, 800])->largestPartBytes(1000));
        self::assertSame(700, self::plan([700, 800])->largestPartBytes(1000));
        self::assertSame(600, self::plan([300, 400])->largestPartBytes(1000));
    }

    /** Where the places do not tell, the largest part may be the whole file. */
    public function testTheLargestPartIsTheWholeFileWhereThePlacesDoNotTell(): void
    {
        self::assertSame(1000, self::plan(null)->largestPartBytes(1000));
        self::assertSame(1000, self::plan([800, 300])->largestPartBytes(1000));
        self::assertSame(1000, self::plan([300, 1300])->largestPartBytes(1000));
    }

    /**
     * A part between two keyframes is re-encoded whole, and its seconds count at the cut that starts it: the
     * three cuts at 60.2, 61.2, and 120.2 seconds re-encode the second between the first two, the 1.2 seconds
     * to the keyframe at 62.4, and the 2.2 seconds after the last with the frame before it.
     */
    public function testAPartBetweenTwoKeyframesCountsWhole(): void
    {
        $plan = new ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6),
            new ExactCutPoint(61.2, 62.4, 30, 61.16, 1, 57.6),
            new ExactCutPoint(120.2, 122.4, 55, 120.16, 1, 117.6),
        ]);

        self::assertSame([false, true, false, false], [$plan->isReencodedWhole(null, 0), $plan->isReencodedWhole(0, 1), $plan->isReencodedWhole(1, 2), $plan->isReencodedWhole(2, null)]);
        self::assertSame([0, 25, 30, 55], [$plan->headFrames(null, 0), $plan->headFrames(0, 1), $plan->headFrames(1, 2), $plan->headFrames(2, null)]);
        self::assertSame([1.0, 1.2, 2.24], $plan->reencodedSeconds());
        self::assertSame([0.0, 0.0], [$plan->openingSeconds(), $plan->openingSeconds(0)]);
        // The stretch from the first cut to the third holds a keyframe, as a trim that keeps both parts has it.
        self::assertEqualsWithDelta(2.2, $plan->headSeconds(0, 2), 0.0001);
        self::assertEqualsWithDelta(0.04, $plan->tailSeconds(0, 2), 0.0001);
        self::assertEqualsWithDelta(0.0, $plan->tailSeconds(0, 1), 0.0001);
    }

    /** After the file's last keyframe a part that ends before the file does is whole too, as the first part is whose first keyframe comes after its cut. */
    public function testAPartWithNoKeyframeAtEitherEndOfTheFileCountsWhole(): void
    {
        $after = [new ExactCutPoint(112.0, 120.04, 201, 112.0, 0, 110.0, true), new ExactCutPoint(113.0, 120.03, 176, 112.96, 1, 110.0, true)];
        $plan = new ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, $after, opening: new ExactCutPoint(0.0, 113.5, 200, 0.0, 0, -1.0));

        self::assertSame([25, 176], [$plan->headFrames(0, 1), $plan->headFrames(1, null)]);
        self::assertTrue($plan->isReencodedWhole(1, null));
        self::assertTrue($plan->isReencodedWhole(null, 0));
        self::assertSame(112.0, $plan->openingSeconds(0));
        self::assertNull($plan->headFrames(null, 0), 'the two cuts do not name the same next keyframe, so the frames are not known');
    }
}
