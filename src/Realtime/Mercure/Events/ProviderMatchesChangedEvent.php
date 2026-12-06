<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A person decided a match on Metadata Matches, such as a confirmed candidate, a hidden title, or an
 * episode order, which changes what its views and the top bar count. Each open page fetches the
 * counts it shows again, and takes away the card of each title the decision took off its view,
 * which the event names, so a second tab never keeps a card that is already decided.
 */
final readonly class ProviderMatchesChangedEvent implements MercureEvent
{
    /** @param list<int> $titleIds The titles the decision took off the view they were on. */
    public function __construct(private array $titleIds = []) {}

    public function eventType(): string
    {
        return MercureEvents::PROVIDER_MATCHES_CHANGED;
    }

    /** @return array{version: int, event_type: string, title_ids: list<int>} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::PROVIDER_MATCHES_CHANGED,
            'title_ids'  => $this->titleIds,
        ];
    }
}
