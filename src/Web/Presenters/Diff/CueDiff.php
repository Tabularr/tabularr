<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * A cue diff as `partials/_cue-diff.php` draws it: the rows, the kinds in chip order, each
 * kind's count, and the Before and After counts.
 *
 * `$sameLabel` names the unchanged chip and `$foldNoun` the cues a fold hides, as
 * `one|many`. `$timingOnly` counts the unchanged rows whose After cue was only retimed.
 */
final readonly class CueDiff
{
    public const string UNCHANGED_LABEL = 'Unchanged';
    public const string UNCHANGED_NOUN = 'unchanged cue|unchanged cues';

    /**
     * @param list<CueDiffRow> $rows
     * @param list<DiffKind> $kinds
     * @param array<string, int> $counts
     */
    public function __construct(
        public array $rows,
        public array $kinds,
        public array $counts,
        public int $sameCount,
        public int $timingOnly,
        public int $beforeCount,
        public int $afterCount,
        public string $sameLabel = self::UNCHANGED_LABEL,
        public string $foldNoun = self::UNCHANGED_NOUN,
    ) {}

    public function count(string $kind): int
    {
        return $this->counts[$kind] ?? 0;
    }

    /** How many rows changed, a row with several kinds counted once. */
    public function changedCount(): int
    {
        return count($this->rows) - $this->sameCount;
    }

    /** The same diff with its unchanged rows named otherwise, as Cover's timing only. */
    public function withSame(string $label, string $foldNoun): self
    {
        return new self($this->rows, $this->kinds, $this->counts, $this->sameCount, $this->timingOnly, $this->beforeCount, $this->afterCount, $label, $foldNoun);
    }
}
