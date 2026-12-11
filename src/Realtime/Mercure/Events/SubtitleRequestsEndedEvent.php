<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * The run that sent requests to the subtitle manager, Delete and Blacklist or Ask Bazarr to
 * Sync, ended. The line New Subtitles showed when the requests were asked, which waits for these
 * request ids, then says what happened, so it never keeps saying that Tabularr is asking after
 * the requests failed or were left out.
 *
 * The event carries the line's whole sentence, so the page needs no read to draw it. `id` tells a
 * repeat apart, because a reconnecting subscriber hears the topic's last event again.
 */
final readonly class SubtitleRequestsEndedEvent implements MercureEvent
{
    /**
     * @param string    $id       one run's own id
     * @param list<int> $requests the ids of the requests the run sent
     * @param string    $message  the line's sentence, such as "Lab Bazarr did not sync 2 subtitles. The row of each subtitle says why.", or '' when the run's one request failed, whose toast said why, so the line says nothing
     * @param bool      $done     whether every request did what it asked
     */
    public function __construct(
        private string $id,
        private array $requests,
        private string $message,
        private bool $done,
    ) {}

    public function eventType(): string
    {
        return MercureEvents::SUBTITLE_REQUESTS_ENDED;
    }

    /** @return array{version: int, event_type: string, id: string, requests: list<int>, message: string, done: bool} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::SUBTITLE_REQUESTS_ENDED,
            'id'         => $this->id,
            'requests'   => $this->requests,
            'message'    => $this->message,
            'done'       => $this->done,
        ];
    }
}
