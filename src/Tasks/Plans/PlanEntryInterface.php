<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * Contract for one entry inside a plan. The launch pipeline and the batch adapter need only
 * the entry's launch-time target path generically, so it can be re-resolved and used to key
 * the registry. A task-specific entry DTO adds its own fields, such as a rename's new name
 * or a track-edit's track list, and the task reads them back with an `instanceof` check on
 * the registry lookup.
 */
interface PlanEntryInterface
{
    /** The launch-time on-disk path this entry targets. */
    public function targetPath(): string;
}
