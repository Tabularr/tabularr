<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\SubtitleCoverage;
use PHPUnit\Framework\TestCase;

/** Covers {@see SubtitleCoverage}: the density segments of the coverage bar and its axis. */
final class SubtitleCoverageTest extends TestCase
{
    public function testAFullyCoveredStretchIsOneSegmentAtTheTopLevel(): void
    {
        // 160 buckets over 160 s: each bucket is one second.
        $coverage = SubtitleCoverage::of($this->cues([[10_000, 20_000]]), 160.0);

        self::assertSame(160_000, $coverage->axisMs);
        self::assertSame([['left' => 6.25, 'width' => 6.25, 'level' => 4]], $coverage->segments);
        self::assertNull($coverage->runtimeAt);
    }

    public function testDensityFallsWithTheShareOfEachBucketACueCovers(): void
    {
        // Bucket 0 covered 300 ms, bucket 1 covered 600 ms, bucket 2 covered 10 ms.
        $coverage = SubtitleCoverage::of($this->cues([[0, 300], [1_000, 1_600], [2_000, 2_010]]), 160.0);

        self::assertSame([
            ['left' => 0.0, 'width' => 0.625, 'level' => 2],
            ['left' => 0.625, 'width' => 0.625, 'level' => 3],
        ], $coverage->segments);
    }

    public function testCuesThatOverlapNeverCountABucketTwice(): void
    {
        $coverage = SubtitleCoverage::of($this->cues([[0, 1_000], [0, 1_000], [200, 700]]), 160.0);

        self::assertSame([['left' => 0.0, 'width' => 0.625, 'level' => 4]], $coverage->segments);
    }

    public function testPartialOverlapsCountOnlyTheirUnion(): void
    {
        foreach ([
            [[0, 300], [0, 300]],
            [[0, 300], [100, 200]],
            [[100, 300], [0, 200]],
            [[200, 300], [100, 250], [0, 150]],
            [[-100, 200], [100, 300]],
        ] as $spans) {
            self::assertSame(
                [['left' => 0.0, 'width' => 0.625, 'level' => 2]],
                SubtitleCoverage::of($this->cues($spans), 160.0)->segments,
            );
        }
    }

    public function testOverlapsAcrossBucketsKeepGapsAndTheSourceOrder(): void
    {
        $cues = $this->cues([[1100, 1300], [800, 1200], [1000, 1100], [500, 600], [900, 800], [2000, 2000]]);
        $sourceOrder = $cues->cues;
        $coverage = SubtitleCoverage::of($cues, 160.0);

        self::assertSame([
            ['left' => 0.0, 'width' => 1.25, 'level' => 2],
        ], $coverage->segments);
        self::assertSame($sourceOrder, $cues->cues);
    }

    public function testCuesPastTheRuntimeStretchTheAxisAndMarkWhereTheVideoEnds(): void
    {
        $coverage = SubtitleCoverage::of($this->cues([[0, 1_000], [199_000, 200_000]]), 160.0);

        self::assertSame(200_000, $coverage->axisMs);
        self::assertSame(80.0, $coverage->runtimeAt);
        self::assertSame(99.375, $coverage->segments[count($coverage->segments) - 1]['left']);
    }

    public function testAnUnknownRuntimeUsesTheLastCue(): void
    {
        $coverage = SubtitleCoverage::of($this->cues([[0, 16_000]]), null);

        self::assertSame(16_000, $coverage->axisMs);
        self::assertSame([['left' => 0.0, 'width' => 100.0, 'level' => 4]], $coverage->segments);
        self::assertNull($coverage->runtimeAt);
    }

    public function testNoCuesAndNoRuntimeDrawNothing(): void
    {
        $coverage = SubtitleCoverage::of(new CueList([]), null);

        self::assertSame(0, $coverage->axisMs);
        self::assertSame([], $coverage->segments);
    }

    /** @param list<array{0: int, 1: int}> $spans */
    private function cues(array $spans): CueList
    {
        return new CueList(array_map(
            static fn(array $span, int $index): Cue => new Cue($index + 1, $span[0], $span[1], 'x', 'x', false, false, false),
            $spans,
            array_keys($spans),
        ));
    }

    public function testDensityIncludesTheThresholdAndClampsNegativeCueStarts(): void
    {
        self::assertSame([['left' => 0.0, 'width' => 0.625, 'level' => 1]], SubtitleCoverage::of($this->cues([[0, 20]]), 160.0)->segments);
        self::assertSame([['left' => 0.0, 'width' => 0.625, 'level' => 1]], SubtitleCoverage::of($this->cues([[-100, 20]]), 160.0)->segments);
        self::assertSame([['left' => 0.0, 'width' => 0.625, 'level' => 1]], SubtitleCoverage::of($this->cues([[600, 620]]), 160.0)->segments);
        self::assertSame([['left' => 99.375, 'width' => 0.625, 'level' => 1]], SubtitleCoverage::of($this->cues([[159_900, 159_950]]), 160.0)->segments);
        self::assertSame([], SubtitleCoverage::of(new CueList([]), 1.6)->segments);
    }

    public function testRuntimeRoundingAndTheEndMarkerHaveExplicitBoundaries(): void
    {
        self::assertNull(SubtitleCoverage::of($this->cues([[0, 1000]]), 1.0)->runtimeAt);
        self::assertNull(SubtitleCoverage::of($this->cues([[0, 1000]]), 0.0)->runtimeAt);
        self::assertNull(SubtitleCoverage::of($this->cues([[0, 1000]]), -1.0)->runtimeAt);
        self::assertSame(1001, SubtitleCoverage::of(new CueList([]), 1.0006)->axisMs);
        self::assertSame(1000, SubtitleCoverage::of(new CueList([]), 1.0004)->axisMs);
        self::assertSame(33.33, SubtitleCoverage::of($this->cues([[0, 3000]]), 1.0)->runtimeAt);
    }
}
