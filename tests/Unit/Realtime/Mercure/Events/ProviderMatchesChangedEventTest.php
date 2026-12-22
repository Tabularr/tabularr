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

        self::assertSame(['version', 'event_type', 'title_ids', 'redraw', 'applying', 'server_reads', 'run_id'], array_keys($payload));
        self::assertFalse($payload['applying'], 'A decision names no series a server is still applying an order of.');
        self::assertTrue((new ProviderMatchesChangedEvent([7], redraw: true, serverReads: true))->toArray()['server_reads'], 'The end of the servers\' reads after a rename draws only the cards that wait for it.');
        self::assertSame(41, (new ProviderMatchesChangedEvent([7], redraw: true, runId: 41))->toArray()['run_id'], 'A run started on a series is named, so a card that shows it draws nothing.');
        self::assertTrue((new ProviderMatchesChangedEvent([7], redraw: true, applying: true))->toArray()['applying'], 'A run that reads a series again soon after its change names it as one its server is still applying.');
        self::assertFalse($payload['redraw'], 'A decision takes its titles off their views.');
        self::assertTrue((new ProviderMatchesChangedEvent([7], redraw: true))->toArray()['redraw'], 'A run that set an order has each view that shows its titles drawn again.');
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::PROVIDER_MATCHES_CHANGED, $payload['event_type']);
        self::assertSame([], $payload['title_ids']);
        self::assertSame([7, 12], (new ProviderMatchesChangedEvent([7, 12]))->toArray()['title_ids']);
    }
}
