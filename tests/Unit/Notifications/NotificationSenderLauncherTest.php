<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Core\Logging\LoggerInterface;
use App\Notifications\NotificationSenderLauncher;
use App\Notifications\NotificationSenderLock;
use PHPUnit\Framework\TestCase;

/** A server that runs no jobs starts no sender, and does not even ask whether one runs. */
final class NotificationSenderLauncherTest extends TestCase
{
    public function testAServerThatRunsNoJobsStartsNoSender(): void
    {
        $lock = $this->createMock(NotificationSenderLock::class);
        $lock->expects(self::never())->method('isHeldByAnother');
        $launcher = new NotificationSenderLauncher($lock, self::createStub(LoggerInterface::class));

        putenv('APP_DISABLE_JOBS=1');
        try {
            $started = $launcher->startIfIdle();
        } finally {
            putenv('APP_DISABLE_JOBS');
        }

        self::assertTrue($started->isSuccess());
        self::assertFalse($started->getValue());
    }
}
