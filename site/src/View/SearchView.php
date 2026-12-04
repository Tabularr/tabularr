<?php

declare(strict_types=1);

namespace Site\View;

use Site\Search\Marker;
use Site\Search\SearchIndex;
use Site\Search\SearchQuery;
use Site\Search\SearchResults;

/**
 * What `/search` shows: the box, the section filter with its counts, and the results.
 *
 * @phpstan-import-type RecordArray from SearchIndex
 */
final readonly class SearchView
{
    /**
     * @param string        $section The chosen key of `SearchIndex::SECTIONS`, or the empty string for all.
     * @param SiteUrls|null $urls    The addresses of both hosts, or null while the preset website is not up.
     */
    public function __construct(
        public SearchQuery $query,
        public string $section,
        public SearchResults $results,
        private ?SiteUrls $urls = null,
    ) {}

    /**
     * Where the preset website looks for the same words, or null before a query and while the
     * preset website is not up. Its presets are not in this search.
     */
    public function presetsUrl(): ?string
    {
        return $this->query->isEmpty() || $this->urls === null ? null : $this->urls->presets('/?' . http_build_query(['q' => $this->query->text], '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * The filter's entries in order, the empty key first for every section, each with its count.
     *
     * @return array<string, array{label: string, count: int}>
     */
    public function sections(): array
    {
        $entries = ['' => ['label' => 'All', 'count' => array_sum($this->results->counts)]];
        foreach (SearchIndex::SECTIONS as $key => $label) {
            $entries[$key] = ['label' => $label, 'count' => $this->results->counts[$key] ?? 0];
        }

        return $entries;
    }

    /**
     * The address of this query in one section, or in every section for the empty key.
     */
    public function url(string $section): string
    {
        $params = array_filter(['q' => $this->query->text, 'section' => $section], static fn(string $value): bool => $value !== '');

        return '/search' . ($params === [] ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * How many results the chosen section holds, such as "12 results", or nothing before a query.
     */
    public function countText(): string
    {
        if ($this->query->isEmpty()) {
            return '';
        }

        return $this->results->total === 1 ? '1 result' : number_format($this->results->total) . ' results';
    }

    /**
     * What an empty list says: where the results are when another section holds them.
     */
    public function emptyText(): string
    {
        $elsewhere = array_sum($this->results->counts);
        if ($elsewhere === 0) {
            return 'Nothing matches that. Try fewer words.';
        }

        return $elsewhere === 1
            ? 'Nothing in this section matches that. Choose All to see the one result.'
            : 'Nothing in this section matches that. Choose All to see the ' . number_format($elsewhere) . ' results.';
    }

    /**
     * Whether more results matched than the page shows.
     */
    public function isCut(): bool
    {
        return $this->results->total > count($this->results->hits);
    }

    /**
     * @param RecordArray $hit
     */
    public function titleHtml(array $hit): string
    {
        return Marker::html($hit['title'], $this->query->words);
    }

    /**
     * @param RecordArray $hit
     */
    public function snippetHtml(array $hit): string
    {
        return Marker::html(Marker::snippet($hit['text'], $this->query->words), $this->query->words);
    }

    public static function sectionLabel(string $section): string
    {
        return SearchIndex::SECTIONS[$section] ?? $section;
    }
}
