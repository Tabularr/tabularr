<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

use App\Web\Presenters\Diff\DiffKind;

/**
 * The track map of one After file against the Before file: General, Tags for an audio file,
 * then every track. A split has one map per part.
 *
 * `$kinds`, `$sameCount`, `$sameLabel` and `count()` are what `partials/_diff-kinds.php`
 * reads for the chips, as it reads a cue diff's. `$foldNoun` names the tracks a fold hides, and
 * `$trackNoun` the same tracks after a row a fold names, as General is.
 */
final readonly class CompareMap
{
    public const string FOLD_NOUN = 'unchanged track|unchanged tracks';
    public const string TRACK_NOUN = 'track|tracks';

    /** @var list<DiffKind> */
    public array $kinds;

    public int $sameCount;

    public string $sameLabel;

    public string $foldNoun;

    public string $trackNoun;

    /** @param list<CompareRow> $rows */
    public function __construct(
        public array $rows,
        public int   $beforeTracks,
        public int   $afterTracks,
    ) {
        $this->kinds = MediaInfoCompareKinds::all();
        $this->sameCount = $this->count(MediaInfoCompareKinds::SAME);
        $this->sameLabel = 'Unchanged';
        $this->foldNoun = self::FOLD_NOUN;
        $this->trackNoun = self::TRACK_NOUN;
    }

    /** The rows of one kind, for its chip. */
    public function count(string $kind): int
    {
        return count(array_filter($this->rows, static fn(CompareRow $row): bool => $row->kind === $kind));
    }
}
