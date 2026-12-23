<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\MoveEpisodesIntoSeasonFolders;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Rename\RenameTemporaryEpisodeNames;
use App\Tasks\User\Rename\RenameTitleFoldersFromTemplate;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\ShortenFilenames;
use App\Tasks\User\Rename\StripSpecialCharacters;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Web\Presenters\SeriesRun;

/**
 * The runs that have not ended and change the file names of a series, or its `.plexmatch` file,
 * which an Episode Matching card and the Order tab say.
 *
 * A run belongs to a series when it was started on the series' folder, on a file in it, on a folder
 * that holds it, or on the whole library. A preview changes nothing, and a run whose start time is
 * still ahead is not supposed to run yet, so neither is named.
 */
class SeriesRuns
{
    /**
     * The tasks that give files other names or move them, which `SeriesRunsTest` holds complete. Join
     * Video Parts takes a file away, which Reorder Files queues after its rename.
     */
    private const array RENAMES = [
        RenameFilesInMediaManager::class,
        RenameToEpisodeOrder::class,
        RenameFiles::class,
        RenameFromTemplate::class,
        RenameFromMediaInfo::class,
        RenameTemporaryEpisodeNames::class,
        ShortenFilenames::class,
        StripSpecialCharacters::class,
        RenameTitleFoldersFromTemplate::class,
        SyncTitleFolderName::class,
        MoveEpisodesIntoSeasonFolders::class,
        MoveFiles::class,
        JoinVideoParts::class,
    ];

    /** The tasks that write or remove a series' `.plexmatch` file. */
    private const array HINTS = [WritePlexmatchFiles::class, RemovePlexmatchFiles::class];

    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry $tasks,
        private readonly MercurePublisher $publisher,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The runs of each of these series, the one that started or was queued first in front. They only
     * add a line to a card, so a failed read is logged and the cards are drawn without it.
     *
     * @param array<int, string> $folders The series' folders, by title ID.
     * @return array<int, list<SeriesRun>>
     */
    public function of(array $folders): array
    {
        $runs = [];
        foreach ($this->jobsOf([...self::RENAMES, ...self::HINTS], $folders) as [$job, $titleIds]) {
            foreach ($titleIds as $titleId) {
                $runs[$titleId][] = new SeriesRun($job->id, $this->tasks->labelFor($job->taskKey), $job->status === JobLifecycle::Queued->value);
            }
        }

        return $runs;
    }

    /**
     * When the first run that renames files of each of these series and asks the media servers to
     * scan them started, as the database stores a time. A run that asks them nothing owes no read.
     *
     * @param array<int, string> $folders
     * @return array<int, string>
     */
    public function renamingSince(array $folders): array
    {
        return $this->startsOf($this->jobsOf(self::RENAMES, $folders), static fn(TaskJob $job): bool => Cast::toBool($job->options['ask_connections_to_rescan'] ?? true, true));
    }

    /**
     * When the first library scan that still works started, for every one of these series, because a
     * scan learns of the renames Sonarr or a person made, and records the reads they need at its end.
     *
     * @param array<int, string> $folders
     * @return array<int, string>
     */
    public function scanningSince(array $folders): array
    {
        $scans = $this->activeOf(array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $this->tasks->scanFamily()));

        return $this->startsOf(array_map(static fn(TaskJob $job): array => [$job, array_keys($folders)], $scans), static fn(TaskJob $job): bool => true);
    }

    /** The line of a run that was just queued. */
    public function started(string $taskClass, int $jobId): SeriesRun
    {
        return new SeriesRun($jobId, $this->tasks->labelFor($this->tasks->keyFor($taskClass)), true);
    }

    /** Tells every open page that a run was started on a series, so each draws the series' card with its line. */
    public function announce(int $titleId, int $jobId): void
    {
        $this->publisher->publishEvent(MercureTopics::tasks(), new ProviderMatchesChangedEvent([$titleId], redraw: true, runId: $jobId))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param list<class-string> $taskClasses
     * @param array<int, string> $folders
     * @return list<array{TaskJob, list<int>}>
     */
    private function jobsOf(array $taskClasses, array $folders): array
    {
        $found = [];
        foreach ($folders === [] ? [] : $this->activeOf(array_map($this->tasks->keyFor(...), $taskClasses)) as $job) {
            $titleIds = $job->isDryRun() ? [] : self::covered($job, $folders);
            if ($titleIds !== []) {
                $found[] = [$job, $titleIds];
            }
        }

        return $found;
    }

    /**
     * @param list<string> $taskKeys
     * @return list<TaskJob>
     */
    private function activeOf(array $taskKeys): array
    {
        $read = $this->jobs->listDueNowOf($taskKeys)->log($this->resultHandler, __METHOD__);

        return $read->isSuccess() ? $read->getValue() : [];
    }

    /**
     * The series a run was started on. A run whose list could not be read names none.
     *
     * @param array<int, string> $folders
     * @return list<int>
     */
    private static function covered(TaskJob $job, array $folders): array
    {
        if ($job->targetCount === 0) {
            return array_keys($folders);
        }
        $covered = [];
        foreach ($job->targetPaths as $path) {
            foreach ($folders as $titleId => $folder) {
                if ($folder !== '' && ($path === $folder || str_starts_with($path, $folder . '/') || str_starts_with($folder, rtrim($path, '/') . '/'))) {
                    $covered[$titleId] = true;
                    unset($folders[$titleId]);
                }
            }
            if ($folders === []) {
                break;
            }
        }

        return array_keys($covered);
    }

    /**
     * @param list<array{TaskJob, list<int>}> $runs
     * @param \Closure(TaskJob): bool $counts
     * @return array<int, string>
     */
    private function startsOf(array $runs, \Closure $counts): array
    {
        $since = [];
        foreach ($runs as [$job, $titleIds]) {
            if ($job->startedAt === null || $job->startedAt === '' || !$counts($job)) {
                continue;
            }
            foreach ($titleIds as $titleId) {
                $since[$titleId] = min($since[$titleId] ?? $job->startedAt, $job->startedAt);
            }
        }

        return $since;
    }
}
