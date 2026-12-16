<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\FileScanningEvent;
use App\Realtime\Mercure\Events\FileStatusEvent;
use App\Realtime\Mercure\Events\MemSummaryEvent;
use App\Realtime\Mercure\Events\TaskFileUpdatedEvent;
use App\Realtime\Mercure\Events\TaskJobsMutatedEvent;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

final class EventFactoriesTest extends TestCase
{
    // TaskProgressEvent

    public function testTaskProgressEventMatchesLegacyOutput(): void
    {
        $event = TaskProgressEvent::make(42, 'running', 55, 'Processing...', '/path/file.mkv', 'my-task', ['extra' => 1], 99);

        $this->assertInstanceOf(MercureEvent::class, $event);
        $this->assertSame('task.progress', $event->eventType());

        $arr = $event->toArray();
        $this->assertSame(1, $arr['version']);
        $this->assertSame('task.progress', $arr['event_type']);
        $this->assertSame(42, $arr['task_job_id']);
        $this->assertSame('running', $arr['status']);
        $this->assertSame(55, $arr['percent']);
        $this->assertSame('Processing...', $arr['message']);
        $this->assertSame('/path/file.mkv', $arr['current_file']);
        $this->assertSame('my-task', $arr['task_key']);
        $this->assertSame(99, $arr['media_file_id']);
        $this->assertSame(1, $arr['extra']);
        $this->assertArrayHasKey('timestamp', $arr);
    }

    public function testTaskProgressEventClampsPercent(): void
    {
        $arr = TaskProgressEvent::make(1, 'running', 150, 'x', null, 't', [])->toArray();
        $this->assertSame(100, $arr['percent']);

        $arr2 = TaskProgressEvent::make(1, 'running', -10, 'x', null, 't', [])->toArray();
        $this->assertSame(0, $arr2['percent']);
    }

    public function testTaskProgressEventQueuedFactory(): void
    {
        $event = TaskProgressEvent::queued(7, 'scanner', 'canceled');
        $arr = $event->toArray();

        $this->assertSame('task.progress', $event->eventType());
        $this->assertSame('canceled', $arr['status']);
        $this->assertSame(0, $arr['percent']);
        $this->assertSame('Job canceled.', $arr['message']);
        $this->assertNull($arr['current_file']);
        $this->assertArrayNotHasKey('media_file_id', $arr);
    }

    /** 690 1: a run whose start moved later is queued, and says so, so the pages read themselves again. */
    public function testTaskProgressEventStartMovedFactory(): void
    {
        $arr = TaskProgressEvent::startMoved(7, 'scanner')->toArray();

        $this->assertSame('queued', $arr['status']);
        $this->assertTrue($arr[TaskProgressEvent::START_MOVED]);
        $this->assertArrayNotHasKey(TaskProgressEvent::START_MOVED, TaskProgressEvent::queued(7, 'scanner', 'queued')->toArray());
    }

    public function testTaskProgressEventOmitsMediaFileIdWhenNull(): void
    {
        $arr = TaskProgressEvent::make(1, 'running', 50, 'x', null, 't', [], null)->toArray();
        $this->assertArrayNotHasKey('media_file_id', $arr);
    }

    // TaskJobsMutatedEvent

    public function testTaskJobsMutatedStatusSetCarriesCountAndStatus(): void
    {
        $event = TaskJobsMutatedEvent::statusSet(2, 'completed');

        $this->assertInstanceOf(MercureEvent::class, $event);
        $this->assertSame('task.jobs.mutated', $event->eventType());

        $arr = $event->toArray();
        $this->assertSame(2, $arr['version']);
        $this->assertSame('task.jobs.mutated', $arr['event_type']);
        $this->assertSame('status_set', $arr['action']);
        $this->assertSame(2, $arr['job_count']);
        $this->assertSame('completed', $arr['status']);
        $this->assertArrayHasKey('timestamp', $arr);
    }

    public function testTaskJobsMutatedDeletedOmitsStatusBecauseDeletionHasNone(): void
    {
        // Regression: bulk delete published a job-progress event with
        // status='deleted'. A status no job ever holds and no client matched.
        // A deletion is an action on the list, not a state a job can be in.
        $arr = TaskJobsMutatedEvent::deleted(1)->toArray();

        $this->assertSame('deleted', $arr['action']);
        $this->assertSame(1, $arr['job_count']);
        $this->assertArrayNotHasKey('status', $arr);
    }

    public function testTaskJobsMutatedIsNotAJobProgressEvent(): void
    {
        // The whole point of the separate type: it carries no task_job_id, so it
        // can never again be a progress event about a sentinel "job 0" that
        // every dashboard consumer silently drops.
        $arr = TaskJobsMutatedEvent::deleted(1)->toArray();

        $this->assertNotSame(MercureEvents::TASK_PROGRESS, $arr['event_type']);
        $this->assertArrayNotHasKey('task_job_id', $arr);
    }

    // TaskFileUpdatedEvent

    public function testTaskFileUpdatedEventMatchesLegacyOutput(): void
    {
        $event = TaskFileUpdatedEvent::make(42, 'success', 99);
        $arr = $event->toArray();

        $this->assertSame('task.file.updated', $event->eventType());
        $this->assertSame(2, $arr['version']);
        $this->assertSame(42, $arr['task_job_id']);
        $this->assertSame(99, $arr['media_file_id']);
        $this->assertSame('success', $arr['status']);
        $this->assertSame('/partials/task-monitor/42/row/99', $arr['row_path']);
        $this->assertArrayHasKey('timestamp', $arr);
    }

    // FileScanningEvent

    public function testFileScanningEventMatchesLegacyOutput(): void
    {
        $event = FileScanningEvent::make(100, 'scan-abc');
        $arr = $event->toArray();

        $this->assertSame('file.scanning', $event->eventType());
        $this->assertSame(1, $arr['version']);
        $this->assertSame(100, $arr['media_file_id']);
        $this->assertSame('scan-abc', $arr['task_job_id']);
        $this->assertArrayHasKey('timestamp', $arr);
    }

    // FileStatusEvent

    public function testFileStatusEventMatchesLegacyOutput(): void
    {
        $event = FileStatusEvent::forTask('skipped', [1, 2, 3], 9);
        $arr = $event->toArray();

        $this->assertSame('file.status', $event->eventType());
        $this->assertSame(1, $arr['version']);
        $this->assertSame('skipped', $arr['status']);
        $this->assertSame([1, 2, 3], $arr['file_ids']);
        $this->assertArrayHasKey('timestamp', $arr);
    }

    // MemSummaryEvent

    public function testMemSummaryEventMatchesLegacyOutput(): void
    {
        $event = MemSummaryEvent::make('128.5 MB');
        $arr = $event->toArray();

        $this->assertSame('mem.summary', $event->eventType());
        $this->assertArrayNotHasKey('version', $arr); // legacy inconsistency
        $this->assertSame('128.5 MB', $arr['current_mb']);
    }
}
