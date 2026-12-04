<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

/**
 * Item execution resolution: whether this candidate was evaluated. Each candidate carries
 * exactly one terminal resolution, and the terminal accounting invariant is
 * `total = evaluated + skipped + failed`.
 *
 * It is orthogonal to the {@see \App\Tasks\Batch\Results\ProcessOutcome} effects changed,
 * matched and would_change. An effect is valid only on an `Evaluated` item and describes
 * what evaluation discovered rather than whether it ran.
 *
 * The transient per-file states `queued` and `running` are not resolutions. They live in
 * `runtime.job_files.status` while a run is in flight and are swept into one of these three
 * at terminal finalization.
 */
enum ItemResolution: string
{
    /** Task logic ran and returned normally. */
    case Evaluated = 'evaluated';

    /** Intentionally not evaluated, by eligibility, filtering or locking policy. */
    case Skipped = 'skipped';

    /** Evaluation was attempted but ended in an item-level error. */
    case Failed = 'failed';
}
