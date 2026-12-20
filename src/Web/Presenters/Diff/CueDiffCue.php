<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * One cue as a diff cell draws it: its number, start time, lines and class, whether it is
 * raised off the bottom, and the change to its timing.
 *
 * A markup cue's lines are the text as the file writes it, which the cell draws with each
 * tag set apart. `$mark` is a word drawn under the time, as Cover's Bridged. `$words` is the
 * cue's text in runs, each saying whether the other side lacks it, when the row marks words.
 * `$empty` says the cue shows nothing a player draws, as one holding no text, only spaces, or
 * only tags does, which the cell writes as Empty.
 */
final readonly class CueDiffCue
{
    /**
     * @param list<string> $lines
     * @param list<array{text: string, changed: bool}> $words
     */
    public function __construct(
        public int $n,
        public string $time,
        public int $startMs,
        public int $endMs,
        public array $lines,
        public string $class,
        public bool $top,
        public bool $markup,
        public int $startDeltaMs = 0,
        public int $endDeltaMs = 0,
        public string $mark = '',
        public array $words = [],
        public bool $empty = false,
    ) {}

    /**
     * The lines a cell of these cues draws, from which the page works out how high a row it never drew is.
     *
     * @param list<self> $cues
     * @return list<string>
     */
    public static function linesOf(array $cues): array
    {
        $lines = [];
        foreach ($cues as $cue) {
            array_push($lines, ...($cue->words === [] ? $cue->lines : explode("\n", implode('', array_column($cue->words, 'text')))));
        }

        return $lines;
    }

    /** Whether the cell draws a timing line under the time. */
    public function hasTiming(): bool
    {
        return $this->startDeltaMs !== 0 || $this->endDeltaMs !== 0 || $this->mark !== '';
    }
}
