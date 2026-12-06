<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TaskProgressEvent}. The progress/life-cycle event every task path emits.
 *
 * The payload logic: percent is clamped into [0, 100], `media_file_id` is
 * present only for a real positive id, arbitrary `extra` fields are merged on top of the
 * base envelope, and the {@see TaskProgressEvent::queued} convenience factory composes a
 * minimal "Job <status>." event.
 */
final class TaskProgressEventTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function payload(
        int $jobId = 7,
        string $status = 'running',
        int $percent = 50,
        string $message = 'Working',
        ?string $currentFile = '/media/x.mkv',
        string $taskKey = 'fix-audio',
        array $extra = [],
        ?int $mediaFileId = null,
    ): array {
        return TaskProgressEvent::make($jobId, $status, $percent, $message, $currentFile, $taskKey, $extra, $mediaFileId)
            ->toArray();
    }

    public function testEventTypeIsTaskProgress(): void
    {
        self::assertSame(
            MercureEvents::TASK_PROGRESS,
            TaskProgressEvent::make(1, 'running', 0, '', null, 't')->eventType(),
        );
    }

    public function testMakeProducesTheFullVersionedEnvelope(): void
    {
        $payload = $this->payload();

        self::assertSame(1, $payload['version']);
        self::assertSame(MercureEvents::TASK_PROGRESS, $payload['event_type']);
        self::assertSame(7, $payload['task_job_id']);
        self::assertSame('running', $payload['status']);
        self::assertSame(50, $payload['percent']);
        self::assertSame('Working', $payload['message']);
        self::assertSame('/media/x.mkv', $payload['current_file']);
        self::assertSame('fix-audio', $payload['task_key']);
        self::assertArrayHasKey('timestamp', $payload);
    }

    // percent clamp

    public function testPercentIsClampedToTheUpperBound(): void
    {
        self::assertSame(100, $this->payload(percent: 150)['percent']);
    }

    public function testPercentIsClampedToTheLowerBound(): void
    {
        self::assertSame(0, $this->payload(percent: -5)['percent']);
    }

    public function testPercentInRangeIsPreserved(): void
    {
        self::assertSame(37, $this->payload(percent: 37)['percent']);
    }

    // media_file_id conditional

    public function testMediaFileIdIsIncludedForAPositiveId(): void
    {
        self::assertSame(42, $this->payload(mediaFileId: 42)['media_file_id']);
    }

    public function testMediaFileIdIsOmittedWhenNull(): void
    {
        self::assertArrayNotHasKey('media_file_id', $this->payload(mediaFileId: null));
    }

    public function testMediaFileIdIsOmittedWhenZero(): void
    {
        // The guard is `!== null && > 0`; a 0 (or negative) is not a real file id.
        self::assertArrayNotHasKey('media_file_id', $this->payload(mediaFileId: 0));
    }

    // extra merge

    public function testExtraFieldsAreMergedIntoThePayload(): void
    {
        self::assertSame('bar', $this->payload(extra: ['foo' => 'bar'])['foo']);
    }

    public function testExtraOverridesBaseFieldsOfTheSameKey(): void
    {
        // array_merge(base, extra) → extra wins on a key collision.
        self::assertSame('overridden', $this->payload(status: 'running', extra: ['status' => 'overridden'])['status']);
    }

    // queued() convenience factory

    public function testQueuedComposesAMinimalEvent(): void
    {
        $payload = TaskProgressEvent::queued(9, 'my-task', 'queued')->toArray();

        self::assertSame(9, $payload['task_job_id']);
        self::assertSame('my-task', $payload['task_key']);
        self::assertSame('queued', $payload['status']);
        self::assertSame(0, $payload['percent']);
        self::assertSame('Job queued.', $payload['message']);
        self::assertNull($payload['current_file']);
        self::assertArrayNotHasKey('media_file_id', $payload);
    }

    public function testQueuedMessageEchoesTheStatus(): void
    {
        self::assertSame('Job canceled.', TaskProgressEvent::queued(1, 't', 'canceled')->toArray()['message']);
    }

    // task label

    /** The browser names a task by `task_label`, which is empty until the publisher fills it. */
    public function testTheLabelIsEmptyUntilOneIsGiven(): void
    {
        self::assertSame('', $this->payload()['task_label']);
        self::assertSame('', TaskProgressEvent::queued(1, 'a1b2c3d4', 'queued')->taskLabel());
    }

    public function testWithTaskChangesTheLabelAndTheIconAndNothingElse(): void
    {
        $event = TaskProgressEvent::make(7, 'running', 50, 'Working', '/media/x.mkv', 'a1b2c3d4', ['stage' => 'copy'], 42);

        $labeled = $event->withTask('Remux', 'fa-box')->toArray();
        $plain = $event->toArray();
        unset($labeled['timestamp'], $plain['timestamp']);

        self::assertSame('fa-box', $labeled['task_icon'] ?? null);
        unset($labeled['task_icon']);
        self::assertSame([...$plain, 'task_label' => 'Remux'], $labeled);
        self::assertSame('', $event->taskLabel(), 'The event is immutable.');
    }

    /**
     * The run's sentence a toast and a desktop notification show names files and folders, so a
     * direction override in a name goes out as its escape and the words after it keep their
     * direction.
     */
    public function testADirectionOverrideInTheMessageGoesOutAsItsEscape(): void
    {
        self::assertSame('The folder "\u{202e}RTL" was kept.', $this->payload(message: "The folder \"\u{202e}RTL\" was kept.")['message']);
    }
}
