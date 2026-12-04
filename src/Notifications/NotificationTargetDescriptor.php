<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * One target type a module declares: the kind stored in `notification_targets.kind`, the
 * name a person reads, the service that sends its deliveries, the group Add Target lists it
 * under, and its logo key, or '' for its initials.
 */
final readonly class NotificationTargetDescriptor
{
    /** @param class-string<NotificationTargetSender> $sender */
    public function __construct(
        public string $kind,
        public string $name,
        public string $sender,
        public NotificationTargetGroup $group = NotificationTargetGroup::Webhook,
        public string $logo = '',
    ) {}
}
