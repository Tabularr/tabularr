<?php

declare(strict_types=1);

namespace App\Library\Watch;

/** What one look at a scanned folder's files found. See {@see WatchSettleCheck::look()}. */
enum WatchSettleOutcome
{
    /** Every file reads as recorded and no earlier look saw a change, so the check ends. */
    case Unchanged;

    /** A file changed since the last look, so the folder is looked at again one gap later. */
    case Changing;

    /** Every file reads as recorded after a look that saw a change, so the folder scans again. */
    case Settled;

    /** Every file reads as recorded in the tail after a rescan, so the next look waits twice as long. */
    case UnchangedInTail;

    /** Every file read as recorded through the whole tail after a rescan, so the check ends. */
    case UnchangedThroughTail;
}
