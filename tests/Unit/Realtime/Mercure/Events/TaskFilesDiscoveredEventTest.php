<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\TaskFilesDiscoveredEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TaskFilesDiscoveredEvent}. The batch "these file ids were discovered"
 * accelerator. make() reindexes the id list with array_values so the payload is always a
 * JSON array, never an object with sparse keys.
 */
final class TaskFilesDiscoveredEventTest extends TestCase
{
    public function testEventTypeIsTaskFilesDiscovered(): void
    {
        self::assertSame(
            MercureEvents::TASK_FILES_DISCOVERED,
            TaskFilesDiscoveredEvent::make(1, [1])->eventType(),
        );
    }

    public function testToArrayCarriesTheJobAndIdList(): void
    {
        $payload = TaskFilesDiscoveredEvent::make(7, [10, 11, 12])->toArray();

        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::TASK_FILES_DISCOVERED, $payload['event_type']);
        self::assertSame(7, $payload['task_job_id']);
        self::assertSame([10, 11, 12], $payload['media_file_ids']);
        self::assertArrayHasKey('timestamp', $payload);
    }

    public function testASparselyKeyedIdListIsReindexedToAList(): void
    {
        // A caller may pass a filtered array with gaps; array_values() must repack it so
        // it serializes as a JSON array, not an object.
        $payload = TaskFilesDiscoveredEvent::make(7, [5 => 10, 9 => 11])->toArray();

        self::assertSame([10, 11], $payload['media_file_ids']);
    }
}
