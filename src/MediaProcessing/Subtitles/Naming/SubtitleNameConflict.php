<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

/**
 * What a rename does when its new name is taken.
 *
 * Replace moves the file that holds the name to the trash. Keep both inserts a counter
 * before the tags. Skip leaves the subtitle as it is.
 */
enum SubtitleNameConflict: string
{
    case Skip = 'skip';
    case Replace = 'replace';
    case KeepBoth = 'keep_both';
}
