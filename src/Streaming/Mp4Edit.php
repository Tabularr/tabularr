<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * The one part of a track that an MP4's edit list plays, in ticks of the track's time scale.
 *
 * The delay is how long the player waits before the part, the start is the place in the track where
 * the part begins, and the length is how much of the track it plays.
 */
final readonly class Mp4Edit
{
    /** The largest time an edit list may hold, which leaves room to add a few of them up. */
    public const int MAX_TICKS = 1 << 52;

    public function __construct(
        public int $delay,
        public int $start,
        public int $length,
    ) {}

    public function holds(int $time): bool
    {
        return $time >= $this->start && $time < $this->end();
    }

    public function end(): int
    {
        return $this->start + $this->length;
    }
}
