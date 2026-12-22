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

    /** The same places with every time `$seconds` earlier. */
    public function earlierBy(float $seconds): self
    {
        return new self(
            self::stretchesEarlierBy($seconds, $this->blacks),
            array_map(static fn(float $time): float => round($time - $seconds, 6), $this->sceneChanges),
            self::stretchesEarlierBy($seconds, $this->silentBlacks),
        );
    }

    /**
     * @param list<array{float, float}> $stretches
     * @return list<array{float, float}>
     */
    private static function stretchesEarlierBy(float $seconds, array $stretches): array
    {
        return array_map(static fn(array $stretch): array => [round($stretch[0] - $seconds, 6), round($stretch[1] - $seconds, 6)], $stretches);
    }
}
