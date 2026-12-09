<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * One part of a {@see SubtitleSyncChange}: the lines from `firstLine` to `lastLine`, whose
 * times are multiplied by `factor` and then moved by `offsetMs`.
 *
 * Lines are numbered from 1 in the order the file holds them, as {@see SubtitleRetimer} counts
 * them: each timing line of SRT or WebVTT, and each Dialogue or Comment event of ASS or SSA. A
 * null `lastLine` runs to the last line of the file, which is how one offset and one speed for
 * the whole file is written as one part.
 */
final readonly class SubtitleSyncPart
{
    public function __construct(
        public int $firstLine,
        public ?int $lastLine,
        public float $factor,
        public int $offsetMs,
    ) {}

    /** Whether this part covers the line with this number. */
    public function covers(int $line): bool
    {
        return $line >= $this->firstLine && ($this->lastLine === null || $line <= $this->lastLine);
    }

    /** Where a time of one of its lines lands, in milliseconds, before any clamp. */
    public function timeOf(int $ms): int
    {
        return (int) round($ms * $this->factor) + $this->offsetMs;
    }

    /** Whether the part leaves its lines' times as they are. */
    public function movesNothing(): bool
    {
        return $this->offsetMs === 0 && abs($this->factor - 1.0) < 1e-9;
    }
}
