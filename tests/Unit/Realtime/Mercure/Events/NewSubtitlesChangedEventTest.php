<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\NewSubtitlesChangedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the New Subtitles event type and its versioned payload of the count and the rows marked as checked or ignored. */
final class NewSubtitlesChangedEventTest extends TestCase
{
    public function testEventTypeNamesNewSubtitlesChanged(): void
    {
        self::assertSame(MercureEvents::NEW_SUBTITLES_CHANGED, (new NewSubtitlesChangedEvent(3))->eventType());
    }

    /** @return iterable<string, array{int}> */
    public static function waitingCounts(): iterable
    {
        yield 'subtitles waiting' => [37];
        yield 'no subtitle waiting' => [0];
    }

    #[DataProvider('waitingCounts')]
    public function testPayloadCarriesOnlyTheSchemaVersionEventTypeCountAndMarkedRows(int $count): void
    {
        $payload = (new NewSubtitlesChangedEvent($count))->toArray();

        self::assertSame(['version', 'event_type', 'count', 'checked', 'ignored'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::NEW_SUBTITLES_CHANGED, $payload['event_type']);
        self::assertSame($count, $payload['count']);
        self::assertSame([], $payload['checked']);
        self::assertSame([], $payload['ignored']);
    }

    /**
     * A mark names the rows it marked as checked, so a page open in another tab draws those of
     * them it shows as checked at once, without drawing its whole list again.
     */
    public function testAMarkNamesTheRowsItMarkedAsChecked(): void
    {
        self::assertSame([7, 9], (new NewSubtitlesChangedEvent(4, [7, 9]))->toArray()['checked']);
    }

    /**
     * Ignore names the rows it ignored, so a page open in another tab draws those of them it
     * shows as ignored at once, in their places on Waiting, as it draws a checked row.
     */
    public function testIgnoreNamesTheRowsItIgnored(): void
    {
        $payload = (new NewSubtitlesChangedEvent(4, ignored: [11]))->toArray();

        self::assertSame([], $payload['checked']);
        self::assertSame([11], $payload['ignored']);
    }
}
