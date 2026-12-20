<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Automatic\AutomaticSettings;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\HostResources;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * Whether the server has memory for one of the tasks {@see TaskRegistry::keysBesideEveryTask()}
 * names beside the runs at work, which the queue, a launch, the duties, the schedule, and the runs
 * of those tasks all ask here and nowhere else.
 *
 * Those tasks take no place under Max Parallel Workers, so that a task a person starts never waits
 * for one of them. On a server whose memory holds one task, that put two runs side by side: with
 * 1 GB of memory and no swap, Read Detailed MediaInfo started by itself beside a move of 50,000
 * files, the memory ran out, Linux ended the web server, and the move failed.
 *
 * The memory holds as many runs as {@see AutomaticSettings::tasksTheMemoryHolds()} says, which is
 * the figure the Automatic value of Max Parallel Workers is held to, the limit of a container or a
 * service included. Every run at work counts, also one of these tasks. Under that number a task
 * starts beside the others while one run's share of memory,
 * {@see SettingsRegistry::TASK_WORKERS_AUTO_MEMORY_PER_WORKER_MB}, is free now, because a large run
 * can hold twice its share, and other programs use the same memory. With no other run at work a
 * task always starts. Where the machine's memory cannot be read, each task starts as it would with
 * room.
 *
 * Without room a task waits, and {@see BackgroundTaskTurns} keeps since when. It makes no run while
 * it waits. A run at work ends between two files when another run leaves no room for it, or when
 * another of these tasks waits and this one had {@see SettingsRegistry::BACKGROUND_TASK_TURN_SECONDS},
 * and the next run goes on. A task that waited {@see SettingsRegistry::BACKGROUND_TASK_LONGEST_WAIT_SECONDS}
 * has a turn of that length although other runs are at work: at once while
 * {@see SettingsRegistry::BACKGROUND_TASK_TURN_FREE_MB} of memory is free, and otherwise as soon as
 * the runs at work have ended, until when no run that Tabularr starts by itself begins. A run a
 * person started always begins.
 *
 * A run a person started of one of these tasks is a run like any other they start: it waits for a
 * place, it holds the place it has, and it does not end for another run.
 */
class BackgroundTaskRoom
{
    /** The closing sentence of a run that ended for another one. */
    public const string PAUSED = 'Paused to leave memory for another task. The next run goes on by itself once there is room.';

    /** The origins of a run that Tabularr starts by itself, at a schedule's time included. */
    private const array AUTOMATIC_ORIGINS = ['auto', ScheduledTaskLauncher::TRIGGER_SCHEDULE, ScheduledTaskLauncher::TRIGGER_CATCHUP];

    /** The run this process last asked about in {@see mustEnd()}, when it first and last asked, and the last answer. */
    private int $run = 0;
    private float $runBegan = 0.0;
    private float $lookedAt = 0.0;
    private bool $mustEnd = false;

