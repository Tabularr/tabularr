<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * The background stored what a subtitle manager's history says of the subtitles of these New
 * Subtitles rows, or no subtitle manager answered when it asked about them. An open New Subtitles
 * page draws those of them it shows again, so each row says where its subtitle came from as soon
 * as its read lands, or when Tabularr asks again.
 */
final readonly class SubtitleDownloadsReadEvent implements MercureEvent
{
    /** @param list<int> $newSubtitleIds the `media_new_subtitles` rows whose subtitle now has a stored read, or whose read failed */
    public function __construct(private array $newSubtitleIds) {}

    public function eventType(): string
    {
        return MercureEvents::SUBTITLE_DOWNLOADS_READ;
    }

    /** @return array{version: int, event_type: string, rows: list<int>} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::SUBTITLE_DOWNLOADS_READ,
            'rows'       => $this->newSubtitleIds,
        ];
    }
}
