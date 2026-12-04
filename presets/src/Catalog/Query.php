<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

use Site\Http\Request;

/**
 * What a visitor asked the list for: which of the two lists, words, a kind, a category, a rating, how recent,
 * whether this release takes it whole, an order, and a page of it.
 *
 * The presets people made and Tabularr's own are two lists, never mixed in one page or one order. People's is
 * the list a visitor lands on where the website shows it, and Tabularr's own is the only one where it does not.
 */
final readonly class Query
{
    /** The query string keys the site reads. */
    public const array KEYS = ['q', 'kind', 'category', 'from', 'rating', 'updated', 'works', 'sort', 'page', 'theme'];

    /** The value of `from` that asks for Tabularr's own list. */
    public const string TABULARR = 'tabularr';

    /** The value of `works` that leaves out what the release shown does not take whole. */
    public const string WORKS = '1';

    /** The ratings a list narrows to: four stars and up, three stars and up, and not rated yet. */
    public const array RATINGS = ['4' => '4 stars and up', '3' => '3 stars and up', 'none' => 'Not rated yet'];

    /** How recently a preset was updated, with its days. */
    public const array UPDATED = ['week' => ['This week', 7], 'month' => ['This month', 30]];

    public const int MAX_CHARACTERS = 100;

    /** More words than a search has. */
    private const int MOST_WORDS = 12;

    /**
     * @param list<string> $words    The words of the text, its Latin letters in lowercase.
     * @param bool         $isPeople Whether it is the list of the presets people made.
     * @param string       $rating   A key of RATINGS, or empty.
     * @param string       $updated  A key of UPDATED, or empty.
     */
    private function __construct(
        public string $text,
        public array $words,
        public bool $isPeople,
        public ?Kind $kind,
        public string $category,
        public string $rating,
        public string $updated,
        public bool $works,
        public Sort $sort,
        public int $page,
        private bool $hasPeople,
    ) {}

    /**
     * @param bool $hasPeople Whether the visitor is shown the presets people made, and so the two lists.
     */
    public static function parse(Request $request, bool $hasPeople = false): self
    {
        // The words are read without an extension, so a host needs none. Text that is not UTF-8 is none.
        $text     = preg_match('~^.{0,' . self::MAX_CHARACTERS . '}~su', $request->input('q'), $start) === 1 ? $start[0] : '';
        $words    = preg_split('/\s+/u', strtolower(trim($text)), -1, PREG_SPLIT_NO_EMPTY);
        $isPeople = $hasPeople && $request->input('from') !== self::TABULARR;
        $sort     = Sort::tryFrom($request->input('sort'));

        return new self(
            $text,
            $words === false ? [] : array_slice(array_values(array_unique($words)), 0, self::MOST_WORDS),
            $isPeople,
            Kind::tryFrom($request->input('kind')),
            $request->input('category'),
            $isPeople && isset(self::RATINGS[$request->input('rating')]) ? $request->input('rating') : '',
            $isPeople && isset(self::UPDATED[$request->input('updated')]) ? $request->input('updated') : '',
            $isPeople && $request->input('works') === self::WORKS,
            $sort !== null && in_array($sort, Sort::offered($isPeople), true) ? $sort : Sort::defaultOf($isPeople),
            max(1, (int) $request->input('page')),
            $hasPeople,
        );
    }

    /** The other list, with the words alone, from its first page. */
    public function withList(bool $isPeople): self
    {
        return new self($this->text, $this->words, $isPeople, null, '', '', '', false, Sort::defaultOf($isPeople), 1, $this->hasPeople);
    }

    /** The query with another kind, from its first page. */
    public function withKind(?Kind $kind): self
    {
        return new self($this->text, $this->words, $this->isPeople, $kind, $this->category, $this->rating, $this->updated, $this->works, $this->sort, 1, $this->hasPeople);
    }

    /** The query with another category, from its first page. */
    public function withCategory(string $category): self
    {
        return new self($this->text, $this->words, $this->isPeople, $this->kind, $category, $this->rating, $this->updated, $this->works, $this->sort, 1, $this->hasPeople);
    }

    /** The query with another rating, from its first page. */
    public function withRating(string $rating): self
    {
        return new self($this->text, $this->words, $this->isPeople, $this->kind, $this->category, $rating, $this->updated, $this->works, $this->sort, 1, $this->hasPeople);
    }

    /** The query with another time of update, from its first page. */
    public function withUpdated(string $updated): self
    {
        return new self($this->text, $this->words, $this->isPeople, $this->kind, $this->category, $this->rating, $updated, $this->works, $this->sort, 1, $this->hasPeople);
    }

    /** The query with or without what the release shown does not take whole, from its first page. */
    public function withWorks(bool $works): self
    {
        return new self($this->text, $this->words, $this->isPeople, $this->kind, $this->category, $this->rating, $this->updated, $works, $this->sort, 1, $this->hasPeople);
    }

    public function withPage(int $page): self
    {
        return new self($this->text, $this->words, $this->isPeople, $this->kind, $this->category, $this->rating, $this->updated, $this->works, $this->sort, $page, $this->hasPeople);
    }

    /** The address of this query on this host. */
    public function url(): string
    {
        $params = array_filter([
            'q'        => trim($this->text),
            'from'     => $this->hasPeople && !$this->isPeople ? self::TABULARR : '',
            'kind'     => $this->kind->value ?? '',
            'category' => $this->category,
            'rating'   => $this->rating,
            'updated'  => $this->updated,
            'works'    => $this->works ? self::WORKS : '',
            'sort'     => $this->sort === Sort::defaultOf($this->isPeople) ? '' : $this->sort->value,
            'page'     => $this->page === 1 ? '' : (string) $this->page,
        ], static fn(string $value): bool => $value !== '');

        return '/' . ($params === [] ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    /** Whether a text holds every word. */
    public function matchesWords(string $search): bool
    {
        return array_all($this->words, static fn(string $word): bool => str_contains($search, $word));
    }
}
