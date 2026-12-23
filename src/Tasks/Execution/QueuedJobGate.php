<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Background\WorkPause;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Jobs\PathHolds;
use App\Tasks\Jobs\RunReach;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Jobs\WholeLibraryFolders;

/**
 * Central authority for which queued job may run next, and for claiming it.
 *
 * Two independent drain paths depend on it, so their eligibility rules cannot drift apart:
 *
 *  - {@see TaskWorkerService}, where a finishing worker chains into the next eligible queued
 *    job and runs it in-process.
 *  - {@see TaskHandler}, which after queueing a job, and on any launch, first reconciles
 *    orphaned jobs and then bootstraps a fresh worker subprocess for each eligible queued
 *    job. That also self-heals a job stranded behind a crashed worker, because
 *    reconciliation frees the dead worker's path first.
 *
 * Eligibility mirrors the launch-time gates in {@see TaskHandler::launch()}:
 *   - allowDuplicateWhileRunning;
 *   - the per-task parallelLimit;
 *   - the global tasks.max_parallel_workers cap, which a task that runs beside every other
 *     task neither counts toward nor waits for, see {@see TaskRegistry::keysBesideEveryTask()};
 *   - the memory for a run of such a task, which {@see BackgroundTaskRoom} answers;
 *   - path exclusivity among mutating tasks only. Two tasks that edit or rename the same file may
 *     not run at once, because they would clobber each other's output, and a task on a folder
 *     takes turns with every task on what is under it, because it may move the file the other
 *     was given. A task on a whole library does so only when it renames, moves, or deletes its
 *     files. A file-safe task never contends, and neither does a dry run, except with another
 *     run on its own path. {@see PathHolds} and {@see RunReach} hold the rule.
 *
 * A run that waits for a path alone keeps its turn: no later run starts on a path that overlaps
 * its own. A rename of a whole library would otherwise wait for as long as small runs keep arriving
 * on its files. It gives up that turn while a run at work it waits for started
 * {@see SettingsRegistry::QUEUE_TURN_YIELD_SECONDS} ago or earlier, because a conversion of hours
 * would otherwise hold back every later run together with it. A run of a task that declares
 * `neverGoesAhead`, such as a conversion, stays behind it all the same, because a line of them that
 * overlap would keep the waiting run from starting for as long as the line takes, and it holds back
 * nothing but runs of such tasks while it does. Each run waits only for runs at work and for runs
 * queued before it, so no two runs ever wait for each other.
 *
 * The claim is an atomic `UPDATE ... WHERE status = 'queued'`, so two workers cannot claim
 * the same job, and it checks the task itself among its conflicts when the task allows one run
 * at a time, so two workers cannot start two of its runs either. A transient overshoot of a
 * larger parallelLimit is possible when two workers pass the count check for different jobs at
 * the same instant, and it self-corrects as jobs finish.
 */
class QueuedJobGate
{
    public function __construct(
        private readonly TaskQueueRepository $taskQueueRepository,
        private readonly TaskRegistry        $taskRegistry,
        private readonly Config            $config,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
        private readonly LibraryRepository $libraryRepository,
        private readonly BackgroundTaskRoom $backgroundRoom,
        private readonly ?WorkPause $workPause = null,
    ) {}

    /** @return string[] Every registered task key, system and user, which is the natural draining set. */
    public function allTaskKeys(): array
    {
        return array_keys($this->taskRegistry->all());
    }

