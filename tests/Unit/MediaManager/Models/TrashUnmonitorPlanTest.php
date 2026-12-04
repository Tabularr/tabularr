<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\TrashUnmonitorPlan;
use PHPUnit\Framework\TestCase;

/** Verifies empty and refused trash plans preserve caller file keys. */
final class TrashUnmonitorPlanTest extends TestCase
{
    public function testNothingKeepsFileIdentitiesAndTheExplanation(): void
    {
        $plan = TrashUnmonitorPlan::nothing('/titles/example', [4 => 8, 9 => null], 'No tracked files.');
        self::assertSame('/titles/example', $plan->titlePath);
        self::assertNull($plan->target);
        self::assertSame([], $plan->unmonitor);
        self::assertSame([], $plan->itemsByKey);
        self::assertSame([4 => 8, 9 => null], $plan->mediaFileIds);
        self::assertSame([], $plan->refusals);
        self::assertSame(['No tracked files.'], $plan->notes);
    }

    public function testRefuseAllAssignsTheReasonToEveryCallerKey(): void
    {
        $plan = TrashUnmonitorPlan::refuseAll('/titles/example', [4 => 8, 9 => null], 'Connection unavailable.');
        self::assertSame('/titles/example', $plan->titlePath);
        self::assertNull($plan->target);
        self::assertSame([], $plan->unmonitor);
        self::assertSame([], $plan->itemsByKey);
        self::assertSame([4 => 8, 9 => null], $plan->mediaFileIds);
        self::assertSame([4 => 'Connection unavailable.', 9 => 'Connection unavailable.'], $plan->refusals);
        self::assertSame([], $plan->notes);
        self::assertSame([], TrashUnmonitorPlan::refuseAll('/titles/example', [], 'Unavailable.')->refusals);
    }
}
