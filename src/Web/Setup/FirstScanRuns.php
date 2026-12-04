<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * The runs the setup checklist's First Scan line is about. Only a scan that walks the files
 * counts, because no other run of the scan family finishes a first scan.
 */
final readonly class FirstScanRuns
{
    public function __construct(
        private LibraryFirstScans $firstScans,
        private TaskJobRepository $jobs,
        private TaskRegistry      $taskRegistry,
        private ResultHandler     $resultHandler,
    ) {}

    /**
     * The scan furthest along that reads a folder with no first scan yet, one at work before
     * one still waiting, or null when none runs or waits.
     */
    public function active(): ?TaskJob
    {
        $active = $this->jobs->listActiveJobs()->log($this->resultHandler, __METHOD__);
        $unstamped = $this->firstScans->unstampedPaths()->log($this->resultHandler, __METHOD__);
        if ($active->isFailure() || $unstamped->isFailure()) {
            return null;
        }
        $folders = array_column($unstamped->getValue(), 'path');
        $scanKeys = $this->scanKeys();
        $furthest = null;
        foreach ($active->getValue() as $job) {
            if (in_array($job->taskKey, $scanKeys, true) && self::reaches($job->targetPaths, $folders)
                && ($furthest === null || self::progressOf($job) >= self::progressOf($furthest))) {
                $furthest = $job;
            }
        }

        return $furthest;
    }

    /** The newest ended scan of a whole folder with no first scan yet, or null when none was run since the folder was added. */
    public function unfinished(): ?int
    {
        $unstamped = $this->firstScans->unstampedPaths()->log($this->resultHandler, __METHOD__);
        $ended = $this->jobs->endedRunsOf($this->scanKeys())->log($this->resultHandler, __METHOD__);
        if ($unstamped->isFailure() || $ended->isFailure()) {
            return null;
        }
        foreach ($ended->getValue() as $run) {
            foreach ($unstamped->getValue() as $folder) {
                if ($run['created_at'] >= $folder['created_at'] && self::covers($run['target_paths'], $folder['path'])) {
                    return $run['id'];
                }
            }
        }

        return null;
    }

    /** The scan that finished the last first scan, or null when its run is gone. */
    public function finished(): ?int
    {
        $last = $this->firstScans->lastStamped()->log($this->resultHandler, __METHOD__);
        if ($last->isFailure() || $last->getValue() === []) {
            return null;
        }
        ['path' => $path, 'stamped_at' => $stampedAt] = $last->getValue();
        $ended = $this->jobs->endedRunsOf($this->scanKeys(), $stampedAt)->log($this->resultHandler, __METHOD__);
        if ($ended->isFailure()) {
            return null;
        }
        foreach ($ended->getValue() as $run) {
            if (self::covers($run['target_paths'], $path)) {
                return $run['id'];
            }
        }

        return null;
    }

    /** @return non-empty-list<string> The keys of the tasks whose runs walk the files. */
    private function scanKeys(): array
    {
        return array_map(fn(string $preset): string => $this->taskRegistry->scanKeyFor($preset), SettingsRegistry::SCHEDULE_SCAN_PRESETS);
    }

    /** @return array{int, bool} */
    private static function progressOf(TaskJob $job): array
    {
        return [$job->percent, $job->status !== JobLifecycle::Queued->value];
    }

    /**
     * Whether a scan of `$targets` reads one of `$folders`. A scan with no target reads them all.
     *
     * @param list<string> $targets
     * @param list<string> $folders
     */
    private static function reaches(array $targets, array $folders): bool
    {
        foreach ($targets as $target) {
            foreach ($folders as $folder) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($target, $folder) || PathNormalizer::isAncestorOrEqualOnDisk($folder, $target)) {
                    return true;
                }
            }
        }

        return $targets === [];
    }

    /**
     * Whether a scan of `$targets` reads all of `$folder`. A scan with no target does.
     *
     * @param list<string> $targets
     */
    private static function covers(array $targets, string $folder): bool
    {
        return $targets === [] || array_any($targets, static fn(string $target): bool => PathNormalizer::isAncestorOrEqualOnDisk($target, $folder));
    }
}
