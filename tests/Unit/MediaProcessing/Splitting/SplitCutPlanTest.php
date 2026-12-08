<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\SplitCutPlan;
use PHPUnit\Framework\TestCase;

/**
 * A sure plan has no cut note. An unsure one names each doubt, which says why the cut is where it
 * is, in the order of the cuts.
 */
final class SplitCutPlanTest extends TestCase
{
    public function testASurePlanHasNoCutNote(): void
    {
        $plan = new SplitCutPlan([1351.0]);

        self::assertSame([], $plan->doubts);
        self::assertNull($plan->cutNote());
    }

    public function testOneUnsureCutIsNamed(): void
    {
        $plan = new SplitCutPlan([900.0, 1800.0], [1 => 'No black screen near 30:00, so the cut is at the chapter mark at 30:10.']);

        self::assertSame('No black screen near 30:00, so the cut is at the chapter mark at 30:10.', $plan->cutNote());
    }

    public function testSeveralUnsureCutsAreNamedInOrder(): void
    {
        $plan = new SplitCutPlan([900.0, 1800.0], [0 => 'First.', 1 => 'Second.']);

        self::assertSame('First. Second.', $plan->cutNote());
    }

    /** Two equal cuts, or two less than a minute apart, are the first crowded pair; a minute apart is not. */
    public function testCrowdedCutsNameTheFirstPairLessThanAMinuteApart(): void
    {
        self::assertSame([700.0, 700.0], (new SplitCutPlan([450.0, 700.0, 700.0, 1350.0]))->crowdedCuts());
        self::assertSame([700.0, 759.9], (new SplitCutPlan([700.0, 759.9]))->crowdedCuts());
        self::assertNull((new SplitCutPlan([700.0, 760.0, 1400.0]))->crowdedCuts());
        self::assertNull((new SplitCutPlan([900.0]))->crowdedCuts());
    }
}
