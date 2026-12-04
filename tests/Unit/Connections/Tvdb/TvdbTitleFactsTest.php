<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Config\Model\MediaKind;
use App\Connections\Tvdb\TvdbEpisodeMapper;
use App\Connections\Tvdb\TvdbTitleMapper;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\TvdbSeasonType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The facts a TheTVDB record gives the media table: each is kept as answered in the shape both
 * providers share, money read from TheTVDB's text, and a value of the wrong shape dropped rather
 * than stored.
 */
final class TvdbTitleFactsTest extends TestCase
{
    public function testASeriesKeepsItsNetworksIdsAirDaysAndOrder(): void
    {
        $facts = TvdbTitleMapper::title([
            'id' => 9, 'name' => 'Show', 'slug' => 'show',
            'originalNetwork' => ['name' => 'Fox Kids'], 'latestNetwork' => ['name' => 'FOX'],
            'remoteIds' => [
                ['sourceName' => 'Wikidata', 'id' => 'Q886'],
                ['sourceName' => 'EIDR', 'id' => '10.5240/58dd-06eb-3eed-a705-ee28-7'],
                ['sourceName' => 'Wikidata', 'id' => 'Q1'],
            ],
            'lastAired' => '2026-11-22', 'nextAired' => '2026-11-29',
            'airsDays' => ['sunday' => true, 'monday' => false, 'tuesday' => true, 'wednesday' => 1, 'saturday' => true],
            'airsTime' => '9:05', 'defaultSeasonType' => 4, 'isOrderRandomized' => true,
            'budget' => '100.00', 'production_countries' => [['country' => 'usa']],
        ], MediaKind::Series, 'eng', 'usa', fetchedAt: '2026-11-29 12:00:00')->facts;

        self::assertSame(['Fox Kids', 'FOX'], $facts->networks, 'A series that moved lists its original network, then its latest.');
        self::assertSame(['Q886', '10.5240/58DD-06EB-3EED-A705-EE28-7'], [$facts->wikidataId, $facts->eidrId], 'The first id of a source wins.');
        self::assertSame(['2026-11-22', '2026-11-29'], [$facts->lastAirDate, $facts->nextAirDate]);
        self::assertSame(['Sunday', 'Tuesday', 'Saturday'], $facts->airsDays, 'A day TheTVDB flags with anything but true is no air day.');
        self::assertSame(['09:05', TvdbSeasonType::Alternate, true], [$facts->airsTime, $facts->defaultSeasonType, $facts->orderRandomized]);
        self::assertSame([null, []], [$facts->budget, $facts->productionCountries], 'A movie\'s fields on a series record are not read.');
    }

