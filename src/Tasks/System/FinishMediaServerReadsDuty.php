<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Launches Finish Media Server Reads once the next batch of owed reads falls due, or the next
 * series whose new episode order a media server had not shown yet when Set Episode Order set it.
 *
 * The due times live on the pending rows, so no job exists while a read waits and the task
 * starts as soon as it appears. A pass launches nothing while a run of the task is unfinished,
 * because that run settles the rows it reads and the next pass sees what is left.
 */
final class FinishMediaServerReadsDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 15;
    private ?float $lastTick = null;

    public function __construct(
        private readonly MediaServerOwedReads $owedReads,
        private readonly OrderFollowUps $orderFollowUps,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'finish-media-server-reads';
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

        // An unfinished run is asked about first, because it reads every row the plan would
        // count, and the plan's reads cost a pass over all of them.
        $taskKey = $this->taskRegistry->keyFor(FinishMediaServerReadsSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        $plan = $this->owedReads->nextFollowUp();
        $orders = $this->orderFollowUps->firstDue();
        $ordersDue = $orders !== null && $orders <= time();
        if (($plan === null || $plan->startsAt > time()) && !$ordersDue) {
            return Result::noOp();
        }
        // A series whose new episode order waits is read by the same task, which names the files' titles when it has some.
        $filesDue = $plan !== null && $plan->startsAt <= time();

        $launched = $this->taskHandler->launch([
            'task_key'       => $taskKey,
            'target_paths'   => $filesDue ? $plan->titlePaths : [],
            'trigger_source' => 'auto',
            'target_summary' => $filesDue ? $plan->summary : 'Series whose new episode order a media server has not shown yet.',
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
