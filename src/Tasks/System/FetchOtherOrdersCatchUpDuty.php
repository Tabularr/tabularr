<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Starts Fetch Other Orders by itself while {@see FetchOtherOrdersOwed} says an update owes the
 * library its run, as any system task starts, at the task's own priority and time limit.
 *
 * It starts nothing while a run of the task is unfinished or ended less than {@see REST_SECONDS}
 * ago, so a run its time limit stopped is followed by the next one a while later, and nothing
 * while neither TMDB nor TVDB is connected, because the run would have nothing to ask. A run that
 * left series without an answer sets when they are asked again, and the duty starts nothing before
 * then, nor while no series is due, as when each that waits has a failed order whose own wait is
 * not over. The run asks only the providers whose connections are on. A run it starts in the first
 * minutes after Tabularr started waits until the startup wait ends, through
 * {@see AfterStartupLauncher}.
 */
final class FetchOtherOrdersCatchUpDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;

    /** How long after a run ended the next one waits. */
    public const int REST_SECONDS = 600;

    private ?float $lastTick = null;

    public function __construct(
        private readonly FetchOtherOrdersOwed $owed,
        private readonly EpisodeOrderFetch $fetch,
        private readonly AfterStartupLauncher $launcher,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'fetch-other-orders-catch-up';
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
        $owed = $this->owed->owed()->log($this->handler, __METHOD__);
        if ($owed->isFailure() || !$owed->getValue() || !$this->fetch->available()) {
            return Result::noOp();
        }
        $retryAt = $this->owed->retryAt()->log($this->handler, __METHOD__);
        if ($retryAt->isFailure() || ($retryAt->getValue() !== '' && DbClock::now() < $retryAt->getValue())) {
            return Result::noOp();
        }
        $schemes = array_filter([ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb], $this->fetch->availableFor(...));
        if (array_sum(array_map($this->fetch->countMissing(...), $schemes)) === 0) {
            return Result::noOp();
        }
        $taskKey = $this->taskRegistry->keyFor(FetchOtherOrdersSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        $recent = $this->jobs->countFinishedWithinSeconds($taskKey, self::REST_SECONDS)->log($this->handler, __METHOD__);
        if ($recent->isFailure() || $recent->getValue() > 0) {
            return Result::noOp();
        }
        $launched = $this->launcher->launch([
            'task_key'       => $taskKey,
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => 'Every series whose episode orders Tabularr does not hold yet, once after the update.',
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
