<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\FileScanningEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see FileScanningEvent}. The "work started on this file" scan-topic payload.
 */
final class FileScanningEventTest extends TestCase
{
    public function testEventTypeIsFileScanning(): void
    {
        self::assertSame(
            MercureEvents::FILE_SCANNING,
            FileScanningEvent::make(1, 'job1')->eventType(),
        );
    }

    public function testToArrayCarriesTheFileIdAndScanJob(): void
    {
        $payload = FileScanningEvent::make(42, 'scan-7')->toArray();

        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::FILE_SCANNING, $payload['event_type']);
        self::assertSame(42, $payload['media_file_id']);
        self::assertSame('scan-7', $payload['task_job_id']);
        self::assertArrayHasKey('timestamp', $payload);
    }
}
