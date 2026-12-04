<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Query\FilenameTerm;
use App\Web\Query\SearchQueryParser;

/**
 * Marks the table search's text terms inside a cell value.
 *
 * The terms come from {@see SearchQueryParser}, the parser the table's WHERE clause uses, so
 * a mark lands only on text the search matched by. Id operators and MusicBrainz ids are
 * identifiers rather than text and are never marked. Every slice of the value is escaped on
 * its own and only this class writes the `<mark>`, so a search string can never add markup.
 */
final readonly class SearchMatchHighlighter
{
    private const string MUSICBRAINZ_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    /** @param list<string> $terms */
    private function __construct(private array $terms) {}

    /** The text terms of a raw top-search string, as the table search reads them. */
    public static function fromQuery(string $query): self
    {
        $query = trim($query);
        if ($query === '') {
            return new self([]);
        }
        $parsed = (new SearchQueryParser())->parse($query);
        $terms = $parsed->terms;
        if ($parsed->year !== null) {
            $terms[] = (string) $parsed->year;
        }
        $hasIdClause = $parsed->imdbId !== null || $parsed->tvdbId !== null || $parsed->tmdbId !== null;
        if ($terms === [] && !$hasIdClause) {
            // The table search falls back to the whole string when nothing parses out of it.
            $terms = [$query];
        }
        $terms = array_values(array_filter(
            $terms,
            static fn(string $term): bool => $term !== '' && preg_match(self::MUSICBRAINZ_ID, $term) !== 1,
        ));

        return new self($terms);
    }

    public function isEmpty(): bool
    {
        return $this->terms === [];
    }

    /**
     * The value as escaped HTML with each case-insensitive match of a term wrapped in
     * `<mark class="filename-match">`, in any of its {@see FilenameTerm} spellings. Overlapping matches merge into one mark.
     */
    public function html(string $text): string
    {
        $ranges = $this->terms === [] ? [] : $this->matchRanges($text);
        if ($ranges === []) {
            return ViewEscape::escape($text);
        }
        $html = '';
        $cursor = 0;
        foreach ($ranges as [$start, $end]) {
            $html .= ViewEscape::escape(substr($text, $cursor, $start - $cursor))
                . '<mark class="filename-match">' . ViewEscape::escape(substr($text, $start, $end - $start)) . '</mark>';
            $cursor = $end;
        }

        return $html . ViewEscape::escape(substr($text, $cursor));
    }

    /**
     * The byte ranges the terms match, sorted and merged. A value that is not valid UTF-8
     * matches nothing, so it is written escaped and unmarked.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function matchRanges(string $text): array
    {
        if ($text === '' || preg_match('//u', $text) !== 1) {
            return [];
        }
        $ranges = [];
        foreach ($this->terms as $term) {
            if (preg_match_all('/' . FilenameTerm::pattern($term) . '/iu', $text, $matches, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($matches[0] as [$found, $offset]) {
                $ranges[] = [$offset, $offset + strlen($found)];
            }
        }
        usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        /** @var list<array{0: int, 1: int}> $merged */
        $merged = [];
        $start = null;
        $end = 0;
        foreach ($ranges as [$from, $to]) {
            if ($start !== null && $from <= $end) {
                $end = max($end, $to);
                continue;
            }
            if ($start !== null) {
                $merged[] = [$start, $end];
            }
            [$start, $end] = [$from, $to];
        }
        if ($start !== null) {
            $merged[] = [$start, $end];
        }

        return $merged;
    }
}
