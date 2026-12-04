<?php

declare(strict_types=1);

namespace Site\Search;

/**
 * The search index as prepared data, and the query that scans it.
 *
 * Every word of a query must start a word of a record's title or text. A word found in the
 * title scores 2 and one found only in the text scores 1. At equal score the documentation
 * comes before the changelog, and then the index's own order holds.
 *
 * @phpstan-type RecordArray array{section: string, place: string, title: string, url: string, text: string, titleKey: string, textKey: string}
 */
final readonly class SearchIndex
{
    /** The sections a result belongs to, in the order the filter offers them, with their names. */
    public const array SECTIONS = [
        'guides'    => 'Guides',
        'manual'    => 'Manual',
        'api'       => 'API',
        'changelog' => 'Changelog',
    ];

    public const int MAX_RESULTS = 50;

    /**
     * @param list<RecordArray> $records
     */
    public function __construct(
        public array $records,
    ) {}

    /**
     * The records matching every word of the query, best first, within one section or all of them.
     *
     * @param string $section A key of `SECTIONS`, or the empty string for every section.
     */
    public function search(SearchQuery $query, string $section): SearchResults
    {
        $counts = array_fill_keys(array_keys(self::SECTIONS), 0);
        if ($query->isEmpty()) {
            return new SearchResults([], 0, $counts);
        }

        $ranked = [];
        foreach ($this->records as $index => $record) {
            $score = self::score($record, $query->words);
            if ($score === 0) {
                continue;
            }
            $counts[$record['section']]++;
            if ($section === '' || $record['section'] === $section) {
                $ranked[] = [$score, $record['section'] === 'changelog' ? 1 : 0, $index];
            }
        }

        usort($ranked, static fn(array $a, array $b): int => [$b[0], $a[1], $a[2]] <=> [$a[0], $b[1], $b[2]]);
        $hits = array_map(fn(array $rank): array => $this->records[$rank[2]], array_slice($ranked, 0, self::MAX_RESULTS));

        return new SearchResults($hits, count($ranked), $counts);
    }

    /**
     * The record's score for the words, or 0 when a word starts no word of the record.
     *
     * @param RecordArray $record
     * @param list<string> $words
     */
    private static function score(array $record, array $words): int
    {
        $score = 0;
        foreach ($words as $word) {
            if (str_contains($record['titleKey'], ' ' . $word)) {
                $score += 2;
            } elseif (str_contains($record['textKey'], ' ' . $word)) {
                $score++;
            } else {
                return 0;
            }
        }

        return $score;
    }
}
