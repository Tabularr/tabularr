<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/** Where a subtitle lives: in its own file beside the video, or as a track inside it. */
enum SubtitleOrigin: string
{
    case External = 'external';
    case Embedded = 'embedded';
}
