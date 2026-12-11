<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\SpeechReadProgressEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Covers {@see SpeechReadProgressEvent}: the minutes a Sync to Audio step shows while a read runs. */
final class SpeechReadProgressEventTest extends TestCase
{
    public function testItCarriesTheVideoAndTheMinutesReadOfTheMinutesItPlays(): void
    {
        $event = new SpeechReadProgressEvent(42, 12, 43);

        $payload = $event->toArray();

        self::assertSame(MercureEvents::SPEECH_READ_PROGRESS, $event->eventType());
        self::assertSame(MercureEvents::SPEECH_READ_PROGRESS, $payload['event_type']);
        self::assertSame(1, $payload['version']);
        self::assertSame(42, $payload['media_file_id']);
        self::assertSame(12, $payload['read_minutes']);
        self::assertSame(43, $payload['total_minutes']);
        self::assertCount(5, $payload);
    }

    public function testATrackOfUnknownLengthHasNoTotal(): void
    {
        self::assertNull((new SpeechReadProgressEvent(7, 3, null))->toArray()['total_minutes']);
    }
}