    /**
     * Find the oldest queued job among $taskKeys that is eligible to run right now and claim
     * it atomically, moving it from queued to starting. It returns the claimed job, or null
     * when nothing is eligible or claimable.
     *
     * The queue is read a page at a time to its end, because the oldest waiting runs can all
     * be runs that must wait, such as the imports of a whole series behind the one run their
     * task allows at a time, and a run behind them that can start must still be found. A task
     * that cannot start now is judged once and left out of the later pages, so a long line of
     * its runs costs one page.
     *
     * Nothing is claimed while a package replaces the program or a database is compacted, see
     * {@see WorkPause}. The runs stay in the queue, and the new server, or the background runner's
     * next pass, starts them.
     *
     * @param string[] $taskKeys
     */
    public function claimNextEligible(array $taskKeys, int $workerPid): ?TaskJob
    {
        if ($this->workPause?->reason() !== null) {
            return null;
        }

        // Running counts grouped by task key, fetched once before the loop rather than with a
        // countRunningByTaskKey call per queued job, which produced 90 identical queries in
        // one request. The map may be a few milliseconds stale, and the atomic claim below
        // remains the authority. A failed fetch makes every job ineligible for this sweep
        // rather than reading as zero running, because treating an error as an empty map
        // could launch a duplicate of a running task.
        $runningByTaskKey = $this->fetchRunningCountsByTaskKey();
        if ($runningByTaskKey === null) {
            return null;
        }

        // Conflicts are resolved once per task key for this sweep. Each lookup rebuilds the
        // registry, about 1.6 ms, and a sweep reads every queued job.
        /** @var array<string, list<string>> $conflictsByTaskKey */
        $conflictsByTaskKey = [];
        /** @var array<string, bool> $mayStartByTaskKey Whether the task's own limits let one more run start. */
        $mayStartByTaskKey = [];
        /** @var array<string, bool> $waitsForMemory Whether the memory holds a run back, by its task and origin. */
        $waitsForMemory = [];
        $capHasRoom = null;
        $besideKeys = $this->taskRegistry->keysBesideEveryTask();
        $launcher = null;
        // The paths of the runs at work, read once for the sweep, and those of the earlier runs
        // that wait for a path and keep their turn.
        $held = null;
        $heldForLong = null;
        $waiting = new PathHolds();
        // The paths of the earlier runs that wait and gave up their turn, behind which only the
        // runs of a task that never goes ahead stay.
        $gaveUpTurn = new PathHolds();
        $libraries = null;
        $remainingTaskKeys = array_values($taskKeys);
        $afterId = 0;

        while ($remainingTaskKeys !== []) {
            $queuedResult = $this->taskQueueRepository->listQueuedJobsByTaskKeys($remainingTaskKeys, SettingsRegistry::QUEUE_DRAIN_PAGE_SIZE, $afterId)
                ->log($this->resultHandler, __METHOD__);
            if ($queuedResult->isFailure()) {
                return null;
            }
            $page = $queuedResult->getValue();

            foreach ($page as $job) {
                if (!$job instanceof TaskJob) {
                    continue;
                }
                $afterId = max($afterId, $job->id);

                $definition = $this->taskRegistry->get($job->taskKey);
                if ($definition === null) {
                    continue;
                }
                $conflictingTaskKeys = $conflictsByTaskKey[$job->taskKey] ??= $this->taskRegistry->conflictingTaskKeys($definition);

                $mayStartByTaskKey[$job->taskKey] ??= $this->taskMayStart($job->taskKey, $definition, $runningByTaskKey, $conflictingTaskKeys);
                if (!$mayStartByTaskKey[$job->taskKey]) {
                    continue;
                }

                // The global cap holds for every task but one that runs beside every other
                // task, so under a full cap the sweep goes on only for the runs of such a task.
                $capHasRoom ??= $this->workerCapHasRoom($besideKeys);
                if (!$capHasRoom && !in_array($job->taskKey, $besideKeys, true)) {
                    $remainingTaskKeys = array_values(array_intersect($remainingTaskKeys, $besideKeys));
                    if ($remainingTaskKeys === []) {
                        return null;
                    }
                    continue;
                }

                $kind = $job->taskKey . '|' . $job->origin;
                $waitsForMemory[$kind] ??= $this->waitsForMemory($job->taskKey, $job->origin, $capHasRoom);
                if ($waitsForMemory[$kind]) {
                    continue;
                }

                $reach = null;
                if ($definition->mutatesFiles()) {
                    $libraries ??= $this->wholeLibraryFolders();
                    $reach = RunReach::of($definition, $job->options, $libraries);
                    $held ??= $this->heldPaths($libraries);
                    if ($held === null || $job->targetPathsUnread()) {
                        return null;
                    }
                    $waitsForWork = $held->holderOf($job->targetPaths, $reach) !== null;
                    $staysBehind = $definition->neverGoesAhead() && $gaveUpTurn->holderOf($job->targetPaths, $reach) !== null;
                    if ($waitsForWork || $staysBehind || $waiting->holderOf($job->targetPaths, $reach) !== null) {
                        // When the long runs cannot be read, the run keeps its turn, as it does
                        // while there are none.
                        if ($waitsForWork) {
                            $heldForLong ??= $this->heldPaths($libraries, self::longSince()) ?? new PathHolds();
                        }
                        $keepsTurn = !$staysBehind && (!$waitsForWork || $heldForLong->holderOf($job->targetPaths, $reach) === null);
                        ($keepsTurn ? $waiting : $gaveUpTurn)->hold($job->id, $job->targetPaths, $reach);
                        continue;
                    }
                }

                // A mutating task claims the job and its path locks in one atomic
                // transaction, so two workers cannot both start on the same path. The path
                // check above is a cheap pre-filter, and this claim is the arbiter that
                // closes the check-then-act race. A file-safe task never contends, so it takes
                // the plain row claim.
                //
                // The claim records this process as the run's launcher, so a run whose
                // launcher stops before it starts a worker is queued again at the next sweep of
                // orphaned runs. The mark is read once per drain, because on macOS it costs a
                // subprocess.
                $launcher ??= ProcessIdentity::current();
                $claimChecks = self::claimChecks($job->taskKey, $definition, $conflictingTaskKeys);
                $claimResult = $reach !== null
                    ? $this->taskQueueRepository->claimQueuedJobWithPathLocks($job->id, $workerPid, $job->targetPaths, $claimChecks, $launcher, $reach)
                        ->log($this->resultHandler, __METHOD__)
                    : $this->taskQueueRepository->claimQueuedJob($job->id, $workerPid, $claimChecks, $launcher)
                        ->log($this->resultHandler, __METHOD__);
                if ($claimResult->isFailure() || !$claimResult->getValue()) {
                    // The race went to another worker, or a live mutating job holds the file by
                    // database arbitration, so the next queued job is tried.
                    if ($reach !== null) {
                        $waiting->hold($job->id, $job->targetPaths, $reach);
                    }
                    continue;
                }

                // A run that waited in the queue since an earlier version of the options starts
                // with them as this version reads them, and its record keeps what it ran with.
                if ($job->optionsVersion !== null && $job->optionsVersion < TaskOptionHistory::VERSION) {
                    $this->taskQueueRepository->settleStartingOptions($job->id, $job->options)->log($this->resultHandler, __METHOD__);
                }

                $this->logger->debug(sprintf(
                    'Claimed queued job #%d for task %s (worker_pid=%d).',
                    $job->id,
                    $job->taskKey,
                    $workerPid,
                ), LogCategory::forClass(self::class));

                return $job;
            }

            if (count($page) < SettingsRegistry::QUEUE_DRAIN_PAGE_SIZE) {
                break;
            }
            $remainingTaskKeys = array_values(array_filter(
                $remainingTaskKeys,
                static fn(string $taskKey): bool => $mayStartByTaskKey[$taskKey] ?? true,
            ));
        }

        return null;
    }

