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
 * A segment a stream copy cut starts on a keyframe that can stand a little before the time FFmpeg names as its
 * start. `keyframeInFile` is where that keyframe stands in the original, in seconds from the start of the file, and
 * null where it is not known, as for a segment cut exactly, which starts on the frame at its cut. `pictureAt` is when
 * the segment shows its first picture, in seconds from its own start, which is a little later where FFmpeg moved an MP4
 * so that no picture is decoded before zero, or where a little sound comes first. A subtitle file beside the segment is
 * counted by both, as the lines inside it are.
 *
 * `reencodedSeconds` is how much of the video around the cut that starts the segment an exact cut
 * re-encoded, 0 for the first segment of an exact split, and null for a segment a stream copy cut.
 * `lostBefore` is how many frames before the segment are in neither it nor the one before it, as {@see LeadingPictures} says.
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
        public ?float $keyframeInFile = null,
        public float  $pictureAt = 0.0,
        public int    $lostBefore = 0,
    ) {}

    /** Where the first picture of the segment stands in the original, in seconds from the start of the file. */
    public function startInFile(): float
    {
        return $this->keyframeInFile ?? $this->startSeconds + $this->videoStart;
    }
}
