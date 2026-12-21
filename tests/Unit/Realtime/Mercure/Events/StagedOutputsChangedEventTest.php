<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\StagedOutputsChangedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the staged badge event type and its versioned count payload. */
final class StagedOutputsChangedEventTest extends TestCase
{
    public function testEventTypeNamesStagedOutputsChanged(): void
    {
        self::assertSame(MercureEvents::STAGED_OUTPUTS_CHANGED, (new StagedOutputsChangedEvent(3))->eventType());
    }

    /** @return iterable<string, array{int}> */
    public static function waitingCounts(): iterable
    {
        yield 'files waiting' => [37];
        yield 'no files waiting' => [0];
    }

    #[DataProvider('waitingCounts')]
    public function testPayloadCarriesOnlyTheSchemaVersionEventTypeAndCount(int $count): void
    {
        $payload = (new StagedOutputsChangedEvent($count))->toArray();

        self::assertSame(['version', 'event_type', 'count'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::STAGED_OUTPUTS_CHANGED, $payload['event_type']);
        self::assertSame($count, $payload['count']);
    }

    /** A message that knows which rows it is about names them, so an open page reads only those. */
    public function testAMessageNamesTheRowsItIsAboutWhenItKnowsThem(): void
    {
        $payload = (new StagedOutputsChangedEvent(5, [41, 40]))->toArray();

        self::assertSame(['version', 'event_type', 'count', 'ids'], array_keys($payload));
        self::assertSame([41, 40], $payload['ids'] ?? null);
    }
}
