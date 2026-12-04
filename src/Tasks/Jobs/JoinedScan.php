<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * The queued scan a launch joined, from {@see TaskQueueRepository::joinQueuedScan()}. `$jobId` is
 * 0 when none took the launch in, and `$grew` says whether the job took a folder it did not cover.
 */
final readonly class JoinedScan
{
    public function __construct(
        public int $jobId = 0,
        public bool $grew = false,
    ) {}
}
