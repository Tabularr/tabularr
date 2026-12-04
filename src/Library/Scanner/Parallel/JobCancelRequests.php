<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Models\Result;

/**
 * Whether the user asked to cancel a job, which {@see LaneAbortWatch} polls between titles.
 *
 * The interface lives beside the scanner and the task engine's job repository implements it,
 * so `App\Library` does not depend on `App\Tasks`.
 */
interface JobCancelRequests
{
    /** @return Result<bool> */
    public function isCancelRequested(int $jobId): Result;
}
