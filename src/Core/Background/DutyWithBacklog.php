<?php

declare(strict_types=1);

namespace App\Core\Background;

/**
 * A {@see BackgroundDuty} that does work inside the background runner itself, rather than only
 * queueing it for a task worker, and can say whether it still has some in hand.
 *
 * The runner gives its memory back once it has been idle for a while, and a duty working
 * through a backlog is not idle even when no job runs, because each of its passes reads the
 * library in the runner's own process. A duty that only queues work needs no answer here,
 * because the job it queued is what keeps the runner from counting as idle.
 */
interface DutyWithBacklog
{
    /** Whether the duty still has work in hand that its next passes do in this process. */
    public function hasBacklog(): bool;
}
