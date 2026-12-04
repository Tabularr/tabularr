<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The Origin filter of the New Subtitles page: a subtitle file beside its video, or a subtitle
 * track inside a video, which the page offers while List Embedded Subtitles is on.
 */
enum NewSubtitleOrigin: string
{
    case All = 'all';
    case External = 'external';
    case Embedded = 'embedded';
}
