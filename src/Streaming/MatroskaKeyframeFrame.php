<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * One video keyframe and the frame that follows it in decode order.
 *
 * Leading frames come after the keyframe in decode order and show before it, which an
 * open GOP encode produces. The next frame size is 0 when the keyframe is the last frame.
 * The earliest tick is the first shown frame's, which is the keyframe's own without leading frames.
 */
final readonly class MatroskaKeyframeFrame
{
    public function __construct(
        public int $ticks,
        public int $bytes,
        public int $nextFrameBytes,
        public int $leadingFrames,
        public int $earliestTicks,
    ) {}
}
