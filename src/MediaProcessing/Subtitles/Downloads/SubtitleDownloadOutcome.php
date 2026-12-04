<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * What a subtitle manager's history said about one subtitle, which `media_subtitle_downloads`
 * stores as `outcome`.
 */
enum SubtitleDownloadOutcome: string
{
    /** The history holds the download under the ids Tabularr holds for the video. */
    case Found = 'found';

    /**
     * The history holds the download under other ids than Tabularr holds for the video, which
     * means the subtitle manager follows another Sonarr or Radarr, so nothing is taken from it.
     */
    case OtherIds = 'other_ids';

    /** The history holds no download of the subtitle, as for a file a person put there. */
    case NotListed = 'not_listed';
}
