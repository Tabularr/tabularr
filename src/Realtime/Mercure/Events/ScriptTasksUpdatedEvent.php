<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A `script_tasks` row moved: a check recorded an answer, a script was switched on or off,
 * changed on disk, left the folder or was removed. It carries nothing more, because Settings →
 * Script Tasks reads its list again when the event arrives.
 */
final readonly class ScriptTasksUpdatedEvent implements MercureEvent
{
    public function eventType(): string
    {
        return MercureEvents::SCRIPT_TASKS_UPDATED;
    }

    /** @return array{version: int, event_type: string} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::SCRIPT_TASKS_UPDATED,
        ];
    }
}
