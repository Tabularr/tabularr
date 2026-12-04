<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * Where a request to a subtitle manager stands: sent or still to be sent, ended as asked, or
 * ended without what it asked for, which its message explains.
 */
enum SubtitleManagerRequestState: string
{
    case Waiting = 'waiting';
    case Done = 'done';
    case Failed = 'failed';
}
