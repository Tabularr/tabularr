<?php

declare(strict_types=1);

namespace Site\Search;

/**
 * What one query found: the results shown, how many matched, and how many in each section.
 *
 * @phpstan-import-type RecordArray from SearchIndex
 */
final readonly class SearchResults
{
    /**
     * @param list<RecordArray> $hits The results shown, best first, at most `SearchIndex::MAX_RESULTS`.
     * @param int $total How many records matched in the chosen section.
     * @param array<string, int> $counts How many records matched in each section, whichever is chosen.
     */
    public function __construct(
        public array $hits,
        public int $total,
        public array $counts,
    ) {}
}
