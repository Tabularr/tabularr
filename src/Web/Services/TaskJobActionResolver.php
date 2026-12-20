<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MetadataLocks\FieldLockRepository;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Plans\ImportPlan;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\ShortenFilenames;
use App\Web\Models\TaskJobActions;

/**
 * Answers "which per-job actions are live?" for a whole dashboard page in one batched
 * query per gated action, rather than one lookup per row. Undo Rename asks only when the
 * page holds a finished rename.
 *
 * A failed LOG lookup degrades to "not available": captured output either exists
 * or it does not, so a dimmed button the user can re-enable by refreshing is a
 * smaller lie than a live-looking one that opens an empty modal.
 *
 * The monitor is not gated. See {@see TaskJobActions::monitorMode()}. Both its bodies
 * render an honest empty state, and the data that would gate it is written by the run's
 * own emits, so a run that has not reported yet and one with nothing to report are the
 * same answer from here. Which body it opens is a
 * different question, and the one place the task's own declaration outranks the
 * data: a user-scope task works file by file from its first second, so it gets
 * the file body before it has written a single row.
 */
final class TaskJobActionResolver
{
    /** What the Undo of a run that moved files into folders does beside the moves. */
    private const string MADE_FOLDERS_DETAIL = 'A folder the run made is removed once it is empty, and every other folder stays.';

    public function __construct(
        private readonly TaskFileHistoryRepository $taskFileHistoryRepository,
        private readonly TaskLogRepository         $taskLogRepository,
        private readonly TaskRegistry              $taskRegistry,
        private readonly ResultHandler             $resultHandler,
        private readonly TaskResultRepository      $taskResultRepository,
        private readonly FieldLockRepository       $fieldLocks,
    ) {}

    /**
     * @param list<TaskJob> ...$jobLists One or more job lists. The dashboard renders the
     *        active cards and the history page from separate queries, and resolving them
     *        together keeps this at one query per gated action for the whole render
     *        rather than one per row.
     */
    public function forJobs(array ...$jobLists): TaskJobActions
    {
        $jobIds = [];
        $perFileTasks = [];
        $liveLogs = [];
        $finishedRenames = [];
        $renameDetails = [];
        $titleFolderRuns = [];
        $finishedLocks = [];
        $withDeferred = [];
        $undoMoves = [];
        $endedByTask = [];
        // Which body a job's monitor opens with is answered from the task's declaration
        // first. See TaskJobActions::monitorMode(). A user task works file by file whether
        // or not it has written its first row. It is read from the in-memory registry, so
        // it costs no query, and an unregistered task key, from a run of a task since
        // removed, stays out of the map and falls back to the data-driven answer.
        foreach ($jobLists as $jobs) {
            foreach ($jobs as $job) {
                if ($job->id < 1) {
                    continue;
                }
                $jobIds[$job->id] = true;
                if (JobLifecycle::tryFrom($job->status)?->isActive() === true) {
                    $liveLogs[$job->id] = true;
                }
                $definition = $this->taskRegistry->get($job->taskKey);
                if ($definition?->getScope() === TaskDefinition::SCOPE_USER) {
                    $perFileTasks[$job->id] = true;
                    if (in_array($job->status, ['canceled', 'completed', 'completed_with_errors', 'failed'], true)) {
                        $endedByTask[$definition->getClassName()][] = $job->id;
                    }
                }
                if ($this->renamedFiles($job)) {
                    $finishedRenames[] = $job->id;
                    $renameDetails[$job->id] = $this->undoDetail($job);
                    if (in_array($this->taskRegistry->get($job->taskKey)?->getClassName(), RenameMoveList::MOVING_TASK_CLASSES, true)) {
                        $undoMoves[$job->id] = true;
                        $renameDetails[$job->id] = self::MADE_FOLDERS_DETAIL;
                    }
                    if (($this->taskRegistry->get($job->taskKey)?->getClassName() === RenameFromTemplate::class
                        && Cast::toBool($job->options[RenameFromTemplate::OPTION_RENAME_TITLE_FOLDERS] ?? false))
                        || ($this->taskRegistry->get($job->taskKey)?->getClassName() === ShortenFilenames::class
                        && Cast::toBool($job->options[ShortenFilenames::OPTION_SHORTEN_TITLE_FOLDER] ?? false))) {
                        $titleFolderRuns[$job->id] = true;
                    }
                }
                if ($this->lockedMetadata($job)) {
                    $finishedLocks[] = $job->id;
                }
                if ($job->resultDeferred > 0 && in_array($job->status, ['completed', 'completed_with_errors'], true)) {
                    $withDeferred[] = $job->id;
                }
            }
        }
        if ($jobIds === []) {
            return TaskJobActions::none();
        }

        $ids = array_keys($jobIds);

        // There is no third query asking whether this job has a stage checklist. The
        // monitor is offered unconditionally and the checklist body is the fallback, so the
        // answer cannot change the button. It would only choose between two panels the
        // file-history lookup already decides between.
        $historyResult = $this->taskFileHistoryRepository->jobIdsWithFileHistory($ids)
            ->log($this->resultHandler, __METHOD__);
        $logsResult = $this->taskLogRepository->jobIdsWithLogs($ids)
            ->log($this->resultHandler, __METHOD__);

        $withFileHistory = $historyResult->isSuccess() ? array_fill_keys($historyResult->getValue(), true) : [];

        // A finished rename with no move list either predates the list or lost it to the
        // history prune. Only the second has lost its file history too.
        $renameMoves = [];
        $prunedRenames = [];
        if ($finishedRenames !== []) {
            $movesResult = $this->taskResultRepository
                ->groupListLengths($finishedRenames, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, RenameMoveList::SIDECAR_OF_KEY)
                ->log($this->resultHandler, __METHOD__);
            $renameMoves = $movesResult->isSuccess() ? $movesResult->getValue() : [];
            foreach ($finishedRenames as $jobId) {
                if ($movesResult->isSuccess() && !isset($renameMoves[$jobId]) && !isset($withFileHistory[$jobId])) {
                    $prunedRenames[$jobId] = true;
                }
            }
        }

        // A Rename from Template run that also renamed title folders, and a Shorten Long Paths for
        // Windows run that had Sonarr or Radarr shorten them, keep those folders' new names through
        // their Undo, which gives the files their names back inside them, so the
        // confirmation says so, counted from the folders the run moved.
        $folderRuns = array_values(array_filter($finishedRenames, fn(int $jobId): bool => isset($titleFolderRuns[$jobId])));
        if ($folderRuns !== []) {
            $foldersResult = $this->taskResultRepository
                ->groupListLengths($folderRuns, RenameMoveList::GROUP_KEY, RenameMoveList::FOLDERS_KEY)
                ->log($this->resultHandler, __METHOD__);
            foreach ($foldersResult->isSuccess() ? $foldersResult->getValue() : [] as $jobId => $folders) {
                $renameDetails[$jobId] = trim(($renameDetails[$jobId] ?? '') . ' ' . self::foldersKeepTheirNames($folders));
            }
        }

        $lockUndos = [];
        if ($finishedLocks !== []) {
            $locksResult = $this->fieldLocks->countsOfRuns($finishedLocks)->log($this->resultHandler, __METHOD__);
            $lockUndos = $locksResult->isSuccess() ? $locksResult->getValue() : [];
        }

        // Read Detailed MediaInfo and Run Again is offered on a finished run that left files out
        // because they wait for their Detailed MediaInfo, which only a run with deferred files can.
        $detailedWaits = [];
        if ($withDeferred !== []) {
            $waitsResult = $this->taskFileHistoryRepository->detailedMediaInfoWaitCounts($withDeferred)->log($this->resultHandler, __METHOD__);
            $detailedWaits = $waitsResult->isSuccess() ? $waitsResult->getValue() : [];
        }

        // Retry Blocked is offered on a canceled or finished run of a task that works file by
        // file, counted with one read for each task on the page, because the task's declarations
        // say which of its reasons are blocked.
        $blockedFiles = [];
        foreach ($endedByTask as $taskClass => $endedIds) {
            $countsResult = $this->taskFileHistoryRepository->blockedCountsForJobs($endedIds, $taskClass)->log($this->resultHandler, __METHOD__);
            foreach ($countsResult->isSuccess() ? $countsResult->getValue() : [] as $jobId => $counts) {
                $blockedFiles[$jobId] = $counts->total();
            }
        }

        return new TaskJobActions(
            $withFileHistory,
            $liveLogs + ($logsResult->isSuccess() ? array_fill_keys($logsResult->getValue(), true) : []),
            $perFileTasks,
            $renameMoves,
            $prunedRenames,
            $renameDetails,
            $lockUndos,
            $detailedWaits,
            $undoMoves,
            $blockedFiles,
        );
    }

