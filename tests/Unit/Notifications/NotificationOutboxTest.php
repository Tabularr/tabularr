<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\SettingsRegistry;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationScanCounts;
use App\Notifications\NotificationTargetRepository;
use PHPUnit\Framework\TestCase;

/** The outbox holds what a target wants, up to its limit, and drains once. */
final class NotificationOutboxTest extends TestCase
{
    public function testARaiseNoTargetWantsIsNotHeld(): void
    {
        $outbox = $this->outbox([NotificationEventType::TaskFailed]);

        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux'));
        $outbox->raise(NotificationEvent::taskFailed(8, 'Remux'));

        [$events, $dropped] = $outbox->drain();
        self::assertSame([NotificationEventType::TaskFailed], array_map(static fn(NotificationEvent $event): NotificationEventType => $event->type, $events));
        self::assertSame(0, $dropped);
    }

    /** A test names its target, so it is held when no target subscribes to anything. */
    public function testATestIsHeldWhateverTheTargetsWant(): void
    {
        $outbox = $this->outbox([]);

        $outbox->raise(NotificationEvent::test(3, 'Home Automation'));

        [$events] = $outbox->drain();
        self::assertCount(1, $events);
        self::assertSame(3, $events[0]->targetId);
    }

    public function testPastItsLimitARaiseIsDroppedAndCountedOnce(): void
    {
        $outbox = $this->outbox([NotificationEventType::TaskFinished]);

        for ($i = 1; $i <= SettingsRegistry::NOTIFICATIONS_OUTBOX_LIMIT + 3; $i++) {
            $outbox->raise(NotificationEvent::taskFinished($i, 'Remux'));
        }

        [$events, $dropped] = $outbox->drain();
        self::assertCount(SettingsRegistry::NOTIFICATIONS_OUTBOX_LIMIT, $events);
        self::assertSame(3, $dropped);
        self::assertSame([[], 0], $outbox->drain());
    }

    /** The recorder's sentence reaches the job's held end events and nothing else. */
    public function testARewordGivesOnlyTheJobsEndEventsTheSentence(): void
    {
        $outbox = $this->outbox(NotificationEventType::cases());
        $outbox->raise(NotificationEvent::taskFinished(7, 'Library Scan'));
        $outbox->raise(NotificationEvent::scanFinished(7, 'Library Scan', [1], new NotificationScanCounts(1, 1, 0, 0, 0, 0, 0, 0)));
        $outbox->raise(NotificationEvent::taskFinished(8, 'Remux'));
        $outbox->raise(NotificationEvent::fileChanged('renamed', 7, 'abc', 'Remux', 'old.mkv', 2, [1]));

        $outbox->reword(7, ' Scanned 1 file. ');
        $outbox->reword(8, '   ');

        [$events] = $outbox->drain();
        self::assertSame(
            ['Scanned 1 file.', 'Scanned 1 file.', "'Remux' finished.", "'Remux' renamed old.mkv."],
            array_map(static fn(NotificationEvent $event): string => $event->message, $events),
        );
        self::assertSame(NotificationEventType::ScanFinished, $events[1]->type);
    }

    public function testEachEventHasItsOwnUlidAndAnRfc3339Time(): void
    {
        $first = NotificationEvent::taskFinished(1, 'Remux');
        $second = NotificationEvent::taskFinished(1, 'Remux');

        self::assertMatchesRegularExpression('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/', $first->id);
        self::assertNotSame($first->id, $second->id);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $first->occurredAt);
    }

    /** @param list<NotificationEventType> $wanted */
    private function outbox(array $wanted): NotificationOutbox
    {
        $targets = self::createStub(NotificationTargetRepository::class);
        $targets->method('isWanted')->willReturnCallback(
            static fn(NotificationEventType $type): bool => in_array($type, $wanted, true),
        );

        return new NotificationOutbox($targets);
    }
}
