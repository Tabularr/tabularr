<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderFollowUpRepository;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Launches Finish Media Server Reads once the next batch of owed reads falls due, or the next
 * series whose new episode order a media server had not shown yet when Set Episode Order set it.
 *
 * The due times live on the pending rows, so no job exists while a read waits and the task
 * starts as soon as it appears. A pass launches nothing while a run of the task is unfinished,
 * because that run settles the rows it reads and the next pass sees what is left. A run that waits
 * in the queue for its next series is woken instead when a new Set Episode Order adds a read that
 * falls due before the run would look, so the read 1 minute after a change happens at 1 minute
 * rather than when the run's earlier wait ends, up to about 10 minutes later.
 *
 * A run for files alone that it starts in the first minutes after Tabularr started waits until the
 * startup wait ends, through {@see AfterStartupLauncher}, because the files a scan left waiting can
 * be most of a library after its first scan, and a restart finds every read that fell due while
 * Tabularr was down. A run for a series whose new episode order waits starts at once, because a
 * person's Set Episode Order set its time, and a held run is woken for such a series as any waiting
 * run of the task is.
 */
final class FinishMediaServerReadsDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 15;
    private ?float $lastTick = null;

    public function __construct(
        private readonly MediaServerOwedReadRepository $waitingReads,
        private readonly OrderFollowUpRepository $orderFollowUps,
        private readonly MediaServerOwedReads $owedReads,
        private readonly AfterStartupLauncher $launcher,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly DateFormatterFactory $dateFormatters,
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
        if ($active->isFailure()) {
            return Result::noOp();
        }
        if ($active->getValue() > 0) {
            return $this->wakeTheWaitingRun($taskKey);
        }
        $plan = $this->aReadWaits() ? $this->owedReads->nextFollowUp() : null;
        $orders = $this->firstOrderDue();
        $ordersDue = $orders !== null && $orders <= time();
        if (($plan === null || $plan->startsAt > time()) && !$ordersDue) {
            return Result::noOp();
        }
        // A series whose new episode order waits is read by the same task, which names the files' titles when it has some.
        $filesDue = $plan !== null && $plan->startsAt <= time();

        // A series read falls due at the time a person's Set Episode Order set, so no wait holds it.
        $launched = $this->launcher->launch([
            'task_key'       => $taskKey,
            'target_paths'   => $filesDue ? $plan->titlePaths : [],
            'trigger_source' => 'auto',
            'target_summary' => $filesDue ? $plan->summary : 'Series whose new episode order a media server has not shown yet.',
        ], $ordersDue)->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /**
     * Brings the run that waits in the queue forward to the first series whose read falls due, where
     * it would look later. Only the series of Set Episode Order are asked about, because reading when
     * the next titles fall due costs a pass over every pending row, and the run reads those it finds
     * due when it looks.
     *
     * @return Result<null>
     */
    private function wakeTheWaitingRun(string $taskKey): Result
    {
        $due = $this->firstOrderDue();
        if ($due === null) {
            return Result::noOp();
        }
        $at = max(time(), $due);
        $woken = $this->launcher->moveStartSooner($taskKey, DbClock::fromTimestamp($at), FinishMediaServerReadsSystemTask::waitLine($this->dateFormatters, $at))
            ->log($this->handler, __METHOD__);

        return $woken->isSuccess() && $woken->getValue() > 0 ? Result::success() : Result::noOp();
    }

    /**
     * Whether any file waits for a read. It is asked first, because planning the reads takes the
     * whole media server sync, which the background runner holds only once a file has waited.
     */
    private function aReadWaits(): bool
    {
        $waiting = $this->waitingReads->anyWaiting()->log($this->handler, __METHOD__);

        return $waiting->isSuccess() && $waiting->getValue();
    }

    /** When the first series whose new episode order waits falls due, as a Unix time, or null while none waits. */
    private function firstOrderDue(): ?int
    {
        $first = $this->orderFollowUps->firstDue()->log($this->handler, __METHOD__);

        return $first->isFailure() || $first->getValue() === '' ? null : DbClock::parse($first->getValue());
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
