<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\MissingApiKeyText;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\LibraryRepository;
use App\Scheduling\Models\Schedule;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use DateTimeImmutable;

/**
 * Avoids scan overlap and routine work covered by a deep scan.
 *
 * A scheduled scan is skipped while a library's first scan is under way, and while a scan at
 * its level or higher is active or queued over all of its folders, whatever its interval mode.
 * The levels are Library Scan, Scan & Update and Deep Scan & Update, in that order. A run queued
 * behind a scan that covers it would only read again what that scan is reading, and a run
 * queued behind a narrower scan, such as a watch scan, still has folders of its own to read.
 */
class ScanScheduleSkips
{
    /** The scheduled scan levels, by the preset each runs, with the name a skip line gives. */
    private const array LEVELS = [
        'scan'                 => [1, 'Library Scan'],
        'scan-and-update'      => [2, 'Scan & Update'],
        'deep-scan-and-update' => [3, 'Deep Scan & Update'],
    ];

    public function __construct(
        private readonly ScheduleRepository $schedules,
        private readonly TaskJobRepository $jobs,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ProviderAvailability $providerAvailability,
        private readonly LibraryFirstScans $firstScans,
        private readonly LibraryRepository $libraries,
    ) {}

    /** @return Result<string> A skip sentence, or an empty string when the schedule runs. */
    public function reasonFor(Schedule $schedule, DateTimeImmutable $now): Result
    {
        $level = $this->levelOf($schedule->taskKey, $schedule->options);
        if ($level !== null) {
            $overlap = $this->activeScanReason($schedule, $level[0]);
            if ($overlap->isFailure() || $overlap->getValue() !== '') {
                return $overlap;
            }
        }
        if ($schedule->isSystem() && $schedule->systemKey === ScheduleSeeder::METADATA_PROVIDER_REFRESH
            && array_intersect(ConnectionRole::MetadataProvider->types(), $this->providerAvailability->connectionTypes()) === []) {
            $keyless = MissingApiKeyText::clause($this->providerAvailability->keylessConnections(ConnectionRole::MetadataProvider->types()));

            return Result::successWithString('Skipped because ' . ($keyless !== '' ? $keyless : 'no metadata provider connection is enabled') . '.');
        }
        if ($schedule->isSystem() && $schedule->systemKey === 'scan-and-update') {
            // An active Deep Scan & Update holds this back through the level rule above, so
            // only when its folders cover the schedule's.
            $enabled = $this->schedules->listEnabled()->log($this->resultHandler, __METHOD__);
            if ($enabled->isFailure()) {
                return $enabled;
            }
            // A deep run already past due is left out. It may be a run missed while the app
            // was down that is never made up. One due in the same tick fires first, because
            // listEnabled() orders by name, and the level rule above then reads its job.
            $windowEnd = $now->getTimestamp() + SettingsRegistry::SCHEDULE_DEEP_SUPERSEDES_WINDOW_HOURS * 3600;
            foreach ($enabled->getValue() as $deep) {
                $due = DbClock::parse($deep->nextDueAt);
                if ($deep->isSystem() && $deep->systemKey === 'deep-scan-and-update' && $due !== null && $due >= $now->getTimestamp() && $due <= $windowEnd) {
                    return Result::successWithString(NameMark::fromStars('Skipped for *Deep Scan & Update* due ') . $deep->nextDueAt . ' UTC.');
                }
            }
        }
        return Result::successWithString('');
    }

