<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * An app's job that writes a webhook Setup adds ended. It carries only which kind of run it
 * belongs to, because the page that shows the result draws it again from the record of the run.
 */
final readonly class SetupWebhooksUpdatedEvent implements MercureEvent
{
    public function __construct(private string $kind) {}

    public function eventType(): string
    {
        return MercureEvents::SETUP_WEBHOOKS_UPDATED;
    }

    /** @return array{version: int, event_type: string, kind: string} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::SETUP_WEBHOOKS_UPDATED,
            'kind'       => $this->kind,
        ];
    }
}
