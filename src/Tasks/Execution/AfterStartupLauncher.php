<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Background\RunnerStartupWait;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Tasks\Jobs\TaskJob;

/**
 * Launches a run that Tabularr starts by itself, and holds it until the startup wait has ended.
 *
 * Nothing Tabularr starts by itself runs in the first minutes after it starts, so a person lands
 * on a calm app, the way Windows starts its secondary programs a while after sign-in. A duty of
 * the background runner that starts a task when a start or an update left it work launches
 * through here, and gets the wait by doing so. While the wait lasts, the run is queued with the
 * rest of {@see SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS} on its row, through
 * {@see TaskHandler::launchDelayed()}, so the Tasks page shows when it starts, and a restart or a
 * recycle of the runner keeps that start. The wait counts from the runner's first start in this
 * launch of the server, which {@see RunnerStartupWait} keeps through a recycle. Once the wait has
 * ended, a launch starts at once, as {@see TaskHandler::launch()} does. Every run launched through here
 * is marked, so {@see StartupWaitDuty} knows which runs of the queue the wait is for.
 *
 * A person is never held by it. A person's Run Task queues a run of its own beside a run that
 * waits, a save, a restore, or a settings import starts the waiting run through
 * {@see TaskHandler::launchNow()}, and a duty that finds work a person waits for calls
 * {@see bringForward()}.
 */
class AfterStartupLauncher
{
    public function __construct(
        private readonly RunnerStartupWait $startupWait,
        private readonly TaskHandler $taskHandler,
    ) {}

    /** Whether the startup wait still holds what Tabularr starts by itself. */
    public function holds(): bool
    {
        return $this->startupWait->secondsLeft() > 0;
    }

    /**
     * Launches the run, to start once the startup wait has ended, or at once when a person waits
     * for its work.
     *
     * @param array<string, mixed> $input As {@see TaskHandler::launch()} takes it.
     * @param bool $forAPerson Whether a person waits for the run's work, which no wait holds.
     * @return Result<mixed> The launch's result.
     */
    public function launch(array $input, bool $forAPerson = false): Result
    {
        if ($forAPerson) {
            return $this->taskHandler->launch($input);
        }
        $input[TaskJob::STARTUP_WAIT_OPTION] = true;
        $left = $this->startupWait->secondsLeft();

        return $left > 0 ? $this->taskHandler->launchDelayed($input, $left) : $this->taskHandler->launch($input);
    }

    /**
     * Starts now each run of the task that waits for a later start, as a run this launcher held,
     * because a person waits for its work. The run's row shows `$line` until the run writes its own.
     *
     * @return Result<int> How many runs start sooner, which the caller logs.
     */
    public function bringForward(string $taskKey, string $line): Result
    {
        $woken = $this->taskHandler->wakeWaitingRuns($taskKey, DbClock::now(), $line);
        if ($woken->isSuccess() && $woken->getValue() > 0) {
            $this->taskHandler->startWaitingRuns();
        }

        return $woken;
    }

    /**
     * Moves the start of each run of the task that waits for a later start sooner, to
     * `$notBefore`, as {@see TaskHandler::wakeWaitingRuns()} does, with `$line` as the sentence its
     * row shows meanwhile. A run whose start is then still ahead goes on waiting.
     *
     * @param string $notBefore The instant the runs start, as canonical naive-UTC text.
     * @return Result<int> How many runs start sooner, which the caller logs.
     */
    public function moveStartSooner(string $taskKey, string $notBefore, string $line): Result
    {
        return $this->taskHandler->wakeWaitingRuns($taskKey, $notBefore, $line);
    }
}
