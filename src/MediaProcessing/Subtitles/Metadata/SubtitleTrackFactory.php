<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Metadata;

use App\MediaProcessing\Subtitles\SubtitleTrack;

class SubtitleTrackFactory
{
    public function create(): SubtitleTrack
    {
        return new SubtitleTrack();
    }
}
