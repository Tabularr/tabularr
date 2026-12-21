<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

/**
 * One cue of a subtitle file whose lines the Edit step keeps: its times, its text as a person edits
 * it, and the cue's own lines cut into `$parts`, which joined again are those lines byte for byte.
 * `$startAt`, `$endAt`, and `$textAt` name the parts that hold the start, the end, and the text, and
 * `$nameAt` the part that names this cue alone, as a WebVTT identifier does. A player shows no
 * Comment of an ASS or SSA file, so `$isShown` is false for one.
 */
final readonly class CueFileCue
{
    /** @param list<string> $parts */
    public function __construct(
        public int $startMs,
        public int $endMs,
        public string $text,
        public array $parts,
        public int $startAt,
        public int $endAt,
        public int $textAt,
        public ?int $nameAt = null,
        public bool $isShown = true,
    ) {}

    /** The same cue for a reader of its times and its text, which holds none of its lines. */
    public function withoutParts(): self
    {
        return new self($this->startMs, $this->endMs, $this->text, [], 0, 0, 0, isShown: $this->isShown);
    }
}
