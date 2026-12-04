<?php

declare(strict_types=1);

namespace App\Core\Events;

/**
 * Writes another in-memory outbox at each point {@see EventFlusher} flushes.
 *
 * It is a port, declared here and implemented by `App\Notifications`, so every process that
 * flushes its events also writes its notifications without `App\Core` naming a higher layer.
 * It runs before the event buffer drains, so a warning it logs lands in the same flush.
 */
interface OutboxFlush
{
    /** Writes what the outbox holds. It never throws, and a failure is logged and dropped. */
    public function flush(): void;

    /**
     * Writes what the outbox holds in the middle of a run, and holds what it dropped for the
     * next {@see flush()} to report. A run that writes batch by batch then logs one warning per
     * target with the run's total, rather than one per batch.
     */
    public function flushDuringRun(): void;
}
