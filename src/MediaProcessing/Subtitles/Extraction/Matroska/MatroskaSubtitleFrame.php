<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

/**
 * One block of a subtitle track, its content encoding undone, with its time and its duration in
 * nanoseconds as mkvextract computes them: the cluster's timestamp plus the block's own, times the
 * timestamp scale, and the BlockDuration times that scale, or the track's default duration.
 */
final readonly class MatroskaSubtitleFrame
{
    public function __construct(
        public int $timestampNs,
        public int $durationNs,
        public string $data,
    ) {}
}