    public function __construct(
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskQueueRepository $queue,
        private readonly AutomaticSettings $automatic,
        private readonly HostResources $host,
        private readonly BackgroundTaskTurns $turns,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Whether a run of this task from this origin is one that Tabularr starts by itself and that asks for room. */
    public function asks(string $taskKey, string $origin): bool
    {
        return in_array($origin, self::AUTOMATIC_ORIGINS, true) && in_array($taskKey, $this->taskRegistry->keysBesideEveryTask(), true);
    }

    /**
     * Whether a run of this task that Tabularr starts by itself may start now. A no is noted as a
     * wait, which the task keeps by asking again.
     *
     * @param bool $forAPerson Whether a person waits for what the run reads, as a person who
     *        opened Sync to Audio does. Such a run goes before the other tasks that wait, and it
     *        starts beside the runs at work while there is memory for it.
     */
    public function mayStart(string $taskKey, bool $forAPerson = false): bool
    {
        $holds = $this->automatic->tasksTheMemoryHolds();
        if ($holds === null) {
            return true;
        }
        if (($this->turns->starts()[$taskKey]['ago'] ?? PHP_INT_MAX) <= SettingsRegistry::BACKGROUND_TASK_START_KEPT_SECONDS) {
            // The duty was given this start a moment ago, and the queue asks for the run it launched.
            return true;
        }
        $work = $this->work();
        if ($work === null) {
            return false;
        }
        $first = $forAPerson ? 0 : $this->waitBefore($taskKey);
        $aRunIsAboutToStart = $work['running'] === 0 && $holds === 1 && $work['queued'] > 0;
        if ($holds - $work['running'] > $first && !$aRunIsAboutToStart
            && ($work['running'] === 0 || $this->hasFree(SettingsRegistry::TASK_WORKERS_AUTO_MEMORY_PER_WORKER_MB))) {
            $this->turns->start($taskKey, false, $forAPerson);

            return true;
        }
        $waited = $this->turns->wait($taskKey, $forAPerson);
        $due = $forAPerson || ($first === 0 && $waited >= SettingsRegistry::BACKGROUND_TASK_LONGEST_WAIT_SECONDS);
        if ($due && $work['beside'] === []
            && ($work['running'] === 0 || $this->hasFree(SettingsRegistry::BACKGROUND_TASK_TURN_FREE_MB))) {
            $this->turns->start($taskKey, true, $forAPerson);

            return true;
        }

        return false;
    }

    /**
     * Whether the run `$jobId` of this task ends now, between two files or batches, to leave the
     * memory to another run. A run asks before each file, so a no stands for a second, and a yes
     * stands until the run has ended.
     *
     * @param string $origin The run's origin, because a run a person started ends for no other run.
     */
    public function mustEnd(string $taskKey, int $jobId, string $origin): bool
    {
        if (!$this->asks($taskKey, $origin)) {
            return false;
        }
        $now = $this->clock->now();
        if ($this->run !== $jobId) {
            $this->run = $jobId;
            $this->runBegan = $now;
        } elseif ($this->mustEnd || $now - $this->lookedAt < 1.0) {
            return $this->mustEnd;
        }
        $this->lookedAt = $now;

        $this->mustEnd = $this->leavesNoRoom($taskKey, $jobId, $now - $this->runBegan);
        if ($this->mustEnd) {
            // The run leaves work behind, so its task waits from now on, and its duty starts the
            // next run as soon as there is room, whatever wait it has after a run that settled nothing.
            $this->turns->wait($taskKey, $this->turns->starts()[$taskKey]['forAPerson'] ?? false);
        }

        return $this->mustEnd;
    }

    /**
     * Whether the run ends in the middle of a file, which costs what it read of it. A read of a
     * film's audio takes minutes, so it goes on to its end unless the memory is nearly gone.
     */
    public function mustEndMidFile(string $taskKey, int $jobId, string $origin): bool
    {
        return $this->mustEnd($taskKey, $jobId, $origin) && !$this->hasFree(SettingsRegistry::TASK_WORKER_BARE_MB);
    }

    /**
     * Whether the queue leaves this run waiting, because one of the tasks that run beside every
     * other one waited as long as it may and has its turn now or as soon as the runs at work end,
     * and the memory does not hold both. A run a person started is never held back.
     */
    public function keepsWaiting(string $taskKey, string $origin): bool
    {
        if (TaskRunEventRecorder::isStartedByPerson($origin) || in_array($taskKey, $this->taskRegistry->keysBesideEveryTask(), true)) {
            return false;
        }
        $waiting = $this->turns->waiting();
        $turns = array_filter($this->turns->starts(), static fn(array $start): bool => $start['aTurn'] && $start['ago'] <= SettingsRegistry::BACKGROUND_TASK_TURN_SECONDS);
        if (($waiting === [] && $turns === []) || $this->automatic->tasksTheMemoryHolds() === null) {
            return false;
        }
        if (array_any($waiting, static fn(array $wait): bool => $wait['waited'] >= SettingsRegistry::BACKGROUND_TASK_LONGEST_WAIT_SECONDS)) {
            return true;
        }

        return $turns !== [] && array_intersect($this->work()['beside'] ?? [], array_keys($turns)) !== []
            && !$this->hasFree(SettingsRegistry::BACKGROUND_TASK_TURN_FREE_MB);
    }

    /**
     * Whether one more run has a place beside `$others` runs at work and the runs a person started
     * of the tasks that run beside every other one, which hold a place like any run a person
     * starts. A server whose memory holds more runs than `$cap`, which is Max Parallel Workers,
     * leaves those runs out of that number, and where the memory cannot be read they never count.
     *
     * @param int $others The runs at work of the tasks that take a place under Max Parallel Workers.
     */
    public function hasPlace(int $others, int $cap): bool
    {
        $holds = $this->automatic->tasksTheMemoryHolds();
        $places = max($cap, $holds ?? PHP_INT_MAX);
        if ($places === PHP_INT_MAX) {
            return true;
        }
        $ofAPerson = $this->queue->countRunningFromOtherOrigins($this->taskRegistry->keysBesideEveryTask(), self::AUTOMATIC_ORIGINS)->log($this->resultHandler, __METHOD__);

        return $ofAPerson->isSuccess() && $others + $ofAPerson->getValue() < $places;
    }

    /**
     * The runs Tabularr started by itself of these tasks that wait for a start time that comes
     * within `$seconds` or has come, and that have no memory to start in then. The queue moves
     * their start, so that no page shows them as about to run.
     *
     * @return array<int, array{string, bool}> the task key and whether the start has come, by the run's ID
     */
    public function runsWithoutRoom(int $seconds): array
    {
        $runs = $this->queue->queuedRunsStartingBy($this->taskRegistry->keysBesideEveryTask(), self::AUTOMATIC_ORIGINS, DbClock::fromTimestamp(time() + $seconds))
            ->log($this->resultHandler, __METHOD__);
        $without = [];
        foreach ($runs->isSuccess() ? $runs->getValue() : [] as $run) {
            if (!$this->mayStart($run['task_key'])) {
                $without[$run['id']] = [$run['task_key'], $run['due']];
            }
        }

        return $without;
    }

    /** Whether the task waits for memory: it asked to start a moment ago, or its run just ended for another one. */
    public function isWaiting(string $taskKey): bool
    {
        return isset($this->turns->waiting()[$taskKey]);
    }

    /** The answer of {@see mustEnd()} for a run that has worked for `$ranSeconds`. */
    private function leavesNoRoom(string $taskKey, int $jobId, float $ranSeconds): bool
    {
        $holds = $this->automatic->tasksTheMemoryHolds();
        if ($holds === null) {
            return false;
        }
        $others = $this->work($jobId);
        if ($others === null) {
            return false;
        }
        $start = $this->turns->starts()[$taskKey] ?? null;
        $holdsATurn = $start !== null && $start['aTurn'] && ($start['forAPerson'] || $start['ago'] <= SettingsRegistry::BACKGROUND_TASK_TURN_SECONDS);
        if ($others['running'] >= $holds) {
            return !$holdsATurn || $others['beside'] !== [] || !$this->hasFree(SettingsRegistry::TASK_WORKER_BARE_MB);
        }
        if ($others['running'] > 0 && !$this->hasFree(SettingsRegistry::TASK_WORKER_BARE_MB)) {
            return true;
        }
        if ($others['running'] === 0 && $holds === 1 && $others['queued'] > 0 && !$holdsATurn) {
            // No run takes this one's place, so a run that waits now waits for this one to end, as
            // Optimize Databases does, which no other run may work beside.
            return true;
        }
        if ($holds - $others['running'] > 1) {
            return false;
        }
        // The place this run holds is the last one, so it is shared with the tasks that wait for it.
        $waiting = array_diff_key($this->turns->waiting(), [$taskKey => true]);

        return array_any($waiting, static fn(array $wait): bool => $wait['forAPerson'])
            || ($waiting !== [] && $ranSeconds >= SettingsRegistry::BACKGROUND_TASK_TURN_SECONDS);
    }

    /** How many of the tasks that wait go before this one: those a person waits for, and those that waited longer. */
    private function waitBefore(string $taskKey): int
    {
        $before = 0;
        $isBeforeThisTask = true;
        foreach ($this->turns->waiting() as $waitingKey => $wait) {
            if ($waitingKey === $taskKey) {
                $isBeforeThisTask = false;
            } elseif ($isBeforeThisTask || $wait['forAPerson']) {
                $before++;
            }
        }

        return $before;
    }

    /**
     * The runs at work other than `$exceptJobId`, the keys of those that are runs of the tasks that
     * run beside every other one, and how many runs of other tasks wait in the queue although their
     * start has come, or null when they cannot be read. A queued run of a task that is gone, such as
     * a removed script's, never starts, so it is not counted.
     *
     * @return array{running: int, beside: list<string>, queued: int}|null
     */
    private function work(int $exceptJobId = 0): ?array
    {
        $read = $this->queue->countUnfinishedByTask($exceptJobId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return null;
        }
        $besideKeys = $this->taskRegistry->keysBesideEveryTask();
        $work = ['running' => 0, 'beside' => [], 'queued' => 0];
        foreach ($read->getValue() as $taskKey => $counts) {
            $isBeside = in_array((string) $taskKey, $besideKeys, true);
            $work['running'] += $counts['running'];
            if ($isBeside && $counts['running'] > 0) {
                $work['beside'][] = (string) $taskKey;
            }
            if (!$isBeside && $counts['queued'] > 0 && $this->taskRegistry->get((string) $taskKey) !== null) {
                $work['queued'] += $counts['queued'];
            }
        }

        return $work;
    }

    /** Whether at least this many MB of memory are free now, or that cannot be read. */
    private function hasFree(int $megabytes): bool
    {
        $free = $this->host->effectiveAvailableMemoryBytes();

        return $free === null || $free >= $megabytes * 1048576;
    }
}
