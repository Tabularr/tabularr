<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\LibraryStatsReadyEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see LibraryStatsReadyEvent}. The "library stats recomputed, reload the panel"
 * broadcast. Its payload deliberately has no timestamp, and library_id is nullable
 * (null = all libraries).
 */
final class LibraryStatsReadyEventTest extends TestCase
{
    public function testEventTypeIsLibraryStatsReady(): void
    {
        self::assertSame(
            MercureEvents::LIBRARY_STATS_READY,
            LibraryStatsReadyEvent::forLibrary(1)->eventType(),
        );
    }

    public function testToArrayCarriesTheLibraryIdWithoutATimestamp(): void
    {
        $payload = LibraryStatsReadyEvent::forLibrary(4)->toArray();

        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::LIBRARY_STATS_READY, $payload['event_type']);
        self::assertSame(4, $payload['library_id']);
        self::assertArrayNotHasKey('timestamp', $payload);
    }

    public function testANullLibraryIdIsPreservedAsNull(): void
    {
        // null = "all libraries"; the key is present and null, not omitted.
        $payload = LibraryStatsReadyEvent::forLibrary(null)->toArray();

        self::assertArrayHasKey('library_id', $payload);
        self::assertNull($payload['library_id']);
    }
}
