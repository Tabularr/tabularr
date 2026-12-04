<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Tasks\Plans\SubtitleEmbedPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\SubtitleApply\SubtitleEmbedPlanAdmission;

/**
 * A real {@see SubtitleEmbedPlanAdmission} for a task test: with no plan, as a Task Picker
 * run has, or seeded with a plan the way the batch adapter seeds a worker.
 */
final class SubtitleEmbedPlanAdmissionFactory
{
    public static function withoutPlan(): SubtitleEmbedPlanAdmission
    {
        return new SubtitleEmbedPlanAdmission(new TaskPlanRegistry(), SubtitleFilePlanAdmissionFactory::reader());
    }

    public static function forPlan(SubtitleEmbedPlan $plan): SubtitleEmbedPlanAdmission
    {
        $registry = new TaskPlanRegistry();
        $entries = [];
        foreach ($plan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $registry->initialize($plan, $entries);

        return new SubtitleEmbedPlanAdmission($registry, SubtitleFilePlanAdmissionFactory::reader());
    }
}
