<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Published on {@see \App\Realtime\Mercure\MercureTopics::mediaInfoRead()} when the MediaInfo of
 * these files is stored, so a New Subtitles row whose Video cell names its video by the file's
 * name, because nothing gave a quality or a resolution yet, is drawn again with the resolution
 * MediaInfo measured.
 */
final readonly class MediaInfoReadEvent implements MercureEvent
{
    /** @param list<int> $mediaFileIds */
    public function __construct(private array $mediaFileIds) {}

    public function eventType(): string
    {
        return MercureEvents::MEDIAINFO_READ;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'        => 1,
            'event_type'     => MercureEvents::MEDIAINFO_READ,
            'media_file_ids' => $this->mediaFileIds,
        ];
    }
}
