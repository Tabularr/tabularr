<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\TitleSearch;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\Kernel\Definitions\MediaServerDefinitions;
use App\Library\Libraries\LibraryRepository;
use App\MediaManager\MediaManagerDeepLinks;
use App\MediaServer\MediaServerDeepLinks;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderMatchState;
use App\Tasks\Results\TaskResultRepository;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Repositories\CompareProvidersRepository;
use App\Web\Repositories\CompareSites;
use App\Web\Repositories\EpisodeOrderReviewRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\CompareProviders;
use App\Web\Services\EpisodeMatchingPlaces;
use App\Web\Services\MediaRowColumnResolver;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\PlexNotSentColumnResolver;
use App\Web\Services\ProviderMatchReview;
use App\Web\Services\StyleWhenMatcher;
use App\Web\Services\TitleEpisodeOrderColumnResolver;
use DI\Container;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\StubConnectionRegistry;

/**
 * Compare Providers' page model over a stubbed repository: what a page counts beside its view's
 * name while a search or a part of the view narrows its rows.
 */
final class CompareProvidersTest extends LibraryMutationDatabaseTest
{
    use \Tests\Support\Database\SharedCountsOnTheDatabase;
    use \Tests\Support\Artwork\ProvidersOnlyArtwork;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /** The artwork authority the comparison asks, which the test of the posters replaces. */
    private ?\App\Web\Services\TitleArtworkUrls $artwork = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'thetvdb', 'TheTVDB', 'thetvdb'), (10, 'themoviedb', 'TMDB', 'themoviedb')");
    }

    /**
     * A page counts its whole view on the side shown beside the view's name, and what its search
     * finds as its total, so the count beside the name is the one the Matches list shows whatever
     * narrows the rows.
     */
    public function testAPageCountsItsWholeViewWhateverNarrowsItsRows(): void
    {
        $repository = self::createStub(CompareProvidersRepository::class);
        $repository->method('titlesCount')->willReturnCallback(static fn(CompareSide $side, CompareSites $sites, ?TitleSearch $search = null, MetadataProviderMatchState $state = MetadataProviderMatchState::NotFound): Result => Result::successWithInt(match (true) {
            $state === MetadataProviderMatchState::Review => 11,
            $search !== null => 7,
            default => 2696,
        }));
        $repository->method('titlesPage')->willReturn(Result::successWithArray([]));
        $repository->method('recordsCounts')->willReturnCallback(static fn(CompareSide $side, CompareSites $sites, ?TitleSearch $search = null): Result => Result::successWithArray($search !== null ? ['other' => 2, 'none' => 3] : ['other' => 348, 'none' => 1057]));
        $repository->method('recordsPage')->willReturn(Result::successWithArray([]));
        $repository->method('seasonsCounts')->willReturnCallback(static fn(CompareSites $sites, ?TitleSearch $search = null): Result => Result::successWithArray($search !== null ? ['differ' => 201, 'noOrder' => 180] : ['differ' => 1034, 'noOrder' => 911]));
        $repository->method('seasonsPage')->willReturn(Result::successWithArray([]));
        $compare = $this->compare($repository);
        $page = static fn(string $view, string $search = '', string $group = '', CompareSide $side = CompareSide::Tmdb): array => $compare->page(new ReviewMatchesQuery($view, group: $group, search: $search, side: $side))->getValue();

        self::assertSame([7, 2696], [$page(ReviewMatchesQuery::COMPARE_TITLES, 'heat')['total'], $page(ReviewMatchesQuery::COMPARE_TITLES, 'heat')['whole']]);
        self::assertSame([2696, 2696], [$page(ReviewMatchesQuery::COMPARE_TITLES)['total'], $page(ReviewMatchesQuery::COMPARE_TITLES)['whole']]);
        self::assertSame([5, 1405], [$page(ReviewMatchesQuery::COMPARE_RECORDS, 'heat')['total'], $page(ReviewMatchesQuery::COMPARE_RECORDS, 'heat')['whole']]);
        self::assertSame([348, 1405], [$page(ReviewMatchesQuery::COMPARE_RECORDS, '', 'other')['total'], $page(ReviewMatchesQuery::COMPARE_RECORDS, '', 'other')['whole']]);
        self::assertSame([201, 1034], [$page(ReviewMatchesQuery::COMPARE_SEASONS, 'the')['total'], $page(ReviewMatchesQuery::COMPARE_SEASONS, 'the')['whole']]);
        self::assertSame([180, 911], [$page(ReviewMatchesQuery::COMPARE_SEASONS, 'the', '', CompareSide::Tvdb)['total'], $page(ReviewMatchesQuery::COMPARE_SEASONS, 'the', '', CompareSide::Tvdb)['whole']]);
    }

    /**
     * The Matches list draws the counts of Unlinked Records and Different Seasons on every page of
     * Metadata Matches, and each reads every title both sites hold, so both are kept until the
     * database changes. A count under a search is never kept, because its key would be a person's
     * input.
     */
    public function testTheCountsOfUnlinkedRecordsAndDifferentSeasonsAreKeptUntilTheDatabaseChanges(): void
    {
        $reads = ['records' => 0, 'seasons' => 0, 'searched' => 0];
        $repository = self::createStub(CompareProvidersRepository::class);
        $repository->method('titlesCount')->willReturn(Result::successWithInt(15));
        $repository->method('recordsCounts')->willReturnCallback(function (CompareSide $side, CompareSites $sites, ?TitleSearch $search = null) use (&$reads): Result {
            $this->standInRead();
            $reads[$search === null ? 'records' : 'searched']++;

            return Result::successWithArray(['other' => $side === CompareSide::Tmdb ? 348 : 40, 'none' => $reads['records']]);
        });
        $repository->method('recordsPage')->willReturn(Result::successWithArray([]));
        $repository->method('seasonsCounts')->willReturnCallback(function (CompareSites $sites, ?TitleSearch $search = null) use (&$reads): Result {
            $this->standInRead();
            $reads[$search === null ? 'seasons' : 'searched']++;

            return Result::successWithArray(['differ' => 1034, 'noOrder' => 911]);
        });
        $compare = $this->compare($repository);

        $first = $compare->figures()->getValue();
        $second = $compare->figures()->getValue();
        self::assertTrue($compare->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_RECORDS, side: CompareSide::Tmdb))->isSuccess());
        self::assertSame(['records' => 2, 'seasons' => 1, 'searched' => 0], $reads, 'Each side of Unlinked Records and Different Seasons is counted once.');
        self::assertEquals($first, $second);

        self::assertTrue($compare->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_RECORDS, search: 'heat', side: CompareSide::Tmdb))->isSuccess());
        self::assertTrue($compare->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_RECORDS, search: 'heat', side: CompareSide::Tmdb))->isSuccess());
        self::assertSame(['records' => 2, 'seasons' => 1, 'searched' => 2], $reads, 'A count under a search is read each time.');

        $this->exec("UPDATE connections SET name = 'The Movie Database' WHERE id = 10");
        self::assertTrue($compare->figures()->isSuccess());
        self::assertSame(['records' => 4, 'seasons' => 2, 'searched' => 2], $reads, 'A write to the database has every count read again.');
    }

    /**
     * The count of Only on TVDB or Only on TMDB on each side and the count of the titles waiting
     * under Title: No Match instead are kept as Unlinked Records' are, because the Matches list
     * draws them on every page of Metadata Matches. A count under a search is read each time.
     */
    public function testTheCountsOfMissingTitlesAreKeptUntilTheDatabaseChanges(): void
    {
        $reads = ['missing' => 0, 'waiting' => 0, 'searched' => 0];
        $repository = self::createStub(CompareProvidersRepository::class);
        $repository->method('titlesCount')->willReturnCallback(function (CompareSide $side, CompareSites $sites, ?TitleSearch $search = null, MetadataProviderMatchState $state = MetadataProviderMatchState::NotFound) use (&$reads): Result {
            $this->standInRead();
            $reads[$search !== null ? 'searched' : ($state === MetadataProviderMatchState::NotFound ? 'missing' : 'waiting')]++;

            return Result::successWithInt($side === CompareSide::Tmdb ? 15 : 4);
        });
        $repository->method('recordsCounts')->willReturn(Result::successWithArray(['other' => 0, 'none' => 0]));
        $repository->method('seasonsCounts')->willReturn(Result::successWithArray(['differ' => 0, 'noOrder' => 0]));
        $repository->method('titlesPage')->willReturn(Result::successWithArray([]));
        $compare = $this->compare($repository);

        $first = $compare->figures()->getValue();
        $second = $compare->figures()->getValue();
        self::assertTrue($compare->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_TITLES, side: CompareSide::Tmdb))->isSuccess());
        self::assertTrue($compare->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_TITLES, side: CompareSide::Tmdb))->isSuccess());
        self::assertSame(['missing' => 2, 'waiting' => 1, 'searched' => 0], $reads, 'Each side of Only on TVDB or TMDB and the titles waiting instead are counted once.');
        self::assertEquals($first, $second);

        self::assertTrue($compare->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_TITLES, search: 'heat', side: CompareSide::Tmdb))->isSuccess());
        self::assertTrue($compare->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_TITLES, search: 'heat', side: CompareSide::Tmdb))->isSuccess());
        self::assertSame(['missing' => 2, 'waiting' => 1, 'searched' => 2], $reads, 'A count under a search is read each time.');

        $this->exec("UPDATE connections SET name = 'The Movie Database' WHERE id = 10");
        self::assertTrue($compare->figures()->isSuccess());
        self::assertSame(['missing' => 4, 'waiting' => 1, 'searched' => 2], $reads, 'A write to the database has every count read again.');
    }

    /**
     * A Different Seasons row links TheTVDB's series page by its slug, opened on its seasons, and
     * a series whose slug Tabularr does not keep yet links TheTVDB's series page by its id.
     */
    public function testADifferentSeasonsRowLinksTheTvdbSeriesPageOnItsSeasons(): void
    {
        $repository = self::createStub(CompareProvidersRepository::class);
        $repository->method('seasonsCounts')->willReturn(Result::successWithArray(['differ' => 2, 'noOrder' => 0]));
        $repository->method('seasonsPage')->willReturn(Result::successWithArray([
            ['id' => 1, 'title' => 'Absolute One', 'year' => 2001, 'path' => '/a', 'tvdbId' => '81797', 'tmdbId' => '37854'],
            ['id' => 2, 'title' => 'No Slug Yet', 'year' => 2002, 'path' => '/b', 'tvdbId' => '81189', 'tmdbId' => '1396'],
        ]));
        $of = static fn(string $slug, string $order): array => ['tvdb' => [1 => 10], 'tmdb' => [1 => 20], 'tvdbOrder' => $order, 'tmdbOrder' => 'aired', 'tvdbSlug' => $slug, 'orders' => []];
        $repository->method('seasonsOf')->willReturn(Result::successWithArray([1 => $of('one-piece', 'absolute'), 2 => $of('', 'dvd')]));

        $orders = self::createStub(EpisodeOrderReviewRepository::class);
        $orders->method('seasons')->willReturn(Result::successWithArray([]));
        $rows = $this->compare($repository, $orders)->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_SEASONS, side: CompareSide::Tmdb))->getValue()['seasons'];

        self::assertSame(['https://thetvdb.com/series/one-piece#seasons', 'https://thetvdb.com/dereferrer/series/81189#seasons-official'], array_map(static fn($row): string => $row->seasonsUrl, $rows));
    }

    /** On an install whose only artwork source is TMDB, every poster Different Seasons shows answers an image. */
    public function testEveryPosterOfDifferentSeasonsAnswersAnImageOnAProvidersOnlyInstall(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Absolute One', '/a', 'series', 'now', 'now'), (2, 'No Slug Yet', '/b', 'series', 'now', 'now')");
        self::holdProviderImages($this->db, [1, 2]);
        $this->artwork = $this->providersOnlyArtwork($this->main, $this->createTemporaryDirectory('compare-posters'));
        $repository = self::createStub(CompareProvidersRepository::class);
        $repository->method('seasonsCounts')->willReturn(Result::successWithArray(['differ' => 2, 'noOrder' => 0]));
        $repository->method('seasonsPage')->willReturn(Result::successWithArray([
            ['id' => 1, 'title' => 'Absolute One', 'year' => 2001, 'path' => '/a', 'tvdbId' => '81797', 'tmdbId' => '37854'],
            ['id' => 2, 'title' => 'No Slug Yet', 'year' => 2002, 'path' => '/b', 'tvdbId' => '81189', 'tmdbId' => '1396'],
        ]));
        $of = static fn(): array => ['tvdb' => [1 => 10], 'tmdb' => [1 => 20], 'tvdbOrder' => 'aired', 'tmdbOrder' => 'aired', 'tvdbSlug' => '', 'orders' => []];
        $repository->method('seasonsOf')->willReturn(Result::successWithArray([1 => $of(), 2 => $of()]));
        $orders = self::createStub(EpisodeOrderReviewRepository::class);
        $orders->method('seasons')->willReturn(Result::successWithArray([]));

        $rows = $this->compare($repository, $orders)->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_SEASONS, side: CompareSide::Tmdb))->getValue()['seasons'];

        $this->assertEveryAddressAnswersAnImage(array_map(static fn($row): string => $row->poster, $rows));
    }

    /**
     * Each series of the page on screen carries the place of its card on Episode Matching, which
     * its Open in Episode Matching opens, and a failed read of the places leaves the tables.
     */
    public function testADifferentSeasonsRowCarriesThePlaceOfItsCardOnEpisodeMatching(): void
    {
        $repository = self::createStub(CompareProvidersRepository::class);
        $repository->method('seasonsCounts')->willReturn(Result::successWithArray(['differ' => 2, 'noOrder' => 0]));
        $repository->method('seasonsPage')->willReturn(Result::successWithArray([
            ['id' => 1, 'title' => 'Absolute One', 'year' => 2001, 'path' => '/a', 'tvdbId' => '81797', 'tmdbId' => '37854'],
            ['id' => 2, 'title' => 'No Slug Yet', 'year' => 2002, 'path' => '/b', 'tvdbId' => '81189', 'tmdbId' => '1396'],
        ]));
        $of = static fn(): array => ['tvdb' => [1 => 10], 'tmdb' => [1 => 20], 'tvdbOrder' => 'aired', 'tmdbOrder' => 'aired', 'tvdbSlug' => '', 'orders' => []];
        $repository->method('seasonsOf')->willReturn(Result::successWithArray([1 => $of(), 2 => $of()]));
        $orders = self::createStub(EpisodeOrderReviewRepository::class);
        $orders->method('seasons')->willReturn(Result::successWithArray([]));
        $places = $this->createMock(EpisodeMatchingPlaces::class);
        $places->expects(self::once())->method('of')->with([1, 2])->willReturn(Result::successWithArray([
            1 => EpisodeMatchingPlace::of('switch', 'Absolute One', 2001, '37854', '81797'),
            2 => EpisodeMatchingPlace::of('uncounted', 'No Slug Yet', 2002, '1396', '81189'),
        ]));
        $query = new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_SEASONS, side: CompareSide::Tmdb);

        $rows = $this->compare($repository, $orders, $places)->page($query)->getValue()['seasons'];
        self::assertSame(['/metadata-matches/episodes?view=orders&group=switch&q=tmdb-37854', ''], array_map(static fn($row): string => $row->place->url ?? 'none', $rows));
        self::assertSame(EpisodeMatchingPlace::NOT_LISTED, $rows[1]->place?->why);

        $failed = self::createStub(EpisodeMatchingPlaces::class);
        $failed->method('of')->willReturn(Result::databaseFailure('locked'));
        $rows = $this->compare($repository, $orders, $failed)->page($query)->getValue()['seasons'];
        self::assertSame([null, null], array_map(static fn($row): ?EpisodeMatchingPlace => $row->place, $rows), 'The tables stay without the button.');
    }

    /**
     * An Only on TVDB or Only on TMDB row whose ID a media manager names opens the title in that media manager,
     * so a person told to remove the title there and add it again under the new ID reaches it in
     * one click. A row no manager names, and one whose manager is turned off or has no web
     * address, has no such link.
     */
    public function testAMissingTitleAMediaManagerNamesOpensInThatManager(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, web_url, enabled) VALUES (3, 'sonarr', 'Sonarr', 'sonarr', 'http://sonarr.example:8989/', 1), (4, 'radarr', 'Radarr', 'radarr', '', 1), (5, 'sonarr-old', 'Old Sonarr', 'sonarr', 'http://old.example', 0)");
        $repository = self::createStub(CompareProvidersRepository::class);
        $repository->method('titlesCount')->willReturn(Result::successWithInt(4));
        $repository->method('titlesPage')->willReturn(Result::successWithArray([
            self::missing(1, 'sonarr', '314622', 3, 'harbor-lights'),
            self::missing(2, '', '', null, ''),
            self::missing(3, 'radarr', '603', 4, 'the-matrix-603'),
            self::missing(4, 'sonarr', '1', 5, 'cold-water'),
        ]));
        $titles = $this->compare($repository)->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_TITLES, side: CompareSide::Tvdb))->getValue()['titles'];

        self::assertSame(['http://sonarr.example:8989/series/harbor-lights', '', '', ''], array_map(static fn($row): string => $row->managerUrl, $titles));
        self::assertSame(['Sonarr', '', '', ''], array_map(static fn($row): string => $row->managerName, $titles));
    }

    /**
     * With two Sonarr connections turned on, a row names the connection its Open in Sonarr opens,
     * because the person cannot tell otherwise which Sonarr the button leads to. With one Sonarr
     * on, or one on and another off, the row names none, because Sonarr alone says it.
     */
    public function testAMissingTitleNamesItsConnectionWhenTwoOfItsKindAreOn(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, web_url, enabled) VALUES (3, 'sonarr', 'Sonarr', 'sonarr', 'http://sonarr.example:8989/', 1), (4, 'sonarr-4k', 'Sonarr 4K', 'sonarr', 'http://sonarr4k.example:8989/', 1), (5, 'radarr', 'Radarr', 'radarr', 'http://radarr.example:7878/', 1), (6, 'radarr-old', 'Old Radarr', 'radarr', 'http://old.example', 0)");
        $repository = self::createStub(CompareProvidersRepository::class);
        $repository->method('titlesCount')->willReturn(Result::successWithInt(3));
        $repository->method('titlesPage')->willReturn(Result::successWithArray([
            self::missing(1, 'sonarr', '314622', 4, 'harbor-lights'),
            self::missing(2, 'sonarr', '314623', 3, 'cold-water'),
            self::missing(3, 'radarr', '603', 5, 'the-matrix-603'),
        ]));
        $titles = $this->compare($repository)->page(new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_TITLES, side: CompareSide::Tvdb))->getValue()['titles'];

        self::assertSame(['http://sonarr4k.example:8989/series/harbor-lights', 'http://sonarr.example:8989/series/cold-water', 'http://radarr.example:7878/movie/the-matrix-603'], array_map(static fn($row): string => $row->managerUrl, $titles));
        self::assertSame(['Sonarr 4K', 'Sonarr', ''], array_map(static fn($row): string => $row->managerConnection, $titles));
    }

    /** @return array<string, mixed> One row of Only on TVDB or Only on TMDB as the repository reads it. */
    private static function missing(int $id, string $namedBy, string $namedId, ?int $connection, string $slug): array
    {
        return ['id' => $id, 'kind' => MediaKind::Series, 'title' => 'Title ' . $id, 'year' => 2020, 'path' => '/tv/' . $id, 'hasId' => (string) (100 + $id), 'markedNotOn' => false,
            'namedBy' => $namedBy, 'namedId' => $namedId, 'namedConnection' => $connection, 'namedSlug' => $slug, 'votes' => null];
    }

    private function compare(CompareProvidersRepository $repository, ?EpisodeOrderReviewRepository $orders = null, ?EpisodeMatchingPlaces $places = null): CompareProviders
    {
        $tmdb = new FakeMetadataProviderTitles();
        $tvdb = new FakeMetadataProviderTitles();
        $tvdb->scheme = ExternalIdScheme::Tvdb;
        $connections = new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class));
        $titleMatching = self::createStub(ProviderMatchReview::class);
        $titleMatching->method('compareRows')->willReturn(Result::successWithArray([]));
        $titleMatching->method('goneIds')->willReturn([]);

        return new CompareProviders(
            $repository,
            $orders ?? self::createStub(EpisodeOrderReviewRepository::class),
            new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb, 'thetvdb' => $tvdb]),
            new ProviderAvailability(StubConnectionRegistry::of([StubConnectionRegistry::connection('themoviedb'), StubConnectionRegistry::connection('thetvdb')])),
            $connections,
            $this->artwork ?? \Tests\Support\Web\TitleArtworkUrlsFactory::over($this->main, self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            new ResultHandler($this->logger),
            $this->sharedCounts($this->main, $this->logger),
            $titleMatching,
            $this->links(),
            $places ?? $this->noPlaces(),
        );
    }

    /** Places that read none, as a page whose places could not be read has. */
    private function noPlaces(): EpisodeMatchingPlaces
    {
        $places = self::createStub(EpisodeMatchingPlaces::class);
        $places->method('of')->willReturn(Result::successWithArray([]));

        return $places;
    }

    /** The links of the media table, with the real deep links of every media manager and this test's database. */
    private function links(): MediaRowEnricher
    {
        $container = new Container(array_merge(MediaManagerDefinitions::definitions(), MediaServerDefinitions::definitions()));
        $managers = $container->get(MediaManagerDeepLinks::class);
        $servers = $container->get(MediaServerDeepLinks::class);
        self::assertInstanceOf(MediaManagerDeepLinks::class, $managers);
        self::assertInstanceOf(MediaServerDeepLinks::class, $servers);
        $resultHandler = new ResultHandler($this->logger);

        return new MediaRowEnricher(
            $this->logger,
            $resultHandler,
            new MediaRowColumnResolver(new SystemMonotonicClock(), $this->logger, $resultHandler, self::createStub(MediaRowEnrichmentRepository::class), self::createStub(MediaManagerLookupRepository::class), new FilterConditionBuilder()),
            self::createStub(LibraryRepository::class),
            self::createStub(TaskResultRepository::class),
            $this->main,
            $this->factory,
            self::createStub(LibraryRegistry::class),
            self::createStub(Config::class),
            $managers,
            $servers,
            self::createStub(StyleWhenMatcher::class),
            self::createStub(PlexNotSentColumnResolver::class),
            self::createStub(TitleEpisodeOrderColumnResolver::class),
        );
    }

    /**
     * Reads the names of the connections, as a stand-in repository's count does in place of its
     * own statements, so the stored count depends on a table a change count covers and a write to
     * a connection leaves it stale.
     */
    private function standInRead(): void
    {
        self::assertTrue($this->factory->createStatementRunner($this->db, $this->logger)->fetchScalarInt("SELECT COUNT(*) FROM connections WHERE name <> ''", [], 'stand-in count')->isSuccess());
    }
}
