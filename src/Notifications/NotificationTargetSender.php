<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * What a target type implements to receive its deliveries.
 *
 * A type that sends over HTTP implements {@see HttpNotificationTargetSender}, which hands the
 * sender a request to send alongside other targets' requests.
 */
interface NotificationTargetSender
{
    /**
     * The longest one attempt to this target may take, in seconds.
     *
     * The sender holds its claim on a delivery for this long and
     * {@see \App\Config\SettingsRegistry::NOTIFICATIONS_CLAIM_MARGIN_SECONDS} more, so a claim
     * is never taken back while its attempt can still be running.
     */
    public function timeLimitSeconds(NotificationTarget $target): int;

    /**
     * Why the target cannot be sent to as stored, or null when it can. The Notifications page
     * refuses a save with this reason, and the sender fails a delivery unsent with it.
     */
    public function refusal(NotificationTarget $target): ?string;
}
