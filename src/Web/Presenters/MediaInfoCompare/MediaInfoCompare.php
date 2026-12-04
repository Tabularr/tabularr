<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

use App\Web\Presenters\Diff\DiffKind;
use App\Web\Presenters\StagedChangesPresenter;

/**
 * What changed in a file's MediaInfo between two versions, at three levels: the summary rows,
 * a track map per After file, and a field view per row.
 *
 * The summary rows are the ones {@see StagedChangesPresenter::summary()} writes for the
 * Staged Files Changes panel, so the two never disagree.
 *
 * @phpstan-import-type ChangeRow from StagedChangesPresenter
 */
final readonly class MediaInfoCompare
{
    /**
     * @param list<ChangeRow> $summary
     * @param list<DiffKind> $kinds
     * @param list<CompareMap> $parts
     */
    public function __construct(
        public array         $summary,
        public string        $footnote,
        public array         $kinds,
        public array         $parts,
        public CompareSource $source,
        public CompareSource $afterSource = CompareSource::Stored,
    ) {}

    /** Whether both versions have every stored field, which "All fields" needs. */
    public function hasAllFields(): bool
    {
        return $this->source->hasAllFields() && $this->afterSource->hasAllFields();
    }

    /** Whether the After side is the parts of a split, each compared with the whole original. */
    public function isSplit(): bool
    {
        return count($this->parts) > 1;
    }
}
