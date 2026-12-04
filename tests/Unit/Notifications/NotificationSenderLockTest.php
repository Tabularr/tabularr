<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Notifications\NotificationSenderLock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** One holder at a time, a holder never reads its own hold as another's, and a release frees it. */
final class NotificationSenderLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testOneHolderAtATime(): void
    {
        $path = $this->createTemporaryDirectory('sender-lock') . '/runtime/' . NotificationSenderLock::FILE_NAME;
        $first = new NotificationSenderLock($path);
        $second = new NotificationSenderLock($path);

        self::assertFalse($second->isHeldByAnother());
        self::assertTrue($first->tryAcquire());
        self::assertTrue($first->tryAcquire(), 'A second take by the holder failed.');
        self::assertFalse($first->isHeldByAnother());
        self::assertTrue($second->isHeldByAnother());
        self::assertFalse($second->tryAcquire());

        $first->release();
        self::assertFalse($second->isHeldByAnother());
        self::assertTrue($second->tryAcquire());
        $second->release();
    }
}
