<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * The queued scan a launch joined, from {@see ScanFoldersOwedRepository::addToWaitingScan()}. `$jobId` is
 * 0 when none took the launch in, `$grew` says whether the job took a folder it did not cover, and
 * `$startMoved` whether a delayed launch moved the job's start later, which the open pages are told, and
 * `$queued` whether no waiting scan took the launch in, so that {@see ScanFoldersOwedRepository::findOrQueueWaitingScan()}
 * queued its own scan as `$jobId`.
 */
final readonly class JoinedScan
{
    public function __construct(
        public int $jobId = 0,
        public bool $grew = false,
        public bool $startMoved = false,
        public bool $queued = false,
    ) {}
}
