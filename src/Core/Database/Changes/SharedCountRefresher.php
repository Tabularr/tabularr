<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * Counts again each value in {@see SharedCounts} that a write left stale, for the process that
 * made the write, before it finishes: a task run's worker as the task ends, and the web kernel
 * after a request whose own writes moved a change count. A value that is still current costs one
 * read of its row and of the change counts, so a run that changed nothing a count reads counts
 * nothing again.
 *
 * It runs no task work and is never called from the scheduling tick, which only enqueues, see
 * CODING_STANDARDS "Scheduling".
 */
final class SharedCountRefresher
{
    /** @param list<SharedCountSource> $sources */
    public function __construct(
        private readonly SharedCounts $counts,
        private readonly array $sources,
    ) {}

    /** Counts again every stale value the sources keep, and stores each for every worker. */
    public function refreshStale(): void
    {
        $this->counts->refreshing(function (): void {
            foreach ($this->sources as $source) {
                $source->refreshSharedCounts();
            }
        });
    }
}
