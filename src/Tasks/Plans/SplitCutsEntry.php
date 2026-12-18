<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * One file Split Multi-Episode Files cuts where a person set the cuts: the original, each cut in
 * milliseconds into it, ascending, and the episode number each part becomes, one more than the
 * cuts, in part order.
 *
 * `hints` carries what the earlier detection found, where each cut was expected, its search
 * window, and the black stretches, chapter marks, nearly black stretches, and scene changes during
 * a silence, in seconds, so the split's new parts open Adjust Cuts on the same candidates without
 * detecting them again.
 */
final readonly class SplitCutsEntry implements PlanEntryInterface
{
    /**
     * @param list<int> $cutsMs
     * @param list<int> $episodes
     * @param array{expected?: list<float>, windows?: list<array{float, float}>, blacks?: list<array{float, float}>, chapters?: list<float>, faint?: list<array{float, float}>, scenes?: list<float>} $hints
     */
    public function __construct(
        public int    $mediaFileId,
        public string $path,
        public array  $cutsMs,
        public array  $episodes,
        public array  $hints = [],
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }

    /**
     * The cuts in seconds, to the thousandth.
     *
     * @return list<float>
     */
    public function cutSeconds(): array
    {
        return array_map(static fn(int $ms): float => $ms / 1000, $this->cutsMs);
    }
}
