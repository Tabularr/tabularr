<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;

/**
 * The body of `bin/notification-worker.php`: one sender at a time, sending until it is idle
 * or its lifetime ends.
 *
 * It exits at once when another sender holds {@see NotificationSenderLock}. After a run it
 * gives the lock up and looks for due work once more, because a flush that wrote a delivery
 * while this sender was finishing saw the lock held and started nothing. When work is due it
 * takes the lock again and goes on, and otherwise it exits. The process exits once
 * {@see SettingsRegistry::NOTIFICATIONS_SENDER_LIFETIME_SECONDS} pass even with work left,
 * so a leak lasts one process, and {@see NotificationDispatchDuty} starts the next.
 */
final class NotificationWorker
{
    public function __construct(
        private readonly NotificationSender $sender,
        private readonly NotificationSenderLock $lock,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return int the process exit code */
    public function run(): int
    {
        if (!$this->lock->tryAcquire()) {
            $this->logger->debug('Another notification sender is running.', LogCategory::forClass(self::class));

            return 0;
        }

        $started = $this->clock->now();
        do {
            $left = (int) floor(SettingsRegistry::NOTIFICATIONS_SENDER_LIFETIME_SECONDS - ($this->clock->now() - $started));
            $sent = $this->sender->run($left)->log($this->resultHandler, __METHOD__);
            $this->lock->release();
            if ($sent->isFailure()) {
                return 1;
            }
            if ($this->clock->now() - $started >= SettingsRegistry::NOTIFICATIONS_SENDER_LIFETIME_SECONDS) {
                $this->logger->debug('The notification sender reached its lifetime and exits for the next one.', LogCategory::forClass(self::class));

                return 0;
            }
        } while ($this->sender->hasDueWork() && $this->lock->tryAcquire());

        return 0;
    }
}
