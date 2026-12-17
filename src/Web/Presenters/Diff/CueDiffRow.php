<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * One row of a cue diff: the Before cues, the After cues they became, and what the row says.
 *
 * An unchanged row has kind `same` and the run of unchanged rows it folds into. A changed
 * row's kind is its first, which sets its tone. `$startMs` is where a player seeks for the
 * row, `$jumpMs` the middle of its first source cue, and `$top` whether that cue is raised.
 * `$labelTooltip` is the tooltip of the change labels, or empty when they have none. `$edit`
 * names the cue a person may edit by hand on the row's After side, or null when there is none,
 * and `$teach` the list of the person's strings the row's cue may go to.
 */
final readonly class CueDiffRow
{
    public const string SAME = 'same';

    /**
     * @param list<string> $kinds
     * @param list<CueDiffCue> $before
     * @param list<CueDiffCue> $after
     * @param list<CueDiffNote> $notes
     */
    public function __construct(
        public int $pos,
        public string $kind,
        public array $kinds,
        public DiffTone $tone,
        public bool $dashed,
        public int $run,
        public array $before,
        public array $after,
        public string $iconHtml,
        public string $label,
        public string $reason,
        public array $notes,
        public ?CueDiffChoice $choice,
        public int $startMs,
        public int $jumpMs,
        public bool $top,
        public bool $timingOnly,
        public string $labelTooltip = '',
        public ?CueDiffEdit $edit = null,
        public ?CueDiffTeach $teach = null,
    ) {}

    public function isChanged(): bool
    {
        return $this->kind !== self::SAME;
    }
}
