<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrCommandStatus;
use PHPUnit\Framework\TestCase;

/** Verifies running and terminal command states. */
final class ServarrCommandStatusTest extends TestCase
{
    public function testOnlyQueuedAndStartedCommandsRemainRunning(): void
    {
        self::assertFalse(ServarrCommandStatus::Queued->isFinished());
        self::assertFalse(ServarrCommandStatus::Started->isFinished());
        foreach ([ServarrCommandStatus::Completed, ServarrCommandStatus::Failed, ServarrCommandStatus::Aborted,
            ServarrCommandStatus::Canceled, ServarrCommandStatus::Orphaned] as $status) {
            self::assertTrue($status->isFinished());
        }
    }
}
