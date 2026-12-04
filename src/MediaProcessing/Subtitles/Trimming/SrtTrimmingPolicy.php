<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Trimming;

/**
 * Trims an SRT file's cues to the video's duration.
 *
 * The work is {@see SubtitleLineTrimmer}'s. This class exists so the container and
 * {@see \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingFactory} can name
 * a trimmer per format.
 */
class SrtTrimmingPolicy extends SubtitleLineTrimmer
{
    #[\Override]
    protected function formatName(): string
    {
        return 'SRT';
    }
}
