<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/** What one {@see RemotePathSnapshot::refreshIfDue()} call did. */
enum RemotePathRefresh
{
    /** The previous answer has not expired, so nothing was fetched. */
    case NotDue;

    /** A fetch answered and replaced the set. */
    case Refreshed;

    /** The first failed fetch after a good one, which the caller reports once. */
    case OutageStarted;

    /** Another failed fetch during the same outage. */
    case Failed;
}
