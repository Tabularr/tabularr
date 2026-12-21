<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * The number of files waiting in Staged Files changed: a run staged one, or a decision
 * removed one. It carries the new count, so the top bar badge can settle without a read, and
 * the IDs of the rows a run staged, changed, or took out when the sender knows them, so an
 * open Staged Files page reads only those rows. A message without them has the page read its
 * whole list.
 */
final readonly class StagedOutputsChangedEvent implements MercureEvent
{
    /** @param list<int>|null $ids the rows the change is about, or null when the sender does not know them */
    public function __construct(private int $count, private ?array $ids = null) {}

    public function eventType(): string
    {
        return MercureEvents::STAGED_OUTPUTS_CHANGED;
    }

    /** @return array{version: int, event_type: string, count: int, ids?: list<int>} */
    public function toArray(): array
    {
        $payload = [
            'version'    => 1,
            'event_type' => MercureEvents::STAGED_OUTPUTS_CHANGED,
            'count'      => $this->count,
        ];

        return $this->ids === null ? $payload : $payload + ['ids' => $this->ids];
    }
}
