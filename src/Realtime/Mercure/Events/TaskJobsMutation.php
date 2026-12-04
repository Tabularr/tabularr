<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

/**
 * What a {@see TaskJobsMutatedEvent} did to the runs it counts.
 *
 * A closed vocabulary separate from a job's status, because "deleted" is something that
 * happened to the rows rather than a state a job can be in. Conflating the two publishes a
 * job-progress event carrying status='deleted', which no job ever has and no client matches.
 */
enum TaskJobsMutation: string
{
    /** An admin forced these jobs to a terminal status. */
    case StatusSet = 'status_set';

    /** These jobs and their job_files rows were permanently removed. */
    case Deleted = 'deleted';

    /** These jobs were marked reviewed, or had the mark cleared. */
    case Reviewed = 'reviewed';
}
