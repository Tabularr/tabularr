<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * The video keyframes of a Matroska file in decode order, packed as 64-bit integers.
 *
 * Each keyframe keeps the five fields of a {@see MatroskaKeyframeFrame}, so an all-intra
 * file costs 40 bytes a frame rather than an object each.
 */
final class MatroskaKeyframeList implements \Countable
{
    private const int FIELDS = 5;

    private const int BYTES_PER_KEYFRAME = self::FIELDS * 8;

    private string $packed = '';

    /** @var int<0, max> */
    private int $count = 0;

    /** @param list<MatroskaKeyframeFrame> $frames */
    public static function of(array $frames): self
    {
        $list = new self();
        foreach ($frames as $frame) {
            $list->add($frame);
        }

        return $list;
    }

    public function add(MatroskaKeyframeFrame $frame): void
    {
        $this->packed .= pack('q5', $frame->ticks, $frame->bytes, $frame->nextFrameBytes, $frame->leadingFrames, $frame->earliestTicks);
        $this->count++;
    }

    #[\Override]
    public function count(): int
    {
        return $this->count;
    }

    /** The keyframe at a position, counted from 0. */
    public function at(int $position): MatroskaKeyframeFrame
    {
        /** @var array{1: int, 2: int, 3: int, 4: int, 5: int} $fields */
        $fields = unpack('q5', $this->packed, $position * self::BYTES_PER_KEYFRAME);

        return new MatroskaKeyframeFrame($fields[1], $fields[2], $fields[3], $fields[4], $fields[5]);
    }

    /** The tick of the keyframe at a position, which reads one field rather than five. */
    public function ticks(int $position): int
    {
        /** @var array{1: int} $value */
        $value = unpack('q', $this->packed, $position * self::BYTES_PER_KEYFRAME);

        return $value[1];
    }
}
