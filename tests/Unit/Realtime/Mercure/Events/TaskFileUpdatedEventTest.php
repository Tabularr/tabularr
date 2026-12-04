<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\TaskFileUpdatedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TaskFileUpdatedEvent}. The per-file row update in the task monitor.
 *
 * Worth pinning: the make() factory reorders its (jobId, status, mediaFileId) arguments
 * onto the payload correctly and derives the HTMX row partial path from the job and file
 * ids, and the envelope is VERSION 2 (this event was bumped; the others are 1).
 */
final class TaskFileUpdatedEventTest extends TestCase
{
    public function testEventTypeIsTaskFileUpdated(): void
    {
        self::assertSame(
            MercureEvents::TASK_FILE_UPDATED,
            TaskFileUpdatedEvent::make(1, 'done', 2)->eventType(),
        );
    }

    public function testToArrayMapsTheReorderedArgumentsAndIsVersionTwo(): void
    {
        $payload = TaskFileUpdatedEvent::make(3, 'completed', 42)->toArray();

        self::assertSame(2, $payload['version']);
        self::assertSame(MercureEvents::TASK_FILE_UPDATED, $payload['event_type']);
        self::assertSame(3, $payload['task_job_id']);
        self::assertSame(42, $payload['media_file_id']);
        self::assertSame('completed', $payload['status']);
        self::assertArrayHasKey('timestamp', $payload);
    }

    public function testRowPathIsDerivedFromTheJobAndFileIds(): void
    {
        $payload = TaskFileUpdatedEvent::make(3, 'completed', 42)->toArray();

        self::assertSame('/partials/task-monitor/3/row/42', $payload['row_path']);
    }

    public function testLaneAndReasonLeaveTheMonitorStatusUnchanged(): void
    {
        $payload = TaskFileUpdatedEvent::make(3, 'skipped', 42, 'deferred', 'modified 2 s ago')->toArray();
        self::assertSame('skipped', $payload['status']);
        self::assertSame('deferred', $payload['lane']);
        self::assertSame('modified 2 s ago', $payload['reason']);
    }

}
