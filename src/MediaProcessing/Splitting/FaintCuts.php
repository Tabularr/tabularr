<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * What {@see FaintCutDetector} found in one search window, at times in the file, in seconds.
 */
final readonly class FaintCuts
{
    /**
     * @param list<array{float, float}> $blacks Each nearly black stretch, start and end, which the
     *        timeline draws as a place a break may be.
     * @param list<float> $sceneChanges Each scene change that falls during a silence.
     * @param list<array{float, float}> $silentBlacks Each nearly black stretch that marks a break:
     *        one that falls during a silence, or every one in a file with no sound, which has none.
     */
    public function __construct(
        public array $blacks = [],
        public array $sceneChanges = [],
        public array $silentBlacks = [],
    ) {}
}
