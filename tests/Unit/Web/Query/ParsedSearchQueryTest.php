<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Query\ParsedSearchQuery;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see ParsedSearchQuery}. The structured top-search result. The logic worth
 * pinning is the two predicates the query builder branches on: hasIdOperator() (any of the
 * three id operators supplied) and isEmpty() (no terms, no year, and no id operator).
 */
final class ParsedSearchQueryTest extends TestCase
{
    /** @param list<string> $terms */
    private static function make(
        array $terms = [],
        ?int $year = null,
        ?string $imdbId = null,
        ?string $tvdbId = null,
        ?string $tmdbId = null,
    ): ParsedSearchQuery {
        return new ParsedSearchQuery($terms, $year, $imdbId, $tvdbId, $tmdbId);
    }

    public function testNoIdOperatorWhenAllThreeAreNull(): void
    {
        self::assertFalse(self::make()->hasIdOperator());
    }

    public function testEachIdOperatorAloneCountsAsAnIdOperator(): void
    {
        // Each disjunct of the OR must independently flip the result true.
        self::assertTrue(self::make(imdbId: 'tt1')->hasIdOperator());
        self::assertTrue(self::make(tvdbId: '42')->hasIdOperator());
        self::assertTrue(self::make(tmdbId: '99')->hasIdOperator());
    }

    public function testIsEmptyWhenNothingWasParsed(): void
    {
        self::assertTrue(self::make()->isEmpty());
    }

    public function testTermsMakeItNonEmpty(): void
    {
        self::assertFalse(self::make(terms: ['blade'])->isEmpty());
    }

    public function testAYearAloneMakesItNonEmpty(): void
    {
        self::assertFalse(self::make(year: 1999)->isEmpty());
    }

    public function testAnIdOperatorAloneMakesItNonEmpty(): void
    {
        // isEmpty() folds in !hasIdOperator(); an id with no terms/year is still a clause.
        self::assertFalse(self::make(tmdbId: '603')->isEmpty());
    }
}
