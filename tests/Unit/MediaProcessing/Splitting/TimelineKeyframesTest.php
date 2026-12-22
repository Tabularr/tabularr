<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\ExactCutPoint;
use App\MediaProcessing\Splitting\TimelineKeyframes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the timeline dialog draws near a cut, from the video packets there in decoding order. */
final class TimelineKeyframesTest extends TestCase
{
    public function testTheKeyframesAreThoseShownWithinReachInOrder(): void
    {
        $packets = [[-0.2, true], [4.0, true], [4.2, false], [12.0, true], [8.0, true], [8.0, true], [20.0, true]];

        self::assertSame([4.0, 8.0, 12.0], TimelineKeyframes::times($packets, -5.0, 15.0));
    }

    /**
     * The dialog draws what the cut re-encodes, so at every frame the answer is the cut's own, as
     * {@see ExactCutPoint::at()} works it out for the run.
     *
     * @param list<array{float, bool}> $packets
     */
    #[DataProvider('streams')]
    public function testEveryFrameAnswersAsTheExactCutThereDoes(array $packets, int $withFramesBefore): void
    {
        $answers = TimelineKeyframes::reencodedFrom($packets, 5.0, 14.9);

        $before = 0;
        foreach ($answers as [$frame, $first]) {
            $point = ExactCutPoint::at($frame, $packets, true);
            self::assertNotNull($point);
            self::assertSame($point->frame, $frame);
            self::assertSame($point->tailFrom, $first, 'a cut at ' . $frame);
            $before += $first < $frame ? 1 : 0;
        }
        // Frames 125 to 372, each once.
        self::assertCount(248, $answers);
        self::assertSame($withFramesBefore, $before);
    }

    /** @return iterable<string, array{list<array{float, bool}>, int}> */
    public static function streams(): iterable
    {
        yield 'closed groups with three B-frames between two P-frames' => [self::packetsOf(false), 171];
        yield 'open groups, whose keyframe is decoded before pictures shown before it' => [self::packetsOf(true), 186];
        yield 'no B-frames' => [array_map(static fn(int $frame): array => [round($frame * 0.04, 3), $frame % 50 === 0], range(0, 499)), 0];
    }

    /**
     * Ten groups of two seconds at 25 frames a second: a P-frame before the three B-frames it shows
     * after, the middle one first. In an open group the keyframe is decoded before the last three
     * pictures of the group before it.
     *
     * @return list<array{float, bool}>
     */
    private static function packetsOf(bool $open): array
    {
        $packets = [];
        $at = static fn(int $frame, bool $key = false): array => [round($frame * 0.04, 3), $key];
        for ($group = 0; $group < 10; $group++) {
            $first = $group * 48;
            $packets[] = $at($first, true);
            if ($open && $group > 0) {
                array_push($packets, $at($first - 2), $at($first - 3), $at($first - 1));
            }
            for ($p = 4; $p < 48; $p += 4) {
                array_push($packets, $at($first + $p), $at($first + $p - 2), $at($first + $p - 3), $at($first + $p - 1));
            }
            if (!$open) {
                array_push($packets, $at($first + 45), $at($first + 46), $at($first + 47));
            }
        }

        return $packets;
    }
}
