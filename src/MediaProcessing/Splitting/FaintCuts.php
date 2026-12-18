<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * What {@see FaintCutDetector} found in one search window, at times in the file, in seconds.
 */
final readonly class FaintCuts
{
    /**
     * @param list<array{float, float}> $blacks Each nearly black stretch, start and end.
     * @param list<float> $sceneChanges Each scene change that falls during a silence.
     */
    public function __construct(
        public array $blacks = [],
        public array $sceneChanges = [],
    ) {}
}
