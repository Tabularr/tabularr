<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/** What {@see SubtitleChecks} did with a subtitle that a source reported. */
enum SubtitleArrivalKind: string
{
    /** The subtitle waits on the New Subtitles page. */
    case Waiting = 'waiting';

    /** The page lists the subtitle as checked, because its content was already checked on this video. */
    case Checked = 'checked';

    /** The subtitle is one the page already held, renamed, moved, or reported again, and its row follows it. */
    case Followed = 'followed';

    /** The file is an earlier subtitle under a new name, which the page never listed, so it stays off the page. */
    case Earlier = 'earlier';

    /**
     * The New Subtitles settings leave the subtitle off the page, because of its language, or
     * because it is a track inside a video while List Embedded Subtitles is off.
     */
    case LeftOut = 'left_out';

    /** The file is no live subtitle of a media item, so there is nothing to check it on. */
    case Ignored = 'ignored';
}
