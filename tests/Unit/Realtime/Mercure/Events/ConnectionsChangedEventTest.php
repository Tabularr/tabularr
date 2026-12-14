<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\ConnectionsChangedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Pins the event type that tells every open page a connection was added, removed, or changed, and its payload, which carries only the schema version and the type. */
final class ConnectionsChangedEventTest extends TestCase
{
    public function testEventTypeNamesConnectionsChanged(): void
    {
        self::assertSame(MercureEvents::CONNECTIONS_CHANGED, (new ConnectionsChangedEvent())->eventType());
        self::assertSame('connections.changed', MercureEvents::CONNECTIONS_CHANGED);
    }

    public function testPayloadCarriesOnlyTheSchemaVersionAndEventType(): void
    {
        $payload = (new ConnectionsChangedEvent())->toArray();

        self::assertSame(['version', 'event_type'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::CONNECTIONS_CHANGED, $payload['event_type']);
    }
}
