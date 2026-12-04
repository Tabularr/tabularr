<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Core\Utils\DbClock;
use App\Web\Models\TaskDashboardDateRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaskDashboardDateRangeTest extends TestCase
{
    public function testNamedRangesAcceptCapitalizationAndWhitespace(): void
    {
        foreach (TaskDashboardDateRange::cases() as $range) {
            self::assertSame($range, TaskDashboardDateRange::fromInput('  ' . strtoupper($range->value) . '  '));
        }
    }

    public function testMissingOrInvalidInputDefaultsToMonth(): void
    {
        self::assertSame(TaskDashboardDateRange::Month, TaskDashboardDateRange::fromInput(''));
        self::assertSame(TaskDashboardDateRange::Month, TaskDashboardDateRange::fromInput('unexpected'));
    }

    #[DataProvider('rollingRangeProvider')]
    public function testRollingRangeProducesExpectedUtcCutoff(
        TaskDashboardDateRange $range,
        int $days,
    ): void {
        $now = 1_800_000_000;

        self::assertSame(
            DbClock::fromTimestamp($now - ($days * 24 * 60 * 60)),
            $range->since($now),
        );
    }

    /** @return iterable<string, array{TaskDashboardDateRange, int}> */
    public static function rollingRangeProvider(): iterable
    {
        yield 'day' => [TaskDashboardDateRange::Day, 1];
        yield 'week' => [TaskDashboardDateRange::Week, 7];
        yield 'month' => [TaskDashboardDateRange::Month, 30];
        yield 'year' => [TaskDashboardDateRange::Year, 365];
    }

    public function testAllHasNoCutoff(): void
    {
        self::assertNull(TaskDashboardDateRange::All->since(1_800_000_000));
    }
}
