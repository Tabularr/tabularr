<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * A delivery a flush wants written: one event's body for one target.
 *
 * `$refusal` is set for a body the flush stores as failed without sending, such as one past
 * the size limit, and such a draft is not held to the pending limits.
 */
final readonly class NotificationDeliveryDraft
{
    public function __construct(
        public string $eventId,
        public NotificationEventType $type,
        public int $targetId,
        public string $targetName,
        public string $body,
        public ?string $refusal = null,
    ) {}
}
