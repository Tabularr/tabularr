<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A feature switch changed which pages the top bar and its Pages menu show, such as List New
 * Subtitles or Match Titles by Name turned on or off. It carries nothing, because each open page
 * fetches its bar again and reads what it shows then.
 */
final readonly class TopbarPagesChangedEvent implements MercureEvent
{
    public function eventType(): string
    {
        return MercureEvents::TOPBAR_PAGES_CHANGED;
    }

    /** @return array{version: int, event_type: string} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::TOPBAR_PAGES_CHANGED,
        ];
    }
}
