<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\MissingApiKeyText;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\RecentChanges\FeedConnections;
use App\Scheduling\Models\Schedule;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * Why the Get Recent Changes from Managers and Servers schedule is skipped this time, or an empty sentence when it runs.
 *
 * It skips while no connection has a change feed, and while a scan level covers a whole
 * library, because that scan reads what changed there itself. A skipped run moves no cursor,
 * so the next run reads every change the skipped one would have.
 */
final class RecentChangesScheduleSkips
{
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry $taskRegistry,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly FeedConnections $feedConnections,
    ) {}

    /** @return Result<string> */
    public function reasonFor(Schedule $schedule): Result
    {
        if (!$schedule->isSystem() || $schedule->systemKey !== ScheduleSeeder::RECENT_CHANGES) {
            return Result::successWithString('', '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->feedConnections->usable() === []) {
            $keyless = MissingApiKeyText::clause($this->feedConnections->keyless());

            return Result::successWithString('Skipped because ' . ($keyless !== '' ? $keyless : 'no media manager or media server connection is enabled') . '.');
        }

        $active = $this->jobs->listActiveJobs();
        if ($active->isFailure()) {
            return $active;
        }
        $scanKeys = array_map(fn(string $preset): string => $this->taskRegistry->scanKeyFor($preset), SettingsRegistry::SCHEDULE_SCAN_PRESETS);
        $roots = $this->libraryRoots();
        foreach ($active->getValue() as $job) {
            if (in_array($job->taskKey, $scanKeys, true) && $this->coversALibrary($job->targetPaths, $roots)) {
                return Result::successWithString('Skipped while a library scan is active.');
            }
        }

        return Result::successWithString('', '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a scan's targets name a whole library. No targets is a scan of every library.
     *
     * @param list<string> $targets
     * @param list<string> $roots
     */
    private function coversALibrary(array $targets, array $roots): bool
    {
        if ($targets === []) {
            return true;
        }
        foreach ($targets as $target) {
            foreach ($roots as $root) {
                if (PathNormalizer::isAncestorOrEqualOnDisk(PathNormalizer::normalize($target), $root)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function libraryRoots(): array
    {
        $roots = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                $roots[] = PathNormalizer::normalize($libraryPath->path);
            }
        }

        return $roots;
    }
}
