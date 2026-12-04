<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/** How a match attempt ended. Every outcome but Matched leaves the file needing a video. */
enum MatchOutcome: string
{
    case Matched = 'matched';
    case NoEvidence = 'no_evidence';
    case Ambiguous = 'ambiguous';
    case NoVideo = 'no_video';
}
