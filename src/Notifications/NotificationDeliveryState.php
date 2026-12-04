<?php

declare(strict_types=1);

namespace App\Notifications;

/** Where one delivery stands, stored as `runtime.notification_deliveries.state`. */
enum NotificationDeliveryState: string
{
    /** Waiting for its next attempt. */
    case Pending = 'pending';

    /**
     * A sender holds it while it sends. A claim past its target's time limit and the margin
     * is abandoned, and the next sender may claim it again.
     */
    case Claimed = 'claimed';

    /** The target accepted it. */
    case Delivered = 'delivered';

    /** It will not be sent again, with the reason in `last_error`. */
    case Failed = 'failed';

    /** The state as the Notifications page lists it. */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting',
            self::Claimed => 'Sending',
            self::Delivered => 'Delivered',
            self::Failed => 'Failed',
        };
    }

    /** Whether a sender still owes the row an attempt. */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Claimed;
    }
}
