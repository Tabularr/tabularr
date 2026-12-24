<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DeferredService;
use App\Core\Models\Result;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/** Stops workers that outlive their cooperative deadline and its grace period. */
class JobDeadlineDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;
    private ?float $lastTick = null;

    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly TaskJobLifecycleRepository $lifecycle,
        private readonly TaskLifecycleService $tasks,
        private readonly MercurePublisher $publisher,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'job-deadlines';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $cutoff = $this->clock->now() - SettingsRegistry::TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS;
        $result = $this->jobs->pastDeadlines($cutoff)->log($this->handler, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }
        // One job that cannot be stopped or finalized must not shield the others, so each is
        // handled on its own and the tick reports the first failure after trying them all.
        $firstFailure = null;
        foreach ($result->getValue() as $job) {
            $stopped = $this->stopOverdue($job)->log($this->handler, __METHOD__);
            if ($stopped->isFailure() && $firstFailure === null) {
                $firstFailure = $stopped;
            }
        }
        return $firstFailure ?? Result::success();
    }

    /**
     * Kills one overdue worker and finalizes its job. A job that finished or moved on since the
     * select is left alone.
     *
     * A worker drains the queue on one process, so a run that ends between a read and the
     * signal leaves a worker that may already be running the next run. The duty therefore
     * stores a stop request in the same write that confirms the run is still going with this
     * worker and this limit, and signals only after that write changed the row. A worker takes
     * no other run after a run that holds a stop request, so the signal reaches only the
     * worker of the run that it is meant for.
     *
     * @return Result<null>
     */
    private function stopOverdue(TaskJob $job): Result
    {
        // A worker that is gone leaves its run to the stale-run sweep, and one that cannot be
        // confirmed is never signaled, because its pid may be another program's.
        $worker = $job->worker();
        if ($job->deadlineClock === null || $worker->presenceBySpawning() !== ProcessPresence::Running) {
            return Result::noOp();
        }
        // The stop request below must be followed by the signal.
        DeferredService::make($this->tasks);
        $asked = $this->lifecycle->requestStopOfOverdueRun($job->id, $worker, $job->deadlineClock)->log($this->handler, __METHOD__);
        if ($asked->isFailure()) {
            return $asked;
        }
        if ($asked->getValue() === 0) {
            return Result::noOp();
        }
        if (!$this->tasks->terminateProcess($worker, $job->startedOnTheCommandLine())) {
            return Result::commandFailure('Could not stop overdue task worker #' . $job->id . '.')->log($this->handler, __METHOD__);
        }
        $reason = ($job->deadlineReason ?? 'The task reached its time limit.')
            . ' The task did not stop on its own.';
        $this->lifecycle->updateDeadline($job->id, null, null)->log($this->handler, __METHOD__);
        $this->lifecycle->finalizeUnresolvedJobFiles($job->id, 'failed')->log($this->handler, __METHOD__);
        $finished = $this->lifecycle->markFinished($job->id, 'failed', $reason)->log($this->handler, __METHOD__);
        if ($finished->isFailure()) {
            return $finished;
        }
        $this->publisher->publishJobQueued($job->id, $job->taskKey, 'failed')->log($this->handler, __METHOD__);
        return Result::success('Stopped overdue task worker #' . $job->id . '.');
    }

    #[Override]
    public function shutdown(): void {}
}
