<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * The job a scan launch queued, from {@see LibraryScanService}.
 *
 * `deduplicated` says a queued scan already covered the folders and `jobId` names it,
 * `joined` says the folders went into a queued scan of the same kind, and `queuedOnly` says the
 * job waits behind a running scan.
 */
final readonly class ScanLaunch
{
    /**
     * @param list<string> $paths The folders the scan covers.
     * @param string $taskName The task's name on screen, such as `Get Latest from Plex`.
     */
    public function __construct(
        public int $jobId,
        public bool $deduplicated,
        public bool $queuedOnly,
        public array $paths,
        public string $taskName,
        public bool $joined = false,
    ) {}
}
