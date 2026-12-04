<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * What {@see RunWorkerLiveness::verdict()} says about a started run's worker, and so whether
 * the stale-run sweep ends the run and with which words.
 */
enum RunWorkerVerdict
{
    /** The worker may still be working, so the run stays. */
    case MayBeAlive;

    /** The recorded worker ended, or its pid now belongs to another process. */
    case Gone;

    /** The worker belongs to the version of the app before an update, which ended it. */
    case EndedByUpdate;

    /** No worker was recorded within the grace a starting worker gets. */
    case NeverRecorded;

    /** The worker cannot be confirmed, and the run has written nothing for too long. */
    case UnconfirmedAndQuiet;

    /** Whether the run's worker may still be working. */
    public function mayBeAlive(): bool
    {
        return $this === self::MayBeAlive;
    }
}
