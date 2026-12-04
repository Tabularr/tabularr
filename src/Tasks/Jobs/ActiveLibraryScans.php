<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Tasks\Execution\TaskRegistry;

/**
 * Whether a library scan runs or waits to run: Library Scan, Scan & Update, or Deep Scan &
 * Update, however it was started, the folder watcher's scans included.
 *
 * Read Detailed MediaInfo asks before each file and its schedule asks before each run, so the
 * detailed read never reads a drive a scan is reading. A scan that only waits counts too,
 * because it starts as soon as a worker is free.
 */
class ActiveLibraryScans
{
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /** @return Result<bool> */
    public function any(): Result
    {
        $active = $this->jobs->listActiveJobs();
        if ($active->isFailure()) {
            return $active;
        }
        $scanKeys = array_map(fn(string $preset): string => $this->taskRegistry->scanKeyFor($preset), SettingsRegistry::SCHEDULE_SCAN_PRESETS);
        foreach ($active->getValue() as $job) {
            if (in_array($job->taskKey, $scanKeys, true)) {
                return Result::successWithBool(true);
            }
        }

        return Result::successWithBool(false);
    }
}
