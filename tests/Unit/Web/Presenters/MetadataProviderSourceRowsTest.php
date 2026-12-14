<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MetadataProviderSourceRows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The metadata provider rows of Explore Library's Sources section count only the kinds the Movie
 * Matching and Series Matching settings require each provider for.
 */
final class MetadataProviderSourceRowsTest extends TestCase
{
    /** A library of 10 movies and 6 series that both providers hold records of. */
    private const array COVERAGE = [
        'themoviedb' => ['movie' => ['total' => 10, 'linked' => 9], 'series' => ['total' => 6, 'linked' => 4]],
        'thetvdb'    => ['movie' => ['total' => 10, 'linked' => 7], 'series' => ['total' => 6, 'linked' => 5]],
    ];

    /**
     * @return iterable<string, array{array<string, list<string>>, list<array{type: string, kinds: list<string>, total: int, linked: int}>}>
     */
    public static function settings(): iterable
    {
        yield 'the defaults, TMDB for movies and TheTVDB for series' => [
            ['themoviedb' => ['movie'], 'thetvdb' => ['series']],
            [
                ['type' => 'thetvdb', 'kinds' => ['series'], 'total' => 6, 'linked' => 5],
                ['type' => 'themoviedb', 'kinds' => ['movie'], 'total' => 10, 'linked' => 9],
            ],
        ];
        yield 'TheTVDB for both kinds' => [
            ['themoviedb' => [], 'thetvdb' => ['movie', 'series']],
            [['type' => 'thetvdb', 'kinds' => ['movie', 'series'], 'total' => 16, 'linked' => 12]],
        ];
        yield 'Both for movies, TMDB for series' => [
            ['themoviedb' => ['movie', 'series'], 'thetvdb' => ['movie']],
            [
                ['type' => 'thetvdb', 'kinds' => ['movie'], 'total' => 10, 'linked' => 7],
                ['type' => 'themoviedb', 'kinds' => ['movie', 'series'], 'total' => 16, 'linked' => 13],
            ],
        ];
    }

    /**
     * Each setting value gives each provider the kinds it names, summed, and a provider required
     * for no kind gets no row.
     *
     * @param array<string, list<string>> $required
     * @param list<array{type: string, kinds: list<string>, total: int, linked: int}> $expected
     */
    #[DataProvider('settings')]
    public function testARowCountsTheKindsItsProviderIsRequiredFor(array $required, array $expected): void
    {
        self::assertSame($expected, MetadataProviderSourceRows::rows(self::COVERAGE, $required, ['themoviedb', 'thetvdb']));
    }

    /** A Movies library holds no series, so TheTVDB required for series only gets no row there. */
    public function testAKindTheLibraryDoesNotHoldGivesNoRow(): void
    {
        $movies = ['themoviedb' => ['movie' => ['total' => 10, 'linked' => 9]], 'thetvdb' => ['movie' => ['total' => 10, 'linked' => 7]]];

        self::assertSame(
            [['type' => 'themoviedb', 'kinds' => ['movie'], 'total' => 10, 'linked' => 9]],
            MetadataProviderSourceRows::rows($movies, ['themoviedb' => ['movie'], 'thetvdb' => ['series']], ['themoviedb', 'thetvdb']),
        );
    }

    /** A provider Tabularr cannot ask, which ProviderAvailability leaves out, gets no row. */
    public function testAProviderTabularrCannotAskGetsNoRow(): void
    {
        self::assertSame(
            [['type' => 'themoviedb', 'kinds' => ['movie'], 'total' => 10, 'linked' => 9]],
            MetadataProviderSourceRows::rows(self::COVERAGE, ['themoviedb' => ['movie'], 'thetvdb' => ['series']], ['mediainfo', 'themoviedb']),
        );
    }

    /** A payload from before the counts existed, or one the cache mangled, gives no row. */
    public function testAPayloadWithoutCountsGivesNoRow(): void
    {
        $required = ['themoviedb' => ['movie']];

        self::assertSame([], MetadataProviderSourceRows::rows(null, $required, ['themoviedb']));
        self::assertSame([], MetadataProviderSourceRows::rows(['themoviedb' => 'x'], $required, ['themoviedb']));
        self::assertSame([], MetadataProviderSourceRows::rows(['themoviedb' => ['movie' => ['total' => 0, 'linked' => 0]]], $required, ['themoviedb']));
    }
}
