<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * One part of a subtitle as {@see SpeechAligner} lines it up with the speech: the lines from
 * `firstLine` to `lastLine`, counted from zero in the order of the subtitle's cue list, each time
 * multiplied by `factor` and then moved by `offsetMs`.
 *
 * `ratio` is how clearly the part's shift beats the best shift at least two seconds away from it,
 * as the part's own search found it, which the Sync to Speech step shows as Clearer Than the Next.
 */
final readonly class SpeechAlignmentPart
{
    public function __construct(
        public int $firstLine,
        public int $lastLine,
        public float $factor,
        public int $offsetMs,
        public float $ratio,
    ) {}

    /** Where a time of one of the part's lines lands, in milliseconds. */
    public function timeOf(int $ms): int
    {
        return (int) round($ms * $this->factor) + $this->offsetMs;
    }

    /** Whether the line at this position in the cue list belongs to the part. */
    public function covers(int $line): bool
    {
        return $line >= $this->firstLine && $line <= $this->lastLine;
    }
}
