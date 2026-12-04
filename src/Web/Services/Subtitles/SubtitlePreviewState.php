<?php

declare(strict_types=1);

namespace App\Web\Services\Subtitles;

/** Where the cues of a previewed subtitle stand. */
enum SubtitlePreviewState: string
{
    /** The cues are read. A PGS track's cues carry timing and no text. */
    case Ready = 'ready';

    /** The video's embedded tracks are being extracted, and the end is published on its topic. */
    case Pending = 'pending';

    /** The source could not be read, for a reason that may pass, such as a share that is down. */
    case Failed = 'failed';

    /** The source holds no cues the preview can read, such as VobSub pictures. */
    case Unreadable = 'unreadable';
}
