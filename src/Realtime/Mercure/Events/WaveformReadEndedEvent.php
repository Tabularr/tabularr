<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Published on {@see \App\Realtime\Mercure\MercureTopics::waveforms()} when a waveform read of a
 * video's audio track ended, so every Edit step that waited for it asks for the kept waveform, or
 * says that the sound could not be read when `read` is false.
 */
final readonly class WaveformReadEndedEvent implements MercureEvent
{
    public function __construct(
        private int $mediaFileId,
        private int $audioStream,
        private bool $read,
    ) {}

    public function eventType(): string
    {
        return MercureEvents::WAVEFORM_READ_ENDED;
    }

    /** @return array{version: int, event_type: string, media_file_id: int, audio_stream: int, read: bool} */
    public function toArray(): array
    {
        return [
            'version'       => 1,
            'event_type'    => MercureEvents::WAVEFORM_READ_ENDED,
            'media_file_id' => $this->mediaFileId,
            'audio_stream'  => $this->audioStream,
            'read'          => $this->read,
        ];
    }
}
