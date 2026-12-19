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

    /**
     * Whether no cue holds text a viewer sees: the list has no cues, or every cue holds only
     * spaces, zero-width spaces, or markup, whichever tool made it. Tabularr's own blank track,
     * which Add Blank Forced Subtitle Tracks writes, is one. The language check and the stored
     * analysis of an embedded track both ask this, so the two never tell blank apart differently.
     */
    public function isBlank(): bool
    {
        foreach ($this->cues as $cue) {
            if (preg_match('/[^\s\p{Z}\p{Cf}]/u', $cue->text) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The same cues, each starting and ending `$ms` milliseconds earlier, as a track read on the
     * clock its file holds is shown on the clock the player plays the file on.
     */
    public function earlierBy(int $ms): self
    {
        if ($ms === 0) {
            return $this;
        }

        return new self(array_map(
            static fn(Cue $cue): Cue => new Cue($cue->index, $cue->startMs - $ms, $cue->endMs - $ms, $cue->text, $cue->markup, $cue->italic, $cue->soundDescription, $cue->lyrics, $cue->shown),
            $this->cues,
        ));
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
