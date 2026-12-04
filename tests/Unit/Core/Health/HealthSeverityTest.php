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
     * The ranks are the two adjacent weights, so a third severity added later has a gap
     * to land in only by deciding where, which is the point at which someone has to
     * think about it.
     */
    public function testTheRanksAreTheTwoAdjacentWeights(): void
    {
        self::assertSame(2, HealthSeverity::Error->rank());
        self::assertSame(1, HealthSeverity::Warning->rank());
    }

    public function testEachSeverityHasItsOwnLabel(): void
    {
        self::assertSame('Error', HealthSeverity::Error->label());
        self::assertSame('Warning', HealthSeverity::Warning->label());
        self::assertSame('Reminder', HealthSeverity::Reminder->label());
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
