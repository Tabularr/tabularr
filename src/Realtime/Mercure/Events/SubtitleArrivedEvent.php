<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Bazarr wrote a subtitle that now waits on the New Subtitles page. Every open page raises one
 * toast with a Review button for it, and a burst of these raises one toast that counts them.
 *
 * The event carries the toast's whole sentence and both addresses, so the page needs no read
 * to raise it. `id` tells a repeat apart, because a reconnecting subscriber hears the topic's
 * last event again.
 */
final readonly class SubtitleArrivedEvent implements MercureEvent
{
    /**
     * @param string $id one arrival's own id
     * @param string $message the toast's sentence, such as "Bazarr downloaded English subtitles for Show, Season 1, Episode 2."
     * @param string $reviewUrl the address that opens this one subtitle, or '' when it cannot open yet
     * @param string $listUrl the New Subtitles page
     */
    public function __construct(
        private string $id,
        private string $message,
        private string $reviewUrl,
        private string $listUrl,
    ) {}

    public function eventType(): string
    {
        return MercureEvents::SUBTITLE_ARRIVED;
    }

    /** @return array{version: int, event_type: string, id: string, message: string, review_url: string, list_url: string} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::SUBTITLE_ARRIVED,
            'id'         => $this->id,
            'message'    => $this->message,
            'review_url' => $this->reviewUrl,
            'list_url'   => $this->listUrl,
        ];
    }
}
