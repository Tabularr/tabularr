<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\MatroskaKeyframeFrame;
use App\Streaming\MatroskaKeyframeList;
use App\Streaming\MatroskaVideoIndex;
use App\Streaming\PlexWebSegmentDrops;
use App\Streaming\PlexWebSkip;
use PHPUnit\Framework\TestCase;

/**
 * PlexWebSegmentDrops against the first two minutes of an HEVC episode and edge cases.
 *
 * The episode rows are its keyframes as tick, keyframe bytes, next frame bytes and leading
 * frames. A fifth column names the first shown frame's tick, which otherwise sits one frame
 * per leading frame before the keyframe. Chrome 152 dropped the segments at 21.98, 69.61 and
 * 79.62 seconds and kept the rest when Plex streamed it on 2026-11-04. Its track names its
 * color, so Plex wrote a colr box.
 */
final class PlexWebSegmentDropsTest extends TestCase
{
    private const array EPISODE = [
        [0, 3955, 121, 0], [2169, 24858, 79118, 0], [12179, 269006, 11405, 5], [22189, 246264, 33278, 5],
        [32199, 229807, 18404, 5], [42209, 290863, 21177, 5], [52219, 324678, 24734, 5], [59810, 193746, 151784, 0],
        [69820, 253317, 31547, 5], [79830, 117677, 28772, 5], [89840, 58851, 13936, 5], [99850, 183256, 140159, 0],
        [109860, 174038, 37971, 5], [117576, 155106, 67351, 0], [125751, 191790, 159399, 0],
    ];

    private const int CODEC_PRIVATE_BYTES = 2491;

    /** 1001/24000 of a second, which is not a whole number of milliseconds. */
    private const int FILM_FRAME_NS = 41708333;

    /** 1001/30000 of a second, which Matroska truncates to whole nanoseconds. */
    private const int NTSC_FRAME_NS = 33366666;

    /**
     * Three keyframes of a 29.97 fps episode whose middle segment Chrome 152 kept.
     *
     * The frame after the keyframe at 1034.567 s crosses the 131072 boundary, but the first
     * frame shown sits 34 ms after the frame before it, and Plex allows a frame 33 ms.
     */
    private const array NTSC_EPISODE = [[1026225, 47920, 10249, 6, 1026025], [1034567, 124423, 2704, 6, 1034367], [1042909, 104397, 6514, 6, 1042708]];

    /**
     * Four keyframes of a 23.976 fps episode, whose segment at 45.17 s Chrome 152 kept.
     *
     * Its first frame sits 42 ms after the frame shown before it, a millisecond more than Plex
     * allows a frame, so the keyframe lands a millisecond early. The segment at 55.597 s is 41 ms
     * after its frame before and dropped.
     */
    private const array FILM_EPISODE = [
        [34993, 288613, 5086, 6, 34743], [45420, 237606, 39998, 6, 45170],
        [55847, 273203, 116293, 6, 55597], [66275, 198328, 75177, 6, 66024],
    ];

    /** The first byte of the frame after the keyframe at 22.189 s, as Plex lays it out. */
    private const int EPISODE_SECOND_FRAME_START = 252611;

    public function testTheEpisodeSkipsTheThreeSegmentsTheBrowserDropped(): void
    {
        $skips = $this->skips(self::EPISODE);

        self::assertSame([[21.98, 31.99], [69.61, 79.62], [79.62, 89.63]], $this->rounded($skips));
    }

    public function testASkipLastsFromItsDisplayStartToTheNextSegments(): void
    {
        $skips = $this->skips(self::EPISODE);

        self::assertEqualsWithDelta(10.01, $skips[0]->seconds(), 0.001);
    }

    /**
     * A keyframe at 22.2 s sits off the frame grid, which the time rule lets through, and its
     * next frame crosses a boundary. Only its missing leading frames keep the segment.
     */
    public function testAKeyframeWithoutLeadingFramesNeverSkips(): void
    {
        $rows = [[12179, 1000, 100, 0], [22200, 246264, 100000, 0], [32199, 229807, 18404, 5]];
        $withLeadingFrames = $rows;
        $withLeadingFrames[1][3] = 5;
        $withLeadingFrames[1][4] = 22200;

        self::assertSame([], $this->skips($rows));
        self::assertSame([[22.2, 31.99]], $this->rounded($this->skips($withLeadingFrames)));
    }

    public function testASecondFrameThatEndsOnTheBoundaryIsKept(): void
    {
        // 262144 is the second 128 KiB boundary, so a frame ending one byte before it is kept.
        $rows = $this->onlyTheSegmentAt22(262144 - self::EPISODE_SECOND_FRAME_START);

        self::assertSame([], $this->skips($rows));
    }

