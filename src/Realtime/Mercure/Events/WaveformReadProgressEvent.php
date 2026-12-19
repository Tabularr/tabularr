<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Published on {@see \App\Realtime\Mercure\MercureTopics::waveforms()} while a waveform read of a
 * video's audio track runs, with how many whole minutes of the track it has read and how many the
 * track plays, so every Edit step that waits for the read says how far it got. The total is null
 * when the video's container does not say how long the track plays.
 */
final readonly class WaveformReadProgressEvent implements MercureEvent
{
    public function __construct(
        private int $mediaFileId,
        private int $audioStream,
        private int $readMinutes,
        private ?int $totalMinutes,
    ) {}

    public function eventType(): string
    {
        return MercureEvents::WAVEFORM_READ_PROGRESS;
    }

    /** @return array{version: int, event_type: string, media_file_id: int, audio_stream: int, read_minutes: int, total_minutes: int|null} */
    public function toArray(): array
    {
        return [
            'version'       => 1,
            'event_type'    => MercureEvents::WAVEFORM_READ_PROGRESS,
            'media_file_id' => $this->mediaFileId,
            'audio_stream'  => $this->audioStream,
            'read_minutes'  => $this->readMinutes,
            'total_minutes' => $this->totalMinutes,
        ];
    }
}
