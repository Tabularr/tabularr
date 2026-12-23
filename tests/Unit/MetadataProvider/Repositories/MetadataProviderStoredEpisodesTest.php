<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Connections\Tmdb\TmdbEpisodeMapper;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Connections\Tvdb\TvdbEpisodeMapper;
use App\Core\Utils\Cast;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisodeWrite;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitleWrite;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The seasons and episodes the database holds after a recorded TMDB or TheTVDB answer goes through
 * its mapper and the episode repository, compared fact by fact with a second, plain reading of the
 * same recorded answer.
 *
 * The plain reading takes each fact from the field the provider's documentation names, so a fact
 * that the mapper or the insert moves to another column, or stores as 0 where the provider
 * answered nothing, shows as a difference.
 */
final class MetadataProviderStoredEpisodesTest extends LibraryMutationDatabaseTest
{
    private const string FACTS = 'season_number, episode_number, provider_id, name, air_date, finale_kind, production_code, rating_tmdb, vote_count,
        airs_before_season, airs_before_episode, airs_after_season, is_movie';

    private MetadataProviderEpisodeRepository $episodes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Series', 'series', '2026-01-01', '2026-01-01')");
        foreach ([3 => 'themoviedb', 4 => 'thetvdb'] as $connection => $service) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
                VALUES (1, {$connection}, '{$service}', '1', 'source_id', '2026-01-01', '2026-01-01', '2026-01-01')");
        }
        $this->episodes = new MetadataProviderEpisodeRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));
    }

    public function testATmdbSeasonsStoredFactsAreTheRecordedOnes(): void
    {
        foreach (['episodes-aired', 'episodes-finales'] as $case) {
            $answer = self::answer('themoviedb', $case);
            $this->store(3, 'themoviedb', TmdbEpisodeMapper::airedList([$answer], self::aired()));

            $expected = [];
            $seasons = [];
            foreach ($answer as $key => $season) {
                if (!str_starts_with($key, 'season/') || !is_array($season)) {
                    continue;
                }
                $average = Cast::toFloat($season['vote_average'] ?? null);
                $seasons[] = ['season_number' => $season['season_number'] ?? null, 'rating_tmdb' => $average > 0 ? $average : null];
                foreach (self::objects($season['episodes'] ?? null) as $episode) {
                    $votes = $episode['vote_count'] ?? null;
                    $code = Cast::toString($episode['production_code'] ?? null);
                    $expected[] = [
                        'season_number'       => $episode['season_number'] ?? null,
                        'episode_number'      => $episode['episode_number'] ?? null,
                        'provider_id'         => Cast::toString($episode['id'] ?? null),
                        'name'                => $episode['name'] ?? null,
                        'air_date'            => $episode['air_date'] ?? null,
                        'finale_kind'         => ['standard' => 0, 'mid_season' => 1, 'finale' => 2][Cast::toString($episode['episode_type'] ?? null)] ?? null,
                        'production_code'     => $code === '' ? null : $code,
                        'rating_tmdb'         => $votes > 0 ? Cast::toFloat($episode['vote_average'] ?? null) : null,
                        'vote_count'          => $votes,
                        'airs_before_season'  => null,
                        'airs_before_episode' => null,
                        'airs_after_season'   => null,
                        'is_movie'            => null,
                    ];
                }
            }

            self::assertNotSame([], $expected, $case);
            self::assertSame($expected, $this->rows('SELECT ' . self::FACTS . ' FROM metadataprovider_entries WHERE connection_id = 3 ORDER BY season_number, episode_number'), $case);
            self::assertSame($seasons, $this->rows('SELECT season_number, rating_tmdb FROM metadataprovider_volumes WHERE connection_id = 3 ORDER BY season_number'), $case);
        }
    }

    public function testATheTvdbOrdersStoredFactsAreTheRecordedOnes(): void
    {
        foreach (['episodes-official', 'episodes-specials-2', 'episodes-alternate'] as $case) {
            $answer = self::answer('thetvdb', $case);
            $this->store(4, 'thetvdb', TvdbEpisodeMapper::list([$answer], self::aired()));

            $expected = [];
            foreach (self::objects(Cast::toStringKeyedArray($answer['data'] ?? null)['episodes'] ?? null) as $episode) {
                $expected[] = [
                    'season_number'       => $episode['seasonNumber'] ?? null,
                    'episode_number'      => $episode['number'] ?? null,
                    'provider_id'         => Cast::toString($episode['id'] ?? null),
                    'name'                => $episode['name'] ?? null,
                    'air_date'            => $episode['aired'] ?? null,
                    'finale_kind'         => ['' => 0, 'midseason' => 1, 'season' => 2, 'series' => 3][Cast::toString($episode['finaleType'] ?? null)] ?? null,
                    'production_code'     => null,
                    'rating_tmdb'         => null,
                    'vote_count'          => null,
                    'airs_before_season'  => $episode['airsBeforeSeason'] ?? null,
                    'airs_before_episode' => $episode['airsBeforeEpisode'] ?? null,
                    'airs_after_season'   => $episode['airsAfterSeason'] ?? null,
                    'is_movie'            => $episode['isMovie'] ?? null,
                ];
            }
            usort($expected, static fn(array $a, array $b): int => [$a['season_number'], $a['episode_number']] <=> [$b['season_number'], $b['episode_number']]);

            self::assertNotSame([], $expected, $case);
            self::assertSame($expected, $this->rows('SELECT ' . self::FACTS . ' FROM metadataprovider_entries WHERE connection_id = 4 ORDER BY season_number, episode_number'), $case);
        }
    }

    /**
     * A new list of episodes makes what the episode map worked out for the provider row stale, so its
     * row goes and the map counts the files again, as the provider row's own columns were cleared
     * before they had a table of their own. Another provider's row keeps its own.
     */
    public function testANewListOfEpisodesForgetsWhatTheMapWorkedOutForItsRow(): void
    {
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1, 'episodes_at_number' => 4, 'episode_map_key' => 'k'], 'media_title_id = 1'));

        $this->store(3, 'themoviedb', TmdbEpisodeMapper::airedList([self::answer('themoviedb', 'episodes-aired')], self::aired()));

        self::assertSame(['4:k'], array_column($this->rows('SELECT m.episodes_at_number || \':\' || m.episode_map_key AS kept FROM ' . EpisodeMapTitles::TABLE . ' m JOIN metadataprovider_titles p ON p.id = m.provider_title_id'), 'kept'), 'Only TheTVDB\'s row keeps its map row.');
    }

    /**
     * The stored runtime of a series follows its episodes, so every page, filter, and sort that reads
     * it shows their usual length, and an answer of the title alone never puts one episode's length back.
     */
    public function testTheStoredRuntimeIsTheUsualLengthOfTheStoredEpisodes(): void
    {
        $season = static fn(int $number, int ...$minutes): array => ['season_number' => $number, 'name' => 'Season', 'episodes' => array_map(
            static fn(int $index, int $runtime): array => ['id' => $number * 100 + $index, 'episode_number' => $index + 1, 'runtime' => $runtime],
            range(0, count($minutes) - 1),
            array_values($minutes),
        )];
        $duration = fn(): float => Cast::toFloat($this->main->getDb()->querySingle('SELECT duration FROM metadataprovider_titles WHERE connection_id = 3'));
        $this->exec('UPDATE metadataprovider_titles SET duration = 3060.0 WHERE connection_id = 3');

        $this->store(3, 'themoviedb', TmdbEpisodeMapper::airedList([['season/0' => $season(0, 5, 5, 5, 5, 5), 'season/1' => $season(1, 22, 22, 23), 'season/2' => $season(2, 22, 51)]], self::aired()));
        self::assertSame(1320.0, $duration());

        $titles = new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));
        $save = static fn(string $id): mixed => $titles->saveMany([new MetadataProviderTitleWrite(
            1,
            3,
            'themoviedb',
            new MetadataProviderAnchor($id, MetadataProviderMatchKind::SourceId, 'servarr', ExternalIdScheme::Tmdb),
            null,
            TmdbTitleMapper::title(['id' => (int) $id, 'name' => 'Series', 'episode_run_time' => [60]], MediaKind::Series, 'US'),
            new MetadataProviderLocale('en-US', 'US'),
            true,
        )])->getValue();
        self::assertSame([1], $save('1'), 'The answer is stored for the first time.');
        self::assertSame(1320.0, $duration());
        self::assertSame([], $save('1'), 'The same answer again changes nothing, though its own runtime is another.');

        $save('2');
        self::assertSame(3600.0, $duration(), 'The episodes of the record before say nothing of another record.');
    }

    private function store(int $connection, string $service, MetadataProviderEpisodeList $list): void
    {
        self::assertSucceeded($this->episodes->saveMany([new MetadataProviderEpisodeWrite(
            1,
            $connection,
            $service,
            new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default),
            [],
            $list,
            'en-US',
            true,
        )]));
    }

    /**
     * The objects of a list in the answer, each as its fields, and nothing for anything else.
     *
     * @return list<array<string, mixed>>
     */
    private static function objects(mixed $list): array
    {
        return array_map(Cast::toStringKeyedArray(...), array_values(array_filter(is_array($list) ? $list : [], is_array(...))));
    }

    private static function aired(): MetadataProviderEpisodeOrder
    {
        return new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, EpisodeOrder::Aired->label());
    }

    /** @return array<string, mixed> */
    private static function answer(string $product, string $case): array
    {
        $recorded = ContractFixtureLibrary::load($product, $case);
        self::assertInstanceOf(ContractFixture::class, $recorded, is_string($recorded) ? $recorded : '');

        return Cast::toStringKeyedArray($recorded->bodyArray());
    }
}
