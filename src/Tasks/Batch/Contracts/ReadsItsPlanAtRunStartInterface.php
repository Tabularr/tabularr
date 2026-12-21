<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Core\Models\Result;

/**
 * Optional hook for a plan-driven processor whose launch gave a plan that the run makes whole when it
 * starts, as the Undo of Move Files gives a plan that names the run it undoes, so the request that
 * launched it held no entry for each file.
 *
 * The run asks it before it reads the plan. A failure stops the run with its message, which the task
 * log and the Tasks page show, because nobody waits for the launch's answer by then.
 */
interface ReadsItsPlanAtRunStartInterface
{
    /**
     * Whether the launch left the entries of this plan to the start of the run.
     *
     * @param array<string, mixed> $plan
     */
    public function readsPlanAtRunStart(array $plan): bool;

    /**
     * The whole plan, or the reason the run cannot make one.
     *
     * @param array<string, mixed> $plan
     * @return Result<array<string, mixed>>
     */
    public function readPlanAtRunStart(array $plan, int $jobId): Result;
}
