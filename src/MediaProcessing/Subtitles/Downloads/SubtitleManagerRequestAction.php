<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * What the New Subtitles page asks a subtitle manager to do with one subtitle it downloaded.
 */
enum SubtitleManagerRequestAction: string
{
    /** Delete and Blacklist: delete the subtitle, keep it from being downloaded again, and search for another. */
    case Reject = 'reject';

    /** Ask Bazarr to Sync: line the subtitle up with the video's sound. */
    case Resync = 'resync';
}
