<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * Counts again each value in {@see SharedCounts} that a write left stale, for the process that
 * made the write, before it finishes: a task run's worker as the task ends, and the web kernel
 * after a request whose own writes moved a change count. A value that is still current costs one
 * read of its row and of the change counts, so a run that changed nothing a count reads counts
 * nothing again. The web kernel names the tables the request wrote, so a value only a scan's
 * writes left stale is left to the scan's worker, see {@see OwnWrites}.
 *
 * A task run also counts again the counts of {@see RunEndCount} as it ends, through
 * {@see refreshAfterRun()}, which the web kernel never calls, because those counts take too long
 * to add to a person's own action. As a run starts, before its first write, it builds what the
 * run's first pages would otherwise build, through {@see prepareBeforeRun()}, see {@see RunStartBuild}.
 *
 * It runs no task work and is never called from the scheduling tick, which only enqueues, see
 * CODING_STANDARDS "Scheduling".
 */
final class SharedCountRefresher
{
    /**
     * @param list<SharedCountSource> $sources
     * @param list<RunEndCount> $afterRun
     * @param list<RunStartBuild> $beforeRun
     */
    public function __construct(
        private readonly SharedCounts $counts,
        private readonly array $sources,
        private readonly array $afterRun = [],
        private readonly array $beforeRun = [],
    ) {}

    /**
     * Builds, for the process that runs a task, what the run's first pages would otherwise build
     * while the run writes, as the run starts and before its first write, see {@see RunStartBuild}.
     */
    public function prepareBeforeRun(): void
    {
        foreach ($this->beforeRun as $build) {
            $build->buildBeforeRun();
        }
    }

    /**
     * Counts again every stale value the sources keep, and stores each for every worker. With
     * `$touched`, the tables a request wrote keyed as
     * {@see ConnectionChangeProbe::changeCounts()} keys them, it counts again only the stale values
     * that read one of them, and asks no source at all when no stored value read one.
     *
     * @param list<string>|null $touched
     */
    public function refreshStale(?array $touched = null): void
    {
        if ($touched !== null && !$this->counts->watchesAny($touched)) {
            return;
        }
        $this->counts->refreshing(function (): void {
            foreach ($this->sources as $source) {
                $source->refreshSharedCounts();
            }
        }, $touched);
    }

    /**
     * Counts again every stale value the sources keep, as {@see refreshStale()} does, and then each
     * count of {@see RunEndCount}, for the process that ran a task, as the run ends.
     */
    public function refreshAfterRun(): void
    {
        $this->refreshStale();
        foreach ($this->afterRun as $count) {
            $count->countAfterRun();
        }
    }
}
