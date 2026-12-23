<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Connections\Tmdb\TmdbEpisodeMapper;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\SeriesType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The facts a TMDB answer gives the media table: each is kept as answered, a value TMDB uses to
 * say it holds none is no value, and a word or a value of the wrong shape is dropped rather than
 * stored.
 */
final class TmdbTitleMapperFactsTest extends TestCase
{
    public function testAMovieKeepsItsMoneyCollectionAndFlags(): void
    {
        $facts = TmdbTitleMapper::title([
            'id' => 11, 'title' => 'Star Wars', 'budget' => 11000000, 'revenue' => 775398007, 'video' => true, 'adult' => false,
            'vote_count' => 0, 'homepage' => 'https://www.starwars.com/', 'belongs_to_collection' => ['id' => 10, 'name' => 'Star Wars Collection'],
            'production_countries' => [['iso_3166_1' => 'us'], ['iso_3166_1' => 'US'], ['iso_3166_1' => 'GB']],
            'external_ids' => ['wikidata_id' => 'Q17738'],
            // A series' fields on a movie answer are not read.
            'networks' => [['name' => 'HBO']], 'type' => 'Scripted', 'number_of_seasons' => 3,
        ], MediaKind::Movie, 'US')->facts;

        self::assertSame([11000000, 775398007, 10, true, false, 0], [$facts->budget, $facts->boxOffice, $facts->collectionId, $facts->video, $facts->adult, $facts->voteCount]);
        self::assertSame(['US', 'GB'], $facts->productionCountries);
        self::assertSame(['https://www.starwars.com/', 'Q17738'], [$facts->homepage, $facts->wikidataId]);
        self::assertSame([[], null, null, null], [$facts->networks, $facts->seriesType, $facts->seasonCount, $facts->softcore]);
    }

