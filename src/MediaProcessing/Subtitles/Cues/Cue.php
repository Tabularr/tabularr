<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

/**
 * One subtitle cue as a preview, the cue table and the diff renderer read it.
 *
 * `markup` is the cue text as the source wrote it, with its tags. `text` is what a viewer
 * sees: tags removed, one "\n" per line break. Neither subtitle model leaks past this record,
 * so the UI never learns which parser produced a cue.
 */
final readonly class Cue
{
    public function __construct(
        public int $index,
        public int $startMs,
        public int $endMs,
        public string $text,
        public string $markup,
        public bool $italic,
        public bool $soundDescription,
        public bool $lyrics,
        /** False for an ASS `Comment:` event, an authoring note such as a chapter name that no player shows. */
        public bool $shown = true,
    ) {}

    /** The same cue as an ASS `Comment:` event, which no player shows. */
    public function asComment(): self
    {
        return new self($this->index, $this->startMs, $this->endMs, $this->text, $this->markup, $this->italic, $this->soundDescription, $this->lyrics, false);
    }

    /** The cue's length in milliseconds, never negative. */
    public function durationMs(): int
    {
        return max(0, $this->endMs - $this->startMs);
    }
}
