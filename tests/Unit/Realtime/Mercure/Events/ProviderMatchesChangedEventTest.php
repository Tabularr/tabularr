<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Pins the event type that tells every open page a decision changed what Metadata Matches counts, and its payload, which carries the schema version, the type, and the titles the decision took off their views. */
final class ProviderMatchesChangedEventTest extends TestCase
{
    public function testEventTypeNamesProviderMatchesChanged(): void
    {
        self::assertSame(MercureEvents::PROVIDER_MATCHES_CHANGED, (new ProviderMatchesChangedEvent())->eventType());
    }

    public function testPayloadCarriesTheSchemaVersionTheEventTypeAndTheDecidedTitles(): void
    {
        $payload = (new ProviderMatchesChangedEvent())->toArray();

        self::assertSame(['version', 'event_type', 'title_ids'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::PROVIDER_MATCHES_CHANGED, $payload['event_type']);
        self::assertSame([], $payload['title_ids']);
        self::assertSame([7, 12], (new ProviderMatchesChangedEvent([7, 12]))->toArray()['title_ids']);
    }
}
