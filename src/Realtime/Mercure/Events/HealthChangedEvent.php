<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A check of the connection monitor changed what Settings → Status shows: a connection is
 * unavailable or answers again, or a run that failed is no longer counted, because the connection
 * it could not read is unavailable. It carries nothing, because the Status page and the top bar's
 * count read it again.
 */
final readonly class HealthChangedEvent implements MercureEvent
{
    public function eventType(): string
    {
        return MercureEvents::HEALTH_CHANGED;
    }

    /** @return array{version: int, event_type: string} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::HEALTH_CHANGED,
        ];
    }
}