    /**
     * The tasks whose starting or running runs the atomic claim checks: the task's conflicts, and
     * the task itself when it allows one run at a time.
     *
     * The running counts the sweep reads come a moment before the claim, so two launches of such
     * a task at the same instant both read none of its runs and both passed the parallel limit,
     * and two purges of one library ran at once, each taking half of it. In the claim the check
     * is one statement with the update, which SQLite runs one writer at a time, so the second
     * launch finds the first run starting and waits. A task that allows several runs at once is
     * left to the count, which can let one run too many start in such a moment.
     *
     * @param list<string> $conflictingTaskKeys
     * @return list<string>
     */
    private static function claimChecks(string $taskKey, TaskDefinition $definition, array $conflictingTaskKeys): array
    {
        if ($definition->allowDuplicateWhileRunning() && $definition->getParallelLimit() > 1) {
            return $conflictingTaskKeys;
        }

        return array_values(array_unique([...$conflictingTaskKeys, $taskKey]));
    }

    /**
     * Running worker counts by task key, or null on failure so the caller skips the whole
     * sweep. A failure means not eligible, decided once rather than per job.
     *
     * @return array<string, int>|null
     */
    private function fetchRunningCountsByTaskKey(): ?array
    {
        $result = $this->taskQueueRepository->summarizeRunningByTaskKey()
            ->log($this->resultHandler, __METHOD__);
        return $result->isSuccess() ? $result->getValue() : null;
    }

    /**
     * Whether the task's own limits let one more of its runs start now, under the same rules
     * TaskHandler applies at launch time: no conflicting task runs, no other run of it is
     * active unless it allows that, and its parallel limit has room. The answer holds for
     * every queued run of the task in one sweep.
     *
     * @param array<string, int> $runningByTaskKey Pre-fetched grouped running counts, so the
     *        check reads from a map instead of issuing a query per queued job.
     * @param list<string> $conflictingTaskKeys Tasks whose starting or running jobs block this one.
     */
    private function taskMayStart(string $taskKey, TaskDefinition $definition, array $runningByTaskKey, array $conflictingTaskKeys): bool
    {
        foreach ($conflictingTaskKeys as $conflictingTaskKey) {
            if (($runningByTaskKey[$conflictingTaskKey] ?? 0) > 0) {
                return false;
            }
        }

        $runningCount = $runningByTaskKey[$taskKey] ?? 0;

        if (!$definition->allowDuplicateWhileRunning() && $runningCount > 0) {
            return false;
        }

        return $runningCount < $definition->getParallelLimit();
    }

