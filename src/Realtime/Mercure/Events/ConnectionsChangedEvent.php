<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A save added, removed, turned on or off, or changed a connection, which changes what a page
 * says a piece of work needs, such as a schedule's row on System Schedules that waits for a media
 * manager or a media server. It carries nothing, because each open page that says such a thing
 * reads it again.
 */
final readonly class ConnectionsChangedEvent implements MercureEvent
{
    public function eventType(): string
    {
        return MercureEvents::CONNECTIONS_CHANGED;
    }

    /** @return array{version: int, event_type: string} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::CONNECTIONS_CHANGED,
        ];
    }
}
