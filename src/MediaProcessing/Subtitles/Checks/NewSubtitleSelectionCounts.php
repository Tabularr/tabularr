<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * What a selection of the New Subtitles page holds, for the bar at the bottom of the page:
 * "8 subtitles selected", and whether Move to Trash, which takes only the files, says in its
 * tooltip that a track inside a video stays in its video.
 */
final readonly class NewSubtitleSelectionCounts
{
    public function __construct(
        public int $files,
        public int $tracks,
    ) {}

    public function subtitles(): int
    {
        return $this->files + $this->tracks;
    }
}
