<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

use App\Nfo\Reading\NfoIds;
use PHPUnit\Framework\TestCase;

final class NfoIdsTest extends TestCase
{
    public function testCombinedIdsFillEachOther(): void
    {
        self::assertEquals(
            new NfoIds('tt0078748', 348, 5, 6),
            new NfoIds(imdb: 'tt0078748', tvdb: 5)->combinedWith(new NfoIds('tt0078748', 348, null, 6)),
        );
    }

    public function testCombinedIdsThatDifferDropTheirKind(): void
    {
        self::assertEquals(
            new NfoIds(tvmaze: 6),
            new NfoIds('tt0078748', 348, 5, 6)->combinedWith(new NfoIds('tt0078749', 349, 7, 6)),
        );
    }

    public function testOnlyNoIdIsEmpty(): void
    {
        self::assertTrue(new NfoIds()->isEmpty());
        foreach ([new NfoIds('tt0078748'), new NfoIds(tmdb: 1), new NfoIds(tvdb: 1), new NfoIds(tvmaze: 1)] as $ids) {
            self::assertFalse($ids->isEmpty());
        }
    }
}
