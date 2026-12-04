<?php

declare(strict_types=1);

namespace App\Library\Statistics;

use App\Config\Model\MediaKind;

/**
 * The whole library in a few numbers: its live files, their bytes, its titles and its titles
 * of each kind. {@see LibraryTotalsCache} reads it.
 */
final readonly class LibraryTotals
{
    /**
     * @param array<string, int> $titlesByKind Keyed by the `media_titles.kind` of every
     *     {@see MediaKind}, which is `movie`, `series` and `album`, a kind with none at zero.
     */
    public function __construct(
        public int $files,
        public int $bytes,
        public int $titles,
        public array $titlesByKind,
    ) {}

    /**
     * Totals from the title count of each stored kind. A kind no {@see MediaKind} names
     * counts in `titles` only.
     *
     * @param array<string, int> $countsByStoredKind
     */
    public static function fromKindCounts(int $files, int $bytes, array $countsByStoredKind): self
    {
        $byKind = [];
        foreach (MediaKind::cases() as $kind) {
            $byKind[$kind->titleKind()] = $countsByStoredKind[$kind->titleKind()] ?? 0;
        }

        return new self($files, $bytes, array_sum($countsByStoredKind), $byKind);
    }
}