    /**
     * TheTVDB's `lastAired` is the air date of the last episode it lists, which can be one that
     * has not aired yet: The Simpsons answered 2027-01-03 beside a next air date of 2026-11-29. A
     * last air date after the day of the fetch is no last air date, and the day itself is one.
     */
    #[DataProvider('lastAirDates')]
    public function testALastAirDateAfterTheDayOfTheFetchIsNone(string $lastAired, ?string $kept): void
    {
        $facts = TvdbTitleMapper::title(['id' => 71663, 'name' => 'The Simpsons', 'lastAired' => $lastAired, 'nextAired' => '2026-11-29'], MediaKind::Series, 'eng', 'usa', fetchedAt: '2026-11-29 12:00:00')->facts;

        self::assertSame([$kept, '2026-11-29'], [$facts->lastAirDate, $facts->nextAirDate]);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function lastAirDates(): iterable
    {
        yield 'a date weeks ahead' => ['2027-01-03', null];
        yield 'the day after the fetch' => ['2026-11-30', null];
        yield 'the day of the fetch' => ['2026-11-29', '2026-11-29'];
        yield 'a day before' => ['2026-11-28', '2026-11-28'];
    }

    /**
     * An episode counts as aired once its date and air time have come in its series' country, so an
     * episode that aired after midnight in Japan shows while the day in UTC is still the one before,
     * and one that airs this evening in New York does not show from midnight in UTC.
     */
    /** @param array<string, mixed> $record */
    #[DataProvider('airInstants')]
    public function testALastAirDateCountsOnceTheEpisodeHasAiredInItsCountry(array $record, string $fetchedAt, ?string $kept): void
    {
        $facts = TvdbTitleMapper::title(['id' => 9, 'name' => 'Show'] + $record, MediaKind::Series, 'eng', 'usa', fetchedAt: $fetchedAt)->facts;

        self::assertSame($kept, $facts->lastAirDate);
    }

    /** @return iterable<string, array{array<string, mixed>, string, ?string}> */
    public static function airInstants(): iterable
    {
        $japan = ['originalCountry' => 'jpn', 'airsTime' => '01:00', 'lastAired' => '2026-11-30'];
        yield 'Japan, 01:30 there, still the day before in UTC' => [$japan, '2026-11-29 16:30:00', '2026-11-30'];
        yield 'Japan, 00:30 there, before the air time' => [$japan, '2026-11-29 15:30:00', null];
        $us = ['originalCountry' => 'usa', 'airsTime' => '20:00', 'lastAired' => '2027-01-03'];
        yield 'New York, 19:30 there, already the next day in UTC' => [$us, '2027-01-04 00:30:00', null];
        yield 'New York, 20:00 there' => [$us, '2027-01-04 01:00:00', '2027-01-03'];
        yield 'the network country over the series country' => [['originalCountry' => 'usa', 'originalNetwork' => ['name' => 'NHK', 'country' => 'jpn']] + $japan, '2026-11-29 16:30:00', '2026-11-30'];
        yield 'no air time counts from the start of the day there' => [['originalCountry' => 'jpn', 'lastAired' => '2026-11-30'], '2026-11-29 15:00:00', '2026-11-30'];
        yield 'no country counts from the start of the day in UTC' => [['airsTime' => '01:00', 'lastAired' => '2026-11-30'], '2026-11-29 23:59:59', null];
        // An air time names a clock of the series' country, so with no country it names no instant.
        yield 'no country, an evening air time, past midnight in UTC' => [['airsTime' => '20:00', 'lastAired' => '2026-11-30'], '2026-11-30 12:00:00', '2026-11-30'];
        yield 'a country that lists no time zone, an evening air time' => [['originalCountry' => 'xkx', 'airsTime' => '20:00', 'lastAired' => '2026-11-30'], '2026-11-30 12:00:00', '2026-11-30'];
        $spring = ['originalCountry' => 'usa', 'airsTime' => '20:00', 'lastAired' => '2027-03-14'];
        yield 'New York on the day summer time starts, 20:00 there' => [$spring, '2027-03-15 00:00:00', '2027-03-14'];
        yield 'New York on the day summer time starts, 19:30 there' => [$spring, '2027-03-14 23:30:00', null];
        yield 'an air time that is no time counts from the start of the day' => [['originalCountry' => 'jpn', 'airsTime' => '25:99', 'lastAired' => '2026-11-30'], '2026-11-29 15:00:00', '2026-11-30'];
    }

    public function testAFetchWithoutAnInstantGivenComparesWithNow(): void
    {
        $future = gmdate('Y-m-d', time() + 3 * 86400);
        $past = gmdate('Y-m-d', time() - 3 * 86400);

        self::assertNull(TvdbTitleMapper::title(['id' => 9, 'name' => 'Show', 'lastAired' => $future], MediaKind::Series, 'eng', 'usa')->facts->lastAirDate);
        self::assertSame($past, TvdbTitleMapper::title(['id' => 9, 'name' => 'Show', 'lastAired' => $past], MediaKind::Series, 'eng', 'usa')->facts->lastAirDate);
    }

    public function testASeriesOnOneNetworkListsItOnce(): void
    {
        $facts = TvdbTitleMapper::title(['id' => 9, 'name' => 'Show', 'originalNetwork' => ['name' => 'HBO'], 'latestNetwork' => ['name' => 'HBO']], MediaKind::Series, 'eng', 'usa')->facts;

        self::assertSame(['HBO'], $facts->networks);
    }

    /** @param array<string, mixed> $record */
    #[DataProvider('unreadableSeriesValues')]
    public function testAValueOfTheWrongShapeIsNoValue(array $record, string $field): void
    {
        $facts = TvdbTitleMapper::title(['id' => 9, 'name' => 'Show'] + $record, MediaKind::Series, 'eng', 'usa')->facts;

        self::assertContains($facts->{$field}, [null, '', []], $field);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function unreadableSeriesValues(): iterable
    {
        yield 'an empty next air date' => [['nextAired' => ''], 'nextAirDate'];
        yield 'a next air date with a time' => [['nextAired' => '2026-11-29T20:00'], 'nextAirDate'];
        yield 'an air time past midnight' => [['airsTime' => '24:00'], 'airsTime'];
        yield 'an air time in words' => [['airsTime' => '8 PM'], 'airsTime'];
        yield 'a season type TheTVDB has not numbered' => [['defaultSeasonType' => 9], 'defaultSeasonType'];
        yield 'an order flag that is no flag' => [['isOrderRandomized' => 1], 'orderRandomized'];
        yield 'a Wikidata id of the wrong shape' => [['remoteIds' => [['sourceName' => 'Wikidata', 'id' => 'https://www.wikidata.org/wiki/Q886']]], 'wikidataId'];
        yield 'an EIDR id of the wrong shape' => [['remoteIds' => [['sourceName' => 'EIDR', 'id' => '10.5240/C1B5']]], 'eidrId'];
        yield 'no air days' => [['airsDays' => null], 'airsDays'];
    }

    public function testAMovieKeepsItsMoneyAndCountries(): void
    {
        $facts = TvdbTitleMapper::title([
            'id' => 190, 'name' => 'Film', 'budget' => '25000000.00', 'boxOffice' => '58,300,000', 'boxOfficeUS' => '',
            'production_countries' => [['country' => 'usa'], ['country' => 'gbr'], ['country' => 'usa'], ['country' => 'zzz']],
            'remoteIds' => [['sourceName' => 'Wikidata', 'id' => 'Q172241']],
            'airsDays' => ['sunday' => true], 'nextAired' => '2026-11-29',
        ], MediaKind::Movie, 'eng', 'usa')->facts;

        self::assertSame([25000000, 58300000, null], [$facts->budget, $facts->boxOffice, $facts->boxOfficeUs]);
        self::assertSame(['US', 'GB'], $facts->productionCountries, 'A country TheTVDB lists twice, or one no code names, is kept once or not at all.');
        self::assertSame('Q172241', $facts->wikidataId);
        self::assertSame([[], null], [$facts->airsDays, $facts->nextAirDate], 'A series\' fields on a movie record are not read.');
    }

    #[DataProvider('money')]
    public function testMoneyIsWholeDollarsOrNone(mixed $answered, ?int $kept): void
    {
        self::assertSame($kept, TvdbTitleMapper::title(['id' => 1, 'name' => 'Film', 'budget' => $answered], MediaKind::Movie, 'eng', 'usa')->facts->budget);
    }

    /** @return iterable<string, array{mixed, int|null}> */
    public static function money(): iterable
    {
        yield 'text with cents' => ['25000000.00', 25000000];
        yield 'text rounded up' => ['1999.50', 2000];
        yield 'a number' => [7500000, 7500000];
        yield 'nothing' => ['', null];
        yield 'zero' => ['0.00', null];
        yield 'words' => ['about a million', null];
        yield 'below a dollar' => ['0.40', null];
    }

    public function testAnEpisodeKeepsItsFinaleSpecialPlaceAndMovieFlag(): void
    {
        $list = TvdbEpisodeMapper::list([[
            'data' => ['episodes' => [
                ['id' => 1, 'seasonNumber' => 0, 'number' => 1, 'finaleType' => 'season', 'airsAfterSeason' => 1, 'isMovie' => 1],
                ['id' => 2, 'seasonNumber' => 0, 'number' => 2, 'airsBeforeSeason' => 2, 'airsBeforeEpisode' => 3, 'finaleType' => null, 'isMovie' => 0],
                ['id' => 3, 'seasonNumber' => 1, 'number' => 1, 'finaleType' => 'midseason'],
                ['id' => 4, 'seasonNumber' => 1, 'number' => 2, 'finaleType' => 'series', 'isMovie' => true],
                ['id' => 5, 'seasonNumber' => 1, 'number' => 3, 'finaleType' => 'cliffhanger', 'isMovie' => 'no', 'airsBeforeSeason' => -1],
            ]],
        ]], new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'));

        self::assertSame(
            [
                [FinaleType::Season, null, null, 1, true],
                [FinaleType::None, 2, 3, null, false],
                [FinaleType::MidSeason, null, null, null, null],
                [FinaleType::Series, null, null, null, true],
                [null, null, null, null, null],
            ],
            array_map(static fn($episode): array => [$episode->facts->finale, $episode->facts->airsBeforeSeason, $episode->facts->airsBeforeEpisode, $episode->facts->airsAfterSeason, $episode->facts->isMovie], $list->episodes),
        );
    }
}
