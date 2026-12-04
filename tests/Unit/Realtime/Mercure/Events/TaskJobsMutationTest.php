<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Events;

use App\Realtime\Mercure\Events\TaskJobsMutation;
use PHPUnit\Framework\TestCase;

final class TaskJobsMutationTest extends TestCase
{
    public function testExactSetOfCases(): void
    {
        $cases = TaskJobsMutation::cases();

        self::assertCount(3, $cases);
        self::assertSame(
            [TaskJobsMutation::StatusSet, TaskJobsMutation::Deleted, TaskJobsMutation::Reviewed],
            $cases,
        );
    }

    public function testBackingValues(): void
    {
        self::assertSame('status_set', TaskJobsMutation::StatusSet->value);
        self::assertSame('deleted', TaskJobsMutation::Deleted->value);
        self::assertSame('reviewed', TaskJobsMutation::Reviewed->value);
    }

    public function testFromBackingValue(): void
    {
        self::assertSame(TaskJobsMutation::StatusSet, TaskJobsMutation::from('status_set'));
        self::assertSame(TaskJobsMutation::Deleted, TaskJobsMutation::from('deleted'));
        self::assertSame(TaskJobsMutation::Reviewed, TaskJobsMutation::from('reviewed'));
    }
}