    public function testASecondFrameThatReachesTheBoundaryByteSkips(): void
    {
        $rows = $this->onlyTheSegmentAt22(262144 - self::EPISODE_SECOND_FRAME_START + 1);

        self::assertSame([[21.98, 31.99]], $this->rounded($this->skips($rows)));
    }

    public function testASecondFrameThatStartsOnTheBoundaryByteSkips(): void
    {
        $rows = $this->onlyTheSegmentAt22(100);
        $rows[1][1] += 262144 - self::EPISODE_SECOND_FRAME_START;

        self::assertSame([[21.98, 31.99]], $this->rounded($this->skips($rows)));
    }

    public function testASecondFrameThatStartsAfterTheBoundaryIsKept(): void
    {
        $rows = $this->onlyTheSegmentAt22(100);
        $rows[1][1] += 262144 - self::EPISODE_SECOND_FRAME_START + 1;

        self::assertSame([], $this->skips($rows));
    }

    public function testFramesOfEvenLengthLeaveTheDurationOutOfEachSampleEntry(): void
    {
        // A 25 fps frame is 40 ticks, so the segment's 250 entries are 8 bytes each and its
        // second frame starts 50 bytes before the 262144 boundary. Entries of 12 bytes
        // would move it past the boundary.
        $rows = [[12000, 1000, 100, 0], [22000, 256627, 100, 5], [32000, 1000, 100, 5]];
        $index = $this->index(40000000);

        self::assertSame([[21.8, 31.8]], $this->rounded((new PlexWebSegmentDrops())->skips($index, $this->frames($rows, 40000000))));
    }

    public function testAFileWithoutAColorDescriptionHasNoColrBox(): void
    {
        $rows = $this->onlyTheSegmentAt22(262144 - self::EPISODE_SECOND_FRAME_START + 1);
        $index = $this->index(self::FILM_FRAME_NS, colorDescribed: false);

        self::assertSame([], (new PlexWebSegmentDrops())->skips($index, $this->frames($rows)));
    }

    public function testASegmentHoldingASecondKeyframeGivesEveryEntryItsFlags(): void
    {
        // The keyframe at 8 s falls before the 10 s cut, so the segment from 5 s holds it.
        // Its 240 entries carry 16 bytes each, which puts the second frame 50 bytes before
        // the 131072 boundary. Entries without flags would end the frame before it.
        $rows = [[0, 1000, 100, 0], [5000, 123719, 100, 5], [8000, 1000, 100, 0], [15000, 1000, 100, 5], [25000, 1000, 100, 5]];

        self::assertSame([[4.79, 14.79]], $this->rounded($this->skips($rows)));
    }

    public function testAFirstFrameTheFileRoundsUpKeepsItsSegment(): void
    {
        self::assertSame([], $this->ntscSkips(self::NTSC_EPISODE));
    }

    public function testAFirstFrameOneFrameLaterSharesTheKeyframeTimeAndSkips(): void
    {
        // One frame later the first frame sits 33 ms after the frame before it.
        $rows = [[1026258, 47920, 10249, 6, 1026058], [1034600, 124423, 2704, 6, 1034400], [1042943, 104397, 6514, 6, 1042742]];

        self::assertSame([[1034.4, 1042.74]], $this->rounded($this->ntscSkips($rows)));
    }

    public function testAFirstFrameAMillisecondLateKeepsItsSegmentAndTheNextSkips(): void
    {
        $index = new MatroskaVideoIndex(1000000, 1, 'V_MPEGH/ISO/HEVC', 2487, self::FILM_FRAME_NS, false);

        self::assertSame([[55.6, 66.02]], $this->rounded((new PlexWebSegmentDrops())->skips($index, $this->frames(self::FILM_EPISODE))));
    }

    public function testAFirstFrameOffTheFrameGridCountsAsSharingTheKeyframeTime(): void
    {
        $rows = self::NTSC_EPISODE;
        $rows[1][4] += 5;

        self::assertSame([[1034.37, 1042.71]], $this->rounded($this->ntscSkips($rows)));
    }

    public function testKeyframesInsideTheFirstSegmentAreNotSegmentStarts(): void
    {
        $rows = [[0, 3955, 121, 0], [2169, 246264, 33278, 5], [12179, 269006, 11405, 5], [22189, 1000, 100, 5]];

        self::assertSame([], $this->skips($rows));
    }

    public function testTheLastKeyframeIsNotJudgedBecauseItsSegmentHasNoEnd(): void
    {
        self::assertSame([], $this->skips([[0, 3955, 121, 0], [22189, 246264, 33278, 5]]));
    }

    public function testAnIndexWithoutAFrameRatePredictsNothing(): void
    {
        $index = $this->index(null);

        self::assertSame([], (new PlexWebSegmentDrops())->skips($index, $this->frames(self::EPISODE)));
    }

