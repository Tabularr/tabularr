<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\FileTransferFactory;

/**
 * A real {@see SubtitleFilePlanAdmission} for a task test: with no plan, as a Task Picker
 * run has, or seeded with a plan the way the batch adapter seeds a worker.
 */
final class SubtitleFilePlanAdmissionFactory
{
    public static function withoutPlan(): SubtitleFilePlanAdmission
    {
        return new SubtitleFilePlanAdmission(new TaskPlanRegistry(), self::reader());
    }

    public static function forPlan(SubtitleFilePlan $plan): SubtitleFilePlanAdmission
    {
        $registry = new TaskPlanRegistry();
        $entries = [];
        foreach ($plan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $registry->initialize($plan, $entries);

        return new SubtitleFilePlanAdmission($registry, self::reader());
    }

    public static function reader(): ExternalSubtitleReader
    {
        return new ExternalSubtitleReader(
            ProbeGuardFactory::probesEverything(),
            CueListLoaderFactory::real(),
            new SubtitleInventoryFactory(),
            new ResultHandler(FileTransferFactory::silentLogger()),
        );
    }
}
