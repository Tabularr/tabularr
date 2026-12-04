<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Web\Models\TaskJobActions;
use App\Web\Models\TaskMonitorMode;
use PHPUnit\Framework\TestCase;

/** Holds monitor body selection and log availability independently. */
final class TaskJobActionsTest extends TestCase
{
    public function testHistoryAndTaskDeclarationsEachSelectTheFileBody(): void
    {
        $actions = new TaskJobActions([7 => true], [9 => true], [8 => true]);

        self::assertSame(TaskMonitorMode::Files, $actions->monitorMode(7));
        self::assertSame(TaskMonitorMode::Files, $actions->monitorMode(8));
        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(9));
        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(10));
        self::assertTrue($actions->canViewLog(9));
        self::assertFalse($actions->canViewLog(7));
    }

    public function testAnEmptyActionSetStillOffersTheStageMonitor(): void
    {
        $actions = TaskJobActions::none();

        self::assertFalse($actions->canViewLog(42));
        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(42));
        self::assertSame(TaskMonitorMode::Stages, (new TaskJobActions([], []))->monitorMode(42));
    }
}
