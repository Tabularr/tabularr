<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\MatroskaKeyframeFrame;
use App\Streaming\MatroskaKeyframeList;
use PHPUnit\Framework\TestCase;

/**
 * MatroskaKeyframeList keeps each keyframe's five fields in the order they were added.
 */
final class MatroskaKeyframeListTest extends TestCase
{
    public function testEachKeyframeReadsBackWithAllItsFields(): void
    {
        $frames = [new MatroskaKeyframeFrame(1100, 500, 80, 2, 1020), new MatroskaKeyframeFrame(-40, PHP_INT_MAX, 0, 0, -40)];
        $list = MatroskaKeyframeList::of($frames);

        self::assertCount(2, $list);
        self::assertEquals($frames[0], $list->at(0));
        self::assertEquals($frames[1], $list->at(1));
        self::assertSame(-40, $list->ticks(1));
    }

    public function testAddAppendsAtTheEnd(): void
    {
        $list = new MatroskaKeyframeList();
        $list->add(new MatroskaKeyframeFrame(0, 1, 2, 3, 0));
        $list->add(new MatroskaKeyframeFrame(10, 11, 12, 13, 9));

        self::assertCount(2, $list);
        self::assertSame(10, $list->ticks(1));
        self::assertSame(13, $list->at(1)->leadingFrames);
    }

    public function testAnEmptyListCountsNone(): void
    {
        self::assertCount(0, MatroskaKeyframeList::of([]));
    }
}
