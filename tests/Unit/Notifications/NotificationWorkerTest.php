<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationSender;
use App\Notifications\NotificationSenderLock;
use App\Notifications\NotificationWorker;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * The worker exits while another sender holds the lock, and after a run it goes on only when
 * work fell due while it was finishing, it can take the lock again and its process has time
 * left.
 */
final class NotificationWorkerTest extends TestCase
{
    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
    }

    public function testAHeldLockEndsTheWorkerWithoutSending(): void
    {
        $sender = $this->createMock(NotificationSender::class);
        $sender->expects(self::never())->method('run');
        $lock = self::createStub(NotificationSenderLock::class);
        $lock->method('tryAcquire')->willReturn(false);

        self::assertSame(0, $this->worker($sender, $lock)->run());
    }

    public function testWorkThatFellDueWhileItFinishedIsSentByTheSameWorker(): void
    {
        $sender = $this->createMock(NotificationSender::class);
        $sender->expects(self::exactly(2))->method('run')->willReturn(Result::successWithInt(1));
        $sender->method('hasDueWork')->willReturnOnConsecutiveCalls(true, false);
        $lock = $this->createMock(NotificationSenderLock::class);
        $lock->method('tryAcquire')->willReturn(true);
        $lock->expects(self::exactly(2))->method('release');

        self::assertSame(0, $this->worker($sender, $lock)->run());
    }

    /** The lifetime caps the process, so a steady stream of work still ends it and the duty starts the next. */
    public function testTheProcessExitsAtItsLifetimeWithWorkStillDue(): void
    {
        $lifetimes = [];
        $sender = $this->createMock(NotificationSender::class);
        $sender->expects(self::exactly(2))->method('run')->willReturnCallback(function (int $lifetime) use (&$lifetimes): Result {
            $lifetimes[] = $lifetime;
            $this->clock->advance(min($lifetime, 400));

            return Result::successWithInt(1);
        });
        $sender->method('hasDueWork')->willReturn(true);
        $lock = self::createStub(NotificationSenderLock::class);
        $lock->method('tryAcquire')->willReturn(true);

        self::assertSame(0, $this->worker($sender, $lock)->run());
        self::assertSame([SettingsRegistry::NOTIFICATIONS_SENDER_LIFETIME_SECONDS, SettingsRegistry::NOTIFICATIONS_SENDER_LIFETIME_SECONDS - 400], $lifetimes);
    }

    public function testAFailedRunExitsNonZero(): void
    {
        $sender = self::createStub(NotificationSender::class);
        $sender->method('run')->willReturn(\App\Core\Models\Result::databaseFailure('The deliveries could not be read.'));
        $lock = self::createStub(NotificationSenderLock::class);
        $lock->method('tryAcquire')->willReturn(true);

        self::assertSame(1, $this->worker($sender, $lock)->run());
    }

    private function worker(NotificationSender $sender, NotificationSenderLock $lock): NotificationWorker
    {
        $logger = new SpyLogger();

        return new NotificationWorker($sender, $lock, $this->clock, new ResultHandler($logger), $logger);
    }
}
