<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;

/**
 * One warning while a notification target is failing.
 *
 * A target is failing once one of its unsent deliveries has been failing for
 * {@see SettingsRegistry::NOTIFICATIONS_FAILING_AFTER_SECONDS}, or once its newest
 * {@see SettingsRegistry::NOTIFICATIONS_FAILING_STREAK} sent deliveries all failed, so the
 * warning appears within the hour and clears on the target's next success. It is computed on
 * every read and stores nothing. A read that fails answers the muted row that says the
 * notifications could not be checked, as {@see HealthCheck} requires.
 */
final class NotificationTargetFailingHealthCheck implements HealthCheck
{
    public const string KEY = 'notifications.target_failing';

    /** @param (\Closure(): int)|null $wallClock the Unix time, which a test sets */
    public function __construct(
        private readonly NotificationDeliveryRepository $deliveries,
        private readonly ResultHandler $resultHandler,
        private readonly ?\Closure $wallClock = null,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $now = $this->wallClock === null ? time() : ($this->wallClock)();
        $failing = $this->deliveries->failingTargets(
            SettingsRegistry::NOTIFICATIONS_FAILING_STREAK,
            DbClock::fromTimestamp($now - SettingsRegistry::NOTIFICATIONS_FAILING_AFTER_SECONDS),
        )->log($this->resultHandler, __METHOD__);
        if ($failing->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check the notifications', 'the record of the notifications it sent', 'a notification keeps failing to send')];
        }
        if ($failing->getValue() === []) {
            return [];
        }

        $targets = $failing->getValue();
        $first = $targets[0];
        $title = count($targets) === 1
            ? 'Notifications to ' . $first['name'] . ' are failing'
            : 'Notifications to ' . CountFormatter::format(count($targets)) . ' targets are failing';
        $names = array_map(static fn(array $target): string => $target['name'], $targets);
        $message = match (true) {
            count($targets) > 1 => 'Notifications to each of ' . ListWords::joined($names) . ' are failing.',
            $first['failingSince'] !== null => 'Notifications to ' . $first['name'] . ' have been failing for over an hour.',
            default => 'The last ' . CountFormatter::format(SettingsRegistry::NOTIFICATIONS_FAILING_STREAK) . ' notifications to ' . $first['name'] . ' failed.',
        };
        if ($first['error'] !== '') {
            $message .= ' ' . (count($targets) === 1 ? '' : $first['name'] . ': ') . $first['error'];
        }

        return [new HealthIssue(
            key      : self::KEY,
            severity : HealthSeverity::Warning,
            title    : $title,
            message  : $message,
            actionUrl: '/settings/notifications',
            actionLabel: 'Open Notifications',
        )];
    }
}
