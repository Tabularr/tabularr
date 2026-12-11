<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Published on {@see \App\Realtime\Mercure\MercureTopics::speechChecks()} while Read Audio for
 * Subtitle Checks reads a video's audio, with how many whole minutes of the track it has read and
 * how many the track plays, so a Sync to Audio step that waits on the read says how far it got.
 * The total is null when the video's container does not say how long the track plays.
 */
final readonly class SpeechReadProgressEvent implements MercureEvent
{
    public function __construct(
        private int $mediaFileId,
        private int $readMinutes,
        private ?int $totalMinutes,
    ) {}

    public function eventType(): string
    {
        return MercureEvents::SPEECH_READ_PROGRESS;
    }

    /** @return array{version: int, event_type: string, media_file_id: int, read_minutes: int, total_minutes: int|null} */
    public function toArray(): array
    {
        return [
            'version'       => 1,
            'event_type'    => MercureEvents::SPEECH_READ_PROGRESS,
            'media_file_id' => $this->mediaFileId,
            'read_minutes'  => $this->readMinutes,
            'total_minutes' => $this->totalMinutes,
        ];
    }
}
