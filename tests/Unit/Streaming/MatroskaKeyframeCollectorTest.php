<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\MatroskaKeyframeCollector;
use App\Streaming\MatroskaKeyframeFrame;
use PHPUnit\Framework\TestCase;

/**
 * MatroskaKeyframeCollector turns frames in decode order into keyframes.
 */
final class MatroskaKeyframeCollectorTest extends TestCase
{
    public function testFramesThatShowBeforeTheKeyframeAreItsLeadingFrames(): void
    {
        $collector = new MatroskaKeyframeCollector();
        $collector->add(100, 500, true);
        $collector->add(20, 80, false);
        $collector->add(60, 60, false);
        $collector->add(140, 70, false);

        self::assertEquals([new MatroskaKeyframeFrame(100, 500, 80, 2, 20)], self::frames($collector));
    }

    /** A frame at the keyframe's own time counts as leading, as the cue-based reader counted it. */
    public function testAFrameAtTheKeyframesTimeCountsAsLeading(): void
    {
        $collector = new MatroskaKeyframeCollector();
        $collector->add(100, 500, true);
        $collector->add(100, 80, false);
        $collector->add(140, 70, false);

        self::assertEquals([new MatroskaKeyframeFrame(100, 500, 80, 1, 100)], self::frames($collector));
    }

    public function testFramesBeforeTheFirstKeyframeAreIgnored(): void
    {
        $collector = new MatroskaKeyframeCollector();
        $collector->add(0, 90, false);
        $collector->add(40, 300, true);

        self::assertEquals([new MatroskaKeyframeFrame(40, 300, 0, 0, 40)], self::frames($collector));
    }

    /**
     * A second keyframe that shows before the first counts as one of its leading frames, and
     * both leave in decode order once each has closed.
     */
    public function testOverlappingKeyframesLeaveInDecodeOrder(): void
    {
        $collector = new MatroskaKeyframeCollector();
        $collector->add(200, 500, true);
        $collector->add(100, 400, true);
        $collector->add(150, 60, false);
        $collector->add(300, 70, false);

        self::assertEquals([
            new MatroskaKeyframeFrame(200, 500, 400, 2, 100),
            new MatroskaKeyframeFrame(100, 400, 60, 0, 100),
        ], self::frames($collector));
    }

    public function testAKeyframeStillOpenAtTheEndKeepsWhatItCounted(): void
    {
        $collector = new MatroskaKeyframeCollector();
        $collector->add(100, 500, true);
        $collector->add(60, 80, false);

        self::assertEquals([new MatroskaKeyframeFrame(100, 500, 80, 1, 60)], self::frames($collector));
    }

    /** @return list<MatroskaKeyframeFrame> */
    private static function frames(MatroskaKeyframeCollector $collector): array
    {
        $list = $collector->finish();
        $frames = [];
        for ($i = 0; $i < count($list); $i++) {
            $frames[] = $list->at($i);
        }

        return $frames;
    }
}
