<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Progress\StageSnapshot;
use App\Core\Utils\CountFormatter;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;

/**
 * The step list and the opening line a library scan writes on its run, which a scan the task
 * worker runs and a scan `bin/library-scan.php` runs share, so the Tasks page follows both alike.
 */
final class ScanStageChecklist
{
    /**
     * The checklist the monitor renders, read only when the run's reporter is about to write.
     *
     * It falls back to the plan's own list until the scan has one of its own, so the opening line
     * carries the full checklist. The fallback is one-way: `LibraryScanner` publishes its reporter
     * for the duration of `scan()` and drops it in the same `finally`, so an empty live snapshot
     * means either that the scan has not started or that it has finished. Once a live snapshot was
     * seen, an empty one is no news, which leaves the stored checklist alone, so the run's last
     * write never puts back a list that says the first step still runs. `$last` keeps the last
     * live snapshot, which the caller turns into the finished list.
     *
     * @return \Closure(): ?StageSnapshot
     */
    public static function provider(LibraryScanner $scanner, ScanPlan $plan, ?StageSnapshot &$last): \Closure
    {
        $scanHasReported = false;

        return static function () use ($scanner, $plan, &$scanHasReported, &$last): ?StageSnapshot {
            $live = $scanner->stageSnapshot();
            if (!$live->isEmpty()) {
                $scanHasReported = true;
                $last = $live;

                return $live;
            }

            return $scanHasReported ? null : ScanProgressReporter::pendingSnapshot($plan);
        };
    }

    /** The run's opening line, which names the scan's steps. */
    public static function startMessage(ScanPlan $plan): string
    {
        if ($plan->isEmpty()) {
            return 'Starting library scan.';
        }

        $labels = array_map(static fn(ScanPhase $p): string => $p->label(), $plan->phases);

        return sprintf('Library scan starts with %s: %s.', CountFormatter::withNoun($plan->phaseCount(), 'step', 'steps'), implode(', ', $labels));
    }

    /**
     * The finished checklist: the last live one's steps, or the plan's when the scan wrote none,
     * with the counts the run's summary shows.
     *
     * @param list<array{label: string, value: int}> $metrics
     */
    public static function finished(?StageSnapshot $last, ScanPlan $plan, array $metrics): StageSnapshot
    {
        return new StageSnapshot($last instanceof StageSnapshot ? $last->stages : ScanProgressReporter::pendingSnapshot($plan)->stages, '', $metrics);
    }
}
