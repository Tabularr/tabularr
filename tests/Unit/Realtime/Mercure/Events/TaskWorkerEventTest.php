<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\TaskWorkerEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TaskWorkerEvent}, the background runner's word on a running run's worker. It is
 * its own event type, so a page that follows progress never takes it for a new line, and it
 * carries no line, percent, or status that such a page could apply.
 */
final class TaskWorkerEventTest extends TestCase
{
    public function testThePayloadNamesTheRunTheWorkersStateAndHowLongItHasBeenQuiet(): void
    {
        $event = TaskWorkerEvent::make(42, 'silent', 960);
        $payload = $event->toArray();

        self::assertSame(MercureEvents::TASK_WORKER, $event->eventType());
        self::assertSame('task.worker', MercureEvents::TASK_WORKER);
        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::TASK_WORKER, $payload['event_type']);
        self::assertSame(42, $payload['task_job_id']);
        self::assertSame('silent', $payload['worker']);
        self::assertSame(960, $payload['quiet_seconds']);
        self::assertArrayNotHasKey('status', $payload);
        self::assertArrayNotHasKey('message', $payload);
        self::assertArrayNotHasKey('percent', $payload);
    }

    public function testAQuietTimeBelowZeroIsZero(): void
    {
        self::assertSame(0, TaskWorkerEvent::make(1, 'working', -5)->toArray()['quiet_seconds']);
    }
}
