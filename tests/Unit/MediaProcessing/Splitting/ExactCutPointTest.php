<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\ExactCutPoint;
use PHPUnit\Framework\TestCase;

/**
 * Where an exact cut divides the video, from the packets near the cut in decoding order, at 25
 * frames a second with a keyframe every 4.8 seconds, as the files of the lab measurement are made.
 */
final class ExactCutPointTest extends TestCase
{
    /**
     * Packets of a closed group of pictures with three B-frames between each P-frame, in decoding
     * order: the keyframe, then each P-frame before the B-frames it shows after, frames 0 to `$count`.
     *
     * @return list<array{float, bool}>
     */
    private static function closedGroups(float $start, int $groups, int $frames = 120): array
    {
        $packets = [];
        for ($group = 0; $group < $groups; $group++) {
            $first = $start + $group * $frames * 0.04;
            $packets[] = [round($first, 3), true];
            for ($p = 4; $p < $frames; $p += 4) {
                $packets[] = [round($first + $p * 0.04, 3), false];
                foreach ([$p - 2, $p - 3, $p - 1] as $b) {
                    $packets[] = [round($first + $b * 0.04, 3), false];
                }
            }
            foreach ([$frames - 3, $frames - 2, $frames - 1] as $b) {
                $packets[] = [round($first + $b * 0.04, 3), false];
            }
        }

        return $packets;
    }

    public function testThePartAfterTheCutReencodesTheFramesFromTheCutToTheNextKeyframe(): void
    {
        $point = ExactCutPoint::at(60.2, self::closedGroups(52.8, 4));

        self::assertNotNull($point);
        self::assertSame(60.2, $point->frame);
        self::assertSame(62.4, $point->nextKeyframe);
        // 60.2 to 62.4 is 2.2 seconds, 55 frames.
        self::assertSame(55, $point->headFrames);
        self::assertSame(57.6, $point->keyframeBefore);
    }

    public function testThePartBeforeTheCutReencodesOnlyTheFramesThatNeedAFramePastTheCut(): void
    {
        // Frame 1505 at 60.2 is the first of three B-frames shown before the P-frame at 60.32, which
        // is decoded before them, so frames 1505 to 1507 are part 2's and nothing of part 1 needs it.
        $atBFrame = ExactCutPoint::at(60.2, self::closedGroups(52.8, 4));
        self::assertNotNull($atBFrame);
        self::assertSame(0, $atBFrame->tailFrames);
        // The frame before the cut is the last one shown before it, which is not the last one decoded before it.
        self::assertSame(60.16, $atBFrame->frameBefore);
        self::assertSame(60.2, $atBFrame->tailFrom);

        // A cut at 60.24 leaves the B-frame at 60.2 in part 1, and that frame is decoded after the
        // P-frame at 60.32, so it and the copied frames shown after it are re-encoded.
        $inTheMiddle = ExactCutPoint::at(60.24, self::closedGroups(52.8, 4));
        self::assertNotNull($inTheMiddle);
        self::assertSame(1, $inTheMiddle->tailFrames);
        self::assertSame(60.2, $inTheMiddle->tailFrom);
        self::assertSame(54, $inTheMiddle->headFrames);
        self::assertSame(60.2, array_last($inTheMiddle->lastFrames));
        self::assertCount(25, $inTheMiddle->lastFrames, 'the frames of the last second before the cut');
        self::assertSame(59.24, $inTheMiddle->lastFrames[0]);
        self::assertEqualsWithDelta(2.16, $inTheMiddle->headSeconds(), 0.0001);
        self::assertEqualsWithDelta(0.04, $inTheMiddle->tailSeconds(), 0.0001);
    }

    public function testACutOnAKeyframeReencodesNothingAfterIt(): void
    {
        $point = ExactCutPoint::at(57.6, self::closedGroups(52.8, 4));

        self::assertNotNull($point);
        self::assertSame(57.6, $point->nextKeyframe);
        self::assertSame(0, $point->headFrames);
        self::assertSame(0, $point->tailFrames);
    }

