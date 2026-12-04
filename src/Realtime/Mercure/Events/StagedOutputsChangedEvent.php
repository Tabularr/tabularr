<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * The number of files waiting in Staged Files changed: a run staged one, or a decision
 * removed one. It carries the new count, so the top bar badge can settle without a read.
 */
final readonly class StagedOutputsChangedEvent implements MercureEvent
{
    public function __construct(private int $count) {}

    public function eventType(): string
    {
        return MercureEvents::STAGED_OUTPUTS_CHANGED;
    }

    /** @return array{version: int, event_type: string, count: int} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::STAGED_OUTPUTS_CHANGED,
            'count'      => $this->count,
        ];
    }
}
