<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * One episode cut from a multi-episode file, written to its output temp path and not yet
 * installed.
 *
 * `startSeconds` and `lengthSeconds` place the segment in the original. They follow the cut
 * points ffmpeg was given, which are whole seconds, and ffmpeg's stream copy moves each cut to
 * the next keyframe, so they are close rather than exact.
 */
final readonly class SplitSegment
{
    public function __construct(
        public string $tempPath,
        public string $finalPath,
        public float  $startSeconds,
        public float  $lengthSeconds,
    ) {}
}
