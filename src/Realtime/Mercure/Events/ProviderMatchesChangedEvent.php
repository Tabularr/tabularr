<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A person decided a match on Metadata Matches, such as a confirmed candidate, a hidden title, or an
 * episode order, which changes what its views and the top bar count. It carries nothing, because
 * each open page fetches the counts it shows again.
 */
final readonly class ProviderMatchesChangedEvent implements MercureEvent
{
    public function eventType(): string
    {
        return MercureEvents::PROVIDER_MATCHES_CHANGED;
    }

    /** @return array{version: int, event_type: string} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::PROVIDER_MATCHES_CHANGED,
        ];
    }
}
