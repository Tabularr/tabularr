<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\Cli\RunEnvironment;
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

    /** A run can start the sender, which outlives it, so the run's variables stay behind. */
    public function testASenderARunStartsIsNoPartOfThatRun(): void
    {
        $launcher = new NotificationSenderLauncher(self::createStub(NotificationSenderLock::class), self::createStub(LoggerInterface::class));
        $environment = (new \ReflectionMethod($launcher, 'passthroughEnv'))->invoke($launcher);

        self::assertIsArray($environment);
        self::assertSame(RunEnvironment::blank(), array_intersect_key($environment, RunEnvironment::blank()));
    }
}
