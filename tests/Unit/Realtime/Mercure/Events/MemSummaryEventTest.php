<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\MemSummaryEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see MemSummaryEvent}. The worker RSS summary. It is the one legacy event with
 * neither a `version` nor a `timestamp` field; the payload is just the event type and the
 * formatted memory string.
 */
final class MemSummaryEventTest extends TestCase
{
    public function testEventTypeIsMemSummary(): void
    {
        self::assertSame(
            MercureEvents::MEM_SUMMARY,
            MemSummaryEvent::make('64.5 MB')->eventType(),
        );
    }

    public function testToArrayCarriesOnlyTheEventTypeAndMemoryString(): void
    {
        $payload = MemSummaryEvent::make('64.5 MB')->toArray();

        self::assertSame(MercureEvents::MEM_SUMMARY, $payload['event_type']);
        self::assertSame('64.5 MB', $payload['current_mb']);
        // Deliberately no envelope version and no timestamp on this legacy event.
        self::assertArrayNotHasKey('version', $payload);
        self::assertArrayNotHasKey('timestamp', $payload);
    }
}
