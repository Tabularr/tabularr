<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;

/**
 * The libraries whose first scan a failed or canceled scan cut off, or a scan that completed with
 * errors left unstamped, so a person learns that it did not finish and can start it again.
 *
 * A path's first scan has started once a library scan indexed a file there, and it has finished
 * once a walk of the whole path stamped it. A first scan that a restart, a crash, or a cancel
 * stops in between leaves the path started and unstamped, and then nothing holds the scans that
 * Sonarr, Radarr, the folder watcher, or a schedule queue, so nothing else would say that the
 * library is only partly read. This reads which libraries are in that state and which a scan
 * that just ended reached. It queues and runs nothing. See docs/LIBRARY_SCAN_CONTRACT.md
 * "A first scan that did not finish".
 *
 * It is a class rather than a final one, because the tests of the job lifecycle stand it in.
 */
readonly class UnfinishedFirstScans
{
    public function __construct(
        private LibraryFirstScans $firstScans,
        private TaskJobRepository $jobs,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The sentence a failed or canceled scan's message ends with, naming the libraries whose
     * first scan it leaves unfinished.
     *
     * @param list<array{id: int, name: string}> $libraries
     * @return non-empty-string
     */
    public static function jobSentence(array $libraries): string
    {
        $one = count($libraries) === 1;

        return sprintf(
            'The first scan of the %s %s did not finish, so Tabularr has not read all of %s files yet. Press the Start First Scan Again button on the Media Table or on the Libraries page in Settings to read the rest.',
            LibraryFirstScans::namesOf($libraries),
            $one ? 'library' : 'libraries',
            $one ? 'its' : 'their',
        );
    }

    /**
     * The libraries to name on the Media Table and on the Libraries page in Settings, in name
     * order: each with a path whose first scan has started and not finished, which a scan that
     * ended failed, canceled, or completed with errors reached after that first scan started. A
     * scan that completed with errors is read, because a root it could not open stays started
     * and unstamped. A library a queued or
     * running scan will walk in full is left out, because that scan is the first scan again.
     *
     * @return Result<list<array{id: int, name: string}>>
     */
    public function libraries(): Result
    {
        $paths = $this->firstScans->unfinishedPaths()->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return $paths;
        }
        if ($paths->getValue() === []) {
            return self::named([]);
        }
        $since = min(array_column($paths->getValue(), 'started_at'));
        $ended = $this->jobs->scansEndedShortSince($since)->log($this->resultHandler, __METHOD__);
        if ($ended->isFailure()) {
            return $ended;
        }
        if ($ended->getValue() === []) {
            return self::named([]);
        }
        // The runs the watcher and the triggers queue are left out, because they read the
        // folders that changed, and thousands of them can wait while a first scan is owed. A
        // scheduled scan is read, because it walks whole libraries.
        $active = $this->jobs->listActiveJobsNotTriggeredBy([
            TaskQueueRepository::WATCH_TRIGGER,
            TaskQueueRepository::RECENT_CHANGES_TRIGGER,
            Trigger::SOURCE_BAZARR,
            ...ConnectionRole::MediaManager->types(),
        ])->log($this->resultHandler, __METHOD__);
        if ($active->isFailure()) {
            return $active;
        }

        $libraries = [];
        foreach ($paths->getValue() as $path) {
            $cutOff = array_any(
                $ended->getValue(),
                static fn(TaskJob $job): bool => ($job->finishedAt ?? '') >= $path['started_at'] && self::reaches($job, $path, wholePath: false),
            );
            if (!$cutOff || array_any($active->getValue(), fn(TaskJob $job): bool => $this->isScan($job) && self::reaches($job, $path, wholePath: true))) {
                continue;
            }
            $libraries[$path['library_id']] = ['id' => $path['library_id'], 'name' => $path['name']];
        }

        return self::named(array_values($libraries));
    }

    /**
     * The sentence to add to the message of run `$jobId`, which has just ended with `$status`,
     * or null when it is not a scan that ended failed or canceled, or when it reached no library
     * whose first scan has started and not finished.
     */
    public function jobNote(int $jobId, string $status): ?string
    {
        if ($status !== JobLifecycle::Failed->value && $status !== JobLifecycle::Canceled->value) {
            return null;
        }
        $job = $this->jobs->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure() || !$this->isScan($job->getValue())) {
            return null;
        }
        $paths = $this->firstScans->unfinishedPaths()->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return null;
        }

        $libraries = [];
        foreach ($paths->getValue() as $path) {
            if (self::reaches($job->getValue(), $path, wholePath: false)) {
                $libraries[$path['library_id']] = ['id' => $path['library_id'], 'name' => $path['name']];
            }
        }

        return $libraries === [] ? null : self::jobSentence(array_values($libraries));
    }

    private function isScan(TaskJob $job): bool
    {
        return $this->taskRegistry->get($job->taskKey)?->getScanPreset() !== null;
    }

    /**
     * Whether `$job` reaches `$path`. A job with folders reaches a path that holds one of them
     * or lies in one, and with `$wholePath` only a path that lies in one, because only that
     * job walks all of it. A job without folders reaches the libraries it names, or every
     * library when it names none.
     *
     * @param array{library_id: int, name: string, path: string, started_at: string} $path
     */
    private static function reaches(TaskJob $job, array $path, bool $wholePath): bool
    {
        if ($job->targetPaths !== []) {
            return array_any(
                $job->targetPaths,
                static fn(string $target): bool => PathNormalizer::isAncestorOrEqualOnDisk($target, $path['path'])
                    || (!$wholePath && PathNormalizer::isAncestorOrEqualOnDisk($path['path'], $target)),
            );
        }
        $libraryIds = TaskDefinition::libraryIds($job->options['library_ids'] ?? null);

        return $libraryIds === [] || in_array($path['library_id'], $libraryIds, true);
    }

    /**
     * @param list<array{id: int, name: string}> $libraries
     * @return Result<list<array{id: int, name: string}>>
     */
    private static function named(array $libraries): Result
    {
        /** @var Result<list<array{id: int, name: string}>> $result */
        $result = Result::successWithArray($libraries, 'Libraries whose first scan did not finish read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }
}
