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
        $plan = new SplitCutPlan([900.0, 1800.0], [1 => 'a chapter mark']);

        self::assertSame('Cut at 30:00, at a chapter mark.', $plan->cutNote());
    }

    /** Two equal cuts, or two less than a minute apart, are the first crowded pair; a minute apart is not. */
    public function testCrowdedCutsNameTheFirstPairLessThanAMinuteApart(): void
    {
        self::assertSame([700.0, 700.0], (new SplitCutPlan([450.0, 700.0, 700.0, 1350.0]))->crowdedCuts());
        self::assertSame([700.0, 759.9], (new SplitCutPlan([700.0, 759.9]))->crowdedCuts());
        self::assertNull((new SplitCutPlan([700.0, 760.0, 1400.0]))->crowdedCuts());
        self::assertNull((new SplitCutPlan([900.0]))->crowdedCuts());
    }

    /** A file with several noted cuts gets one sentence, and cuts at the same kind of place share its name. */
    public function testSeveralNotedCutsShareOneSentence(): void
    {
        $cuts = [900.0, 1800.0, 2700.0];

        self::assertSame(
            'Cut at 15:00, at a chapter mark, and at 45:00, at a nearly black screen.',
            new SplitCutPlan($cuts, [0 => 'a chapter mark', 2 => 'a nearly black screen'])->cutNote(),
        );
        self::assertSame(
            'Cut at 15:00 and 45:00, each at a scene change during a silence, and at 30:00, at a nearly black screen.',
            new SplitCutPlan($cuts, ['a scene change during a silence', 'a nearly black screen', 'a scene change during a silence'])->cutNote(),
        );
        self::assertSame(
            'Cut at 15:00, at a chapter mark; at 30:00, at a nearly black screen; and at 45:00, at a black screen 3:39 from where the cut was expected.',
            new SplitCutPlan($cuts, ['a chapter mark', 'a nearly black screen', 'a black screen 3:39 from where the cut was expected'])->cutNote(),
        );
    }
}
