<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\SplitCutPlan;
use PHPUnit\Framework\TestCase;

/**
 * A sure plan gives no reason. An unsure one names each doubt, then says where to look: the
 * episode after the one unsure cut, or every cut when there are several.
 */
final class SplitCutPlanTest extends TestCase
{
    public function testASurePlanNeedsNoLook(): void
    {
        $plan = new SplitCutPlan([1351.0]);

        self::assertFalse(($plan->doubts !== []));
        self::assertNull($plan->reviewReason());
    }

    public function testOneUnsureCutNamesTheEpisodeItStarts(): void
    {
        $plan = new SplitCutPlan([900.0, 1800.0], [1 => 'No black screen near 30:00, so the cut is at an even share of the runtime.']);

        self::assertTrue(($plan->doubts !== []));
        self::assertSame(
            'No black screen near 30:00, so the cut is at an even share of the runtime. Play from the cut to check where episode 3 starts.',
            $plan->reviewReason(),
        );
    }

    public function testSeveralUnsureCutsAskForALookAtEach(): void
    {
        $plan = new SplitCutPlan([900.0, 1800.0], [0 => 'First.', 1 => 'Second.']);

        self::assertSame('First. Second. Play from each cut to check where the episodes start.', $plan->reviewReason());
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
