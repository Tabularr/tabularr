<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Core\Events\EventEntry;
use App\Realtime\Mercure\Events\EventsFlushedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/** Holds the complete event row envelope delivered to the live events panel. */
final class EventsFlushedEventTest extends TestCase
{
    /** Nullable fields retain their keys so live rows share one wire schema. */
    public function testAllRowFieldsAndOrderSurviveSerialization(): void
    {
        $first = new EventEntry('created', 'last', 'warning', 'scan', 'First', 'origin', 'source', 17, 23, 4, 91);
        $second = new EventEntry('later', 'latest', 'error', 'task', 'Second', null, 'worker', 19, null);
        $event = EventsFlushedEvent::make([$first, $second]);

        self::assertSame(MercureEvents::EVENTS_FLUSHED, $event->eventType());
        /** @phpstan-ignore mercure.inlinePayload (The expected envelope is assertion data, not a published payload.) */
        self::assertSame([
            'version' => 1,
            'event_type' => MercureEvents::EVENTS_FLUSHED,
            'rows' => [
                ['id' => 91, 'created_at' => 'created', 'last_at' => 'last', 'level' => 'warning', 'type' => 'scan', 'message' => 'First', 'origin' => 'origin', 'source_tag' => 'source', 'pid' => 17, 'job_id' => 23, 'repeat_count' => 4],
                ['id' => null, 'created_at' => 'later', 'last_at' => 'latest', 'level' => 'error', 'type' => 'task', 'message' => 'Second', 'origin' => null, 'source_tag' => 'worker', 'pid' => 19, 'job_id' => null, 'repeat_count' => 1],
            ],
        ], $event->toArray());
    }

    /** Empty flushes retain the version and event type consumed by the browser. */
    public function testEmptyFlushKeepsAnEmptyRowList(): void
    {
        /** @phpstan-ignore mercure.inlinePayload (The expected envelope is assertion data, not a published payload.) */
        self::assertSame(['version' => 1, 'event_type' => MercureEvents::EVENTS_FLUSHED, 'rows' => []], EventsFlushedEvent::make([])->toArray());
    }
}
