<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * The cut points chosen for a split, a sentence for each cut the choice is unsure of, and the
 * cuts that nothing confirms.
 *
 * A cut is unsure when no black screen was found near it, so it sits at a chapter mark, or
 * when the nearest black screen is far from where the cut was expected. The parts of such a
 * split follow Auto-accept Output like any other, and the sentences say on the file's row why
 * each cut is where it is. A cut that neither a black screen nor a chapter mark confirms sits
 * at an even share of the runtime and is unconfirmed rather than unsure, because Allow
 * Unconfirmed Cuts decides it: off, the file is not split, and on, the cut is made there.
 */
final readonly class SplitCutPlan
{
    /** The least time between two cuts, in seconds, below which the parts are not episodes. */
    public const float MINIMUM_CUT_GAP = 60.0;

    /**
     * @param list<float>        $cuts   Seconds into the original, ascending.
     * @param array<int, string> $doubts One sentence per unsure cut, keyed by the cut's
     *                                   position, where 0 is the cut before episode 2.
     * @param array<int, float> $unconfirmed The even share of the runtime, in seconds, of each
     *                                   cut nothing confirms, keyed the same way.
     */
    public function __construct(
        public array $cuts,
        public array $doubts = [],
        public array $unconfirmed = [],
    ) {}

    /**
     * The first two neighboring cuts less than {@see MINIMUM_CUT_GAP} apart, or null when each
     * cut follows the one before it by at least that much. Two equal cuts give one part too
     * few, so a part would hold two episodes under one name.
     *
     * @return array{float, float}|null
     */
    public function crowdedCuts(): ?array
    {
        for ($index = 1, $count = count($this->cuts); $index < $count; $index++) {
            if ($this->cuts[$index] - $this->cuts[$index - 1] < self::MINIMUM_CUT_GAP) {
                return [$this->cuts[$index - 1], $this->cuts[$index]];
            }
        }

        return null;
    }

    /**
     * What the task monitor and the Staged Files page say of a plan with doubts, which is why
     * each unsure cut is where it is, or null for a sure plan.
     */
    public function cutNote(): ?string
    {
        return $this->doubts === [] ? null : implode(' ', $this->doubts);
    }
}
