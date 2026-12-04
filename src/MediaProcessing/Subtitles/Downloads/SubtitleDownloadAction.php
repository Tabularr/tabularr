<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * How the subtitle manager came by the subtitle, as its history records it.
 */
enum SubtitleDownloadAction: string
{
    /** Its own search downloaded the best subtitle it found. */
    case Downloaded = 'downloaded';

    /** Its search replaced an earlier subtitle with a better one. */
    case Upgraded = 'upgraded';

    /** A person chose the subtitle in its manual search. */
    case ChosenByHand = 'chosen_by_hand';

    /** A person uploaded the subtitle to it, so no provider gave it. */
    case Uploaded = 'uploaded';
}
