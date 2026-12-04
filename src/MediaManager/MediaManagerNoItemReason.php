<?php

declare(strict_types=1);

namespace App\MediaManager;

/**
 * Why a media manager answered no item for a title, read from a Result without parsing its message.
 *
 * A copy of a title in a second root folder is refused on purpose, so a task skips it at info.
 * A task warns about a title the connection has not matched.
 */
enum MediaManagerNoItemReason
{
    /** The media manager holds the item at another folder than the title's. */
    case HeldAtAnotherFolder;

    /** No item of the media manager is matched to the title. */
    case NotMatched;
}
