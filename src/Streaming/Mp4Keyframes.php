<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * The keyframes of an MP4's first video track, timed as ffmpeg's own MP4 reader times them.
 *
 * A time is the keyframe's presentation time after the edit list, which is the time a copied
 * segment carries. The first one is below zero when the edit list starts in the middle of a group
 * of pictures, because ffmpeg keeps the pictures before the start, which the first shown one is
 * decoded from.
 *
 * A seek is the position that makes ffmpeg's MP4 reader start at that keyframe. The reader looks
 * for it among decode times moved by the edit list, and the distance between a keyframe's decode
 * time and its presentation time changes with the frame rate, so no fixed distance from the
 * keyframe's time finds every one of them.
 */
final readonly class Mp4Keyframes
{
    /**
     * @param list<float> $times in seconds, in the order of the file
     * @param list<float> $seeks in seconds, one for each time
     * @param float $earlyUntil the time of the last keyframe that is decoded before 0, or 0.0
     * @param int|null $evenGapTicks how far apart the keyframes are when every gap between them is
     *     the same, in ticks of the track's time scale
     * @param positive-int $timescale the ticks in one second
     */
    public function __construct(
        public array $times,
        public array $seeks,
        public float $earlyUntil,
        public ?int $evenGapTicks,
        public int $timescale,
    ) {}

    /** The average gap between two keyframes in seconds, or null for a single one. */
    public function averageGap(): ?float
    {
        $gaps = count($this->times) - 1;

        return $gaps > 0 ? ($this->times[$gaps] - $this->times[0]) / $gaps : null;
    }
}
