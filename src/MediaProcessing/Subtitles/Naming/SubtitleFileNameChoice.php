<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

/**
 * Where a renamed external subtitle takes its name from.
 *
 * Match the video names it after its video, as `<video stem>.en.sdh.srt`. Keep the name
 * keeps the part of its own name that is not a tag and rewrites only the tags.
 */
enum SubtitleFileNameChoice: string
{
    case MatchVideo = 'video';
    case Keep = 'keep';
}
