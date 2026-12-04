<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Metadata;

/** Names the refusal of a non-MKV track read that a task answers with a skip rather than a failure. */
enum ContainerTrackFailure
{
    /** The stored MediaInfo was read before the file last changed, so its tracks may not be the file's. */
    case StaleMediaInfo;
}
