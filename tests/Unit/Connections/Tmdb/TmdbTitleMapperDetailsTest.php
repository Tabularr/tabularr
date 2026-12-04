<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Core\Utils\Cast;
use App\MetadataProvider\Models\MetadataProviderCompanyRole;
use App\MetadataProvider\Models\MetadataProviderTitleLinks;
use PHPUnit\Framework\TestCase;

/**
 * What a TMDB answer gives a connection that keeps Detailed: the keywords one more
 * `append_to_response` entry brings, the networks and production companies, and a rating in
 * every country. The answers are the recordings `title-series-details` and
 * `title-movie-details`, Game of Thrones and Fight Club as TMDB sent them, and the entries TMDB
 * could send wrong are added to a recorded answer rather than written as a whole answer by hand.
 */
final class TmdbTitleMapperDetailsTest extends TestCase
{
    public function testOnlyAConnectionThatKeepsDetailedAsksForTheKeywords(): void
    {
        self::assertStringNotContainsString('keywords', TmdbTitleMapper::appendsFor(MediaKind::Series, true));
        self::assertStringEndsWith(',credits,keywords', TmdbTitleMapper::appendsFor(MediaKind::Series, true, true));
        self::assertStringEndsWith('release_dates,keywords', TmdbTitleMapper::appendsFor(MediaKind::Movie, false, true));
    }

    public function testAConnectionThatKeepsStandardMapsNoDetails(): void
    {
        $series = TmdbFixtures::answer('title-series-details');

        self::assertNull(TmdbTitleMapper::title($series, MediaKind::Series, 'US')->links);
        self::assertNotNull(TmdbTitleMapper::title($series, MediaKind::Series, 'US', true)->links);
    }

    public function testASeriesReadsItsKeywordsUnderResults(): void
    {
        self::assertSame(
            [
                ['818', 'based on novel or book'],
                ['4152', 'kingdom'],
                ['12554', 'dragon'],
                ['13084', 'king'],
                ['34038', 'intrigue'],
                ['170362', 'fantasy world'],
            ],
            self::keywords(self::series()),
        );
        self::assertSame([''], array_values(array_unique(array_column(self::series()->keywords, 'category'))), 'TMDB keeps no keyword categories.');
    }

    public function testASeriesNamesItsNetworksBeforeItsProducers(): void
    {
        self::assertSame(
            [
                ['network-49', 'HBO', 'US', MetadataProviderCompanyRole::Network],
                ['12525', 'Television 360', 'US', MetadataProviderCompanyRole::Production],
                ['5820', 'Generator Entertainment', 'GB', MetadataProviderCompanyRole::Production],
                ['12526', 'Bighead Littlehead', 'US', MetadataProviderCompanyRole::Production],
                ['286828', 'Grok! Television', 'US', MetadataProviderCompanyRole::Production],
                ['3268', 'HBO', 'US', MetadataProviderCompanyRole::Production],
                ['258229', 'Startling Television', 'US', MetadataProviderCompanyRole::Production],
            ],
            self::companies(self::series()),
            'HBO the network and HBO the producer are two companies with their own ids.',
        );
    }

    public function testASeriesReadsARatingInEachCountryOfItsContentRatings(): void
    {
        self::assertSame(
            [
                ['country' => 'FR', 'rating' => '16', 'description' => ''],
                ['country' => 'US', 'rating' => 'TV-MA', 'description' => ''],
                ['country' => 'CA', 'rating' => '18+', 'description' => ''],
                ['country' => 'RU', 'rating' => '18+', 'description' => ''],
                ['country' => 'KR', 'rating' => '19', 'description' => ''],
                ['country' => 'GB', 'rating' => '18', 'description' => ''],
                ['country' => 'BR', 'rating' => '16', 'description' => ''],
                ['country' => 'NL', 'rating' => '16', 'description' => ''],
            ],
            self::series()->ratings,
            'The recording keeps 8 of the 39 countries, and none of them sends descriptors.',
        );
        self::assertSame([], self::series()->lists, 'TMDB keeps no official lists.');
    }

    public function testAMovieReadsItsKeywordsUnderKeywords(): void
    {
        self::assertSame(
            [
                ['851', 'dual identity'],
                ['3927', 'rage and hate'],
                ['818', 'based on novel or book'],
                ['1541', 'nihilism'],
                ['1721', 'fight'],
                ['825', 'support group'],
                ['4565', 'dystopia'],
                ['4142', 'insomnia'],
            ],
            self::keywords(self::movie()),
            'The recording keeps 8 of the 14 keywords.',
        );
    }

    public function testAMovieHasProducersAndNoNetworks(): void
    {
        self::assertSame(
            [
                ['711', 'Fox 2000 Pictures', 'US', MetadataProviderCompanyRole::Production],
                ['508', 'Regency Enterprises', 'US', MetadataProviderCompanyRole::Production],
                ['4700', 'Linson Entertainment', 'US', MetadataProviderCompanyRole::Production],
                ['25', '20th Century Fox', 'US', MetadataProviderCompanyRole::Production],
                ['20555', 'Taurus Film', 'DE', MetadataProviderCompanyRole::Production],
            ],
            self::companies(self::movie()),
        );
    }

