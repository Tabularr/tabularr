<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * One cue of a fix run with the source cues it came from and the steps that changed it.
 *
 * `$index` is the cue's 1-based position in its list. `$text` is SRT markup, as the fixer
 * reads or writes it. `$rules` are the text rules that changed it, each once. A source cue traces
 * to itself and carries no step and no rule.
 */
final readonly class TracedCue
{
    /**
     * @param list<int> $sourceIndexes
     * @param list<FixStep> $steps
     * @param list<FixRule> $rules
     */
    public function __construct(
        public int $index,
        public int $startMs,
        public int $endMs,
        public string $text,
        public array $sourceIndexes,
        public array $steps,
        public array $rules = [],
    ) {}
}
