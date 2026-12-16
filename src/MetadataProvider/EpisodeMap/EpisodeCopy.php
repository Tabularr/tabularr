<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * A further video file of an episode beside the file the episode's match rests on, such as a 720p
 * version beside a 1080p one, which a scan keeps on the same media item. A subtitle or another
 * file beside the video is none, and neither is the second part of an episode split in parts or a
 * file that holds two episodes, because each of those is a media item of its own.
 *
 * `$namesOther` says that its own file name gives another episode's title or numbers another
 * episode, by {@see FileNamedOtherwise::copyNamesOther()}, which sends its episode to review.
 */
final readonly class EpisodeCopy
{
    public function __construct(
        public int $fileId,
        public string $fileName,
        public bool $namesOther,
    ) {}
}