    /**
     * Each layout branch, pinned to the byte by the smallest next frame that skips.
     *
     * The episode rows sit far from any boundary, so they pin no byte count. One row per
     * branch does: the colr box, the 8 or 12 byte trun entry, and the per-sample flags a
     * segment with a second keyframe gives every entry.
     *
     * @return iterable<string, array{int, bool, list<list<int>>, int, int}>
     */
    public static function byteLayouts(): iterable
    {
        $film = [[12179, 1000, 100, 0], [22189, 246264, 0, 5], [32199, 229807, 18404, 5]];
        yield 'film frames with a colr box' => [self::FILM_FRAME_NS, true, $film, 1, 9534];
        yield 'film frames without a colr box' => [self::FILM_FRAME_NS, false, $film, 1, 9553];
        yield 'frames of even length' => [40000000, true, [[12000, 1000, 100, 0], [22000, 256627, 0, 5], [32000, 1000, 100, 5]], 1, 51];
        yield 'a segment holding a second keyframe' => [
            self::FILM_FRAME_NS,
            true,
            [[0, 1000, 100, 0], [5000, 123719, 0, 5], [8000, 1000, 100, 0], [15000, 1000, 100, 5], [25000, 1000, 100, 5]],
            1,
            51,
        ];
    }

    /** @param list<list<int>> $rows */
    #[\PHPUnit\Framework\Attributes\DataProvider('byteLayouts')]
    public function testEachByteLayoutPutsTheChunkBoundaryAtItsExactByte(int $frameNs, bool $colorDescribed, array $rows, int $judged, int $smallestSkippingFrame): void
    {
        $index = $this->index($frameNs, $colorDescribed);
        $rows[$judged][2] = $smallestSkippingFrame - 1;
        self::assertSame([], (new PlexWebSegmentDrops())->skips($index, $this->frames($rows, $frameNs)));

        $rows[$judged][2] = $smallestSkippingFrame;
        self::assertCount(1, (new PlexWebSegmentDrops())->skips($index, $this->frames($rows, $frameNs)));
    }

    public function testALargerCodecPrivateMovesEveryByteAfterIt(): void
    {
        $rows = $this->onlyTheSegmentAt22(262144 - self::EPISODE_SECOND_FRAME_START);
        $index = new MatroskaVideoIndex(1000000, 1, 'V_MPEGH/ISO/HEVC', self::CODEC_PRIVATE_BYTES + 1, self::FILM_FRAME_NS, false, true);

        self::assertSame([[21.98, 31.99]], $this->rounded((new PlexWebSegmentDrops())->skips($index, $this->frames($rows))));
    }

    /**
     * Three keyframes whose middle one starts the only judged segment at 22.189 s.
     *
     * @return array<int, array<int, int>>
     */
    private function onlyTheSegmentAt22(int $secondFrameBytes): array
    {
        return [[12179, 1000, 100, 0], [22189, 246264, $secondFrameBytes, 5], [32199, 229807, 18404, 5]];
    }

    /**
     * The rows as keyframes of a 29.97 fps track without a color description.
     *
     * @param array<int, array<int, int>> $rows
     * @return list<PlexWebSkip>
     */
    private function ntscSkips(array $rows): array
    {
        $index = new MatroskaVideoIndex(1000000, 1, 'V_MPEGH/ISO/HEVC', 2107, self::NTSC_FRAME_NS, false);

        return (new PlexWebSegmentDrops())->skips($index, $this->frames($rows, self::NTSC_FRAME_NS));
    }

    /**
     * @param array<int, array<int, int>> $rows
     * @return list<PlexWebSkip>
     */
    private function skips(array $rows): array
    {
        $index = $this->index(self::FILM_FRAME_NS);

        return (new PlexWebSegmentDrops())->skips($index, $this->frames($rows));
    }

    private function index(?int $frameNs, bool $colorDescribed = true): MatroskaVideoIndex
    {
        return new MatroskaVideoIndex(1000000, 1, 'V_MPEGH/ISO/HEVC', self::CODEC_PRIVATE_BYTES, $frameNs, false, $colorDescribed);
    }

    /** @param array<int, array<int, int>> $rows */
    private function frames(array $rows, int $frameNs = self::FILM_FRAME_NS): MatroskaKeyframeList
    {
        return MatroskaKeyframeList::of(array_values(array_map(static fn(array $row): MatroskaKeyframeFrame => new MatroskaKeyframeFrame(
            $row[0],
            $row[1],
            $row[2],
            $row[3],
            $row[4] ?? $row[0] - (int) round($row[3] * $frameNs / 1e6),
        ), $rows)));
    }

    /**
     * @param list<PlexWebSkip> $skips
     * @return list<list<float>>
     */
    private function rounded(array $skips): array
    {
        return array_map(static fn(PlexWebSkip $skip): array => [round($skip->startSeconds, 2), round($skip->endSeconds, 2)], $skips);
    }
}
