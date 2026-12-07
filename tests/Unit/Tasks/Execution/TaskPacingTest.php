<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskPacing;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** Pins pacing across item boundaries and the remaining run budget. */
final class TaskPacingTest extends TestCase
{
    public function testFirstItemHasNoDelayAndResetStartsANewRun(): void
    {
        $state = new ProcessState();
        $sleeps = [];
        $pacing = new TaskPacing($state, new TaskDeadline(new SettableMonotonicClock()), static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $pacing->beforeItem(7);
        self::assertTrue($state->hasStartedItem());
        self::assertSame([], $sleeps);
        $pacing->beforeItem(7);
        $pacing->beforeItem(3);
        self::assertSame([7.0, 3.0], $sleeps);
        $state->reset();
        $pacing->beforeItem(9);
        // @phpstan-ignore staticMethod.alreadyNarrowedType (the pacing runs the sleep callback that appends to $sleeps by reference, which PHPStan does not follow)
        self::assertSame([7.0, 3.0], $sleeps);
    }

    public function testDelayUsesOnlyTheRunBudgetOutsideTheFileClock(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(10, 1);
        $state = new ProcessState();
        $sleeps = [];
        $pacing = new TaskPacing($state, $deadline, static function (float $seconds) use (&$sleeps, $clock): void {
            $sleeps[] = $seconds;
            $clock->advance($seconds);
        });
        $pacing->beforeItem(20);
        $clock->advance(8.75);
        $pacing->beforeItem(20);
        self::assertSame([1.25], $sleeps);
        self::assertNull($deadline->secondsLeft());
        self::assertSame(0.0, $deadline->runSecondsLeft());
        $pacing->beforeItem(20);
        self::assertSame([1.25], $sleeps);
    }

    public function testNonpositiveDelayNeverInvokesSleep(): void
    {
        $state = new ProcessState();
        $state->markItemStarted();
        $pacing = new TaskPacing($state, new TaskDeadline(new SettableMonotonicClock()), static function (float $seconds): void {
            self::fail('A nonpositive delay calls sleep with ' . $seconds);
        });
        $pacing->beforeItem(-2);
        $pacing->beforeItem(0);
        self::assertTrue($state->hasStartedItem());
    }
}
