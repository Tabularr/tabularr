<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\NameMark;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;

/**
 * Keeps the scans nobody asked for out of a library path whose first scan has not started.
 *
 * A person who chose Later on Setup's First Scan step expects nothing to scan until they start
 * it, so the folder watcher, Get Recent Changes from Managers and Servers, a media manager's or Bazarr's trigger, and a
 * schedule queue no scan there. Run Now on a schedule is a person asking, so it is not held. A
 * path has started once it holds a stamp or a file row, or while a scan those sources did not
 * queue reaches it, which is the first scan itself.
 * See docs/LIBRARY_SCAN_CONTRACT.md "First scan".
 */
final readonly class FirstScanHold
{
    /** A schedule's run at its time, and the run that makes up for a time it missed. */
    private const array SCHEDULE_SOURCES = [ScheduledTaskLauncher::TRIGGER_SCHEDULE, ScheduledTaskLauncher::TRIGGER_CATCHUP];

    /** The trigger sources a scan is held from, besides the media manager types. */
    private const array HELD_SOURCES = [
        TaskQueueRepository::WATCH_TRIGGER,
        TaskQueueRepository::RECENT_CHANGES_TRIGGER,
        Trigger::SOURCE_BAZARR,
        ...self::SCHEDULE_SOURCES,
    ];

    public function __construct(
        private LibraryFirstScans $firstScans,
        private TaskJobRepository $jobs,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /** Whether a scan queued by `$triggerSource` waits for the first scan of the paths it reaches. */
    public static function holdsSource(string $triggerSource): bool
    {
        return in_array($triggerSource, self::heldSources(), true);
    }

    /**
     * Every trigger source whose scans wait for a first scan: the watcher, the change feeds, the
     * schedules, Bazarr, and each type of media manager.
     *
     * @return list<string>
     */
    private static function heldSources(): array
    {
        return [...self::HELD_SOURCES, ...ConnectionRole::MediaManager->types()];
    }

    /** Whether `$triggerSource` is a schedule's own run, which nobody pressed Run Now for. */
    public static function isScheduledRun(string $triggerSource): bool
    {
        return in_array($triggerSource, self::SCHEDULE_SOURCES, true);
    }

    /**
     * The line a scheduled scan writes into its task log about the libraries it left out.
     *
     * @param list<string> $names The names of the libraries that were left out.
     */
    public static function leftOutLine(array $names): string
    {
        $one = count($names) === 1;

        return sprintf(
            'This scheduled scan left out the %s %s, because %s not started. A scheduled scan reads a library only after its first scan has started, and you start that with the Start First Scan button on the Media Table or on the Libraries page in Settings.',
            ListWords::joined($names),
            $one ? 'library' : 'libraries',
            $one ? 'its first scan has' : 'their first scans have',
        );
    }

    /**
     * The live library paths whose first scan has not started, less those a scan a person,
     * Setup, a script, or the API queued is reaching now.
     *
     * @return Result<list<array{library_id: int, name: string, path: string}>>
     */
    public function notStartedPaths(): Result
    {
        $paths = $this->firstScans->notStartedPaths()->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure() || $paths->getValue() === []) {
            return $paths;
        }
        // Every active job that a held source did not queue, with no limit, because a first scan a
        // person queued can wait behind thousands of runs of the watcher. None of those runs can
        // start a first scan, so the read leaves them out and stays as short as the few other jobs.
        $active = $this->jobs->listActiveJobsNotTriggeredBy(self::heldSources())->log($this->resultHandler, __METHOD__);
        if ($active->isFailure()) {
            return $active;
        }

        $notStarted = [];
        foreach ($paths->getValue() as $path) {
            if (!array_any($active->getValue(), fn(TaskJob $job): bool => $this->startsTheFirstScanOf($job, $path))) {
                $notStarted[] = $path;
            }
        }

        return Result::successWithArray($notStarted, 'Library paths with no first scan started read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folders a scan queued by `$triggerSource` may still read: those that neither lie in
     * nor hold a library path whose first scan has not started. Any other source keeps every
     * folder, and so does a failed read, because a held scan is only ever a delay.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    public function foldersToScan(array $folders, string $triggerSource): array
    {
        if ($folders === [] || !self::holdsSource($triggerSource)) {
            return $folders;
        }
        $notStarted = $this->notStartedPaths();
        if ($notStarted->isFailure() || $notStarted->getValue() === []) {
            return $folders;
        }

        $kept = [];
        $heldLibraries = [];
        foreach ($folders as $folder) {
            $holding = array_values(array_filter(
                $notStarted->getValue(),
                static fn(array $path): bool => PathNormalizer::isAncestorOrEqualOnDisk($path['path'], $folder) || PathNormalizer::isAncestorOrEqualOnDisk($folder, $path['path']),
            ));
            if ($holding === []) {
                $kept[] = $folder;
                continue;
            }
            foreach ($holding as $path) {
                $heldLibraries[$path['library_id']] = ['id' => $path['library_id'], 'name' => $path['name']];
            }
        }
        $held = count($folders) - count($kept);
        if ($held > 0) {
            $this->logger->verbose(sprintf(
                '%s queued no scan of %s, because the first scan of %s has not started.',
                self::sourceName($triggerSource),
                CountFormatter::withNoun($held, 'folder', 'folders'),
                LibraryFirstScans::namesOf(array_values($heldLibraries)),
            ), LogCategory::forClass(self::class));
        }

        return $kept;
    }

    /**
     * The libraries `$folders` reach that have not started their first scan, in name order, or
     * none when the read failed.
     *
     * @param list<string> $folders
     * @return list<array{id: int, name: string}>
     */
    public function heldLibraries(array $folders): array
    {
        $notStarted = $this->notStartedPaths();
        $libraries = [];
        foreach ($notStarted->isSuccess() ? $notStarted->getValue() : [] as $path) {
            foreach ($folders as $folder) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($path['path'], $folder) || PathNormalizer::isAncestorOrEqualOnDisk($folder, $path['path'])) {
                    $libraries[$path['library_id']] = ['id' => $path['library_id'], 'name' => $path['name']];
                }
            }
        }

        return array_values($libraries);
    }

    /**
     * The sentence a held launch answers with, naming the libraries `$folders` reach that have
     * not started their first scan. A schedule's run names its task too, because the sentence
     * is the one record of a scheduled scan that started no run.
     *
     * @param list<string> $folders
     */
    public function heldMessage(array $folders, string $triggerSource = '', string $taskLabel = ''): string
    {
        $libraries = $this->heldLibraries($folders);
        $names = $libraries === [] ? 'this library' : LibraryFirstScans::namesOf($libraries);
        if (self::isScheduledRun($triggerSource)) {
            return sprintf(
                NameMark::fromStars('Skipped a scheduled run of %s, because the first scan of %s has not started. A scheduled scan waits until you press *Start First Scan* on the *Media Table* or on the *Libraries* page in *Settings*.'),
                $taskLabel,
                $names,
            );
        }

        return sprintf(
            NameMark::fromStars('No scan was queued, because the first scan of %s has not started. Start it on the *Media Table* or on the *Libraries* page in *Settings*.'),
            $names,
        );
    }

    /** What a log line calls the source that queued a held scan, as in "The folder watcher". */
    private static function sourceName(string $triggerSource): string
    {
        return match (true) {
            $triggerSource === TaskQueueRepository::WATCH_TRIGGER          => 'The folder watcher',
            $triggerSource === TaskQueueRepository::RECENT_CHANGES_TRIGGER => 'Get Recent Changes from Managers and Servers',
            self::isScheduledRun($triggerSource)                           => 'A schedule',
            default                                                        => 'A trigger from ' . ConnectionTypeCatalog::label($triggerSource),
        };
    }

    /** @param array{library_id: int, name: string, path: string} $path */
    private function startsTheFirstScanOf(TaskJob $job, array $path): bool
    {
        if (self::holdsSource($job->triggerSource) || $this->taskRegistry->get($job->taskKey)?->getScanPreset() === null) {
            return false;
        }
        if ($job->targetPaths !== []) {
            return array_any(
                $job->targetPaths,
                static fn(string $target): bool => PathNormalizer::isAncestorOrEqualOnDisk($target, $path['path']) || PathNormalizer::isAncestorOrEqualOnDisk($path['path'], $target),
            );
        }
        $libraryIds = TaskDefinition::libraryIds($job->options['library_ids'] ?? null);

        return $libraryIds === [] || in_array($path['library_id'], $libraryIds, true);
    }
}
