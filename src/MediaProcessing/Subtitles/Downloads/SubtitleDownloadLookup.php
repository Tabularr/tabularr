<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Config\Model\MediaKind;

/**
 * Which subtitle a {@see SubtitleDownloadHistory} looks for, and the ids Tabularr holds for its
 * video.
 *
 * The ids come from the media manager connection the subtitle manager follows: the episode ids
 * of a Sonarr connection, or the movie id of a Radarr connection. A subtitle manager keys its
 * history by the same ids, so a history row for the subtitle that names other ids shows that it
 * follows another Sonarr or Radarr than the one Tabularr reads.
 */
final readonly class SubtitleDownloadLookup
{
    /**
     * @param string $subtitlePath the subtitle's path on this machine
     * @param MediaKind $kind whether the video is an episode or a movie
     * @param list<string> $remoteIds the episode ids or the movie id Tabularr holds for the video,
     *        empty when the followed media manager holds none
     */
    public function __construct(
        public string $subtitlePath,
        public MediaKind $kind,
        public array $remoteIds,
    ) {}
}
