<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * The grouped destinations of the plan a run works through, built once for that plan and given
 * again for each of its files, because {@see FileOperationNamePlanner::destinations()} reads every
 * entry of the plan. A run of another plan builds them again.
 */
final class PlanDestinationsOfRun
{
    private MovePlan|CopyPlan|ImportPlan|UploadPlan|null $plan = null;

    private ?PlanDestinations $destinations = null;

    public function of(MovePlan|CopyPlan|ImportPlan|UploadPlan $plan): PlanDestinations
    {
        if ($this->destinations === null || $this->plan !== $plan) {
            $this->plan = $plan;
            $this->destinations = FileOperationNamePlanner::destinations($plan);
        }

        return $this->destinations;
    }
}