    /**
     * Fight Club's releases: the United Arab Emirates' Blu-ray carries no certification, Canada's
     * premiere carries 18A with the descriptor Violence and its theatrical release 18A with none,
     * and Switzerland's two releases both carry 18.
     */
    public function testAMovieReadsARatingFromEachReleaseOfACountryWithItsDescriptors(): void
    {
        self::assertSame(
            [
                ['country' => 'AR', 'rating' => '+18', 'description' => ''],
                ['country' => 'AU', 'rating' => 'R 18+', 'description' => ''],
                ['country' => 'BE', 'rating' => '18', 'description' => ''],
                ['country' => 'BG', 'rating' => 'c', 'description' => ''],
                ['country' => 'BR', 'rating' => '16', 'description' => ''],
                ['country' => 'CA', 'rating' => '18A', 'description' => 'Violence'],
                ['country' => 'CH', 'rating' => '18', 'description' => ''],
            ],
            self::movie()->ratings,
            'An empty certification is none, and a rating sent twice in a country is kept once.',
        );
    }

    /**
     * A country's releases with one rating can each carry other descriptors, as a premiere and a
     * home release rated again for another cut do. The rating keeps the descriptors of every one
     * of those releases, each once, in the order TMDB first sends them, and a release with another
     * rating keeps its own.
     */
    public function testAMovieRatingJoinsTheDescriptorsOfEveryReleaseOfItsCountry(): void
    {
        $links = TmdbTitleMapper::links(['release_dates' => ['results' => [
            ['iso_3166_1' => 'CA', 'release_dates' => [
                ['certification' => '18A', 'descriptors' => ['Violence'], 'type' => 1],
                ['certification' => '18A', 'descriptors' => [], 'type' => 3],
                ['certification' => '18A', 'descriptors' => ['Coarse Language', ' Violence ', ''], 'type' => 5],
                ['certification' => '14A', 'descriptors' => ['Violence'], 'type' => 4],
            ]],
            ['iso_3166_1' => 'US', 'release_dates' => [
                ['certification' => 'R', 'descriptors' => [], 'type' => 3],
            ]],
        ]]], false);

        self::assertSame(
            [
                ['country' => 'CA', 'rating' => '18A', 'description' => 'Violence, Coarse Language'],
                ['country' => 'CA', 'rating' => '14A', 'description' => 'Violence'],
                ['country' => 'US', 'rating' => 'R', 'description' => ''],
            ],
            $links->ratings,
        );
    }

    public function testASeriesRatingSentTwiceInACountryJoinsTheDescriptorsOfBoth(): void
    {
        $links = TmdbTitleMapper::links(['content_ratings' => ['results' => [
            ['iso_3166_1' => 'US', 'rating' => 'TV-14', 'descriptors' => ['Violence']],
            ['iso_3166_1' => 'US', 'rating' => 'TV-14', 'descriptors' => ['Language', 'Violence']],
        ]]], true);

        self::assertSame([['country' => 'US', 'rating' => 'TV-14', 'description' => 'Violence, Language']], $links->ratings);
    }

    /** The entries TMDB could send wrong, added to the recorded series and movie answers. */
    public function testAnEntryWithoutAnIdANameOrATwoLetterCountryIsLeftOut(): void
    {
        $series = TmdbFixtures::answer('title-series-details');
        $series['keywords'] = ['results' => [
            ...Cast::toList(Cast::toStringKeyedArray($series['keywords'] ?? null)['results'] ?? null),
            ['id' => 0, 'name' => 'zero'],
            ['id' => 77, 'name' => ' '],
            ['id' => 818, 'name' => 'based on novel or book'],
        ]];
        $series['production_companies'] = [
            ...Cast::toList($series['production_companies'] ?? null),
            ['id' => 9, 'name' => '', 'origin_country' => 'US'],
            ['id' => 5820, 'name' => ' Generator Entertainment ', 'origin_country' => 'gb'],
            ['id' => 10, 'name' => 'Nowhere Pictures', 'origin_country' => ''],
        ];
        $series['content_ratings'] = ['results' => [
            ['descriptors' => ['Violence', 'Language'], 'iso_3166_1' => 'US', 'rating' => 'TV-14'],
            ['descriptors' => [], 'iso_3166_1' => 'DE', 'rating' => ''],
            ['descriptors' => [], 'iso_3166_1' => 'XYZ', 'rating' => '18+'],
        ]];
        $links = TmdbTitleMapper::links($series, true);

        self::assertCount(6, $links->keywords, 'A keyword with id 0, a blank name, or one already kept adds nothing.');
        $companies = self::companies($links);
        self::assertCount(8, $companies, 'A company without a name is left out, and a company sent twice is kept once.');
        self::assertSame(['5820', 'Generator Entertainment', 'GB', MetadataProviderCompanyRole::Production], $companies[2], 'A name is read trimmed and a country in capitals.');
        self::assertSame(['10', 'Nowhere Pictures', '', MetadataProviderCompanyRole::Production], $companies[7], 'A company without a country is kept with none.');
        self::assertSame([['country' => 'US', 'rating' => 'TV-14', 'description' => 'Violence, Language']], $links->ratings, 'A rating without a name or a two-letter country is left out, and its descriptors are its description.');
    }

    private static function series(): MetadataProviderTitleLinks
    {
        return TmdbTitleMapper::links(TmdbFixtures::answer('title-series-details'), true);
    }

    private static function movie(): MetadataProviderTitleLinks
    {
        return TmdbTitleMapper::links(TmdbFixtures::answer('title-movie-details'), false);
    }

    /** @return list<array{string, string}> */
    private static function keywords(MetadataProviderTitleLinks $links): array
    {
        return array_map(static fn(array $keyword): array => [$keyword['id'], $keyword['name']], $links->keywords);
    }

    /** @return list<array{string, string, string, MetadataProviderCompanyRole}> */
    private static function companies(MetadataProviderTitleLinks $links): array
    {
        return array_map(static fn(array $company): array => [$company['id'], $company['name'], $company['country'], $company['role']], $links->companies);
    }
}
