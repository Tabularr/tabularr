<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * Where {@see SplitCutFinder} looks for each cut of one file, as the run's options set it.
 *
 * The task reads its options once per file and passes them in, because the finder is shared and
 * long-lived and holds no run state.
 */
final readonly class SplitCutSearch
{
    /**
     * @param float $windowRatio the share of the runtime searched either side of each expected cut
     * @param float $introPaddingSeconds how far after the exact share of the runtime the next
     *              episode's opening is expected to end, which moves each expected cut later
     * @param int $downscaleFactor how many times smaller each frame is read for black screens,
     *            where 1 reads it whole
     */
    public function __construct(
        public float $windowRatio,
        public float $introPaddingSeconds,
        public int $downscaleFactor,
    ) {}
}