    /**
     * Whether `tasks.max_parallel_workers` leaves room for one more worker. A count that
     * cannot be read answers no, so a transient error never starts a worker past the cap.
     *
     * @param list<string> $besideKeys The tasks whose runs take no place under the cap.
     */
    private function workerCapHasRoom(array $besideKeys): bool
    {
        $maxWorkers = $this->config->maxParallelTasks();
        if ($maxWorkers <= 0) {
            return true;
        }
        $totalResult = $this->taskQueueRepository->countTotalRunningWorkers($besideKeys)
            ->log($this->resultHandler, __METHOD__);

        return $totalResult->isSuccess() && $totalResult->getValue() < $maxWorkers
            && $this->backgroundRoom->hasPlace($totalResult->getValue(), $maxWorkers);
    }

    /**
     * Whether a run of this task from this origin waits because of the memory, as
     * {@see BackgroundTaskRoom} answers it: a run that Tabularr starts by itself of a task that runs
     * beside every other one waits for room, a run a person started of such a task takes its turn
     * as any run a person starts, and a run no person started leaves such a task the turn it is due.
     *
     * @param bool|null $capHasRoom Whether `tasks.max_parallel_workers` leaves a place, when the caller knows.
     */
    public function waitsForMemory(string $taskKey, string $origin, ?bool $capHasRoom = null): bool
    {
        if ($this->backgroundRoom->asks($taskKey, $origin)) {
            return !$this->backgroundRoom->mayStart($taskKey);
        }
        $besideKeys = $this->taskRegistry->keysBesideEveryTask();
        if (!in_array($taskKey, $besideKeys, true)) {
            return $this->backgroundRoom->keepsWaiting($taskKey, $origin);
        }
        if ($capHasRoom === true) {
            return false;
        }
        $others = $this->taskQueueRepository->countTotalRunningWorkers($besideKeys)->log($this->resultHandler, __METHOD__);

        return $others->isSuccess() && !$this->backgroundRoom->hasPlace($others->getValue(), $this->config->maxParallelTasks());
    }

    /** Whether a run of this task from this origin is one that Tabularr starts by itself once there is memory for it. */
    public function startsByItself(string $taskKey, string $origin): bool
    {
        return $this->backgroundRoom->asks($taskKey, $origin);
    }

    /**
     * Moves the start of each run of a task that runs beside every other one, which Tabularr
     * started by itself, whose start comes before the next look and which has no memory to start in
     * then, as a run held for the end of the startup wait can find. It waits with a start time
     * ahead, so it has no card in Active Now, see {@see \App\Tasks\Jobs\StartTimeWait}.
     *
     * @return array<int, string> the task key of each run that was shown as waiting to run, by the run's ID
     */
    public function postponeRunsWithoutMemory(): array
    {
        $shown = [];
        foreach ($this->backgroundRoom->runsWithoutRoom(SettingsRegistry::BACKGROUND_TASK_POSTPONE_AHEAD_SECONDS) as $jobId => [$taskKey, $isDue]) {
            $moved = $this->taskQueueRepository->postponeStart($jobId, DbClock::fromTimestamp(time() + SettingsRegistry::BACKGROUND_TASK_POSTPONE_SECONDS))
                ->log($this->resultHandler, __METHOD__);
            if ($isDue && $moved->isSuccess() && $moved->getValue() > 0) {
                $shown[$jobId] = $taskKey;
            }
        }

        return $shown;
    }

    /** The folders of the libraries, or none when they cannot be read, so that every run on a folder holds what is under it. */
    private function wholeLibraryFolders(): WholeLibraryFolders
    {
        $folders = $this->libraryRepository->listPathStrings()->log($this->resultHandler, __METHOD__);

        return WholeLibraryFolders::of($folders->isSuccess() ? $folders->getValue() : []);
    }

    /**
     * The paths the running mutating jobs hold, or those of the ones that started by `$startedBy`,
     * or null when they cannot be read, so a transient error never causes a premature or duplicate
     * launch.
     *
     * Keep this scoped to mutatesFiles(). A file-safe task is meant to run concurrently, including
     * against the same file as a mutating job, so widening this to serialize every task would
     * throw that away. See TaskDefinition::mutatesFiles().
     */
    private function heldPaths(WholeLibraryFolders $libraries, ?string $startedBy = null): ?PathHolds
    {
        $held = $this->taskQueueRepository->runningPathHolds($this->taskRegistry->mutatingTaskKeys(), $libraries, $startedBy)
            ->log($this->resultHandler, __METHOD__);

        return $held->isSuccess() ? $held->getValue() : null;
    }

    /**
     * The latest start, as `jobs.started_at` holds one, of a run at work whose waiting runs have
     * given up their turn. The Tasks page judges by it too, so a card names what the queue waits for.
     */
    public static function longSince(): string
    {
        return DbClock::fromTimestamp(time() - SettingsRegistry::QUEUE_TURN_YIELD_SECONDS);
    }
}
