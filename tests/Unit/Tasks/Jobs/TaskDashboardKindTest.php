<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Tasks\Jobs\TaskDashboardKind;
use PHPUnit\Framework\TestCase;

final class TaskDashboardKindTest extends TestCase
{
    public function testMissingOrInvalidInputListsEveryTask(): void
    {
        self::assertSame(TaskDashboardKind::All, TaskDashboardKind::fromInput(''));
        self::assertSame(TaskDashboardKind::All, TaskDashboardKind::fromInput('unexpected'));
    }

    public function testInputIsTrimmedAndCaseFolded(): void
    {
        self::assertSame(TaskDashboardKind::System, TaskDashboardKind::fromInput('  System '));
        self::assertSame(TaskDashboardKind::User, TaskDashboardKind::fromInput('USER'));
    }

    public function testEachKindIsNamedForTheMenu(): void
    {
        self::assertSame(
            ['All Tasks', 'User Tasks', 'System Tasks'],
            array_map(static fn(TaskDashboardKind $kind): string => $kind->label(), TaskDashboardKind::cases()),
        );
    }
}
