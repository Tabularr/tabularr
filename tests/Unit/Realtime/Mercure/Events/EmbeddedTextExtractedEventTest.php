<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\EmbeddedTextExtractedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Covers {@see EmbeddedTextExtractedEvent}: the payload a pending subtitle track waits for. */
final class EmbeddedTextExtractedEventTest extends TestCase
{
    public function testReadyCarriesTheVideoAndNoReason(): void
    {
        $event = EmbeddedTextExtractedEvent::ready(42, '42-100-1');

        $payload = $event->toArray();

        self::assertSame(MercureEvents::EMBEDDED_TEXT_EXTRACTED, $event->eventType());
        self::assertSame(MercureEvents::EMBEDDED_TEXT_EXTRACTED, $payload['event_type']);
        self::assertSame(1, $payload['version']);
        self::assertSame(42, $payload['media_file_id']);
        self::assertSame('ready', $payload['state']);
        self::assertSame('', $payload['reason']);
        self::assertSame('42-100-1', $payload['cache_key']);
        self::assertCount(6, $payload);
    }

    public function testFailedCarriesTheReason(): void
    {
        $payload = EmbeddedTextExtractedEvent::failed(7, 'The video cannot be read.', '7-100-1')->toArray();

        self::assertSame('failed', $payload['state']);
        self::assertSame(7, $payload['media_file_id']);
        self::assertSame('The video cannot be read.', $payload['reason']);
    }
}
