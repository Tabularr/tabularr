<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\MediaServer\Support\MediaServerScopeCost;
use PHPUnit\Framework\TestCase;

/**
 * The price of searching for titles by name against the price of walking each library that holds
 * their folders, which decides which libraries a plain pass with titles it never read walks.
 */
final class MediaServerScopeCostTest extends TestCase
{
    /**
     * A fetched item costs 380 ms and a walked file 3.8 ms, as on Jellyfin, so 65 titles cost
     * 49.4 s to search for. A walk of 20,000 files costs 76.38 s and a walk of 12,000 costs 45.98 s.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('prices')]
    public function testTheSearchesForALibrarysTitlesArePricedAgainstItsWalk(int $titles, int $files, bool $walks): void
    {
        $cost = new MediaServerScopeCost(380_000, 3_800, 2_000, static fn(array $ids): array => []);

        self::assertSame($walks, $cost->walkCostsLess($titles, $files));
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function prices(): iterable
    {
        yield 'a large library costs more to walk' => [65, 20_000, false];
        yield 'a small library costs less to walk' => [65, 12_000, true];
        yield 'equal prices walk' => [1, 100, true];
        yield 'one more file searches' => [1, 101, false];
        yield 'an empty library costs its count alone' => [1, 0, true];
        yield 'a library with no title of the scan is not walked for it' => [0, 0, false];
        yield 'a first fill of a TV library walks' => [22, 812, true];
        yield 'a first fill of a film library walks' => [112, 118, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ceilings')]
    public function testSearchesPastHalfTheItemCeilingCostMoreThanAnyWalk(int $titles, int $ceiling, bool $above): void
    {
        $cost = new MediaServerScopeCost(380_000, 3_800, $ceiling, static fn(array $ids): array => []);

        self::assertSame($above, $cost->searchesPassTheCeiling($titles));
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function ceilings(): iterable
    {
        yield 'half the item ceiling is still priced per library' => [1_000, 2_000, false];
        yield 'past half the item ceiling is above any walk' => [1_001, 2_000, true];
        yield 'a ceiling of zero walks' => [26, 0, true];
    }

    public function testTheSizesAreReadOnlyForTheLibrariesAsked(): void
    {
        $asked = [];
        $cost = new MediaServerScopeCost(1, 1, 1, static function (array $ids) use (&$asked): array {
            $asked[] = $ids;

            return array_fill_keys($ids, 5);
        });

        self::assertSame([], $cost->libraryFiles([]));
        self::assertSame(['a' => 5], $cost->libraryFiles(['a']));
        self::assertSame([['a']], $asked, 'no read for an empty list');
    }
}
