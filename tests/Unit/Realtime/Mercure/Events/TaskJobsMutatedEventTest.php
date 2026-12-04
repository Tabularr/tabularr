<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\TaskJobsMutatedEvent;
use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TaskJobsMutatedEvent}. The out-of-band "the job list changed" broadcast.
 *
 * The behavior worth pinning is the wire payload: the named constructors map to the right
 * action string, the run count is carried and no id list is, and `status` appears only for a
 * status-set, because a deletion has no resulting status.
 */
final class TaskJobsMutatedEventTest extends TestCase
{
    public function testEventTypeIsTheTaskJobsMutatedTopicEvent(): void
    {
        self::assertSame(
            MercureEvents::TASK_JOBS_MUTATED,
            TaskJobsMutatedEvent::deleted(1)->eventType(),
        );
    }

    public function testStatusSetPayloadCarriesActionCountAndStatus(): void
    {
        $payload = TaskJobsMutatedEvent::statusSet(3, 'canceled')->toArray();

        self::assertSame(2, $payload['version']);
        self::assertSame(MercureEvents::TASK_JOBS_MUTATED, $payload['event_type']);
        self::assertSame('status_set', $payload['action']);
        self::assertSame(3, $payload['job_count']);
        self::assertArrayHasKey('status', $payload);
        self::assertSame('canceled', $payload['status']);
    }

    public function testDeletedPayloadUsesTheDeletedActionAndOmitsStatus(): void
    {
        $payload = TaskJobsMutatedEvent::deleted(1)->toArray();

        self::assertSame('deleted', $payload['action']);
        self::assertSame(1, $payload['job_count']);
        // A deletion has no resulting status → the key must be absent, not present-and-null.
        self::assertArrayNotHasKey('status', $payload);
    }

    public function testReviewedPayloadCarriesWhichWayAndOmitsStatus(): void
    {
        $marked = TaskJobsMutatedEvent::reviewed(2, true)->toArray();
        $cleared = TaskJobsMutatedEvent::reviewed(1, false)->toArray();

        self::assertSame('reviewed', $marked['action']);
        self::assertSame(2, $marked['job_count']);
        self::assertTrue($marked['reviewed']);
        self::assertFalse($cleared['reviewed']);
        self::assertArrayNotHasKey('status', $marked);
        self::assertArrayNotHasKey('reviewed', TaskJobsMutatedEvent::deleted(1)->toArray());
    }

    /** A matching action can change tens of thousands of runs, so the payload stays one number. */
    public function testALargeChangeCarriesOneNumberAndNoIds(): void
    {
        $payload = TaskJobsMutatedEvent::reviewed(48_000, true)->toArray();

        self::assertSame(48_000, $payload['job_count']);
        self::assertArrayNotHasKey('job_ids', $payload);
        self::assertLessThan(200, strlen(json_encode($payload, JSON_THROW_ON_ERROR)));
    }

    public function testTimestampIsAnIso8601AtomString(): void
    {
        $payload = TaskJobsMutatedEvent::deleted(1)->toArray();

        self::assertArrayHasKey('timestamp', $payload);
        self::assertIsString($payload['timestamp']);
        // Round-trips through the ATOM format the event stamps it with.
        self::assertInstanceOf(
            \DateTimeImmutable::class,
            \DateTimeImmutable::createFromFormat(DATE_ATOM, $payload['timestamp']),
        );
    }
}
