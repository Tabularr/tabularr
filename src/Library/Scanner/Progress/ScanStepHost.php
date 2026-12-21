<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Core\Progress\StageState;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;

/**
 * What a scan step reads of the scan it belongs to, which the scan's progress reporter answers.
 *
 * A step knows its own work and nothing of the other steps by name, so whatever it needs from
 * the rest of the scan it asks here: the plan, the clock, the workload the walk found, the other
 * steps to ask a question of each, and the state of a row. See {@see ScanStep}.
 */
interface ScanStepHost
{
    /** The monotonic clock's reading, in seconds. */
    public function now(): float;

    public function plan(): ScanPlan;

    /** What the walk found to do, and what the database holds in the scan's scope. */
    public function work(): ScanWork;

    /**
     * Every step the scan has made, those of the plan first in its order, which a step asks a
     * question of each, as the merge asks each source what share of its titles it changed.
     *
     * @return list<ScanStep>
     */
    public function steps(): array;

    /** The step of `$phase`, made the first time it is asked for. */
    public function step(ScanPhase $phase): ScanStep;

    /** The state the checklist draws a step's row in. */
    public function stateOf(ScanPhase $phase): StageState;

    /** Whether `$step` is the sequential step running now. */
    public function isCurrent(ScanStep $step): bool;

    /** Progress of the sequential step running now, as {@see \App\Core\Progress\WorkProgressListener::advance()}. */
    public function advance(int $done, int $total, string $detail = ''): void;

    /** The row that runs inside a step and makes the steps waiting for it wait, while it runs, or null. */
    public function runningInterlude(): ?ScanInterlude;

    /**
     * Whether `$step` runs as a lane of the open group and has not finished its first pass, so
     * a step whose reads slow while it runs, as media info's do beside the media servers' lanes,
     * prices what is left by it.
     */
    public function inFirstPass(ScanStep $step): bool;
}
