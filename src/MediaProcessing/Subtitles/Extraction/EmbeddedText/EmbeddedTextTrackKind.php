<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

/** What the cache holds for one subtitle track of a video. */
enum EmbeddedTextTrackKind: string
{
    /** A text file in the track's own format: SRT, ASS or WebVTT. */
    case Text = 'text';

    /** The start and end of each image of a PGS track, with no text. */
    case Timing = 'timing';

    /** Nothing, because the cache cannot read this codec. VobSub and DVB are examples. */
    case Unsupported = 'unsupported';
}
