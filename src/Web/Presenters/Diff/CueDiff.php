<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * A cue diff as `partials/_cue-diff.php` draws it: the rows, the kinds in chip order, each
 * kind's count, and the Before and After counts.
 *
 * `$sameLabel` names the unchanged chip and `$foldNoun` the cues a fold hides, as
 * `one|many`. `$timingOnly` counts the unchanged rows whose After cue was only retimed.
 *
 * `each()` builds one row at a time, which a reader of a long subtitle's rows goes through, and
 * `$rows` is all of them at once.
 */
final class CueDiff
{
    public const string UNCHANGED_LABEL = 'Unchanged';
    public const string UNCHANGED_NOUN = 'unchanged cue|unchanged cues';

    /** @var list<CueDiffRow> */
    public array $rows {
        get => iterator_to_array($this->each(), false);
    }

    /**
     * @param \Closure(): iterable<int, CueDiffRow> $build gives the rows, again each time
     * @param list<DiffKind> $kinds
     * @param array<string, int> $counts
     */
    public function __construct(
        private readonly \Closure $build,
        public readonly array $kinds,
        public readonly array $counts,
        public readonly int $rowCount,
        public readonly int $sameCount,
        public readonly int $timingOnly,
        public readonly int $beforeCount,
        public readonly int $afterCount,
        public readonly string $sameLabel = self::UNCHANGED_LABEL,
        public readonly string $foldNoun = self::UNCHANGED_NOUN,
    ) {}

    /** @return iterable<int, CueDiffRow> the rows in their order, each built when it is reached */
    public function each(): iterable
    {
        return ($this->build)();
    }

    public function count(string $kind): int
    {
        return $this->counts[$kind] ?? 0;
    }

    /** How many rows changed, a row with several kinds counted once. */
    public function changedCount(): int
    {
        return $this->rowCount - $this->sameCount;
    }

    /** The same diff with its unchanged rows named otherwise, as Cover's timing only. */
    public function withSame(string $label, string $foldNoun): self
    {
        return new self($this->build, $this->kinds, $this->counts, $this->rowCount, $this->sameCount, $this->timingOnly, $this->beforeCount, $this->afterCount, $label, $foldNoun);
    }
}
