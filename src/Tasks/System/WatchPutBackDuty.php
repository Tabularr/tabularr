<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Queues Restore Watch History After Renames while a run that gave files other episode numbers has left a
 * ledger. A canceled run is ended with its process, so no run queues the task itself.
 */
final class WatchPutBackDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 15;

    private ?float $lastTick = null;

    public function __construct(
        private readonly WatchPutBackLedgers $ledgers,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'watch-history-put-back';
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
        // A ledger a run still writes to is locked, and is looked at again until that run ends.
        $owed = 0;
        foreach ($this->ledgers->anyWaiting() ? $this->ledgers->waiting() : [] as $ledger) {
            if ($this->isCanceled($ledger->contents()->lastJobId)) {
                $ledger->finish();
                continue;
            }
            $ledger->release();
            $owed++;
        }
        if ($owed === 0) {
            return Result::noOp();
        }
        $taskKey = $this->taskRegistry->keyFor(WatchPutBackSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        $launched = $this->taskHandler->launch(['task_key' => $taskKey, 'trigger_source' => 'auto'])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Whether a person canceled the task that took a ledger up last, whose process ended before it could say so. */
    private function isCanceled(int $jobId): bool
    {
        if ($jobId < 1) {
            return false;
        }
        $job = $this->jobs->getById($jobId)->log($this->handler, __METHOD__);

        // A run that stopped because Tabularr stopped, as for an update or a restart, ends as
        // canceled too, but nobody asked, so what it owed is put back by the next run.
        return $job->isSuccess() && $job->getValue()->status === JobLifecycle::Canceled->value && $job->getValue()->cancelRequestedAt !== null;
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
