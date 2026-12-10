<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Published on {@see \App\Realtime\Mercure\MercureTopics::speechChecks()} when a check of one of
 * a video's subtitles against its speech ends, so a Sync to Speech step that waits on it draws
 * itself again with what the check found.
 */
final readonly class SpeechCheckedEvent implements MercureEvent
{
    public function __construct(private int $mediaFileId) {}

    public function eventType(): string
    {
        return MercureEvents::SPEECH_CHECKED;
    }

    /** @return array{version: int, event_type: string, media_file_id: int} */
    public function toArray(): array
    {
        return [
            'version'       => 1,
            'event_type'    => MercureEvents::SPEECH_CHECKED,
            'media_file_id' => $this->mediaFileId,
        ];
    }
}
