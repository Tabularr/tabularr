<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\HealthChangedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Pins the event type that tells every open page what Status shows changed, and its payload, which carries only the schema version and the type. */
final class HealthChangedEventTest extends TestCase
{
    public function testEventTypeNamesHealthChanged(): void
    {
        self::assertSame(MercureEvents::HEALTH_CHANGED, (new HealthChangedEvent())->eventType());
        self::assertSame('health.changed', MercureEvents::HEALTH_CHANGED);
    }

    public function testPayloadCarriesOnlyTheSchemaVersionAndEventType(): void
    {
        $payload = (new HealthChangedEvent())->toArray();

        self::assertSame(['version', 'event_type'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::HEALTH_CHANGED, $payload['event_type']);
    }
}
