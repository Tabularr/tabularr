<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Tasks\Plans\PlanInterface;

/**
 * Optional hook for a plan-driven processor that can put a planned source back under its name
 * before the run looks for its files.
 *
 * A file that is not at its path is dropped when the run's files are looked for, so it never
 * reaches the processor's own check of it. A move that ended between the rename aside of its source
 * and the delete leaves the source under another name, and the next run on the same plan is the
 * one that has to find it, so the hook runs once the plan is read and before any path is asked.
 */
interface RestoresPlannedSourcesInterface
{
    /** Puts back what an earlier run of the same plan left under another name. A dry run changes nothing. */
    public function restorePlannedSources(PlanInterface $plan): void;
}
