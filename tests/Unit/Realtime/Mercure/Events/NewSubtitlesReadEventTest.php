<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\NewSubtitlesReadEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Pins the event that tells an open New Subtitles page which rows Read New Subtitles read, and its versioned payload. */
final class NewSubtitlesReadEventTest extends TestCase
{
    public function testEventTypeNamesTheRowsRead(): void
    {
        self::assertSame('subtitles.new.read', MercureEvents::NEW_SUBTITLES_READ);
        self::assertSame(MercureEvents::NEW_SUBTITLES_READ, (new NewSubtitlesReadEvent([7]))->eventType());
    }

    public function testPayloadCarriesOnlyTheSchemaVersionEventTypeAndTheRows(): void
    {
        $payload = (new NewSubtitlesReadEvent([7, 9]))->toArray();

        self::assertSame(['version', 'event_type', 'rows'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::NEW_SUBTITLES_READ, $payload['event_type']);
        self::assertSame([7, 9], $payload['rows']);
    }
}
