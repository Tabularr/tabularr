<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\FileStatusEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see FileStatusEvent}. The batched "these file ids are now <status>" payload
 * published on the scan topic. The contract worth pinning is the exact wire shape every
 * dashboard consumer keys off.
 */
final class FileStatusEventTest extends TestCase
{
    public function testEventTypeIsFileStatus(): void
    {
        self::assertSame(
            MercureEvents::FILE_STATUS,
            FileStatusEvent::forScan('completed', [1], '9')->eventType(),
        );
    }

    public function testToArrayCarriesTheStatusAndIdsInTheVersionedEnvelope(): void
    {
        $payload = FileStatusEvent::forScan('completed', [10, 11, 12], '9')->toArray();

        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::FILE_STATUS, $payload['event_type']);
        self::assertSame('completed', $payload['status']);
        self::assertSame([10, 11, 12], $payload['file_ids']);
        self::assertArrayHasKey('timestamp', $payload);
        self::assertIsString($payload['timestamp']);
    }

    public function testAnEmptyIdListStaysAnEmptyList(): void
    {
        self::assertSame([], FileStatusEvent::forScan('completed', [], '9')->toArray()['file_ids']);
    }

    /** The task monitor filters by task_job_id, so a scan names its run in a key of its own. */
    public function testAScanNamesItsRunApartFromATasks(): void
    {
        $scan = FileStatusEvent::forScan('failed', [1], '9')->toArray();
        self::assertSame(['9', 'failed', 'failed'], [$scan['scan_job_id'], $scan['status'], $scan['lane']]);
        self::assertArrayNotHasKey('task_job_id', $scan);
        self::assertArrayNotHasKey('scan_job_id', FileStatusEvent::forTask('skipped', [1], 9)->toArray());
    }

    public function testTaskEngineShapeCarriesTheJobIdForTheMonitorFilter(): void
    {
        $payload = FileStatusEvent::forTask('skipped', [7, 8], 42)->toArray();

        self::assertSame(42, $payload['task_job_id']);
        self::assertSame('skipped', $payload['status']);
        self::assertSame([7, 8], $payload['file_ids']);
    }

    public function testLaneAndReasonLeaveTheMonitorStatusUnchanged(): void
    {
        $payload = FileStatusEvent::forTask('skipped', [42, 43], 3, 'deferred', [42 => 'modified 2 s ago'])->toArray();
        self::assertSame('skipped', $payload['status']);
        self::assertSame('deferred', $payload['lane']);
        self::assertSame([42 => 'modified 2 s ago'], $payload['reasons']);
        self::assertSame('', $payload['reason']);
    }

    /** A scan did one thing to every file of the batch, so it is said once. */
    public function testAScanSaysWhatItDidToEveryFile(): void
    {
        $payload = FileStatusEvent::forScan('completed', [42, 43], '9', 'Read MediaInfo')->toArray();
        self::assertSame('Read MediaInfo', $payload['reason']);
        self::assertArrayNotHasKey('reasons', $payload);
    }

}