    public function testTheLeadingPicturesOfAnOpenGroupThatShowBeforeTheCutAreReencodedForThePartBefore(): void
    {
        // An open group: the keyframe at 57.6 is decoded before two leading pictures shown at 57.52
        // and 57.56, which belong before it. A cut at 57.6 leaves them to part 1, which re-encodes them.
        $packets = [[52.8, true], [53.0, false], [57.48, false], [57.6, true], [57.52, false], [57.56, false], [57.8, false], [57.64, false]];
        $point = ExactCutPoint::at(57.6, $packets);

        self::assertNotNull($point);
        self::assertSame(57.52, $point->tailFrom);
        self::assertSame(2, $point->tailFrames);
        self::assertSame(0, $point->headFrames);
        // The pictures re-encoded are decoded from the group before.
        self::assertSame(52.8, $point->keyframeBefore);
    }

    /** A cut after the last keyframe of a file that ends within reach re-encodes the part after it to the end. */
    public function testACutAfterTheLastKeyframeOfAFileReencodesThePartAfterItToTheEnd(): void
    {
        // Two groups from 110.4, the last keyframe at 115.2, and the last frame at 119.96.
        $packets = self::closedGroups(110.4, 2, 120);

        self::assertNull(ExactCutPoint::at(115.4, $packets));
        $point = ExactCutPoint::at(115.4, $packets, true);
        self::assertNotNull($point);
        self::assertTrue($point->toTheEnd);
        self::assertSame(115.4, $point->frame);
        // Frames 115.4 to 119.96 are 115, and the file ends one frame after the last.
        self::assertSame(115, $point->headFrames);
        self::assertSame(120.0, $point->nextKeyframe);
    }

    public function testWhyACutIsNotExactNamesTheSideWithNoKeyframe(): void
    {
        self::assertSame('because no keyframe lies within 15 seconds after the cut at 1:55.4', ExactCutPoint::why(115.4, [[110.4, true], [115.2, true]], 15, '1:55.4'));
        self::assertSame('because no keyframe lies within 15 seconds before the cut at 0:10.0', ExactCutPoint::why(10.0, [[12.0, true]], 15, '0:10.0'));
    }

    public function testACutWithNoKeyframeAfterItOrNoneBeforeItInReachIsNotExact(): void
    {
        self::assertNull(ExactCutPoint::at(60.2, [[57.6, true], [57.64, false], [60.24, false]]));
        self::assertNull(ExactCutPoint::at(60.2, [[60.0, false], [60.24, false], [62.4, true]]));
        self::assertNull(ExactCutPoint::at(70.0, [[57.6, true], [60.0, false]]));
    }

    /**
     * The byte a part starts at is the first of its frames in the file. In a file of several tracks it
     * tells how large the part is only where another track's bytes stand between the video's packets.
     */
    public function testTheByteAPartStartsAtIsReadWhereItsTracksStandBetweenEachOther(): void
    {
        $packets = [[57.6, true], [60.24, false], [60.2, false], [62.4, true]];

        self::assertSame(2000, ExactCutPoint::placeOf(60.2, $packets, [[1000, 500], [2000, 100], [2100, 50], [2400, 700]], 2));
        // Each packet follows the one before it, so the other track stands somewhere else.
        $whole = [[1000, 1000], [2000, 100], [2100, 50], [2150, 700]];
        self::assertNull(ExactCutPoint::placeOf(60.2, $packets, $whole, 2));
        self::assertSame(2000, ExactCutPoint::placeOf(60.2, $packets, $whole, 1));
        self::assertNull(ExactCutPoint::placeOf(60.2, $packets, [[1000, 500], null, [2100, 50], [2400, 700]], 2));
    }

    /** Packets that stop more than a second short of the 15 seconds after the cut are the end of the file, so the part after it is re-encoded to there. */
    public function testAReadThatStopsShortOfItsEndIsTheEndOfTheFile(): void
    {
        $upTo = static fn(float $end): array => array_values(array_filter(self::closedGroups(100.0, 1, 500), static fn(array $packet): bool => $packet[0] < $end));

        self::assertTrue(ExactCutPoint::inRead(100.4, $upTo(113.0), 15.0)?->toTheEnd);
        self::assertNull(ExactCutPoint::inRead(100.4, $upTo(115.4), 15.0));
    }
}
