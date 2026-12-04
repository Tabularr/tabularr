<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * One attempt to send a notification ended: delivered, failed for good, or waiting to be tried
 * again. The Notifications page refreshes the target's row and shows a Test button's result
 * from it. It names the target and never its address.
 */
final readonly class NotificationDeliveredEvent implements MercureEvent
{
    public function __construct(
        private int $targetId,
        private int $deliveryId,
        private string $eventId,
        private string $eventKind,
        private string $state,
        private ?int $status,
        private ?string $error,
        private ?int $durationMs,
    ) {}

    public function eventType(): string
    {
        return MercureEvents::NOTIFICATION_DELIVERED;
    }

    /**
     * @return array{version: int, event_type: string, target_id: int, delivery_id: int, event_id: string, event_kind: string, state: string, status: int|null, error: string|null, duration_ms: int|null}
     */
    public function toArray(): array
    {
        return [
            'version'     => 1,
            'event_type'  => MercureEvents::NOTIFICATION_DELIVERED,
            'target_id'   => $this->targetId,
            'delivery_id' => $this->deliveryId,
            'event_id'    => $this->eventId,
            'event_kind'  => $this->eventKind,
            'state'       => $this->state,
            'status'      => $this->status,
            'error'       => $this->error,
            'duration_ms' => $this->durationMs,
        ];
    }
}