    /** @param array<string, mixed> $answer */
    #[DataProvider('emptyMovieValues')]
    public function testAValueTmdbUsesForNoneIsNoValue(array $answer, string $field): void
    {
        $facts = TmdbTitleMapper::title(['id' => 1, 'title' => 'Film'] + $answer, MediaKind::Movie, 'US')->facts;

        self::assertContains($facts->{$field}, [null, ''], $field);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function emptyMovieValues(): iterable
    {
        yield 'a budget of 0' => [['budget' => 0], 'budget'];
        yield 'a revenue of 0' => [['revenue' => 0], 'boxOffice'];
        yield 'a negative budget' => [['budget' => -5], 'budget'];
        yield 'no collection' => [['belongs_to_collection' => null], 'collectionId'];
        yield 'an empty homepage' => [['homepage' => ''], 'homepage'];
        yield 'a homepage with no scheme' => [['homepage' => 'www.example.com'], 'homepage'];
        yield 'a homepage of another scheme' => [['homepage' => 'javascript:alert(1)'], 'homepage'];
        yield 'a homepage with a space' => [['homepage' => 'https://exa mple.com/'], 'homepage'];
        yield 'a Wikidata id of the wrong shape' => [['external_ids' => ['wikidata_id' => '17738']], 'wikidataId'];
        yield 'a video flag that is no flag' => [['video' => 'yes'], 'video'];
        yield 'no vote count' => [['vote_count' => null], 'voteCount'];
    }

    public function testASeriesKeepsItsNetworksKindProductionStateAndNextEpisode(): void
    {
        $facts = TmdbTitleMapper::title([
            'id' => 456, 'name' => 'The Simpsons', 'type' => 'Talk Show', 'in_production' => true, 'number_of_seasons' => 38,
            'last_air_date' => '2026-11-15', 'softcore' => false, 'adult' => false,
            'networks' => [['name' => 'FOX'], ['name' => ' FOX '], ['name' => 'Disney+'], ['name' => '']],
            'next_episode_to_air' => ['air_date' => '2026-11-29', 'season_number' => 38, 'episode_number' => 9],
            // A movie's fields on a series answer are not read.
            'budget' => 100, 'belongs_to_collection' => ['id' => 5],
        ], MediaKind::Series, 'US')->facts;

        self::assertSame(['FOX', 'Disney+'], $facts->networks);
        self::assertSame([SeriesType::TalkShow, true, 38, '2026-11-15'], [$facts->seriesType, $facts->inProduction, $facts->seasonCount, $facts->lastAirDate]);
        self::assertSame(['2026-11-29', 38, 9], [$facts->nextAirDate, $facts->nextSeasonNumber, $facts->nextEpisodeNumber]);
        self::assertSame([false, false, null, null], [$facts->softcore, $facts->adult, $facts->budget, $facts->collectionId]);
    }

    public function testASeriesWithNoNextEpisodeOrAnUnknownKindKeepsNone(): void
    {
        $facts = TmdbTitleMapper::title(['id' => 1, 'name' => 'Show', 'type' => 'Puppetry', 'next_episode_to_air' => null, 'last_air_date' => '2019-5-19'], MediaKind::Series, 'US')->facts;

        self::assertSame([null, null, null, null, null], [$facts->seriesType, $facts->nextAirDate, $facts->nextSeasonNumber, $facts->nextEpisodeNumber, $facts->lastAirDate]);
    }

    /** Every kind TMDB lists reads as its case, whatever its letter case. */
    #[DataProvider('kinds')]
    public function testEachKindTmdbListsIsKept(string $word, SeriesType $kind): void
    {
        self::assertSame($kind, SeriesType::fromTmdb($word));
    }

    /** @return iterable<string, array{string, SeriesType}> */
    public static function kinds(): iterable
    {
        foreach (['Scripted' => SeriesType::Scripted, 'Documentary' => SeriesType::Documentary, 'Reality' => SeriesType::Reality, 'Miniseries' => SeriesType::Miniseries, 'Talk Show' => SeriesType::TalkShow, 'News' => SeriesType::News, 'Video' => SeriesType::Video, ' talk show ' => SeriesType::TalkShow] as $word => $kind) {
            yield $word => [$word, $kind];
        }
    }

    public function testASeasonAndItsEpisodesKeepTheirFinalesCodesAndRatings(): void
    {
        $list = TmdbEpisodeMapper::airedList([[
            'season/1' => ['season_number' => 1, 'name' => 'Season 1', 'vote_average' => 8.4, 'episodes' => [
                ['id' => 1, 'episode_number' => 1, 'episode_type' => 'standard', 'production_code' => ' 101 ', 'vote_average' => 8.2, 'vote_count' => 548],
                ['id' => 2, 'episode_number' => 2, 'episode_type' => 'mid_season', 'production_code' => '', 'vote_average' => 0, 'vote_count' => 0],
                ['id' => 3, 'episode_number' => 3, 'episode_type' => 'finale', 'vote_average' => 9.9, 'vote_count' => 0],
                ['id' => 4, 'episode_number' => 4, 'episode_type' => 'double_finale', 'vote_average' => 12.0, 'vote_count' => 3],
            ]],
            'season/0' => ['season_number' => 0, 'vote_average' => 0, 'episodes' => []],
        ]], new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'));

        self::assertSame([0 => null, 1 => 8.4], array_column(array_map(static fn($season): array => ['n' => $season->number, 'r' => $season->rating], $list->seasons), 'r', 'n'), 'A season rated 0 has no votes behind it.');
        self::assertSame(
            [
                [FinaleType::None, '101', 8.2, 548],
                [FinaleType::MidSeason, '', null, 0],
                [FinaleType::Season, '', null, 0],
                [null, '', null, 3],
            ],
            array_map(static fn($episode): array => [$episode->facts->finale, $episode->facts->productionCode, $episode->facts->rating, $episode->facts->voteCount], $list->episodes),
            'A rating with no votes, or past 10, is none, and a word TMDB has not used is no finale.',
        );
    }

    /**
     * An episode group lists each episode with its aired `episode_type`, so in a DVD order that
     * puts Serenity first, the aired season finale would read as the finale of season 1 episode 1.
     * An episode read from a group keeps no finale kind, and its other facts stay.
     */
    public function testAnEpisodeOfAGroupKeepsNoFinaleKind(): void
    {
        $list = TmdbEpisodeMapper::groupList(['groups' => [
            ['name' => 'Season 1', 'order' => 1, 'episodes' => [
                ['id' => 5, 'season_number' => 1, 'order' => 0, 'name' => 'Serenity', 'episode_type' => 'finale', 'production_code' => '1AGE79', 'vote_average' => 8.1, 'vote_count' => 40],
                ['id' => 6, 'season_number' => 1, 'order' => 1, 'name' => 'The Train Job', 'episode_type' => 'standard'],
                ['id' => 7, 'season_number' => 1, 'order' => 2, 'name' => 'Bushwhacked', 'episode_type' => 'mid_season'],
            ]],
        ]], new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'DVD Order', 'group-1'));

        self::assertSame(
            [[1, null, '1AGE79', 8.1, 40], [2, null, '', null, null], [3, null, '', null, null]],
            array_map(static fn($episode): array => [$episode->episodeNumber, $episode->facts->finale, $episode->facts->productionCode, $episode->facts->rating, $episode->facts->voteCount], $list->episodes),
        );
    }

    /**
     * Many newer series answer `episode_run_time` as an empty list. The answer's last aired episode
     * never gives the runtime, because a finale is often much longer than the other episodes, so
     * without a season's episodes in the answer such a series keeps none.
     *
     * @param array<string, mixed> $answer
     */
    #[DataProvider('seriesRuntimes')]
    public function testTheLastAiredEpisodeNeverGivesASeriesItsRuntime(array $answer, ?float $seconds): void
    {
        self::assertSame($seconds, TmdbTitleMapper::title(['id' => 1, 'name' => 'Show'] + $answer, MediaKind::Series, 'US')->durationSeconds);
    }

    /** @return iterable<string, array{array<string, mixed>, ?float}> */
    public static function seriesRuntimes(): iterable
    {
        yield 'an empty list and a last episode' => [['episode_run_time' => [], 'last_episode_to_air' => ['id' => 9, 'runtime' => 52]], null];
        yield 'no list and a last episode' => [['last_episode_to_air' => ['runtime' => 24]], null];
        yield 'a list and a last episode' => [['episode_run_time' => [45], 'last_episode_to_air' => ['runtime' => 52]], 2700.0];
        yield 'a list of 0 and a last episode' => [['episode_run_time' => [0], 'last_episode_to_air' => ['runtime' => 30]], null];
        yield 'an empty list and no runtime on the last episode' => [['episode_run_time' => [], 'last_episode_to_air' => ['runtime' => null]], null];
        yield 'an empty list and no last episode' => [['episode_run_time' => [], 'last_episode_to_air' => null], null];
    }

    public function testAMovieKeepsOnlyItsOwnRuntime(): void
    {
        self::assertNull(TmdbTitleMapper::title(['id' => 1, 'title' => 'Film', 'last_episode_to_air' => ['runtime' => 52]], MediaKind::Movie, 'US')->durationSeconds);
    }

    public function testAnAbsoluteRunKeepsEachEpisodesFacts(): void
    {
        $list = TmdbEpisodeMapper::airedList([[
            'season/1' => ['season_number' => 1, 'episodes' => [['id' => 7, 'episode_number' => 1, 'episode_type' => 'finale', 'production_code' => 'X1', 'vote_average' => 7.5, 'vote_count' => 4]]],
        ]], new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute'));

        self::assertSame(1, $list->episodes[0]->absoluteNumber);
        self::assertSame([FinaleType::Season, 'X1', 7.5, 4], [$list->episodes[0]->facts->finale, $list->episodes[0]->facts->productionCode, $list->episodes[0]->facts->rating, $list->episodes[0]->facts->voteCount]);
    }
}
