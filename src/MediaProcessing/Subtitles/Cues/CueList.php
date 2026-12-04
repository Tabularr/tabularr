<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

/**
 * The cues of one subtitle in source order.
 *
 * The order is the order the source holds them, which is not always time order. A preview
 * compares two lists position by position or by index, so sorting here would hide a
 * reordering the engine made.
 */
final readonly class CueList
{
    /** @param list<Cue> $cues */
    public function __construct(
        public array $cues,
    ) {}

    public function count(): int
    {
        return count($this->cues);
    }

    public function isEmpty(): bool
    {
        return $this->cues === [];
    }

    /** The earliest start of any cue, or null for an empty list. */
    public function firstStartMs(): ?int
    {
        if ($this->cues === []) {
            return null;
        }

        return min(array_map(static fn(Cue $cue): int => $cue->startMs, $this->cues));
    }

    /** The latest end of any cue, or null for an empty list. */
    public function lastEndMs(): ?int
    {
        if ($this->cues === []) {
            return null;
        }

        return max(array_map(static fn(Cue $cue): int => $cue->endMs, $this->cues));
    }
}
