<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * What one run of ffmpeg has written of an HLS session: the first run, or the one a seek started.
 *
 * A session's folder can hold the segments of several runs. Only the last one can still grow, so
 * it alone says whether a segment that is missing can come.
 */
final readonly class HlsEncodeRun
{
    /**
     * @param int $firstIndex the number of the run's first segment
     * @param int $lastIndex the number of the last segment it finished, or one less than the first when it has none
     * @param float $lastStart the time in the file the last finished segment starts at
     * @param float $end the time in the file the last finished segment ends at
     * @param bool $reachedTheEnd whether ffmpeg ended by itself and finished its list of segments,
     *     so the last segment is the last one there is
     * @param bool $endedEarly whether it ended that way well short of the end of the file, where a
     *     restart finds out whether more follows
     */
    public function __construct(
        public int $firstIndex,
        public int $lastIndex,
        public float $lastStart,
        public float $end,
        public bool $reachedTheEnd,
        public bool $endedEarly = false,
    ) {}

    /** Whether ffmpeg has gone and left a closed list, so no segment of this run is still to come. */
    public function isOver(): bool
    {
        return $this->reachedTheEnd || $this->endedEarly;
    }

    public function hasSegments(): bool
    {
        return $this->lastIndex >= $this->firstIndex;
    }
}
