<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;

/**
 * A new subtitle track to add right after the subtitle track it was made from, which stays in
 * the video as it was.
 *
 * `$after` names the source track as a rewrite names a track, so a plan made against an older
 * file is refused. The new track takes the source track's language and flags, with `$name` as
 * its title, and is not the Default track, so a player shows what it showed before. With
 * `$takesDefault` the new track takes the Default flag the source track has, and the source
 * track gives it up.
 */
final readonly class SubtitleTrackAddition
{
    public function __construct(
        public TrackRewrite $after,
        public string $contentPath,
        public string $name,
        public bool $takesDefault = false,
    ) {}
}
