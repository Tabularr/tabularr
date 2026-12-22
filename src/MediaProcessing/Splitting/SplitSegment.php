<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * One episode cut from a multi-episode file, written to its output temp path and not yet
 * installed.
 *
 * `startSeconds` and `lengthSeconds` place the segment in the original. A stream copy starts a
 * part on the first keyframe at or after its cut, so they are where the copy started and ended it,
 * and an exact cut starts and ends a part at its cuts. The start counts from the start of the video, as a
 * cut does, and `videoStart` is how far after the start of the file the video starts, in seconds, because
 * the times of a subtitle count from the start of the file.
 *
 * `reencodedSeconds` is how much of the video around the cut that starts the segment an exact cut
 * re-encoded, 0 for the first segment of an exact split, and null for a segment a stream copy cut.
 */
final readonly class SplitSegment
{
    public function __construct(
        public string $tempPath,
        public string $finalPath,
        public float  $startSeconds,
        public float  $lengthSeconds,
        public ?float $reencodedSeconds = null,
        public float  $videoStart = 0.0,
    ) {}

    /** Where the segment starts in the original, in seconds from the start of the file. */
    public function startInFile(): float
    {
        return $this->startSeconds + $this->videoStart;
    }
}
