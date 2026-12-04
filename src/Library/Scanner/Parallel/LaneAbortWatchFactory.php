<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Logging\LoggerInterface;
use App\Core\Progress\WorkProgressListener;

/**
 * Builds the lane child's abort watch, which needs both injected collaborators, the job cancel
 * check and a logger, and per-run values, the listener it decorates, the job to watch and
 * the parent to outlive.
 */
final class LaneAbortWatchFactory
{
    public function __construct(
        private readonly \App\Core\Utils\MonotonicClock $monotonicClock,
        private readonly JobCancelRequests $jobs,
        private readonly LoggerInterface   $logger,
    ) {}

    public function create(WorkProgressListener $inner, int $cancelJobId, int $parentPid): LaneAbortWatch
    {
        return new LaneAbortWatch($this->monotonicClock, $inner, $this->jobs, $this->logger, $cancelJobId, $parentPid);
    }
}
