<?php

declare(strict_types=1);

namespace App\Streaming;

/** What an edit of a Matroska file's header left behind, as {@see MatroskaEditCheck} reads it. */
enum MatroskaEditTrace
{
    /** The header holds together, so the edit finished, never began, or another program wrote the file since. */
    case Whole;

    /** The header is cut short in the middle of a write. */
    case Torn;

    /** The header is cut short, and another program changed a part of it that the edit never writes. */
    case TornAndChangedSince;

    /**
     * Nothing but the tags is gone, and no SeekHead ever named them. An edit of the tags that stopped and one
     * of another program that took them out leave the same bytes then.
     */
    case TagsGone;
}
