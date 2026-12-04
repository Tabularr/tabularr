<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\SubtitleDownloadsReadEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Pins the event that tells an open New Subtitles page which rows the background read, and its versioned payload. */
final class SubtitleDownloadsReadEventTest extends TestCase
{
    public function testEventTypeNamesTheDownloadsRead(): void
    {
        self::assertSame('subtitles.downloads.read', MercureEvents::SUBTITLE_DOWNLOADS_READ);
        self::assertSame(MercureEvents::SUBTITLE_DOWNLOADS_READ, (new SubtitleDownloadsReadEvent([7]))->eventType());
    }

    public function testPayloadCarriesOnlyTheSchemaVersionEventTypeAndTheRows(): void
    {
        $payload = (new SubtitleDownloadsReadEvent([7, 9]))->toArray();

        self::assertSame(['version', 'event_type', 'rows'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::SUBTITLE_DOWNLOADS_READ, $payload['event_type']);
        self::assertSame([7, 9], $payload['rows']);
    }
}
