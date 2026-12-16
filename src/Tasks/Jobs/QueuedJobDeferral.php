<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * What {@see TaskQueueRepository::deferQueuedJob()} did to a run that waits in the queue.
 *
 * A run whose start moved later may have had a card in Active Now, a chip, and a place in the top
 * bar's count, because its start had come while it waited behind another run, so the open pages
 * are told, and they leave it out until its new start.
 */
enum QueuedJobDeferral
{
    /** The run is not in the queue or has no start of its own, so nothing was written. */
    case NotWaiting;

    /** The run waits, and its start stays where it was, because it was later already or at its cap. */
    case Kept;

    /** The run waits, and its start moved later. */
    case Moved;

    /** Whether the launch may join the run, which it may whenever the run waits for a start. */
    public function joins(): bool
    {
        return $this !== self::NotWaiting;
    }
}
