<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A request to the subtitle manager, Delete and Blacklist or Ask Bazarr to Sync, did not end as
 * asked. Every open page raises one toast with why, because the request runs in a task and can
 * end after the person has left the row that asked.
 *
 * The event carries the toast's whole sentence, so the page needs no read to raise it. `id`
 * tells a repeat apart, because a reconnecting subscriber hears the topic's last event again.
 */
final readonly class SubtitleRequestFailedEvent implements MercureEvent
{
    /**
     * @param string $id one failure's own id
     * @param string $message the toast's sentence, such as "Bazarr did not take the sync. Bazarr did not answer."
     */
    public function __construct(
        private string $id,
        private string $message,
    ) {}

    public function eventType(): string
    {
        return MercureEvents::SUBTITLE_REQUEST_FAILED;
    }

    /** @return array{version: int, event_type: string, id: string, message: string} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::SUBTITLE_REQUEST_FAILED,
            'id'         => $this->id,
            'message'    => $this->message,
        ];
    }
}
