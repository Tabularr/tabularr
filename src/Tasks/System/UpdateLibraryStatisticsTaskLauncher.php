<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * Single launch and deduplication authority for the library-statistics task.
 *
 * Deduplication has two parts. "Not already active" stops two runs overlapping, and the
 * auto cool-down stops a sequence of them. The library stats panel asks for a launch every
 * time it renders stale, and a finished run pushes `library.stats.ready`, which re-renders
 * the panel, so a stale state that a completed run cannot clear would relaunch forever
 * while "nothing active" stayed true at every point in the loop.
 *
 * Holding a launch back is not this class's job. The panel holds its own compute POST for
 * {@see SettingsRegistry::LIBRARY_STATS_AUTO_LAUNCH_DELAY_SECONDS}, so the run keeps clear
 * of the page the person is waiting for. The only clock the web tier owns is process age,
 * and process age is not page load, so a server-side hold cannot express it.
 */
class UpdateLibraryStatisticsTaskLauncher
{
    public function __construct(
        private readonly TaskJobRepository $taskJobRepository,
        private readonly TaskHandler $taskHandler,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * Launches unless a statistics task is already active.
     *
     * A launch driven by the panel's render state is also refused when a run finished
     * inside the cool-down window.
     *
     * @param bool $bypassCooldown True for a trigger that cannot loop, because it
     *        answers to a one-off event rather than to a render: a person clicking
     *        "Recalculate", or a scan warming a library that has no payload yet.
     *        Only the panel's own launches are braked, because only they re-arm
     *        themselves every time the panel is drawn.
     * @return bool True when the task was queued; false when a run covers it, the cool-down
     *         holds it back, or the launch failed.
     */
    public function launchIfNotActive(?int $libraryId, bool $bypassCooldown = false): bool
    {
        $activeResult = $this->taskJobRepository->countActiveByTaskKey($this->taskRegistry->keyFor(UpdateLibraryStatisticsSystemTask::class))
            ->log($this->resultHandler, __METHOD__);

        if ($activeResult->isSuccess() && $activeResult->getValue() > 0) {
            return false;
        }

        if (!$bypassCooldown && $this->ranWithinCooldown()) {
            return false;
        }

        // The library travels as the task's declared option, and never as a target path.
        // A target path is a file the task works on, and the launch guard refuses one that
        // is outside every library root, so a library id encoded as a pseudo-path was
        // refused on arrival and the statistics were silently never recomputed.
        $options = [];
        if ($libraryId !== null) {
            $options[UpdateLibraryStatisticsSystemTask::LIBRARY_ID_OPTION] = $libraryId;
        }

        $launchResult = $this->taskHandler->launch([
            'task_key' => $this->taskRegistry->keyFor(UpdateLibraryStatisticsSystemTask::class),
            'options' => $options,
            'trigger_source' => 'auto',
        ]);
        $this->resultHandler->log($launchResult, __METHOD__);

        return !$launchResult->isFailureOrNoOp();
    }

    /**
     * True when a statistics run is queued or running right now.
     *
     * The panel's "Analyzing Libraries" spinner is drawn from this and from nothing else.
     * Staleness is not the same thing. The panel goes stale when the TTL lapses, but the
     * run does not start until the delayed trigger fires a minute later, so a spinner
     * keyed on staleness reports work for a minute in which none is happening.
     *
     * A failed count reads as "no", the opposite of the cool-down's failure direction, so
     * an unreadable jobs table cannot invent a run on screen.
     */
    public function isRunActive(): bool
    {
        $activeResult = $this->taskJobRepository->countActiveByTaskKey($this->taskRegistry->keyFor(UpdateLibraryStatisticsSystemTask::class))
            ->log($this->resultHandler, __METHOD__);

        return $activeResult->isSuccess() && $activeResult->getValue() > 0;
    }

    /**
     * True when a statistics run reached a terminal state inside the cool-down window.
     *
     * A failed count reads as "yes, hold off". The brake exists to stop a runaway, so an
     * unreadable jobs table must not be the thing that lets one through. A held-back auto
     * launch costs at most one cool-down of staleness on the panel.
     */
    private function ranWithinCooldown(): bool
    {
        $recentResult = $this->taskJobRepository->countFinishedWithinSeconds(
            $this->taskRegistry->keyFor(UpdateLibraryStatisticsSystemTask::class),
            SettingsRegistry::LIBRARY_STATS_AUTO_RELAUNCH_COOLDOWN_SECONDS,
        )->log($this->resultHandler, __METHOD__);

        return $recentResult->isFailure() || $recentResult->getValue() > 0;
    }
}
