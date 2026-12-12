<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Core\Health\HealthSeverity;
use PHPUnit\Framework\TestCase;

/**
 * The sort weight behind the health list's order and the topbar badge's color.
 *
 * The ranks are compared, never displayed, so a wrong one is invisible everywhere except
 * in the ordering it produces. And an ordering is exactly the thing that looks plausible
 * whichever way round it is. What the list has to guarantee is that an Error is never
 * shown below a Warning: the badge takes its color from the worst issue present, so
 * inverting these turns a red badge amber on an install that has a real error.
 */
final class HealthSeverityTest extends TestCase
{
    public function testAnErrorOutranksAWarning(): void
    {
        self::assertGreaterThan(HealthSeverity::Warning->rank(), HealthSeverity::Error->rank());
    }

    /**
     * The ranks are adjacent weights, so a severity added later has a gap to land in only by
     * deciding where, which is the point at which someone has to think about it.
     */
    public function testTheRanksAreAdjacentWeights(): void
    {
        self::assertSame(3, HealthSeverity::Error->rank());
        self::assertSame(2, HealthSeverity::Warning->rank());
        self::assertSame(1, HealthSeverity::NotChecked->rank());
        self::assertSame(0, HealthSeverity::Reminder->rank());
    }

    public function testEachSeverityHasItsOwnLabel(): void
    {
        self::assertSame('Error', HealthSeverity::Error->label());
        self::assertSame('Warning', HealthSeverity::Warning->label());
        self::assertSame('Reminder', HealthSeverity::Reminder->label());
        self::assertSame('Not checked', HealthSeverity::NotChecked->label());
    }

    /**
     * A check that could not read what it looks at knows of no fault, so it is no problem, but
     * it sorts above a reminder, because what it could not check may be one.
     */
    public function testANotCheckedRowIsNoProblemAndSortsAboveAReminder(): void
    {
        self::assertFalse(HealthSeverity::NotChecked->isProblem());
        self::assertGreaterThan(HealthSeverity::Reminder->rank(), HealthSeverity::NotChecked->rank());
        self::assertLessThan(HealthSeverity::Warning->rank(), HealthSeverity::NotChecked->rank());
    }

    /** A reminder sorts below every problem, and it is the one severity that is no problem. */
    public function testAReminderRanksBelowAWarningAndIsNoProblem(): void
    {
        self::assertSame(0, HealthSeverity::Reminder->rank());
        self::assertFalse(HealthSeverity::Reminder->isProblem());
        self::assertTrue(HealthSeverity::Warning->isProblem());
        self::assertTrue(HealthSeverity::Error->isProblem());
    }
}