    /**
     * Why a scheduled scan at `$level` waits for the active scans, or an empty string. A first
     * scan of any library holds back every scheduled scan, and an active or queued scan at the
     * same level or higher holds back one whose folders it all covers.
     *
     * @return Result<string>
     */
    private function activeScanReason(Schedule $schedule, int $level): Result
    {
        $active = $this->jobs->listActiveJobs()->log($this->resultHandler, __METHOD__);
        if ($active->isFailure()) {
            return $active;
        }
        $scans = [];
        foreach ($active->getValue() as $job) {
            $jobLevel = $this->levelOf($job->taskKey, $job->options);
            if ($jobLevel === null) {
                continue;
            }
            $folders = $this->foldersOf($job);
            if ($folders->isFailure()) {
                return $folders;
            }
            $scans[] = [$job, $jobLevel, $folders->getValue()['folders']];
        }
        if ($scans === []) {
            return Result::successWithString('');
        }
        $unstamped = $this->firstScans->unstampedPaths()->log($this->resultHandler, __METHOD__);
        if ($unstamped->isFailure()) {
            return $unstamped;
        }
        foreach ($scans as [$job, $jobLevel, $folders]) {
            foreach ($unstamped->getValue() as $path) {
                if (self::overlaps($path['path'], $folders)) {
                    return Result::successWithString(sprintf('Skipped while the first scan of %s is under way, job #%d.', $path['name'], $job->id));
                }
            }
        }
        $scheduleFolders = $schedule->targetPaths !== [] ? $schedule->targetPaths : null;
        foreach ($scans as [$job, $jobLevel, $folders]) {
            if ($jobLevel[0] < $level) {
                continue;
            }
            if ($folders !== null && $scheduleFolders === null) {
                // A schedule with no folders reads every library, so a scan that names folders
                // covers it only when those folders hold every library path.
                $paths = $this->libraries->listActivePaths()->log($this->resultHandler, __METHOD__);
                if ($paths->isFailure()) {
                    return $paths;
                }
                $scheduleFolders = array_values($paths->getValue());
            }
            if (self::covers($folders, $scheduleFolders ?? [])) {
                return Result::successWithString(sprintf('Skipped while %s job #%d covers its folders.', $jobLevel[1], $job->id));
            }
        }

        return Result::successWithString('');
    }

    /**
     * The scan level of a task and its options, or null for a task that is not one of the
     * three scheduled scan levels, such as Get Latest from Plex.
     *
     * @param array<string, mixed> $options
     * @return array{int, string}|null
     */
    private function levelOf(string $taskKey, array $options): ?array
    {
        $preset = $this->taskRegistry->get($taskKey)?->getScanPreset();
        if ($preset === null) {
            return null;
        }
        $gates = is_string($options['scan_gates'] ?? null) ? trim($options['scan_gates']) : '';

        return self::LEVELS[$gates !== '' ? $gates : $preset] ?? null;
    }

    /**
     * The folders an active scan reads, as the scan task resolves them: the folders it names,
     * else the live paths of the libraries its `library_ids` option names, else null for every
     * library. Libraries with no live path give an empty list, a scan of nothing.
     *
     * @return Result<array{folders: list<string>|null}>
     */
    private function foldersOf(TaskJob $job): Result
    {
        if ($job->targetPaths !== []) {
            return Result::successWithArray(['folders' => $job->targetPaths]);
        }
        $libraryIds = TaskDefinition::libraryIds($job->options['library_ids'] ?? null);
        if ($libraryIds === []) {
            return Result::successWithArray(['folders' => null]);
        }
        $paths = $this->libraries->listActivePaths($libraryIds)->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return $paths;
        }

        return Result::successWithArray(['folders' => array_values($paths->getValue())]);
    }

    /**
     * Whether `$path` and one of `$folders` hold each other. Null folders are every library, so
     * they hold any path, and an empty list holds none.
     *
     * @param list<string>|null $folders
     */
    private static function overlaps(string $path, ?array $folders): bool
    {
        if ($folders === null) {
            return true;
        }
        $path = PathNormalizer::normalize($path);
        foreach ($folders as $folder) {
            $folder = PathNormalizer::normalize($folder);
            if ($path !== '' && $folder !== '' && (PathNormalizer::isDescendantOrSelf($path, $folder) || PathNormalizer::isDescendantOrSelf($folder, $path))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every folder of `$folders` is a folder of `$scan` or under one. A null scan is
     * every library, so it covers any list.
     *
     * @param list<string>|null $scan
     * @param list<string> $folders
     */
    private static function covers(?array $scan, array $folders): bool
    {
        if ($scan === null) {
            return true;
        }
        foreach ($folders as $folder) {
            $held = false;
            foreach ($scan as $root) {
                if (PathNormalizer::isDescendantOrSelf($folder, $root)) {
                    $held = true;
                    break;
                }
            }
            if (!$held) {
                return false;
            }
        }

        return true;
    }
}
