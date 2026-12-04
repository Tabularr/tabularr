<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

/**
 * What a file's run accomplished or deferred, as `runtime.job_files.effect` stores it.
 *
 * `status` carries the resolution alone, so without this column a row cannot say whether
 * the task changed the file or found nothing to do. NULL means it accomplished nothing. A
 * finder's hit stays in the `matched` column, which predates this one.
 */
enum JobFileEffect: string
{
    case Deferred = 'deferred';
    case Changed = 'changed';
    case WouldChange = 'would_change';
    /** The verified output waits in Staged Files for Accept or Reject. */
    case Staged = 'staged';
    /** The staged output was rejected in Staged Files, and the original stays as it was. */
    case Rejected = 'rejected';

    /** The effect an outcome records, or null for one that accomplished nothing. */
    public static function fromOutcome(ProcessOutcome $outcome): ?self
    {
        if ($outcome->isDeferred()) {
            return self::Deferred;
        }
        if ($outcome->changed) {
            return self::Changed;
        }
        if ($outcome->wouldChange) {
            return self::WouldChange;
        }
        if ($outcome->isStaged()) {
            return self::Staged;
        }

        return null;
    }
}
