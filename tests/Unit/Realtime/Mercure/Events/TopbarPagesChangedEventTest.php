<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\TopbarPagesChangedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Pins the event type that tells every top bar to fetch its pages again, and its payload, which carries only the schema version and the type. */
final class TopbarPagesChangedEventTest extends TestCase
{
    public function testEventTypeNamesTopbarPagesChanged(): void
    {
        self::assertSame(MercureEvents::TOPBAR_PAGES_CHANGED, (new TopbarPagesChangedEvent())->eventType());
    }

    public function testPayloadCarriesOnlyTheSchemaVersionAndEventType(): void
    {
        $payload = (new TopbarPagesChangedEvent())->toArray();

        self::assertSame(['version', 'event_type'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::TOPBAR_PAGES_CHANGED, $payload['event_type']);
    }
}
