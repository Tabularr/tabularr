<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Starts the notification sender from the background runner when a delivery falls due and
 * no sender runs.
 *
 * A flush starts the sender for a new delivery, so this duty is there for a retry whose wait
 * ends, a claim a dead sender abandoned, and a sender that reached its lifetime with work
 * left. Its pass is one read of the earliest due head every
 * {@see SettingsRegistry::NOTIFICATIONS_DISPATCH_INTERVAL_SECONDS}. Once a day it also starts
 * a sender when finished deliveries are old enough to prune. The runner never sends.
 */
final class NotificationDispatchDuty implements BackgroundDuty
{
    private ?float $lastTick = null;

    private ?float $lastPruneCheck = null;

    /** @param (\Closure(): int)|null $wallClock the Unix time, which a test sets */
    public function __construct(
        private readonly NotificationDeliveryRepository $deliveries,
        private readonly NotificationSenderLauncher $launcher,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
        private readonly ?\Closure $wallClock = null,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'notification-dispatch';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(SettingsRegistry::NOTIFICATIONS_DISPATCH_INTERVAL_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $now = $this->wallClock === null ? time() : ($this->wallClock)();

        $next = $this->deliveries->nextHeadDueAt($now)->log($this->resultHandler, __METHOD__);
        if ($next->isFailure()) {
            return Result::noOp();
        }
        $due = $next->getValue() !== null && $next->getValue() <= $now;
        if (!$due && $this->pruneIsDue($now)) {
            $due = true;
        }
        if ($due) {
            $this->launcher->startIfIdle()->log($this->resultHandler, __METHOD__);
        }

        return Result::success();
    }

    #[Override]
    public function shutdown(): void {}

    /** Whether a daily look finds finished deliveries past the log's keep time. */
    private function pruneIsDue(int $now): bool
    {
        if ($this->lastPruneCheck !== null && $this->clock->now() - $this->lastPruneCheck < SettingsRegistry::NOTIFICATIONS_PRUNE_INTERVAL_SECONDS) {
            return false;
        }
        $this->lastPruneCheck = $this->clock->now();
        $old = $this->deliveries->hasFinishedBefore(DbClock::fromTimestamp($now - SettingsRegistry::NOTIFICATIONS_KEPT_SECONDS))
            ->log($this->resultHandler, __METHOD__);

        return $old->isSuccess() && $old->getValue();
    }
}