    /** Whether the job is a finished lock run. One that was killed counts, because what it locked is kept. */
    private function lockedMetadata(TaskJob $job): bool
    {
        return $this->taskRegistry->get($job->taskKey)?->getClassName() === LockMetadataInPlex::class
            && !JobLifecycle::isUnfinishedStatus($job->status)
            && !$job->isDryRun();
    }

    /** What the undo of a rename to an episode order, or of its undo, does beside the names. */
    private function undoDetail(TaskJob $job): string
    {
        $ofOrder = $this->taskRegistry->get($job->taskKey)?->getClassName() === RenameToEpisodeOrder::class;
        if (!$ofOrder && !Cast::toBool($job->planChoices()['renumbers'] ?? false)) {
            return '';
        }
        $history = Cast::toBool($ofOrder ? $job->options[RenameToEpisodeOrder::SAVE_WATCH_HISTORY] ?? true : $job->planChoices()['put_watch_history_back'] ?? false);

        return 'Files return to their previous season folders.' . ($history ? ' Watch history is put back by file.' : '');
    }

    /** The sentence that says the title folders a run renamed keep their new names after its Undo. */
    private static function foldersKeepTheirNames(int $folders): string
    {
        return $folders === 1
            ? 'The title folder the run renamed keeps its new name.'
            : 'The ' . CountFormatter::format($folders) . ' title folders the run renamed keep their new names.';
    }

    /**
     * Whether the job is a finished rename that changed at least one name for real. A run that was
     * stopped may have renamed files it did not count, so its move list answers. An import that
     * copied its files moved none, so it is no rename.
     */
    private function renamedFiles(TaskJob $job): bool
    {
        $class = $this->taskRegistry->get($job->taskKey)?->getClassName();

        return in_array($class, RenameMoveList::TASK_CLASSES, true)
            && ($class !== ImportFiles::class || Cast::toString($job->planChoices()['mode'] ?? '') === ImportPlan::MODE_MOVE)
            && !JobLifecycle::isUnfinishedStatus($job->status)
            && !$job->isDryRun()
            && ($job->resultChanged > 0 || in_array($job->status, [JobLifecycle::Failed->value, JobLifecycle::Canceled->value], true));
    }
}
