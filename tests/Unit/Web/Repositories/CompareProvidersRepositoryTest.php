<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\TitleSearch;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Models\MetadataProviderMatchState;
use App\Web\Presenters\CompareSide;
use App\Web\Repositories\CompareProvidersRepository;
use App\Web\Repositories\CompareSites;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Each view of Compare Providers on each side over a real schema: which titles, records, and
 * series it lists, which it leaves out, and in what order.
 *
 * TheTVDB is connection 1 and TMDB connection 2. Every title is seeded by itself, so a test
 * names the ids it expects and a title that should be left out proves it is.
 */
final class CompareProvidersRepositoryTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-30 12:00:00';

    private CompareProvidersRepository $repository;

    private CompareSites $sites;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (\App\Core\Database\Schema\RuntimeSchema::metadataProviderMatchStatements() as $statement) {
            $this->exec($statement);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'tvdb-1', 'TheTVDB', 'thetvdb'), (2, 'tmdb-2', 'TMDB', 'themoviedb'), (3, 'sonarr-3', 'Sonarr', 'sonarr')");
        $this->repository = new CompareProvidersRepository($this->main, $this->logger, $this->factory);
        $this->sites = new CompareSites('thetvdb', 1, 'themoviedb', 2);
    }

    /**
     * Every column the kept counts of Only on TVDB or TMDB, Unlinked Records, and Different Seasons read
     * moves a change count, so the memo keeps them across a fetch that writes its times again, and
     * a fetch time itself is never among them.
     */
    public function testEveryColumnTheKeptCountsReadIsCounted(): void
    {
        foreach ([...RuntimeSchema::metadataProviderConversionAbsenceStatements(), ...RuntimeSchema::mediaManagerOwedReadStatements(), ...TableChangeCounts::statements(TableChangeCounts::RUNTIME, 'runtime')] as $statement) {
            $this->exec($statement);
        }
        $repository = $this->repository;
        $sites = $this->sites;
        $texts = [];
        foreach (CompareSide::cases() as $side) {
            foreach ([MetadataProviderMatchState::NotFound, MetadataProviderMatchState::Review] as $state) {
                [, $read] = $this->db->recordingStatements(static fn(): Result => $repository->titlesCount($side, $sites, null, $state));
                $texts = [...$texts, ...$read];
            }
            [, $read] = $this->db->recordingStatements(static fn(): Result => $repository->recordsCounts($side, $sites));
            $texts = [...$texts, ...$read];
        }
        [, $read] = $this->db->recordingStatements(static fn(): Result => $repository->seasonsCounts($sites));
        $texts = [...$texts, ...$read];
        $probe = new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger));
        $reads = $probe->readsOf($texts);
        $counts = $probe->changeCounts();
        self::assertNotNull($reads);
        self::assertNotNull($counts);

        self::assertNotNull(ConnectionChangeProbe::watchedCounts($reads, $counts), 'Every table and column the counts read is counted.');
        self::assertArrayHasKey('fetched', $reads['.metadataprovider_titles'] ?? $reads['main.metadataprovider_titles'] ?? []);
    }

    public function testMissingTitlesListsWhatTheOtherSitesSearchFoundNothingFor(): void
    {
        $this->title(1, 'Elena of Avalor', 'series');
        $this->record(1, 1, '312964');
        $this->matchAttempt(1, 2, MetadataProviderMatchState::NotFound);
        $this->title(2, 'Waits for a Decision', 'series');
        $this->record(2, 1, '2');
        $this->matchAttempt(2, 2, MetadataProviderMatchState::Review);
        $this->title(3, 'Found on TMDB but not fetched', 'series');
        $this->record(3, 1, '3');
        $this->matchAttempt(3, 2, MetadataProviderMatchState::NotFound);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, failed_at, created_at, updated_at) VALUES (3, 2, 'themoviedb', '33', 'search', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->title(4, 'Famous Last Words', 'series');
        $this->record(4, 1, '467036');
        $this->matchAttempt(4, 2, MetadataProviderMatchState::NotFound);
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tmdb_id, slug, created_at, updated_at) VALUES (4, 3, 'sonarr', 314622, 'famous-last-words', '" . self::NOW . "', '" . self::NOW . "')");
        $this->title(5, 'Not Searched Yet', 'series');
        $this->record(5, 1, '5');

        $rows = $this->ok($this->repository->titlesPage(CompareSide::Tvdb, $this->sites, null, 10, 0));

        self::assertSame([1, 4], array_column($rows, 'id'), 'A title with a record on TMDB, one that waits under Title: No Match with candidates, and one never searched are left out.');
        self::assertSame(['312964', '467036'], array_column($rows, 'hasId'));
        self::assertSame(['', 'sonarr'], array_column($rows, 'namedBy'));
        self::assertSame(['', '314622'], array_column($rows, 'namedId'));
        self::assertSame([null, 3], array_column($rows, 'namedConnection'), 'The connection of the media manager that names the ID, which its link opens.');
        self::assertSame(['', 'famous-last-words'], array_column($rows, 'namedSlug'), 'The word the media manager names the title by in its addresses.');
        self::assertSame(2, $this->ok($this->repository->titlesCount(CompareSide::Tvdb, $this->sites)));
        self::assertSame(1, $this->ok($this->repository->titlesCount(CompareSide::Tvdb, $this->sites, null, MetadataProviderMatchState::Review)));
        self::assertSame(0, $this->ok($this->repository->titlesCount(CompareSide::Tmdb, $this->sites)), 'No title is on TMDB and missing from TheTVDB.');
    }

    /**
     * With two Sonarr connections that both name a title's ID, the row names the first of them and
     * carries that connection's own slug, so its link opens the title in the Sonarr that named it,
     * and while that Sonarr is turned off the row names the other one with its slug.
     */
    public function testASecondSonarrNamesTheTitleWithItsOwnSlugWhileTheFirstIsOff(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'sonarr-4', 'Sonarr 4K', 'sonarr')");
        $this->title(4, 'Famous Last Words', 'series');
        $this->record(4, 1, '467036');
        $this->matchAttempt(4, 2, MetadataProviderMatchState::NotFound);
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tmdb_id, slug, created_at, updated_at) VALUES (4, 4, 'sonarr', 314622, 'famous-last-words-4k', '" . self::NOW . "', '" . self::NOW . "'), (4, 3, 'sonarr', 314622, 'famous-last-words', '" . self::NOW . "', '" . self::NOW . "')");

        $rows = $this->ok($this->repository->titlesPage(CompareSide::Tvdb, $this->sites, null, 10, 0));
        self::assertSame([[3, 'famous-last-words']], array_map(static fn(array $row): array => [$row['namedConnection'], $row['namedSlug']], $rows));

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 3');
        $rows = $this->ok($this->repository->titlesPage(CompareSide::Tvdb, $this->sites, null, 10, 0));
        self::assertSame([[4, 'famous-last-words-4k']], array_map(static fn(array $row): array => [$row['namedConnection'], $row['namedSlug']], $rows), 'A Sonarr that is off names nothing.');
    }

    public function testMissingTitlesOnTmdbListsMarkedTitlesTooTheBestKnownFirst(): void
    {
        $this->title(1, 'A Small Movie', 'movie');
        $this->record(1, 2, '100', votes: 5);
        $this->matchAttempt(1, 1, MetadataProviderMatchState::NotFound);
        $this->title(2, 'Battle Angel', 'movie');
        $this->record(2, 2, '17189', votes: 900);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at) VALUES (2, 'thetvdb', '" . self::NOW . "')");
        $this->title(3, 'Confirmed Elsewhere', 'movie');
        $this->record(3, 2, '300', votes: 1000);
        $this->matchAttempt(3, 1, MetadataProviderMatchState::NotFound);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (3, 'thetvdb', '77', '" . self::NOW . "')");

        $rows = $this->ok($this->repository->titlesPage(CompareSide::Tmdb, $this->sites, null, 10, 0));

        self::assertSame([2, 1], array_column($rows, 'id'), 'The movie with more votes comes first, and a confirmed match is left out.');
        self::assertSame([true, false], array_column($rows, 'markedNotOn'));
    }

    public function testUnlinkedRecordsSplitsNamesNoneFromNamesAnother(): void
    {
        $this->both(1, 'Names None', 'series', tvdb: '11', tmdb: '21', tmdbNames: null, tvdbNames: 21);
        $this->both(2, 'Names Another', 'series', tvdb: '12', tmdb: '22', tmdbNames: 999, tvdbNames: null);
        $this->both(3, 'Linked', 'series', tvdb: '13', tmdb: '23', tmdbNames: 13, tvdbNames: 23);
        $this->both(4, 'A Movie', 'movie', tvdb: '14', tmdb: '24', tmdbNames: null, tvdbNames: 888);

        $tvdb = $this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, '', null, 10, 0));
        self::assertSame([2, 1], array_column($tvdb, 'id'), 'On the TheTVDB side only series are listed, because the TMDB record of a movie has no TheTVDB field.');
        self::assertSame(['22', '21'], array_column($tvdb, 'lacksId'));
        self::assertSame(['999', ''], array_column($tvdb, 'lacksNames'));
        self::assertSame(['12', '11'], array_column($tvdb, 'hasId'));
        self::assertSame(['', '21'], array_column($tvdb, 'hasNames'));
        self::assertSame(['other' => 1, 'none' => 1], $this->ok($this->repository->recordsCounts(CompareSide::Tvdb, $this->sites)));
        self::assertSame([2], array_column($this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, 'other', null, 10, 0)), 'id'));
        self::assertSame([1], array_column($this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, 'none', null, 10, 0)), 'id'));

        $tmdb = $this->ok($this->repository->recordsPage(CompareSide::Tmdb, $this->sites, '', null, 10, 0));
        self::assertSame([4, 2], array_column($tmdb, 'id'), 'On the TMDB side movies are listed too.');
        self::assertSame(['other' => 1, 'none' => 1], $this->ok($this->repository->recordsCounts(CompareSide::Tmdb, $this->sites)));
    }

    /**
     * The mockup's order: the records that name another record first, because a record that
     * names the wrong one is a mistake to correct rather than a gap to fill, then in each part
     * the records that the having site's record names in return, and the rest by name. Each name
     * is chosen so that an order by name alone would put the rows the other way round.
     */
    public function testUnlinkedRecordsListsTheRecordsThatNameAnotherFirstThenThoseNamedInReturn(): void
    {
        $this->both(1, 'Alpha Names None', 'series', tvdb: '11', tmdb: '21', tmdbNames: null, tvdbNames: null);
        $this->both(2, 'Bravo Names None, Named in Return', 'series', tvdb: '12', tmdb: '22', tmdbNames: null, tvdbNames: 22);
        $this->both(3, 'Charlie Names Another', 'series', tvdb: '13', tmdb: '23', tmdbNames: 913, tvdbNames: null);
        $this->both(4, 'Echo Names Another, Named in Return', 'series', tvdb: '14', tmdb: '24', tmdbNames: 914, tvdbNames: 24);
        $this->both(5, 'delta Names Another, Named in Return', 'series', tvdb: '15', tmdb: '25', tmdbNames: 915, tvdbNames: 25);

        $all = $this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, '', null, 10, 0));
        self::assertSame([5, 4, 3, 2, 1], array_column($all, 'id'), 'Records that name another come first, then in each part those named in return, then by name without regard to case.');
        self::assertSame([3, 2], array_column($this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, '', null, 2, 2)), 'id'), 'A later page continues the same order.');
        self::assertSame([5, 4, 3], array_column($this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, 'other', null, 10, 0)), 'id'));
        self::assertSame([2, 1], array_column($this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, 'none', null, 10, 0)), 'id'));

        // On TMDB's side the lacking record is TheTVDB's, so the two columns trade places, and the
        // series above that TheTVDB's record links to the right TMDB record (2, 4, and 5) leave.
        $this->both(6, 'Foxtrot Names None', 'movie', tvdb: '16', tmdb: '26', tmdbNames: null, tvdbNames: null);
        $this->both(7, 'Golf Names Another', 'movie', tvdb: '17', tmdb: '27', tmdbNames: null, tvdbNames: 927);
        $this->both(8, 'Hotel Names None, Named in Return', 'movie', tvdb: '18', tmdb: '28', tmdbNames: 18, tvdbNames: null);
        $this->both(9, 'India Names Another, Named in Return', 'movie', tvdb: '19', tmdb: '29', tmdbNames: 19, tvdbNames: 929);

        self::assertSame([9, 7, 8, 1, 3, 6], array_column($this->ok($this->repository->recordsPage(CompareSide::Tmdb, $this->sites, '', null, 10, 0)), 'id'));
    }

    /**
     * Compare Providers ranks Different Seasons itself, so the repository hands it every series of
     * the view at once, in order by name, when it asks for no limit.
     */
    public function testDifferentSeasonsReadsEverySeriesOfTheViewByNameWithoutALimit(): void
    {
        $this->series(1, 'bear', tvdb: [1 => 10, 2 => 10, 3 => 10], tmdb: [1 => 12, 2 => 8, 3 => 11]);
        $this->series(2, 'Aardvark', tvdb: [1 => 10, 2 => 10], tmdb: [1 => 10, 2 => 11]);

        self::assertSame([2, 1], array_column($this->ok($this->repository->seasonsPage(CompareSide::Tmdb, $this->sites, null, PHP_INT_MAX, 0)), 'id'));
    }

    public function testDifferentSeasonsLeavesOutSpecialsEmptySeasonsAndSplitsATmdbOrderMatches(): void
    {
        $this->series(1, 'Split Apart', tvdb: [1 => 10, 2 => 10], tmdb: [1 => 20]);
        $this->series(2, 'An Order Fits', tvdb: [1 => 10, 2 => 10], tmdb: [1 => 20], orders: ['{"0":4,"1":10,"2":10}']);
        $this->series(3, 'Only Specials Differ', tvdb: [0 => 3, 1 => 10], tmdb: [0 => 5, 1 => 10, 2 => 0]);
        $this->series(4, 'Only One Site', tvdb: [1 => 10], tmdb: []);

        self::assertSame(['differ' => 2, 'noOrder' => 1], $this->ok($this->repository->seasonsCounts($this->sites)));
        self::assertSame([1], array_column($this->ok($this->repository->seasonsPage(CompareSide::Tvdb, $this->sites, null, 10, 0)), 'id'));
        self::assertSame([2, 1], array_column($this->ok($this->repository->seasonsPage(CompareSide::Tmdb, $this->sites, null, 10, 0)), 'id'));

        $seasons = $this->ok($this->repository->seasonsOf($this->sites, [2]));
        self::assertSame([1 => 10, 2 => 10], $seasons[2]['tvdb']);
        self::assertSame([1 => 20], $seasons[2]['tmdb']);
        self::assertSame([0 => 4, 1 => 10, 2 => 10], $seasons[2]['orders'][0]['seasons']);
    }

    /**
     * TheTVDB's link of a Different Seasons row opens the series page its slug names, so the slug
     * TheTVDB keeps is read for each series, whatever order Tabularr follows there, and TMDB's slug
     * is never taken for it.
     */
    public function testDifferentSeasonsReadsTheTvdbSlug(): void
    {
        $this->series(1, 'Kept Slug', tvdb: [1 => 10], tmdb: [1 => 20]);
        $this->series(2, 'By Id', tvdb: [1 => 10], tmdb: [1 => 20]);
        $this->series(3, 'Fell Back', tvdb: [1 => 10], tmdb: [1 => 20]);
        $this->series(4, 'No Slug', tvdb: [1 => 10], tmdb: [1 => 20]);
        $this->exec("UPDATE metadataprovider_titles SET slug = 'kept-slug', episode_order = 'dvd', episode_order_request = 'dvd' WHERE media_title_id = 1 AND connection_id = 1");
        $this->exec("UPDATE metadataprovider_titles SET slug = 'by-id', episode_order = 'alternate', episode_order_name = 'Netflix', episode_order_request = 'id:regional', episode_order_fell_back = 0 WHERE media_title_id = 2 AND connection_id = 1");
        $this->exec("UPDATE metadataprovider_titles SET slug = 'fell-back', episode_order = 'aired', episode_order_request = 'id:regional', episode_order_fell_back = 1 WHERE media_title_id = 3 AND connection_id = 1");
        $this->exec("UPDATE metadataprovider_titles SET slug = 'not-tvdbs' WHERE media_title_id = 4 AND connection_id = 2");

        $seasons = $this->ok($this->repository->seasonsOf($this->sites, [1, 2, 3, 4]));

        self::assertSame('kept-slug', $seasons[1]['tvdbSlug']);
        self::assertSame('by-id', $seasons[2]['tvdbSlug']);
        self::assertSame('fell-back', $seasons[3]['tvdbSlug']);
        self::assertSame('', $seasons[4]['tvdbSlug'], 'TMDB\'s slug is not TheTVDB\'s.');
    }

    public function testASearchOfDigitsFindsATitleByEitherSitesId(): void
    {
        $this->both(1, 'Names None', 'series', tvdb: '11', tmdb: '21', tmdbNames: null, tvdbNames: null);
        $this->both(2, 'Another One', 'series', tvdb: '12', tmdb: '22', tmdbNames: null, tvdbNames: null);

        self::assertSame([1], array_column($this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, '', TitleSearch::of('21'), 10, 0)), 'id'));
        self::assertSame([2], array_column($this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, '', TitleSearch::of('12'), 10, 0)), 'id'));
        self::assertSame([2], array_column($this->ok($this->repository->recordsPage(CompareSide::Tvdb, $this->sites, '', TitleSearch::of('another'), 10, 0)), 'id'));
        self::assertSame(['other' => 0, 'none' => 1], $this->ok($this->repository->recordsCounts(CompareSide::Tvdb, $this->sites, TitleSearch::of('names'))));
    }

    private function title(int $id, string $name, string $kind): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$name}', '/media/{$name}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function record(int $titleId, int $connection, string $providerId, ?int $names = null, ?int $votes = null): void
    {
        $service = $connection === 1 ? 'thetvdb' : 'themoviedb';
        $column = $connection === 1 ? 'tmdb_id' : 'tvdb_id';
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, {$column}, vote_count, fetched_at, created_at, updated_at)
                     VALUES ({$titleId}, {$connection}, '{$service}', '{$providerId}', 'source_id', " . ($names ?? 'NULL') . ', ' . ($votes ?? 'NULL') . ", '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function matchAttempt(int $titleId, int $connection, MetadataProviderMatchState $state): void
    {
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, attempted_at)
                     VALUES ({$connection}, {$titleId}, 'h', '{$state->value}', '', '" . self::NOW . "')");
    }

    private function both(int $id, string $name, string $kind, string $tvdb, string $tmdb, ?int $tmdbNames, ?int $tvdbNames): void
    {
        $this->title($id, $name, $kind);
        $this->record($id, 1, $tvdb, $tvdbNames);
        $this->record($id, 2, $tmdb, $tmdbNames);
    }

    /**
     * @param array<int, int> $tvdb
     * @param array<int, int> $tmdb
     * @param list<string> $orders
     */
    private function series(int $id, string $name, array $tvdb, array $tmdb, array $orders = []): void
    {
        $this->both($id, $name, 'series', (string) (100 + $id), (string) (200 + $id), 100 + $id, 200 + $id);
        foreach ([1 => $tvdb, 2 => $tmdb] as $connection => $seasons) {
            foreach ($seasons as $season => $count) {
                $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, episode_count, fetched_at, created_at, updated_at)
                             VALUES ({$id}, {$connection}, '" . ($connection === 1 ? 'thetvdb' : 'themoviedb') . "', {$season}, {$count}, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            }
        }
        foreach ($orders as $index => $json) {
            $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, fetched_at, created_at, updated_at, members_json)
                         VALUES ({$id}, 2, 'themoviedb', 'alternate', 'group-{$index}', 'Seasons', '{$json}', 10, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "', '[]')");
        }
    }

    /**
     * @template T
     * @param \App\Core\Models\Result<T> $result
     * @return T
     */
    private function ok(\App\Core\Models\Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
