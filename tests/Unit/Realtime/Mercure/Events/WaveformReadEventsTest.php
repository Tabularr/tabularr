<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\WaveformReadEndedEvent;
use App\Realtime\Mercure\Events\WaveformReadProgressEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see WaveformReadProgressEvent} and {@see WaveformReadEndedEvent}: the minutes an Edit
 * step shows while a waveform read runs, and its end, each naming the video and its audio track.
 */
final class WaveformReadEventsTest extends TestCase
{
    public function testProgressCarriesTheTrackAndTheMinutesReadOfTheMinutesItPlays(): void
    {
        $event = new WaveformReadProgressEvent(42, 1, 12, 185);

        self::assertSame(MercureEvents::WAVEFORM_READ_PROGRESS, $event->eventType());
        $payload = $event->toArray();
        self::assertSame(MercureEvents::WAVEFORM_READ_PROGRESS, $payload['event_type']);
        self::assertSame([1, 42, 1, 12, 185], [$payload['version'], $payload['media_file_id'], $payload['audio_stream'], $payload['read_minutes'], $payload['total_minutes']]);
        self::assertCount(6, $payload);
        self::assertNull((new WaveformReadProgressEvent(42, 0, 3, null))->toArray()['total_minutes']);
    }

    public function testTheEndSaysWhetherTheTrackWasRead(): void
    {
        $event = new WaveformReadEndedEvent(42, 1, false);

        self::assertSame(MercureEvents::WAVEFORM_READ_ENDED, $event->eventType());
        $payload = $event->toArray();
        self::assertSame(MercureEvents::WAVEFORM_READ_ENDED, $payload['event_type']);
        self::assertSame([1, 42, 1, false], [$payload['version'], $payload['media_file_id'], $payload['audio_stream'], $payload['read']]);
        self::assertCount(5, $payload);
    }
}
