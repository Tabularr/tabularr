<?php

declare(strict_types=1);

namespace App\Web\Query;

/**
 * Structured result of parsing a top-search string (see {@see SearchQueryParser}).
 *
 * All text {@see $terms} are AND-combined; the optional {@see $year} and the
 * id operators ({@see $imdbId}/{@see $tvdbId}/{@see $tmdbId}) are additional AND
 * clauses. Values are raw and unescaped, because SQL escaping happens in
 * {@see MediaTableQueryBuilder} where the LIKE/equality fragments are assembled.
 */
final readonly class ParsedSearchQuery
{
    /** @param list<string> $terms */
    public function __construct(
        public array   $terms,
        public ?int    $year,
        public ?string $imdbId,
        public ?string $tvdbId,
        public ?string $tmdbId,
    ) {}

    /** True when a narrow id operator (imdb:/tvdb:/tmdb:) was supplied. */
    public function hasIdOperator(): bool
    {
        return $this->imdbId !== null || $this->tvdbId !== null || $this->tmdbId !== null;
    }

    /** True when parsing produced no usable clause (e.g. punctuation-only input). */
    public function isEmpty(): bool
    {
        return $this->terms === [] && $this->year === null && !$this->hasIdOperator();
    }
}
