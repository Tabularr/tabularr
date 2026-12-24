<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Services\PlexSyncService;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\PeopleRepository;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerTagRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Repositories\MediaServerVolumeRepository;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerAdapters;
use App\MediaServer\Sync\MediaServerFeedTitles;
use App\MediaServer\Sync\MediaServerSatelliteWriter;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\Sync\MediaServerSyncStatistics;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\LargeLibraryTargetRepository;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Outcome test for the partial-run stale-sweep guard (Fix 1): a mid-run page fetch
 * failure must NOT trigger the sweep. Uses real satellite/connection repositories on
 * a temp DB and only stubs the HTTP adapter, so the real sweep behavior is exercised.
 */
final class PlexSyncServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $old = '2000-01-01 00:00:00';

    /** Whether the service reads the fixture's own library sizes rather than live-sized ones. */
    private bool $fixtureLibrarySizes = false;

    /** The check of a held-back show GUID the service is built with, a stub that settles nothing where null. */
    private ?\App\MediaServer\EpisodeOrders\SameShowCheck $sameShow = null;

    /** @var \WeakMap<PlexSyncService, MediaServerSyncPipeline> the pipeline each built service runs on */
    private \WeakMap $pipelines;

    /** The clock every built service reads, which a test moves past the person cache's hour. */
    private SettableMonotonicClock $clock;

    /** Whether each connection the test opens attaches a runtime database, which the check of each show reads. */
    private bool $withRuntime = false;

    protected function setUp(): void
    {
        $this->pipelines = new \WeakMap();
        $this->clock = new SettableMonotonicClock();
        $this->tempDir = $this->createTemporaryDirectory('plexsync');
        $this->runMigration();
        $db = $this->db();
        // A connection the sync can resolve, a canonical title (satellites now require a
        // non-NULL media_title_id. Addendum A), and one satellite row stamped with an
        // OLD updated_at (i.e. "not touched this run") in section 1 so a scoped sweep of
        // section 1 would delete it.
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Movie', '/media/Movie', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (1, 1, 'plex', 1, 99, 'movie', '{$this->old}', '{$this->old}')");
    }

    public function testPartialRunSkipsStaleSweep(): void
    {
        // getSections succeeds; the first page fetch fails → partial run.
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturn(Result::runtimeFailure('page fetch failed', LogLevel::Warning)->withCategory('test'));
        $logger = new SpyLogger();

        $stats = $this->syncConnection($this->service($api, logger: $logger), $this->plexConnection(), false);

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        // The stale row survives. A partial run must not mass-delete satellites.
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
        // The Events page shows this line, so it names the connection and says what follows.
        self::assertContains(
            'Tabularr could not finish 1 of the pages it read from Plex in this run, so it removed nothing it could not check, and it did not mark the libraries of those pages as read, so the next run reads them again.',
            $logger->messagesAt(LogLevel::Warning),
        );
    }

    /**
     * A page that times out once and then answers leaves the run whole, so the stale sweep runs
     * and no library is left for the next run, because the page is asked for once more.
     */
    public function testAPageThatTimesOutOnceIsAskedAgainAndTheRunEndsWhole(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $asked = 0;
        $api->method('getSectionItems')->willReturnCallback(static function () use (&$asked): Result {
            $asked++;

            return $asked === 1
                ? Result::runtimeFailure('Operation timed out after 30001 milliseconds with 0 bytes received', LogLevel::Warning)->withCategory('test')
                : Result::successWithArray(['items' => [], 'total' => 0]);
        });
        $logger = new SpyLogger();

        $stats = $this->syncConnection($this->service($api, logger: $logger), $this->plexConnection(), false);

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(2, $asked);
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /**
     * The listing reads the order each library of series follows when its series set none, from the
     * library's own settings, and asks nothing of another kind of library. A library whose settings
     * cannot be read leaves the order unknown, so the stored one stays.
     */
    public function testListingReadsTheEpisodeOrderOfEachLibraryOfSeries(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => 1, 'type' => 'movie'],
            ['key' => 2, 'type' => 'show'],
            ['key' => 3, 'type' => 'show'],
        ]));
        $api->expects(self::exactly(2))->method('getSectionEpisodeOrder')->willReturnCallback(
            static fn(string $baseUrl, string $token, string $section): Result => $section === '2'
                ? Result::successWithString('aired')
                : Result::dependencyFailure('Plex did not answer.', LogLevel::Debug),
        );

        $libraries = $this->service($api)->listLibraries($this->listingRun())->getValue();

        self::assertSame([null, 'aired', null], array_map(static fn($library): ?string => $library->listingState?->episodeOrder, $libraries));
    }

    /**
     * A scan of one whole library reads that library's order alone, and one of a folder inside a
     * library reads that library's order too while no read has stored one, and never a library it
     * does not reach.
     */
    public function testAScanOfOneWholeLibraryReadsItsOrderAlone(): void
    {
        $api = $this->createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => 2, 'type' => 'show', 'Location' => [['path' => '/media/tv']]],
            ['key' => 3, 'type' => 'show', 'Location' => [['path' => '/media/anime']]],
        ]));
        $asked = [];
        $api->method('getSectionEpisodeOrder')->willReturnCallback(static function (string $baseUrl, string $token, string $section) use (&$asked): Result {
            $asked[] = $section;

            return Result::successWithString('aired');
        });

        self::assertTrue($this->service($api)->listLibraries($this->listingRun(scope: ['/media/tv']))->isSuccess());
        self::assertTrue($this->service($api)->listLibraries($this->listingRun(scope: ['/media/anime/Show']))->isSuccess());

        self::assertSame(['2', '3'], $asked);
    }

    /**
     * A first scan and a scan over selected folders read the order of each Plex library of shows
     * they reach whose order no read has stored, one request a library, so the Episode Matching card
     * names it before any pass over every library has run. A library whose order is stored, even as
     * a library that answered that it has none, is asked nothing again.
     */
    public function testAScanOverSelectedPathsReadsTheOrderOfALibraryNoReadHasStored(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => 2, 'type' => 'show', 'Location' => [['path' => '/media/tv']]],
            ['key' => 3, 'type' => 'show', 'Location' => [['path' => '/media/anime']]],
            ['key' => 4, 'type' => 'show', 'Location' => [['path' => '/media/cartoons']]],
            ['key' => 5, 'type' => 'movie', 'Location' => [['path' => '/media/movies']]],
        ]));
        $now = '2026-12-05 00:00:00';
        $this->db()->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, episode_order, created_at, updated_at)
                           VALUES (1, 'plex', '3', 'Anime', 'show', '{$now}', 'tmdbAiring', '{$now}', '{$now}'),
                                  (1, 'plex', '4', 'Cartoons', 'show', '{$now}', '', '{$now}', '{$now}')");
        $api->expects(self::once())->method('getSectionEpisodeOrder')->with('https://plex.test', 'fake-token', '2')->willReturn(Result::successWithString('aired'));

        $libraries = $this->service($api)->listLibraries($this->listingRun(fenced: true, scope: ['/media/tv/Show A', '/media/anime/Show B', '/media/cartoons/Show C', '/media/movies/Film']))->getValue();

        self::assertSame(['aired', null, null, null], array_map(static fn($library): ?string => $library->listingState?->episodeOrder, $libraries));
    }

    /** A scan over selected paths reads the settings of no library it does not reach, so every such library keeps its stored order. */
    public function testAListingForAScanOverSelectedPathsReadsNoLibrarysOrder(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => 2, 'type' => 'show', 'Location' => [['path' => '/media/tv']]]]));
        $api->expects(self::never())->method('getSectionEpisodeOrder');

        $libraries = $this->service($api)->listLibraries($this->listingRun(fenced: true, scope: ['/media/anime/Show']))->getValue();

        self::assertSame([null], array_map(static fn($library): ?string => $library->listingState?->episodeOrder, $libraries));
    }

    /** Library listings preserve all locations and normalize supported section kinds. */
    public function testListingKeepsEveryLocationAndNormalizesSupportedKinds(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => 1, 'type' => 'MOVIE', 'Location' => [['path' => '/first'], null, ['path' => '/second'], ['path' => '']]],
            ['key' => 2, 'type' => 'SHOW', 'Location' => 'invalid'],
            ['key' => 3, 'type' => 'ARTIST'],
        ]));
        $result = $this->service($api)->listLibraries($this->listingRun());
        self::assertTrue($result->isSuccess());
        $libraries = $result->getValue();
        self::assertSame(['/first', '/second'], $libraries[0]->locations);
        self::assertSame([], $libraries[1]->locations);
        self::assertSame(['Movie', 'Series', 'Music'], array_map(static fn($library): ?string => $library->kind?->name, $libraries));
    }

    /**
     * A sync outside a library scan that writes many rows refreshes the planner statistics of
     * the tables it grew, as a scan does after its media server pass, so a media server connected
     * after the first scan gets statistics before the night's maintenance. One that writes fewer
     * rows leaves them, because every table it could have grown is still under the minimum.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function rowsBeforeARefresh(): iterable
    {
        yield 'as many rows as the sync wrote' => [4, 1];
        yield 'one more than it wrote' => [5, 0];
    }

    #[DataProvider('rowsBeforeARefresh')]
    public function testASyncThatWritesManyRowsRefreshesThePlannerStatistics(int $manyRows, int $refreshes): void
    {
        $file = '/media/Show300/S01/pilot.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'type' => 'show', 'title' => 'Shows', 'Location' => [['path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(static fn(string $base, string $token, string $section, int $type): Result => match ($type) {
            4 => Result::successWithArray(['items' => [[
                'ratingKey' => 1, 'parentRatingKey' => 70, 'grandparentRatingKey' => 60, 'parentIndex' => 1, 'index' => 1,
                'Media' => [['id' => 2, 'Part' => [['id' => 3, 'file' => $file]]]],
            ]], 'total' => 1]),
            3 => Result::successWithArray(['items' => [['ratingKey' => 70, 'title' => 'First season']], 'total' => 1]),
            2 => Result::successWithArray(['items' => [['ratingKey' => 60, 'type' => 'show', 'title' => 'Show']], 'total' => 1]),
            default => Result::successWithArray(['items' => [], 'total' => 0]),
        });
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));
        $refresher = $this->createMock(PlannerStatisticsRefresher::class);
        $refresher->expects(self::exactly($refreshes))->method('refreshOutgrown')
            ->with(SettingsRegistry::SCAN_STATISTICS_MINIMUM_ROWS, SettingsRegistry::SCAN_STATISTICS_GROWTH_FACTOR)
            ->willReturn(Result::successWithArray([]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), statistics: new MediaServerSyncStatistics($refresher, new ResultHandler(self::createStub(LoggerInterface::class)), $manyRows));

        self::assertSame([1, 1, 1, 1], [$stats->getTitles(), $stats->getGroups(), $stats->getMembers(), $stats->getFiles()], 'the sync wrote four rows');
    }

    /**
     * A show walk pages leaves before storing their season and title in the same section, and
     * each page after the first starts on the last leaf the page before it read.
     */
    public function testShowWalkPagesLeavesAndPersistsTheSeasonTheyResolve(): void
    {
        $file = '/media/Show300/S01/pilot.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'type' => 'show', 'title' => 'Shows', 'Location' => [['path' => '/media']]],
        ]));
        $requests = [];
        // One more leaf than a page holds, of which only the first has a file Tabularr tracks.
        $leaves = [[
            'ratingKey' => 1, 'parentRatingKey' => 70, 'grandparentRatingKey' => 60,
            'parentIndex' => 1, 'index' => 1,
            'Media' => [['id' => 2, 'Part' => [['id' => 3, 'file' => $file]]]],
        ]];
        for ($key = 2; $key <= SettingsRegistry::PLEX_SYNC_PAGE_SIZE + 1; $key++) {
            $leaves[] = ['ratingKey' => $key];
        }
        $api->expects(self::exactly(4))->method('getSectionItems')->willReturnCallback(
            function (string $base, string $token, string $section, int $type, int $start, int $size) use ($leaves, &$requests): Result {
                $requests[] = [$section, $type, $start, $size];
                return match (true) {
                    $type === 4 => Result::successWithArray(['items' => array_slice($leaves, $start, $size), 'total' => count($leaves)]),
                    $type === 3 => Result::successWithArray(['items' => [[
                        'ratingKey' => 70, 'guid' => 'plex://season/70', 'title' => 'First season', 'summary' => 'Season summary.',
                    ]], 'total' => 1]),
                    $type === 2 => Result::successWithArray(['items' => [['ratingKey' => 60, 'type' => 'show', 'title' => 'Show']], 'total' => 1]),
                    default => Result::successWithArray(['items' => [], 'total' => 0]),
                };
            },
        );
        $api->expects(self::once())->method('getMetadataBatch')->with(self::anything(), self::anything(), [60], false, false)
            ->willReturn(Result::successWithArray([]));
        $stats = $this->syncConnection($this->service($api), $this->plexConnection());
        self::assertSame([
            ['7', 4, 0, SettingsRegistry::PLEX_SYNC_PAGE_SIZE],
            ['7', 4, SettingsRegistry::PLEX_SYNC_PAGE_SIZE - 1, SettingsRegistry::PLEX_SYNC_PAGE_SIZE],
            ['7', 3, 0, SettingsRegistry::PLEX_SYNC_PAGE_SIZE],
            ['7', 2, 0, SettingsRegistry::PLEX_SYNC_PAGE_SIZE],
        ], $requests);
        self::assertSame([1, 1, 1, 1, 0, [300]], [
            $stats->getTitles(), $stats->getGroups(), $stats->getMembers(), $stats->getFiles(),
            $stats->getPagesFailed(), $stats->getTouchedTitleIds(),
        ]);
        self::assertSame(
            ['remote_id' => '70', 'remote_library_id' => '7', 'guid' => 'plex://season/70',
                'title' => 'First season', 'summary' => 'Season summary.'],
            $this->row('SELECT remote_id, remote_library_id, guid, title, (SELECT value FROM shared_strings WHERE id = summary_id) AS summary FROM mediaserver_volumes'),
        );
    }

    /**
     * A show's order comes from the batch that reads its full metadata, which asks for shows'
     * preferences and no movie's, and never from the listing's attribute. Its episode's ids come
     * from the listing.
     */
    public function testASectionWalkStoresEpisodeIdsAndReadsTheOrderWithTheShowsBatch(): void
    {
        $file = '/media/Show300/S01/pilot.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'type' => 'show', 'Location' => [['path' => '/media']]]]));
        $api->method('getSectionItems')->willReturnCallback(static fn(string $base, string $token, string $section, int $type): Result => Result::successWithArray(match ($type) {
            4 => ['items' => [[
                'ratingKey' => 1, 'guid' => 'plex://episode/1', 'parentRatingKey' => 70, 'grandparentRatingKey' => 60, 'parentIndex' => 1, 'index' => 1,
                'Guid' => [['id' => 'imdb://tt303'], ['id' => 'tmdb://101'], ['id' => 'tvdb://202']],
                'Media' => [['id' => 2, 'Part' => [['id' => 3, 'file' => $file]]]],
            ]], 'total' => 1],
            2 => ['items' => [['ratingKey' => 60, 'type' => 'show', 'title' => 'Show', 'showOrdering' => 'tvdbAbsolute']], 'total' => 1],
            default => ['items' => [], 'total' => 0],
        }));
        $api->expects(self::exactly(2))->method('getMetadataBatch')->with(self::anything(), self::anything(), [60], false, false, true)
            ->willReturnOnConsecutiveCalls(
                Result::successWithArray([60 => ['ratingKey' => 60, 'type' => 'show', 'Preferences' => ['Setting' => [
                    ['id' => 'showOrdering', 'value' => 'tmdbGroup-g1', 'enumValues' => ':Library default|tmdbGroup-g1:The Movie Database (Seasons)'],
                ]]]]),
                Result::runtimeFailure('Plex is busy.'),
            );
        foreach ([1, 2] as $pass) {
            $this->syncConnection($this->service($api), $this->plexConnection());
            self::assertSame(
                ['tmdb_id' => 101, 'tvdb_id' => 202, 'imdb_id' => 'tt303'],
                $this->row('SELECT tmdb_id, tvdb_id, imdb_id FROM mediaserver_entries WHERE remote_id = 1'),
            );
            self::assertSame(
                ['episode_order' => 'alternate', 'episode_order_group' => 'g1', 'remote_episode_order' => 'tmdbGroup-g1', 'remote_episode_order_name' => 'The Movie Database (Seasons)'],
                $this->row('SELECT episode_order, episode_order_group, remote_episode_order, remote_episode_order_name FROM mediaserver_titles WHERE remote_id = 60'),
                'Pass ' . $pass . ', where the second reads no batch and keeps the stored order.',
            );
        }
    }

    /**
     * After a show's row is written, the sync asks whether a new GUID the write
     * held back names the same show, with what it wrote.
     */
    public function testASyncAsksWhetherAShowsHeldBackGuidIsTheSameShow(): void
    {
        $file = '/media/Show300/S01/pilot.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'type' => 'show', 'Location' => [['path' => '/media']]]]));
        $api->method('getSectionItems')->willReturnCallback(static fn(string $base, string $token, string $section, int $type): Result => Result::successWithArray(match ($type) {
            4 => ['items' => [[
                'ratingKey' => 1, 'guid' => 'plex://episode/1', 'parentRatingKey' => 70, 'grandparentRatingKey' => 60, 'parentIndex' => 1, 'index' => 1,
                'Media' => [['id' => 2, 'Part' => [['id' => 3, 'file' => $file]]]],
            ]], 'total' => 1],
            2 => ['items' => [['ratingKey' => 60, 'type' => 'show', 'guid' => 'plex://show/new', 'title' => 'Show (US)', 'year' => 2019, 'Guid' => [['id' => 'tmdb://4545']]]], 'total' => 1],
            default => ['items' => [], 'total' => 0],
        }));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));
        $asked = [];
        $check = $this->createMock(\App\MediaServer\EpisodeOrders\SameShowCheck::class);
        $check->expects(self::once())->method('settle')->willReturnCallback(static function (Connection $connection, int $connectionId, string $baseUrl, int $titleId, array $data) use (&$asked): bool {
            $asked = [$connection->type, $connectionId, $titleId, $data['remote_id'], $data['guid'] ?? null, $data['title'] ?? null, $data['year'] ?? null];

            return true;
        });
        $this->sameShow = $check;

        $this->syncConnection($this->service($api), $this->plexConnection());

        self::assertSame(['plex', 1, 300, '60', 'plex://show/new', 'Show (US)', 2019], $asked);
    }

    /**
     * An NFO episode with no id of its own carries its show's ids. A sync that stored them before
     * is mended by the next one, in which nothing but what is kept has changed.
     */
    public function testTheNextSyncClearsTheShowsIdsAnEarlierOneStoredOnAnEpisode(): void
    {
        $file = '/media/Show300/S01/pilot.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'type' => 'show', 'Location' => [['path' => '/media']]]]));
        $api->method('getSectionItems')->willReturnCallback(static fn(string $base, string $token, string $section, int $type): Result => Result::successWithArray($type === 4 ? ['items' => [[
            'ratingKey' => 1, 'guid' => 'tv.plex.agents.nfo.series://episode/tvdb_78874_1_1', 'parentRatingKey' => 70, 'grandparentRatingKey' => 60, 'parentIndex' => 1, 'index' => 1, 'updatedAt' => 5,
            'Guid' => [['id' => 'tvdb://78874'], ['id' => 'tmdb://1437'], ['id' => 'imdb://tt0303461']],
            'Media' => [['id' => 2, 'Part' => [['id' => 3, 'file' => $file]]]],
        ]], 'total' => 1] : ['items' => [], 'total' => 0]));
        $this->syncConnection($this->service($api), $this->plexConnection());
        $this->db()->exec("UPDATE mediaserver_entries SET tvdb_id = 78874, tmdb_id = 1437, imdb_id = 'tt0303461' WHERE remote_id = 1");

        $this->syncConnection($this->service($api), $this->plexConnection());

        self::assertSame(
            ['guid' => 'tv.plex.agents.nfo.series://episode/tvdb_78874_1_1', 'tmdb_id' => null, 'tvdb_id' => null, 'imdb_id' => null],
            $this->row('SELECT guid, tmdb_id, tvdb_id, imdb_id FROM mediaserver_entries WHERE remote_id = 1'),
        );
    }

    /** Movies and shows are read in batches of their own, and only a show's asks for its preferences. */
    public function testOnlyTheShowsBatchAsksForPreferences(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $asked = [];
        $api->expects(self::exactly(2))->method('getMetadataBatch')->willReturnCallback(static function (string $base, string $token, array $keys, bool $files, bool $markers, bool $preferences) use (&$asked): Result {
            $asked[] = [$keys, $preferences];

            return Result::successWithArray([]);
        });
        $session = new \App\Connections\Plex\Services\PlexWalkSession(false, false);
        $session->enrichmentTargets = [1 => 1, 60 => 2, 2 => 3];
        $session->enrichmentShows = [60 => true];
        $this->service($api)->finishWalks($session, $this->listingRun());

        self::assertSame([[[1, 2], false], [[60], true]], $asked);
    }

    /**
     * Reading full metadata says how far it has got after each batch, in its row's words and its
     * fraction, because on a live server it ran for hours with its row standing still, and the
     * scan stops a lane that reports nothing for 15 minutes once it waits for the lanes.
     */
    public function testReadingFullMetadataReportsEachBatchItRead(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));
        $session = new \App\Connections\Plex\Services\PlexWalkSession(false, false);
        $session->enrichmentTargets = array_fill_keys(range(1, 120), 1);
        $progress = new \Tests\Support\RecordingWorkProgress();

        $this->service($api)->finishWalks($session, $this->listingRun($progress));

        self::assertSame([
            'reading full metadata for matched titles',
            'reading full metadata: 50 of 120 matched titles',
            'reading full metadata: 100 of 120 matched titles',
            'reading full metadata: 120 of 120 matched titles',
        ], $progress->lines);
        self::assertSame([0.0, 50 / 120, 100 / 120, 1.0], $progress->fractions);
        self::assertSame([null, 'reading full metadata|50 of 120 matched titles', 'reading full metadata|100 of 120 matched titles', 'reading full metadata|120 of 120 matched titles'], self::countCells($progress));
    }

    /**
     * The read of the matched episodes' full metadata hands its count beside each batch's line, as
     * the titles' read does, so the scan's count cell shows the episodes read against the total and
     * the row's message names only what is being read.
     */
    public function testReadingTheEpisodesFullMetadataHandsItsCountToTheCountCell(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));
        $session = new \App\Connections\Plex\Services\PlexWalkSession(false, false);
        $session->leafTargets = array_fill_keys(range(1, 70), true);
        $progress = new \Tests\Support\RecordingWorkProgress();

        $this->service($api)->finishWalks($session, $this->listingRun($progress));

        self::assertSame([
            'reading full metadata for matched titles',
            'reading full metadata for matched episodes',
            'reading full metadata: 50 of 70 matched episodes',
            'reading full metadata: 70 of 70 matched episodes',
        ], $progress->lines);
        self::assertSame([null, null, 'reading full metadata|50 of 70 matched episodes', 'reading full metadata|70 of 70 matched episodes'], self::countCells($progress));
    }

    /**
     * What a listener with a count cell draws for each note, the message and the count joined by a
     * bar, or null for a note that hands no count.
     *
     * @return list<string|null>
     */
    private static function countCells(\Tests\Support\RecordingWorkProgress $progress): array
    {
        return array_map(static fn(?\App\Core\Progress\ProgressCount $count): ?string => $count === null ? null : $count->label . '|' . $count->figure(), $progress->noteCounts);
    }

    /** A targeted show uses its reported section and decorates the season its leaves resolve. */
    /**
     * A show whose episodes Plex lists differently while Tabularr reads them, because an
     * episode before the page's end was deleted, is read once more and counts as read, and the
     * episode the first read passed over is written. A show whose list changes in both reads is
     * read on to the end of its list, so that episode is written too, and counts one failed page
     * and is left out of what the read fetched, so the next run reads it again.
     */
    public function testATargetedShowWhoseEpisodesMoveIsReadOnceMoreAndOnlyASecondMoveFails(): void
    {
        foreach ([0 => [true, 0], 1 => [true, 0], 2 => [false, 1]] as $moves => [$read, $failed]) {
            $titleId = 300 + $moves;
            $file = '/media/Show' . $titleId . '/S01/last.mkv';
            $this->seedEpisodeChain($titleId, '/media/Show' . $titleId, $file, 1, 1);
            $page = SettingsRegistry::PLEX_SYNC_PAGE_SIZE;
            $leaves = [];
            for ($key = 1000; $key < 1000 + $page + 10; $key++) {
                $leaves[] = ['ratingKey' => $key, 'parentRatingKey' => 70, 'grandparentRatingKey' => 1];
            }
            $leaves[] = ['ratingKey' => 8, 'parentRatingKey' => 70, 'grandparentRatingKey' => 1, 'parentIndex' => 1, 'index' => 1, 'Media' => [['id' => 2, 'Part' => [['id' => 3, 'file' => $file]]]]];
            $firstPages = 0;
            $api = self::createStub(PlexApiClient::class);
            $api->method('getMetadata')->willReturn(Result::successWithArray(['ratingKey' => 1, 'type' => 'show', 'librarySectionID' => 7, 'title' => 'Scrubs']));
            $api->method('getChildren')->willReturn(Result::successWithArray([['ratingKey' => 70, 'title' => 'Season One']]));
            $api->method('getAllLeaves')->willReturnCallback(static function (string $base, string $token, int $ratingKey, int $start, int $size) use (&$leaves, &$firstPages, $moves): Result {
                $answer = Result::successWithArray(['items' => array_slice($leaves, $start, $size), 'total' => count($leaves), 'offset' => $start]);
                if ($start === 0 && ++$firstPages <= $moves) {
                    array_splice($leaves, 5, 1);
                }

                return $answer;
            });
            $logger = new SpyLogger();
            $run = $this->listingRun();

            $fetched = $this->service($api, logger: $logger)->syncTargetedTitles($run, [$titleId => [
                'title' => null, 'kind' => null, 'title_path' => '/media/Show' . $titleId, 'remote_items' => [['remote_id' => '1', 'library_type' => 'series', 'remote_library_id' => '7']],
            ]], new \App\Connections\Plex\Services\PlexSyncOptions());

            self::assertSame([$failed, $moves], [$run->stats->getPagesFailed(), $run->stats->getListingsMoved()], $moves . ' move(s)');
            self::assertSame($read ? [['media_title_id' => $titleId, 'remote_library_id' => '7']] : [], $fetched, $moves . ' move(s)');
            self::assertSame(1, $run->stats->getFiles(), 'The episode on the second page is written, also after a second move. ' . $moves . ' move(s)');
            if (!$read) {
                self::assertContains(
                    'Plex\'s list of episodes of "Scrubs" changed again while Tabularr read it once more, so Tabularr read the rest of the list as it stood, counts this read as incomplete, and removes nothing that the list no longer holds.',
                    $logger->messagesAt(LogLevel::Warning),
                );
            }
        }
    }

    public function testTargetedShowUsesReportedSectionAndChildren(): void
    {
        $file = '/media/Show300/S01/pilot.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $api = $this->createMock(PlexApiClient::class);
        $api->expects(self::once())->method('getMetadata')->with('https://plex.test', 'fake-token', 1, false, true)
            ->willReturn(Result::successWithArray(['ratingKey' => 1, 'type' => 'show', 'librarySectionID' => 7, 'title' => 'Show', 'Preferences' => ['Setting' => [
                ['id' => 'showOrdering', 'value' => 'tvdbDvd', 'enumValues' => ':Library default|tvdbDvd:TheTVDB (DVD)'],
            ]]]));
        $api->expects(self::once())->method('getAllLeaves')->with('https://plex.test', 'fake-token', 1, 0, SettingsRegistry::PLEX_SYNC_PAGE_SIZE)
            ->willReturn(Result::successWithArray(['items' => [[
                'ratingKey' => 8, 'parentRatingKey' => 70, 'grandparentRatingKey' => 1, 'parentIndex' => 1, 'index' => 1,
                'Media' => [['id' => 2, 'Part' => [['id' => 3, 'file' => $file]]]],
            ]], 'total' => 1]));
        $api->expects(self::once())->method('getChildren')->with('https://plex.test', 'fake-token', 1)
            ->willReturn(Result::successWithArray([['ratingKey' => 70, 'title' => 'Season One']]));
        $run = $this->listingRun();
        $fetched = $this->service($api)->syncTargetedTitles($run, [300 => [
            'title' => null, 'kind' => null, 'title_path' => '/media/Show300', 'remote_items' => [['remote_id' => '1', 'library_type' => 'series', 'remote_library_id' => '4']],
        ]], new \App\Connections\Plex\Services\PlexSyncOptions());
        self::assertSame([['media_title_id' => 300, 'remote_library_id' => '7']], $fetched);
        self::assertSame([1, 1, 1, 1, 0], [$run->stats->getTitles(), $run->stats->getGroups(), $run->stats->getMembers(), $run->stats->getFiles(), $run->stats->getPagesFailed()]);
        self::assertSame(['remote_library_id' => '7', 'title' => 'Season One'], $this->row('SELECT remote_library_id, title FROM mediaserver_volumes'));
        self::assertSame('7', $this->scalar('SELECT remote_library_id FROM mediaserver_titles WHERE remote_id = 1'));
        self::assertSame('TheTVDB (DVD)', $this->scalar('SELECT remote_episode_order_name FROM mediaserver_titles WHERE remote_id = 1'));
    }

    /** Leaf enrichment requests rating keys and stores an independently reported disk flag. */
    public function testLeafEnrichmentUsesLeafKeysAndIndependentDiskFlags(): void
    {
        $file = '/media/Show300/S01/pilot.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'Location' => [['path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(static fn(string $base, string $token, string $section, int $type): Result
            => Result::successWithArray(['items' => $type === 4 ? [[
                'ratingKey' => 800, 'parentIndex' => 1, 'index' => 1,
                'Media' => [['Part' => [['id' => 1, 'file' => $file]]]],
            ]] : [], 'total' => $type === 4 ? 1 : 0]));
        $api->expects(self::once())->method('getMetadataBatch')->with(self::anything(), self::anything(), [800], true, true)
            ->willReturnCallback(static function (string $base, string $token, array $keys): Result {
                self::assertSame([800], $keys);
                return Result::successWithArray([800 => [
                    'ratingKey' => 800, 'Marker' => [['type' => 'intro']],
                    'Media' => [['Part' => [['id' => 1, 'exists' => 0]]]],
                ]]);
            });
        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), checkFiles: true, enrichLeaves: true);
        self::assertSame([1, 1, 0], [$stats->getEntriesEnriched(), $stats->getFilesEnriched(), $stats->getPagesFailed()]);
        self::assertSame(['file_exists' => 0, 'file_accessible' => null], $this->row('SELECT file_exists, file_accessible FROM mediaserver_files'));
    }

    /**
     * A batch of episode details Plex did not answer within the time limit is asked for once more
     * in batches of ten in the same run, so its markers and file checks are filled, while a batch
     * that failed in another way is left for the next run.
     *
     * @param list<int> $expectedBatches
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('detailFailures')]
    public function testABatchOfEpisodeDetailsThatTimedOutIsAskedAgainInSmallerBatches(bool $timedOut, array $expectedBatches, int $enriched): void
    {
        $sections = [];
        for ($n = 0; $n < 12; $n++) {
            $file = '/media/Show' . (300 + $n) . '/S01/pilot.mkv';
            $this->seedEpisodeChain(300 + $n, '/media/Show' . (300 + $n), $file, 1, 1);
            $sections[] = ['ratingKey' => 800 + $n, 'parentIndex' => 1, 'index' => 1, 'Media' => [['Part' => [['id' => 1 + $n, 'file' => $file]]]]];
        }
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'Location' => [['path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(static fn(string $base, string $token, string $section, int $type): Result
            => Result::successWithArray(['items' => $type === 4 ? $sections : [], 'total' => $type === 4 ? 12 : 0]));
        $batches = [];
        $api->method('getMetadataBatch')->willReturnCallback(static function (string $base, string $token, array $keys) use (&$batches, $timedOut): Result {
            $batches[] = count($keys);
            if (count($keys) > SettingsRegistry::PLEX_METADATA_RETRY_BATCH_SIZE) {
                return $timedOut
                    ? Result::runtimeFailure('Empty response: Operation timed out', LogLevel::Warning)->withFailureReason(\App\Connections\Registry\ConnectionFailure::Silent)
                    : Result::runtimeFailure('HTTP 500', LogLevel::Warning);
            }

            $details = [];
            foreach ($keys as $key) {
                if (is_int($key) || is_string($key)) {
                    $details[$key] = ['ratingKey' => $key, 'Marker' => [['type' => 'credits']]];
                }
            }

            return Result::successWithArray($details);
        });

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), enrichLeaves: true);

        self::assertSame($expectedBatches, $batches);
        self::assertSame($enriched, $stats->getEntriesEnriched());
        self::assertSame((string) $enriched, $this->scalar('SELECT COUNT(*) FROM mediaserver_entries WHERE has_credits_marker = 1'));
    }

    /**
     * A Plex that answers no batch in time, large or small, is not asked for every batch six
     * times over. The first smaller batch that times out as well ends the smaller batches of this
     * pass, so each later batch costs one time limit and not six, because a server that answers
     * ten episodes no sooner than fifty is not helped by a smaller batch.
     */
    public function testAPlexThatAnswersNoSmallerBatchEitherIsNotAskedInSmallerBatchesAgain(): void
    {
        $sections = [];
        for ($n = 0; $n < 120; $n++) {
            $file = '/media/Show' . (300 + $n) . '/S01/pilot.mkv';
            $this->seedEpisodeChain(300 + $n, '/media/Show' . (300 + $n), $file, 1, 1);
            $sections[] = ['ratingKey' => 800 + $n, 'parentIndex' => 1, 'index' => 1, 'Media' => [['Part' => [['id' => 1 + $n, 'file' => $file]]]]];
        }
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'Location' => [['path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(static fn(string $base, string $token, string $section, int $type): Result
            => Result::successWithArray(['items' => $type === 4 ? $sections : [], 'total' => $type === 4 ? 120 : 0]));
        $batches = [];
        $api->method('getMetadataBatch')->willReturnCallback(static function (string $base, string $token, array $keys) use (&$batches): Result {
            $batches[] = count($keys);

            return Result::runtimeFailure('Empty response: Operation timed out', LogLevel::Warning)->withFailureReason(\App\Connections\Registry\ConnectionFailure::Silent);
        });

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), enrichLeaves: true);

        self::assertSame([50, 10, 50, 20], $batches, 'the first batch is tried smaller once, and no later batch is');
        self::assertSame(0, $stats->getEntriesEnriched());
    }

    /** @return iterable<string, array{bool, list<int>, int}> */
    public static function detailFailures(): iterable
    {
        yield 'a batch that timed out is asked again in batches of ten' => [true, [12, 10, 2], 12];
        yield 'a batch that failed in another way waits for the next run' => [false, [12], 0];
    }

    /** Targeted progress counts every item and leaves failed fetches out of the sweep list. */
    public function testTargetedProgressCountsAllItemsAndExcludesFailedFetches(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->expects(self::exactly(2))->method('getMetadata')->willReturnCallback(
            static fn(string $base, string $token, int $key, bool $markers): Result => $key === 1 && !$markers
                ? Result::success()
                : Result::runtimeFailure('Metadata unavailable.'),
        );
        $progress = $this->createMock(\App\Core\Progress\WorkProgressListener::class);
        $counts = [];
        $progress->expects(self::exactly(4))->method('advance')->willReturnCallback(
            static function (int $done, int $total, string $unit) use (&$counts): void {
                $counts[] = [$done, $total, $unit];
            },
        );
        $run = $this->listingRun($progress);
        $fetched = $this->service($api)->syncTargetedTitles($run, [
            300 => ['title' => null, 'kind' => null, 'title_path' => '/media/A', 'remote_items' => [
                ['remote_id' => '1', 'library_type' => 'movie', 'remote_library_id' => '4'],
                ['remote_id' => '2', 'library_type' => 'movie', 'remote_library_id' => '4'],
            ]],
            400 => ['title' => null, 'kind' => null, 'title_path' => '/media/B', 'remote_items' => [
                ['remote_id' => '0', 'library_type' => 'movie', 'remote_library_id' => '4'],
            ]],
        ], new \App\Connections\Plex\Services\PlexSyncOptions());
        self::assertSame([[0, 3, 'titles'], [0, 3, 'titles'], [1, 3, 'titles'], [2, 3, 'titles']], $counts);
        self::assertSame([['media_title_id' => 300, 'remote_library_id' => '4']], $fetched);
        self::assertSame(1, $run->stats->getPagesFailed());
        self::assertSame([], $run->stats->getTouchedTitleIds());
    }

    /** An invalid reported section preserves the stored section on fetched movie rows. */
    public function testInvalidReportedSectionFallsBackToStoredSection(): void
    {
        $file = '/media/Movie300/movie.mkv';
        $this->seedTitleChain(300, '/media/Movie300', $file);
        $api = self::createStub(PlexApiClient::class);
        $item = $this->movieItemWithFile(1, $file, null);
        $item['librarySectionID'] = 0;
        $api->method('getMetadata')->willReturn(Result::successWithArray($item));
        $run = $this->listingRun();
        $fetched = $this->service($api)->syncTargetedTitles($run, [300 => [
            'title' => null, 'kind' => null, 'title_path' => '/media/Movie300', 'remote_items' => [['remote_id' => '1', 'library_type' => 'movie', 'remote_library_id' => '4']],
        ]], new \App\Connections\Plex\Services\PlexSyncOptions());
        self::assertSame([['media_title_id' => 300, 'remote_library_id' => '4']], $fetched);
        self::assertSame('4', $this->scalar('SELECT remote_library_id FROM mediaserver_titles WHERE remote_id = 1'));
    }

    /** Default sync options leave both expensive enrichment requests disabled. */
    public function testSyncOptionsLeaveDiskAndLeafEnrichmentOffByDefault(): void
    {
        $options = new \App\Connections\Plex\Services\PlexSyncOptions();
        self::assertFalse($options->checkFiles);
        self::assertFalse($options->enrichLeaves);
    }

    /** A failed enrichment batch preserves the next batch and its successful count. */
    public function testFailedTitleEnrichmentBatchDoesNotSkipTheNextBatch(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->expects(self::exactly(2))->method('getMetadataBatch')->willReturnOnConsecutiveCalls(
            Result::runtimeFailure('First batch unavailable.'),
            Result::successWithArray([99 => ['ratingKey' => 99, 'Label' => [['id' => 1, 'tag' => 'Favorite']]]]),
        );
        $session = new \App\Connections\Plex\Services\PlexWalkSession(false, false);
        foreach (range(1, SettingsRegistry::PLEX_METADATA_BATCH_SIZE) as $key) {
            $session->enrichmentTargets[$key] = 1;
        }
        $session->enrichmentTargets[99] = 1;
        $run = $this->listingRun();
        $this->service($api)->finishWalks($session, $run);
        self::assertSame('["Favorite"]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE remote_id = 99'));
        self::assertSame([1, 0], [$run->stats->getTitlesEnriched(), $run->stats->getPagesFailed()]);
    }

    /**
     * The section listing carries no labels, so only an answered metadata batch reads a title's
     * labels: the titles of a batch that failed keep their stored labels and are no tag read,
     * which the tag sync would otherwise take as what Plex holds now.
     */
    public function testOnlyTheTitlesOfAnAnsweredMetadataBatchHaveTheirLabelsRead(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->expects(self::exactly(2))->method('getMetadataBatch')->willReturnOnConsecutiveCalls(
            Result::runtimeFailure('First batch unavailable.'),
            Result::successWithArray([99 => ['ratingKey' => 99, 'Label' => [['id' => 1, 'tag' => 'Favorite']]]]),
        );
        $session = new \App\Connections\Plex\Services\PlexWalkSession(false, false);
        foreach (range(1, SettingsRegistry::PLEX_METADATA_BATCH_SIZE) as $key) {
            $session->enrichmentTargets[$key] = 7;
        }
        $session->enrichmentTargets[99] = 8;
        $run = $this->listingRun();
        $run->stats->recordTouchedTitle(7);
        $run->stats->recordTouchedTitle(8);
        $this->service($api)->finishWalks($session, $run);

        self::assertSame([8], $run->stats->getTagsReadTitleIds());
        self::assertSame([7, 8], $run->stats->getTouchedTitleIds(), 'both titles stay in the merge scope');
    }

    /** Stored section zero remains unknown in the fetched-item sweep list. */
    public function testInvalidStoredSectionDoesNotBecomeARealLibrary(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadata')->willReturn(Result::success());
        $run = $this->listingRun();
        $fetched = $this->service($api)->syncTargetedTitles($run, [1 => [
            'title' => null, 'kind' => null, 'title_path' => '/media/Movie', 'remote_items' => [['remote_id' => '1', 'library_type' => 'movie', 'remote_library_id' => '0']],
        ]], new \App\Connections\Plex\Services\PlexSyncOptions());
        self::assertSame([['media_title_id' => 1, 'remote_library_id' => null]], $fetched);
    }

    /** A failed section listing retains the client's failure result. */
    public function testFailedSectionListingPreservesTheClientFailure(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $failure = Result::runtimeFailure('HTTP 503 from the section listing.');
        $api->method('getSections')->willReturn($failure);
        $result = $this->service($api)->listLibraries($this->listingRun());
        self::assertSame([false, $failure], [$result->isSuccess(), $result]);
    }

    /** Unknown section kinds and invalid ids remain visible without becoming walkable. */
    public function testUnknownSectionKindsAndInvalidIdsRemainUnwalkable(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => 'bad', 'title' => 'Photos', 'type' => 'PHOTO', 'Location' => [['path' => '/photos']]],
            ['key' => 0, 'title' => 'Missing type'],
        ]));
        $result = $this->service($api)->listLibraries($this->listingRun());
        $libraries = $result->isSuccess() ? $result->getValue() : [];
        self::assertSame([LogLevel::Debug, 'Listed 2 Plex sections.'], [$result->getLogLevel(), $result->getMessage()]);
        self::assertSame([true, 'Listed 2 Plex sections.', [
            ['', 'Photos', 'Plex/Photos', null, 'photo', ['/photos']],
            ['', 'Missing type', 'Plex/Missing type', null, '', []],
        ]], [$result->isSuccess(), $result->getMessage(), array_map(static fn($library): array => [
            $library->id, $library->name, $library->label, $library->kind, $library->type, $library->locations,
        ], $libraries)]);
    }

    /** Builds a listing pass over the fixture connection without starting a walk. */
    #[\PHPUnit\Framework\Attributes\DataProvider('locatePlexKinds')]
    public function testLocateUsesTheTitleFilterAndTheKindsFolderEvidence(bool $show): void
    {
        $urls = [];
        $http = $this->createMock(\App\Core\Http\HttpClient::class);
        $http->expects(self::exactly($show ? 4 : 2))->method('get')->willReturnCallback(static function (string $url) use ($show, &$urls): array {
            $urls[] = $url;
            if (str_ends_with($url, '/library/sections')) {
                $container = ['Directory' => [['key' => '1', 'type' => $show ? 'show' : 'movie', 'title' => 'Video', 'Location' => [['path' => '/media']]]]];
            } elseif (str_contains($url, '/sections/1/all?')) {
                $container = ['Metadata' => $show
                    ? [['ratingKey' => '10', 'title' => 'Scrubs'], ['ratingKey' => '11', 'title' => 'Scrubs']]
                    : [['ratingKey' => '12', 'Media' => [['Part' => [['file' => '/media/The Matrix/movie.mkv']]]]]]];
            } else {
                $container = ['Metadata' => [['Location' => [['path' => str_contains($url, '/metadata/10?') ? '/media/Old/Scrubs' : '/media/Scrubs']]]]];
            }
            return ['body' => json_encode(['MediaContainer' => $container], JSON_THROW_ON_ERROR), 'status' => 200, 'error' => ''];
        });
        $real = new PlexApiClient(self::createStub(LoggerInterface::class), $http);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturnCallback($real->getSections(...));
        $api->method('findTitlesByTitle')->willReturnCallback($real->findTitlesByTitle(...));
        $api->method('getMetadata')->willReturnCallback($real->getMetadata(...));
        $name = $show ? 'Scrubs' : 'The Matrix';

        $located = $this->service($api)->locateTitles($this->listingRun(), [7 => ['title' => $name, 'kind' => $show ? 'series' : 'movie', 'title_path' => '/media/' . $name]]);

        self::assertSame([7 => [['remote_id' => $show ? '11' : '12', 'library_type' => $show ? 'series' : 'movie', 'remote_library_id' => '1']]], $located);
        parse_str((string) parse_url($urls[1], PHP_URL_QUERY), $query);
        self::assertSame(['type' => $show ? '2' : '1', 'title' => $name, 'X-Plex-Container-Start' => '0', 'X-Plex-Container-Size' => '50'], $query);
        self::assertArrayNotHasKey('guid', $query);
        self::assertCount($show ? 2 : 0, array_filter($urls, static fn(string $url): bool => str_contains($url, '/library/metadata/')));
    }

    /** @return iterable<string, array{bool}> */
    public static function locatePlexKinds(): iterable
    {
        yield 'show Location' => [true];
        yield 'movie Part' => [false];
    }

    public function testLocateCapsShowMetadataAtFiveAndDeclinesAnIncompleteSearch(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'type' => 'show', 'Location' => [['path' => '/media']]]]));
        $api->expects(self::once())->method('findTitlesByTitle')->willReturn(Result::successWithArray(array_map(static fn(int $id): array => ['ratingKey' => $id], range(1, 6))));
        $api->expects(self::exactly(5))->method('getMetadata')->willReturn(Result::successWithArray(['Location' => [['path' => '/media/Scrubs']]]));

        self::assertSame([], $this->service($api)->locateTitles($this->listingRun(), [7 => ['title' => 'Scrubs', 'kind' => 'series', 'title_path' => '/media/Scrubs']]));
    }

    /** The year is left out of the search, and the nearest names spend the metadata budget first. */
    public function testAShowTitleIsSearchedWithoutItsYearAndTheNearestNamesAreReadFirst(): void
    {
        $read = [];
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'type' => 'show', 'Location' => [['path' => '/media']]]]));
        $api->expects(self::once())->method('findTitlesByTitle')->with(self::anything(), self::anything(), '1', 2, 'Scrubs')
            ->willReturn(Result::successWithArray([
                ...array_map(static fn(int $id): array => ['ratingKey' => $id, 'title' => 'Scrubs: Interns, Episode ' . $id], range(1, 6)),
                ['ratingKey' => 40, 'title' => 'Scrubs'],
            ]));
        $api->method('getMetadata')->willReturnCallback(static function (string $base, string $token, int $ratingKey) use (&$read): Result {
            $read[] = $ratingKey;
            return Result::successWithArray(['Location' => [['path' => $ratingKey === 40 ? '/media/Scrubs (2026) (2026) {tvdb-465690}' : '/media/Other ' . $ratingKey]]]);
        });

        self::assertSame(
            [7 => [['remote_id' => '40', 'library_type' => 'series', 'remote_library_id' => '1']]],
            $this->service($api)->locateTitles($this->listingRun(), [7 => ['title' => 'Scrubs (2026)', 'kind' => 'series', 'title_path' => '/media/Scrubs (2026) (2026) {tvdb-465690}']]),
        );
        self::assertSame(40, $read[0]);
    }

    /**
     * A film kept loose in the section, or in a folder that holds several films, is its own title,
     * so the item's own file locates it, while a film in a folder of its own is located by the
     * folder as before.
     */
    public function testLocateMovieKeptLooseUsesItsOwnFile(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'type' => 'movie', 'Location' => [['path' => '/media']]]]));
        $api->method('findTitlesByTitle')->willReturn(Result::successWithArray([
            $this->movieItemWithFile(20, '/media/Alien (1979).mkv', null),
            $this->movieItemWithFile(21, '/media/Alien (1979)/Alien (1979).mkv', null),
            $this->movieItemWithFile(22, '/media/Trilogy/Back to the Future (1985).mkv', null),
        ]));

        self::assertSame([
            7 => [['remote_id' => '20', 'library_type' => 'movie', 'remote_library_id' => '1']],
            8 => [['remote_id' => '22', 'library_type' => 'movie', 'remote_library_id' => '1']],
            9 => [['remote_id' => '21', 'library_type' => 'movie', 'remote_library_id' => '1']],
        ], $this->service($api)->locateTitles($this->listingRun(), [
            7 => ['title' => 'Alien', 'kind' => 'movie', 'title_path' => '/media/Alien (1979).mkv'],
            8 => ['title' => 'Back to the Future', 'kind' => 'movie', 'title_path' => '/media/Trilogy/Back to the Future (1985).mkv'],
            9 => ['title' => 'Alien', 'kind' => 'movie', 'title_path' => '/media/Alien (1979)'],
        ]));
    }

    /** A full page without the folder proves no absence and counts as no failure. */
    public function testAFullMovieSearchPageWithoutTheFolderLocatesNothing(): void
    {
        $items = array_map(fn(int $id): array => $this->movieItemWithFile($id, '/media/Other ' . $id . '/movie.mkv', null), range(1, 50));
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'type' => 'movie', 'Location' => [['path' => '/media']]]]));
        $api->method('findTitlesByTitle')->willReturn(Result::successWithArray($items));
        $run = $this->listingRun();

        self::assertSame([], $this->service($api)->locateTitles($run, [7 => ['title' => 'It', 'kind' => 'movie', 'title_path' => '/media/It']]));
        self::assertSame(0, $run->stats->getPagesFailed());
    }

    /** A candidate that also names another folder makes the match ambiguous, across libraries too. */
    public function testLocateSharesOneLibraryListingAndRejectsDifferentFoldersAcrossLibraries(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->expects(self::once())->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'movie', 'Location' => [['path' => '/media']]],
            ['key' => '2', 'type' => 'movie', 'Location' => [['path' => '/media']]],
        ]));
        $api->expects(self::exactly(4))->method('findTitlesByTitle')->willReturnCallback(function (string $base, string $token, string $section, int $type, string $title): Result {
            $parts = [['id' => 9001, 'file' => '/media/' . $title . '/movie.mkv']];
            if ($section === '2') {
                $parts[] = ['id' => 9002, 'file' => '/media/Elsewhere/' . $title . '.mkv'];
            }
            return Result::successWithArray([['ratingKey' => (int) $section, 'type' => 'movie', 'title' => $title, 'Media' => [['id' => 1, 'Part' => $parts]]]]);
        });
        $api->expects(self::never())->method('getMetadata');

        self::assertSame([], $this->service($api)->locateTitles($this->listingRun(), [
            7 => ['title' => 'Movie A', 'kind' => 'movie', 'title_path' => '/media/Movie A'],
            8 => ['title' => 'Movie B', 'kind' => 'movie', 'title_path' => '/media/Movie B'],
        ]));
    }

    /**
     * One folder Plex holds twice, in two sections or as two editions, is one title, and every
     * item is located, lowest rating key first, whichever section the search reads first.
     * @param array<int, list<int>> $keysBySection
     * @param list<array{string, string}> $located each item's rating key and section
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('oneFolderHeldTwice')]
    public function testOneFolderPlexHoldsTwiceLocatesEveryItem(string $kind, array $keysBySection, array $located): void
    {
        $show = $kind === 'series';
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray(array_map(
            static fn(string $key): array => ['key' => $key, 'type' => $show ? 'show' : 'movie', 'Location' => [['path' => '/media']]],
            array_map('strval', array_keys($keysBySection)),
        )));
        $api->method('findTitlesByTitle')->willReturnCallback(fn(string $base, string $token, string $library): Result => Result::successWithArray(array_map(
            fn(int $key): array => $show ? ['ratingKey' => $key, 'title' => 'Scrubs'] : $this->movieItemWithFile($key, '/media/Scrubs/Scrubs ' . $key . '.mkv', null),
            $keysBySection[(int) $library] ?? [],
        )));
        $api->method('getMetadata')->willReturn(Result::successWithArray(['Location' => [['path' => '/media/Scrubs']]]));
        $run = $this->listingRun();

        self::assertSame(
            [7 => array_map(static fn(array $item): array => ['remote_id' => $item[0], 'library_type' => $kind, 'remote_library_id' => $item[1]], $located)],
            $this->service($api)->locateTitles($run, [7 => ['title' => 'Scrubs', 'kind' => $kind, 'title_path' => '/media/Scrubs']]),
        );
        self::assertSame(0, $run->stats->getPagesFailed());
    }

    /** @return iterable<string, array{string, array<int, list<int>>, list<array{string, string}>}> */
    public static function oneFolderHeldTwice(): iterable
    {
        yield 'movie, lowest key in the second section' => ['movie', [1 => [20], 2 => [10]], [['10', '2'], ['20', '1']]];
        yield 'movie, lowest key in the first section' => ['movie', [1 => [10], 2 => [20]], [['10', '1'], ['20', '2']]];
        yield 'movie, two editions in one section' => ['movie', [1 => [31, 30]], [['30', '1'], ['31', '1']]];
        yield 'show in two sections' => ['series', [1 => [41], 2 => [40]], [['40', '2'], ['41', '1']]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('locatePlexFailures')]
    public function testLocateFailuresCountAsFailedPages(string $stage): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn($stage === 'listing' ? Result::runtimeFailure('listing failed') : Result::successWithArray([['key' => '1', 'type' => 'show', 'Location' => [['path' => '/media']]]]));
        $api->method('findTitlesByTitle')->willReturn($stage === 'search' ? Result::runtimeFailure('search failed') : Result::successWithArray([['ratingKey' => 11]]));
        $api->method('getMetadata')->willReturn(Result::runtimeFailure('metadata failed'));
        $run = $this->listingRun();

        self::assertSame([], $this->service($api)->locateTitles($run, [7 => ['title' => 'Scrubs', 'kind' => 'series', 'title_path' => '/media/Scrubs']]));
        self::assertSame(1, $run->stats->getPagesFailed());
    }

    /** @return iterable<string, array{string}> */
    public static function locatePlexFailures(): iterable
    {
        foreach (['listing', 'search', 'metadata'] as $stage) {
            yield $stage => [$stage];
        }
    }

    /** @param list<string>|null $scope */
    private function listingRun(?\App\Core\Progress\WorkProgressListener $progress = null, bool $sweep = true, ?SpyLogger $refusals = null, bool $fenced = false, ?array $scope = null): \App\MediaServer\Sync\MediaServerSyncRun
    {
        return \App\MediaServer\Sync\MediaServerSyncRun::start(
            $this->plexConnection(),
            1,
            MediaServerService::from('plex'),
            'https://plex.test',
            'fake-token',
            new MediaServerSyncStats(),
            $progress ?? new \App\Core\Progress\NullWorkProgress(),
            $scope,
            $sweep,
            false,
            MusicSectionMode::Include,
            ['/media'],
            new ResultHandler($refusals ?? new SpyLogger()),
            fenced: $fenced,
        );
    }

    public function testLibraryListingRefreshesTheStoredFolderMonitoringStatus(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([]));
        $watch = $this->createMock(\App\MediaServer\FolderWatchStatusStore::class);
        $watch->expects(self::once())->method('record')->with(1, \App\Connections\Registry\FolderWatchStatus::Unknown);
        self::assertTrue($this->service($api, folderWatch: $watch)->listLibraries($this->listingRun())->isSuccess());
    }

    /**
     * Plex gives each library its agent's primary identifier, so the listing tells which libraries
     * have Tabularr as their primary provider and keeps it for Settings, Status.
     */
    public function testLibraryListingKeepsTheLibrariesWithTabularrAsTheirPrimaryProvider(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'title' => 'TV', 'agent' => 'tv.plex.agents.series'],
            ['key' => '2', 'type' => 'show', 'title' => 'Matched Again', 'agent' => 'tv.plex.agents.custom.tabularr.39139e450cdd'],
        ]));
        $primary = $this->createMock(\App\MediaServer\ProviderSetup\ProviderPrimaryLibraries::class);
        $primary->expects(self::once())->method('record')->with(self::anything(), ['Matched Again']);
        self::assertTrue($this->service($api, providerPrimary: $primary)->listLibraries($this->listingRun())->isSuccess());
    }

    /**
     * A library whose agent holds Tabularr's provider shows what the provider sent, so the listing keeps
     * which libraries those are: one whose primary provider is Tabularr's, and one whose agent lists
     * Tabularr's provider behind Plex's own. A library whose agent does not list it is not one.
     */
    public function testLibraryListingKeepsTheLibrariesWhoseAgentHoldsTheProvider(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'title' => 'TV', 'agent' => 'tv.plex.agents.series'],
            ['key' => '2', 'type' => 'show', 'title' => 'Matched Again', 'agent' => 'tv.plex.agents.custom.tabularr.39139e450cdd'],
            ['key' => '3', 'type' => 'show', 'title' => 'Shows', 'agent' => 'tv.plex.agents.series', 'metadataAgentProviderGroupId' => '7'],
            ['key' => '4', 'type' => 'movie', 'title' => 'Movies', 'agent' => 'tv.plex.agents.movie', 'metadataAgentProviderGroupId' => '8'],
        ]));
        $client = self::agentClient(
            [['id' => 5, 'identifier' => 'tv.plex.agents.custom.tabularr.39139e450cdd', 'uri' => ''], ['id' => 6, 'identifier' => 'tv.plex.agents.other', 'uri' => '']],
            [
                new \App\Connections\Plex\ProviderSetup\PlexMetadataAgent(7, 'Shows', 'tv.plex.agents.series', false, [['item' => 1, 'provider' => 1], ['item' => 2, 'provider' => 5]]),
                new \App\Connections\Plex\ProviderSetup\PlexMetadataAgent(8, 'Movies', 'tv.plex.agents.movie', false, [['item' => 3, 'provider' => 2], ['item' => 4, 'provider' => 6]]),
            ],
        );
        $agent = $this->createMock(\App\MediaServer\ProviderSetup\ProviderAgentLibraries::class);
        $agent->expects(self::once())->method('record')->with(self::anything(), ['2', '3']);

        self::assertTrue($this->service($api, providerAgent: $agent, agentClient: $client)->listLibraries($this->listingRun())->isSuccess());
    }

    /** A server that cannot list its agents keeps the verdict of its last reading. */
    public function testALibraryListingWhoseAgentsDoNotAnswerKeepsTheLastVerdict(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '3', 'type' => 'show', 'title' => 'Shows', 'agent' => 'tv.plex.agents.series', 'metadataAgentProviderGroupId' => '7'],
        ]));
        $client = self::createStub(\App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient::class);
        $client->method('providers')->willReturn(Result::runtimeFailure('HTTP 500 from the providers.'));
        $agent = $this->createMock(\App\MediaServer\ProviderSetup\ProviderAgentLibraries::class);
        $agent->expects(self::never())->method('record');

        self::assertTrue($this->service($api, providerAgent: $agent, agentClient: $client)->listLibraries($this->listingRun())->isSuccess());
    }

    /** A failed library listing records a failure and preserves stored satellite rows. */
    public function testFailedSectionListingCannotSweepStoredRows(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::runtimeFailure('HTTP 503 from the section listing.'));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection());

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /**
     * A movie whose video a library scan found gone keeps its title row while Plex still lists the
     * movie, because the request after the scan reads that row to send Plex a library scan of the
     * movie's folder. A pass that refreshes finds no tracked file under the item, and the title its
     * stored row names keeps the row. A row of an item Plex no longer lists still goes.
     */
    public function testARefreshKeepsTheRowOfAMovieThatPlexStillListsAfterItsVideoWentAway(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                   VALUES (1, '/media/Movie/movie.mkv', 'movie.mkv', 'mkv', 1, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (1, 1, 'plex', 1, 98, 'movie', '{$this->old}', '{$this->old}')");
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(fn(string $b, string $t, string $section, int $type, int $start): Result => Result::successWithArray(
            ['items' => $start === 0 ? [$this->movieItemWithFile(99, '/media/Movie/movie.mkv', null)] : [], 'total' => 1],
        ));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection());

        self::assertSame(1, $stats->getUnmatchedFiles(), 'the video is gone, so the file matches nothing');
        self::assertSame(1, (int) $db->querySingle("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = '99' AND media_title_id = 1"), 'Plex still lists the movie');
        self::assertNotSame($this->old, $db->querySingle("SELECT updated_at FROM mediaserver_titles WHERE remote_id = '99'"), 'the pass wrote the row again');
        self::assertSame(0, (int) $db->querySingle("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = '98'"), 'Plex no longer lists that item');
    }

    /**
     * A show whose every episode a library scan found gone, as when its folder went, keeps its
     * title row while Plex still lists the show, also when no episode of its section matches and
     * the show carries no ID of a provider.
     */
    public function testARefreshKeepsTheRowOfAShowThatPlexStillListsAfterItsEpisodesWentAway(): void
    {
        $file = '/media/Show300/S01/pilot.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $db = $this->db();
        $db->exec('UPDATE media_files SET deleted_at = \'' . $this->old . '\'');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (300, 1, 'plex', 7, 60, 'series', '{$this->old}', '{$this->old}')");
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'type' => 'show', 'title' => 'Shows', 'Location' => [['path' => '/media']]]]));
        $api->method('getSectionItems')->willReturnCallback(static fn(string $base, string $token, string $section, int $type): Result => Result::successWithArray(match ($type) {
            4 => ['items' => [[
                'ratingKey' => 1, 'parentRatingKey' => 70, 'grandparentRatingKey' => 60, 'parentIndex' => 1, 'index' => 1,
                'Media' => [['id' => 2, 'Part' => [['id' => 3, 'file' => $file]]]],
            ]], 'total' => 1],
            3 => ['items' => [['ratingKey' => 70, 'title' => 'Season 1']], 'total' => 1],
            2 => ['items' => [['ratingKey' => 60, 'type' => 'show', 'title' => 'Show']], 'total' => 1],
            default => ['items' => [], 'total' => 0],
        }));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $this->syncConnection($this->service($api), $this->plexConnection());

        self::assertSame(1, (int) $db->querySingle("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = '60' AND media_title_id = 300"), 'Plex still lists the show');
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_titles WHERE id = 300'));
    }

    /**
     * An album whose every track a library scan found gone keeps its title row, and the labels it
     * holds, while Plex still lists the album, also when no track of the section matched.
     */
    public function testARefreshKeepsTheRowOfAnAlbumThatPlexStillListsAfterItsTracksWentAway(): void
    {
        $file = '/media/Music/An Artist/An Album/01 - Song.flac';
        $this->seedMusicChain(400, '/media/Music/An Artist/An Album', $file, 1, 1);
        $db = $this->db();
        $db->exec("UPDATE media_files SET deleted_at = '{$this->old}'");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, labels_json, created_at, updated_at)
                   VALUES (400, 1, 'plex', 2, 6001, 'album', '[\"Kept\"]', '{$this->old}', '{$this->old}')");
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->method('getSectionItems')->willReturnCallback(fn(string $b, string $t, string $section, int $type): Result => Result::successWithArray(match ($type) {
            10 => ['items' => [$this->trackItem(5001, 6001, 7001, 1, 1, $file)], 'total' => 1],
            9 => ['items' => [$this->albumItem(6001, 7001, 'An Artist', 'An Album', 'A Label')], 'total' => 1],
            8 => ['items' => [$this->artistItem(7001, 'An Artist', ['Pop'])], 'total' => 1],
            default => ['items' => [], 'total' => 0],
        }));
        $api->method('getLabelCatalog')->willReturn(Result::successWithArray([]));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $this->syncConnection($this->service($api), $this->plexConnection());

        self::assertSame(1, (int) $db->querySingle("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = '6001' AND media_title_id = 400"), 'Plex still lists the album');
        self::assertSame('["Kept"]', $db->querySingle("SELECT labels_json FROM mediaserver_titles WHERE remote_id = '6001'"));
    }

    public function testCompleteRunRunsStaleSweep(): void
    {
        // getSections succeeds; the (empty) page fetch succeeds → complete run.
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getSwept());
        // The stale row (not re-stamped this run, in the walked section) is swept away.
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /**
     * A section Plex lists with no `totalSize` is read on to its short page, and the walk counts as
     * partial, so the stored row of a movie the pages did not list is not swept.
     */
    public function testASectionWithNoTotalIsReadToItsEndAndSweepsNothing(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $page = SettingsRegistry::PLEX_SYNC_PAGE_SIZE;
        $starts = [];
        $movies = array_map(static fn(int $n): array => ['ratingKey' => 1000 + $n, 'type' => 'movie'], range(1, $page + 1));
        $api->method('getSectionItems')->willReturnCallback(static function (string $baseUrl, string $token, string $section, int $type, int $start, int $size) use ($movies, &$starts): Result {
            $starts[] = $start;

            return Result::successWithArray(['items' => array_slice($movies, $start, $size), 'total' => null]);
        });

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame([0, $page - 1], $starts, 'The second page starts on the last movie of the first.');
        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /**
     * A movie deleted in Plex between two pages of the walk moves the movie that held the stored
     * row onto the page already read, so the walk never lists it. The walk counts as partial and
     * the row of a movie Plex still has is not swept.
     */
    public function testASectionThatShrinksBetweenPagesKeepsTheRowItPassedOver(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $page = SettingsRegistry::PLEX_SYNC_PAGE_SIZE;
        $api->method('getSectionItems')->willReturnCallback(static fn(string $baseUrl, string $token, string $section, int $type, int $start): Result => Result::successWithArray(
            $start === 0
                ? ['items' => array_map(static fn(int $n): array => ['ratingKey' => 1000 + $n, 'type' => 'movie'], range(1, $page)), 'total' => $page + 1, 'offset' => 0]
                : ['items' => [], 'total' => $page, 'offset' => $start],
        ));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /**
     * FIX-SYNC-WALKS' property of a listing that moves, run over the walk of a Plex movie
     * section: while movies join and leave the section at random places between two pages, a
     * Scan & Update that sweeps never removes the row of a movie that stayed in the section, and
     * a section whose listing moved only once is no failed page. Every seed also moves the
     * listing in the one way a changed total cannot show, one movie gone before the page's end
     * and one added after it, on some of its pages. The slow, simple answer is the section's
     * movies that never left it.
     */
    public function testASweepNeverRemovesTheRowOfAMovieThatStayedInAMovingSection(): void
    {
        $page = SettingsRegistry::PLEX_SYNC_PAGE_SIZE;
        $outcomes = ['held still' => 0, 'read again' => 0, 'failed' => 0];
        for ($seed = 1; $seed <= 24; $seed++) {
            mt_srand($seed);
            $this->resetMovieSection();
            $count = mt_rand($page + 1, $page + 120);
            $this->seedMovieSection($count);
            $listing = range(1, $count);
            $before = $listing;
            $left = [];
            $nextKey = 100_000;

            $api = self::createStub(PlexApiClient::class);
            $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
            $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));
            $api->method('getSectionItems')->willReturnCallback(function (string $base, string $token, string $section, int $type, int $start, int $size) use (&$listing, &$left, &$nextKey): Result {
                if ($type !== 1) {
                    return Result::successWithArray(['items' => [], 'total' => 0, 'offset' => $start]);
                }
                $items = array_map(fn(int $key): array => $this->movieItemWithFile($key, $key < 100_000 ? '/media/M' . $key . '/m.mkv' : '/media/New' . $key . '/m.mkv', null), array_slice($listing, $start, $size));
                $answer = Result::successWithArray(['items' => $items, 'total' => count($listing), 'offset' => $start]);
                $end = $start + $size;
                if (mt_rand(0, 2) === 0 && $end < count($listing)) {
                    $at = mt_rand(0, min($end, count($listing)) - 1);
                    $left[$listing[$at]] = true;
                    array_splice($listing, $at, 1);
                    array_splice($listing, mt_rand($end, count($listing)), 0, [$nextKey++]);
                }
                for ($change = mt_rand(0, 4) - 2; $change > 0; $change--) {
                    if ($listing !== [] && mt_rand(0, 1) === 0) {
                        $at = mt_rand(0, count($listing) - 1);
                        $left[$listing[$at]] = true;
                        array_splice($listing, $at, 1);
                    } else {
                        array_splice($listing, mt_rand(0, count($listing)), 0, [$nextKey++]);
                    }
                }

                return $answer;
            });

            $stats = $this->syncConnection($this->service($api), $this->plexConnection());

            $kept = array_map(intval(...), array_column($this->rows('SELECT remote_id FROM mediaserver_titles'), 0));
            if ($stats->getPagesFailed() > 0) {
                self::assertSame(1, $stats->getPagesFailed(), sprintf('Seed %d: a listing that moved in both reads is one failed page.', $seed));
                self::assertCount($count, $kept, sprintf('Seed %d: a walk with a failed page removes nothing.', $seed));
                $outcomes['failed']++;
                continue;
            }
            $outcomes[$stats->getListingsMoved() === 0 ? 'held still' : 'read again']++;
            $stayed = array_values(array_filter($before, static fn(int $key): bool => !isset($left[$key])));
            self::assertSame([], array_values(array_diff($stayed, $kept)), sprintf('Seed %d: the sweep removed the row of a movie that never left the section.', $seed));
        }
        foreach ($outcomes as $outcome => $seen) {
            self::assertGreaterThan(3, $seen, sprintf('Enough walks ended as "%s" for the property to be tried on it.', $outcome));
        }
    }

    /** Clears the movie section's rows between the seeds of a property test. */
    private function resetMovieSection(): void
    {
        foreach (['mediaserver_files', 'mediaserver_entries', 'mediaserver_volumes', 'mediaserver_titles', 'mediaserver_libraries', 'media_files', 'media_items', 'media_entries', 'media_volumes', 'media_titles'] as $table) {
            $this->db()->exec('DELETE FROM ' . $table);
        }
    }

    /**
     * Seeds `$count` tracked movies, each with the row an earlier walk left, whose rating key is
     * its title id and whose file is `/media/M<id>/m.mkv`.
     */
    private function seedMovieSection(int $count): void
    {
        $old = $this->old;
        $db = $this->db();
        $run = static function (string $sql) use ($db): void {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        };
        $run('BEGIN');
        $run("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$count})
            INSERT INTO media_titles (id, title, title_path, created_at, updated_at) SELECT i, 'Movie ' || i, '/media/M' || i, '{$old}', '{$old}' FROM n");
        $run("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) SELECT id, 1, '{$old}', '{$old}' FROM media_titles");
        $run("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) SELECT id, media_title_id, 1, '{$old}', '{$old}' FROM media_volumes");
        $run("INSERT INTO media_items (media_title_id, part_number, created_at, updated_at) SELECT id, 1, '{$old}', '{$old}' FROM media_titles");
        $run("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) SELECT id, '/media/M' || media_title_id || '/m.mkv', 'm.mkv', 'mkv', 1, 1, '{$old}' FROM media_items");
        $run("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) SELECT id, 1, 'plex', 1, id, 'movie', '{$old}', '{$old}' FROM media_titles");
        $run('COMMIT');
    }

    /**
     * The season/album pass builds an in-memory map and writes nothing at all, so it must not
     * take the writer lock, and a lock it could not have used must never be able to fail the
     * run. A page transaction around it made a failed BEGIN increment
     * `pagesFailed`, which skips the stale sweep and freezes the section watermark, over work
     * that had nothing to commit. Same for the empty tail page every paginated pass ends on.
     */
    public function testAWriteFreePassCannotFailTheRunWhenTheWriterLockIsUnavailable(): void
    {
        // A show section: the episode (4) and show (2) passes return nothing, the season (3)
        // pass returns one item. So the ONLY pass with anything to do is the write-free one.
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'title' => 'Shows', 'Location' => [['id' => 1, 'path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $baseUrl, string $token, string $sectionKey, int $type): Result => Result::successWithArray(
                $type === 3
                    ? ['items' => [['ratingKey' => 700, 'title' => 'Season 1']], 'total' => 1]
                    : ['items' => [], 'total' => 0],
            ),
        );

        // Every write transaction fails, as if another writer held the lock throughout.
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturn(null);

        $stats = $this->syncConnection($this->service($api, null, $transaction), $this->plexConnection(), false);

        self::assertSame(0, $stats->getPagesFailed(), 'a pass that writes nothing cannot fail a page');
        self::assertSame(1, $stats->getSwept(), 'so the run stays complete and the sweep runs');
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    public function testSyncPersistsThePlexMachineIdentifierAsAConnectionProperty(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        $stored = $this->scalar('SELECT properties_json FROM connections WHERE id = 1');
        self::assertSame(
            ['plex.machine_identifier' => 'server-machine-id'],
            json_decode($stored, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testNonOverlappingSectionIsSkippedAndNotSwept(): void
    {
        // The section's location does not overlap any app library_path → the section is
        // never walked (guardrail 9). Its stale row must NOT be swept: a scoped sweep
        // only touches walked sections.
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'movie', 'title' => 'Plex-only Movies', 'Location' => [['id' => 1, 'path' => '/not-in-library']]],
        ]));
        $api->expects(self::never())->method('getSectionItems');

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(1, $stats->getSectionsSkipped());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    public function testScopedPassSkipsSweep(): void
    {
        // A scan's incremental Plex pass (sweep=false): the overlapping section is
        // walked but the stale sweep never runs, so the old row survives.
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false);

        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    public function testScopedPassSkipsSectionOutsideScope(): void
    {
        // Scope path /other does not overlap the section's /media location → the
        // section is never walked (getSectionItems never called), even with sweep on.
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->expects(self::never())->method('getSectionItems');

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/other'], true);

        // No section walked → empty walked-set → sweep deletes nothing.
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    // The sweep guard's remaining seams

    /**
     * A page whose WRITE failed is as unfetched as a page whose fetch failed.
     *
     * `inPageTransaction()` is the only place that says so, and its whole statement is one
     * `!==`. `PlexSyncService:135:NotIdentical` inverts it: a failed transaction is read as
     * a committed page, `pagesFailed` stays 0, and a run that just lost a section's rows to
     * a rolled-back transaction goes on to sweep that section. Deleting rows the server
     * still has, because nothing re-stamped them.
     *
     * The existing lock test is the mirror image (a pass with nothing to commit must not
     * fail a page), and it cannot see this: it is built so no transaction is ever opened.
     * This one opens one, an episode page with an item in it, and refuses it.
     */
    public function testAFailedPageWriteMarksThePageUnfetchedSoTheSweepIsSkipped(): void
    {
        $file = '/media/Show300/S01/s01e01.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $episode = [
            'ratingKey'            => 800,
            'type'                 => 'episode',
            'title'                => 'Episode 1',
            'parentRatingKey'      => 700,
            'grandparentRatingKey' => 600,
            'parentIndex'          => 1,
            'index'                => 1,
            'Media'                => [['id' => 1, 'Part' => [['id' => 9001, 'file' => $file]]]],
        ];

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'title' => 'Shows', 'Location' => [['id' => 1, 'path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(
                $type === 4 ? ['items' => [$episode], 'total' => 1] : ['items' => [], 'total' => 0],
            ),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        // Every write transaction is refused, as if another writer held the lock.
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturn(null);

        $stats = $this->syncConnection($this->service($api, null, $transaction), $this->plexConnection(), false);

        self::assertGreaterThan(0, $stats->getPagesFailed(), 'a refused page write counts as a failed page');
        self::assertSame(0, $stats->getSwept(), 'and a run with a failed page never sweeps');
        self::assertSame(
            1,
            (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'),
            'the stale row survives — nothing this run wrote is evidence it is gone',
        );
    }

    /**
     * The force pass's watermark default. `PlexSyncService:293:FalseValue` flips
     * `$respectWatermark = false` to `true`, so every caller that takes the default. The
     * whole-connection sync. Starts skipping sections whose stored watermark still
     * matches Plex's. A force refresh would then walk nothing on an unchanged server and
     * report a clean, successful, entirely empty run.
     *
     * Both epochs and the uuid match here, which is exactly what makes the plain-scan gate
     * skip; the default pass must walk anyway.
     */
    public function testTheDefaultPassIgnoresAMatchingWatermarkAndWalksAnyway(): void
    {
        $this->seedState(1, new MediaServerLibraryState('1', 'uuid-a', 'Movies', 'movie', 1000, 900, 1000));

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            $this->overlappingSectionWithWatermark(1000, 900, 'uuid-a'),
        ]));
        $api->expects(self::atLeastOnce())->method('getSectionItems')
            ->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        // Only the connection is passed: every other argument is the declared default.
        $stats = $this->syncConnection($this->service($api), $this->plexConnection());

        self::assertSame(0, $stats->getSectionsFresh(), 'the default pass does not consult the watermark');
        self::assertSame(1, $stats->getSwept(), 'so it walks the section and sweeps it');
    }

    /**
     * A music-only pass has nothing for the targeted path. It routes `movie` and `show`
     * only. So it must go straight to the section walk.
     *
     * Kills `PlexSyncService:266:LogicalAnd` (`$targetedAllowed && hasTargeted()` →
     * `||`), which lets a music-only pass target the very show titles the mode was asked
     * to leave alone.
     */
    public function testAMusicOnlyPassNeverTakesTheTargetedPath(): void
    {
        $this->seedTitleChain(20, '/media/Show A', '/media/Show A/S01/s01e01.mkv', 1234);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', 1, 777, 'series', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->artistSection()]));
        $api->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->expects(self::never())->method('getMetadata');
        $api->expects(self::never())->method('getAllLeaves');

        $stats = $this->syncScopedForPaths(
            $this->scopedService($api),
            ['/media/Show A'],
            sweep: false,
            musicSections: MusicSectionMode::Only,
        )['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(0, $stats->getTitles(), 'a music-only pass decorates no show');
    }

    /**
     * A title that was both walked and swept reaches the merge exactly once, as a list.
     *
     * `PlexSyncService:532:UnwrapArrayUnique` and `:532:UnwrapArrayValues` sit on
     * `array_values(array_unique(array_merge(touched, swept)))`. Neither could be seen
     * before, because no test produced a title in BOTH sets, and the merge is the
     * expensive tail of every sync, so a duplicated scope re-materializes canonical
     * columns for the same title twice on every run that sweeps anything it touched.
     */
    public function testATitleThatWasBothWalkedAndSweptMergesOnceAsAList(): void
    {
        // Title 300 is in the listing (touched) AND carries a second, un-restamped
        // satellite row in the same section (swept).
        $this->seedEpisodeChain(300, '/media/Show300', '/media/Show300/S01/s01e01.mkv', 1, 1);
        // A second season the walk's listing no longer carries. Its satellite row is the
        // one this run sweeps, while season 1's is re-stamped by the walk itself.
        // ONE handle: `db()` opens a fresh SQLite3 connection per call, and
        // `lastInsertRowID()` on a second one answers 0.
        $db = $this->db();
        $db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES (300, 2, '{$this->old}', '{$this->old}')");
        $goneVolumeId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$goneVolumeId}, 1, 'plex', 1, 4242, '{$this->old}', '{$this->old}')");

        $episode = [
            'ratingKey'            => 800,
            'type'                 => 'episode',
            'title'                => 'Episode 1',
            'parentRatingKey'      => 700,
            'grandparentRatingKey' => 600,
            'parentIndex'          => 1,
            'index'                => 1,
            'Media'                => [['id' => 1, 'Part' => [['id' => 9001, 'file' => '/media/Show300/S01/s01e01.mkv']]]],
        ];

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'title' => 'Shows', 'Location' => [['id' => 1, 'path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(
                $type === 4 ? ['items' => [$episode], 'total' => 1] : ['items' => [], 'total' => 0],
            ),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $mergedScopes = [];
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(
            function (array $ids) use (&$mergedScopes): Result {
                // Narrowed at the boundary rather than annotated: the production signature
                // is list<int>, and the assertion below is about de-duplication and keying.
                $mergedScopes[] = array_values(array_map(Cast::toInt(...), $ids));
                return Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test');
            },
        );

        $this->syncConnection($this->service($api, $merge), $this->plexConnection(), false, null, true);

        self::assertCount(1, $mergedScopes);
        $scope = $mergedScopes[0];
        self::assertContains(300, $scope, 'the title was both decorated and swept');
        self::assertSame(
            array_values(array_unique($scope)),
            $scope,
            'the merge scope is a de-duplicated list — no title merges twice, and it is keyed 0..n',
        );
    }

    // Watermark gate

    /** An owed read's library mark is the section listing's stamp trio, at no request beyond the listing. */
    public function testTheLibraryMarkIsTheSectionListingsStamps(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->expects(self::once())->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSectionWithWatermark(1000, 900, 'uuid-a')]));
        $api->expects(self::never())->method('getSectionItems');
        $service = $this->service($api);
        $sync = new MediaServerSync($this->pipelines[$service], new MediaServerAdapters(['plex' => $service]), self::createStub(LoggerInterface::class));

        $marks = $sync->libraryMarks($this->plexConnection(), ['/media/Movie']);

        self::assertSame(['1' => ['mark' => 'uuid-a|1000|900|1000|900', 'scan' => '900', 'title_paths' => ['/media/Movie'], 'walked_through' => null, 'walked_mark' => '', 'state_read' => true]], $marks, "The scan stamp is the section's scannedAt, and no walk stored a scan time.");
    }

    public function testFreshSectionIsSkippedAndMergeIsNotRun(): void
    {
        // Pre-seed a stored watermark equal to what Plex will report → the plain-scan
        // gate must skip the walk entirely, and (nothing walked) the merge is skipped.
        $section = $this->overlappingSectionWithWatermark(1000, 900, 'uuid-a');
        $this->seedState(1, $this->reportedState($section));
        $section['title'] = 'Cinema';

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->expects(self::never())->method('getSectionItems');

        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::never())->method('mergeTitles');

        $stats = $this->syncConnection($this->service($api, $merge), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame(1, $stats->getSectionsFresh());
        self::assertSame(0, $stats->getTitles());
        self::assertSame('Cinema', $this->scalar('SELECT title FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'));
    }

    public function testWatermarkAdvancesOnFirstScanThenSecondScanSkips(): void
    {
        $section = $this->overlappingSectionWithWatermark(1000, 900, 'uuid-a');

        // First plain scan: no stored watermark → the section is walked (empty page) and
        // its watermark is stored.
        $api1 = self::createStub(PlexApiClient::class);
        $api1->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api1->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $stats1 = $this->syncConnection($this->service($api1), $this->plexConnection(), false, ['/media'], false, true);
        self::assertSame(0, $stats1->getSectionsFresh());
        self::assertSame(1000, (int) $this->db()->querySingle('SELECT remote_updated_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'));

        // Second plain scan, nothing changed in Plex → the section is skipped as fresh.
        $api2 = $this->createMock(PlexApiClient::class);
        $api2->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api2->expects(self::never())->method('getSectionItems');
        $stats2 = $this->syncConnection($this->service($api2), $this->plexConnection(), false, ['/media'], false, true);
        self::assertSame(1, $stats2->getSectionsFresh());
    }

    public function testChangedWatermarkForcesWalk(): void
    {
        // Stored watermark is older than what Plex now reports → not fresh → must walk.
        $this->seedState(1, new MediaServerLibraryState('1', 'uuid-a', 'Movies', 'movie', 1000, 900, 1000));

        $section = $this->overlappingSectionWithWatermark(2000, 1900, 'uuid-a');
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->expects(self::atLeastOnce())->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame(0, $stats->getSectionsFresh());
        self::assertSame(2000, (int) $this->db()->querySingle('SELECT remote_updated_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'));
    }

    public function testUuidMismatchForcesWalkEvenWhenEpochsMatch(): void
    {
        // Same epoch tuple but a different uuid (Plex reused the section key for a new
        // library) → treated as never-synced → must walk.
        $this->seedState(1, new MediaServerLibraryState('1', 'uuid-old', 'Movies', 'movie', 1000, 900, 1000));

        $section = $this->overlappingSectionWithWatermark(1000, 900, 'uuid-new');
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->expects(self::atLeastOnce())->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame(0, $stats->getSectionsFresh());
        self::assertSame('uuid-new', $this->scalar("SELECT uuid FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1"));
    }

    /**
     * A plain scan of a TV section whose stamps moved reads again only the show whose episode
     * count went up, in place of a walk of every show and episode of the section, stores the
     * section's new stamps, and keeps the time of the last full walk. On lab guest 648 on
     * 2026-11-30 a section of 1,001 shows was walked in full for one new episode.
     */
    public function testAPlainScanReadsOnlyTheShowWhoseEpisodeCountWentUp(): void
    {
        $this->withRuntime = true;
        $this->seedEpisodeChain(11, '/media/ShowA', '/media/ShowA/S01/a1.mkv', 1, 1);
        $this->seedEpisodeChain(12, '/media/ShowB', '/media/ShowB/S01/b1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->showSectionApi($phase, $types, $leavesOf);

        // The first plain scan has no stored stamps, so it walks the section and stores them.
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        self::assertContains(4, $types, 'probe: the first scan walked the episodes');
        $walkedAt = $this->scalar('SELECT last_walked_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1');
        self::assertSame(1000, (int) $this->db()->querySingle('SELECT remote_updated_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'));

        // Show A gets a second episode, in Tabularr and in Plex, and the section's stamps move.
        $db = $this->db();
        $db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) SELECT id, 11, 2, '2099-01-01 00:00:00', '2099-01-01 00:00:00' FROM media_volumes WHERE media_title_id = 11");
        $entryId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_items (media_title_id, part_number, created_at, updated_at) VALUES (11, 1, '2099-01-01 00:00:00', '2099-01-01 00:00:00')");
        $itemId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$itemId}, 11, 1, '2099-01-01 00:00:00')");
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$itemId}, '/media/ShowA/S01/a2.mkv', 'a2.mkv', 'mkv', 1, 1, '2099-01-01 00:00:00')");
        $phase = 2;
        $types = [];
        $leavesOf = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame([2], array_values(array_unique($types)), 'Only the list of shows is read, not the episodes or seasons of the section.');
        self::assertSame([600], $leavesOf, 'Only the show whose count went up is read again.');
        self::assertSame(1, (int) $this->db()->querySingle("SELECT COUNT(*) FROM mediaserver_files f JOIN media_files mf ON mf.id = f.media_file_id WHERE mf.file_path = '/media/ShowA/S01/a2.mkv'"), 'The new episode is decorated.');
        self::assertSame(2000, (int) $this->db()->querySingle('SELECT remote_updated_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'), 'The section\'s new stamps are stored.');
        self::assertSame($walkedAt, $this->scalar('SELECT last_walked_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'), 'The time of the last full walk stays.');
    }

    /**
     * A show whose episode Plex updated since the section's stored stamp is read again although
     * its count did not change, because Plex may have matched it since, which gives values a
     * plain scan fills.
     */
    public function testAPlainScanReadsAShowWhoseEpisodePlexUpdated(): void
    {
        $this->withRuntime = true;
        $this->seedEpisodeChain(11, '/media/ShowA', '/media/ShowA/S01/a1.mkv', 1, 1);
        $this->seedEpisodeChain(12, '/media/ShowB', '/media/ShowB/S01/b1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->showSectionApi($phase, $types, $leavesOf, [['ratingKey' => 810, 'type' => 'episode', 'grandparentRatingKey' => 610]]);
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        $phase = 3;
        $types = [];
        $leavesOf = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame([2], array_values(array_unique($types)));
        self::assertSame([610], $leavesOf, 'Only the show whose episode Plex updated is read again.');
    }

    /**
     * Plex's scan of one folder moves only the section's `contentChangedAt`, so its `updatedAt`
     * stays as it was hours ago, and a check that asked for the episodes Plex updated since that
     * stamp would read again every show any check read since. The check asks from the newest
     * change the last check saw instead, with the same margin, which lab guest 650 needed on
     * 2026-12-01, where a check read 86 shows for one changed show.
     */
    public function testASecondCheckReadsOnlyWhatPlexChangedAfterTheFirst(): void
    {
        $this->withRuntime = true;
        $this->seedEpisodeChain(11, '/media/ShowA', '/media/ShowA/S01/a1.mkv', 1, 1);
        $this->seedEpisodeChain(12, '/media/ShowB', '/media/ShowB/S01/b1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->showSectionApi($phase, $types, $leavesOf, [
            ['ratingKey' => 810, 'type' => 'episode', 'grandparentRatingKey' => 610, 'updatedAt' => 2100],
            ['ratingKey' => 800, 'type' => 'episode', 'grandparentRatingKey' => 600, 'updatedAt' => 2900],
        ]);
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        $phase = 3;
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        sort($leavesOf);
        self::assertSame([600, 610], $leavesOf, 'probe: the first check read both shows Plex updated');
        $phase = 5;
        $types = [];
        $leavesOf = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame([2], array_values(array_unique($types)), 'The section is checked, not walked.');
        self::assertSame([600], $leavesOf, 'Only the show Plex updated within the margin before the last check\'s newest change is listed, and it is read again because Plex gave its episode no stamp when the check read it.');
    }

    /**
     * A Library Scan checks a Plex TV section twice, in its pass over Plex and again in the pass
     * that reads the titles the scan changed, and Plex can move the section's stamps in between,
     * as it does while it works through files it noticed. The second check asks from the first
     * check's newest change less a margin, so it lists again the episodes Plex updated in that
     * margin, but it reads none of their shows, because Tabularr stored each episode's stamp
     * when the first check read the show, and Plex lists the same stamps. On lab guest 650 on
     * 2026-12-01 the second check read 36 shows again in every scan.
     */
    public function testASecondCheckReadsNoShowTheFirstReadAtTheStampPlexStillLists(): void
    {
        $this->withRuntime = true;
        $this->seedEpisodeChain(11, '/media/ShowA', '/media/ShowA/S01/a1.mkv', 1, 1);
        $this->seedEpisodeChain(12, '/media/ShowB', '/media/ShowB/S01/b1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->showSectionApi($phase, $types, $leavesOf, [
            ['ratingKey' => 810, 'type' => 'episode', 'grandparentRatingKey' => 610, 'updatedAt' => 2100],
            ['ratingKey' => 800, 'type' => 'episode', 'grandparentRatingKey' => 600, 'updatedAt' => 2900],
        ], leavesCarryStamps: true);
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        $phase = 3;
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        sort($leavesOf);
        self::assertSame([600, 610], $leavesOf, 'probe: the first check read both shows Plex updated');
        $phase = 5;
        $types = [];
        $leavesOf = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame([2], array_values(array_unique($types)), 'The section is checked, not walked.');
        self::assertSame([], $leavesOf, 'No show is read again, because Plex changed nothing in it since the first check read it.');
        self::assertSame(3000, (int) $this->db()->querySingle('SELECT remote_content_changed_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'), 'The section\'s new stamps are stored.');
    }

    /**
     * A show whose episode Plex updated again after the check read it is read once more, because
     * the stamp Plex lists is newer than the one Tabularr stored.
     */
    public function testACheckReadsAShowWhoseEpisodePlexUpdatedAfterTheLastRead(): void
    {
        $this->withRuntime = true;
        $this->seedEpisodeChain(11, '/media/ShowA', '/media/ShowA/S01/a1.mkv', 1, 1);
        $this->seedEpisodeChain(12, '/media/ShowB', '/media/ShowB/S01/b1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->showSectionApi($phase, $types, $leavesOf, [
            ['ratingKey' => 810, 'type' => 'episode', 'grandparentRatingKey' => 610, 'updatedAt' => 2100],
            ['ratingKey' => 800, 'type' => 'episode', 'grandparentRatingKey' => 600, 'updatedAt' => 2900],
        ], leavesCarryStamps: true);
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        $phase = 3;
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        // Tabularr read episode 800 a second before Plex gave it the stamp it lists now.
        $this->db()->exec("UPDATE mediaserver_entries SET remote_updated_at = '" . DbClock::fromTimestamp(2899) . "' WHERE connection_id = 1 AND remote_id = '800'");
        $phase = 5;
        $types = [];
        $leavesOf = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame([600], $leavesOf, 'The show whose episode Plex stamped after the stored stamp is read again.');
    }

    /**
     * A Library Scan that runs its passes in lanes checks a Plex TV section in its lane over Plex
     * and again in the pass that reads the titles the scan changed. When Plex's stamps of the
     * section are still the ones the first check stored, the second check runs only because
     * Tabularr tracked a file since the last full walk, such as a subtitle file, and Plex changed
     * nothing the first check did not read, so the second check asks from the first check's
     * newest change without the margin and reads no show again. The first check's read stored
     * no newer stamp of an episode it already held, because a plain scan does not refresh a row,
     * so without the rule the second check read again every show Plex changed in the margin, 10
     * shows twice on lab guest 672 on 2026-12-01.
     */
    public function testASecondCheckOfAnUnchangedSectionReadsNoShowTheFirstRead(): void
    {
        $this->withRuntime = true;
        $this->seedEpisodeChain(11, '/media/ShowA', '/media/ShowA/S01/a1.mkv', 1, 1);
        $this->seedEpisodeChain(12, '/media/ShowB', '/media/ShowB/S01/b1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->showSectionApi($phase, $types, $leavesOf, [
            ['ratingKey' => 810, 'type' => 'episode', 'grandparentRatingKey' => 610, 'updatedAt' => 2100],
            ['ratingKey' => 800, 'type' => 'episode', 'grandparentRatingKey' => 600, 'updatedAt' => 2900],
        ], leavesCarryStamps: true);
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        $phase = 3;
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        sort($leavesOf);
        self::assertSame([600, 610], $leavesOf, 'probe: the first check read both shows Plex updated');
        // Tabularr held episode 800 at an older stamp, which the first check's read left as it was.
        $this->db()->exec("UPDATE mediaserver_entries SET remote_updated_at = '" . DbClock::fromTimestamp(2899) . "' WHERE connection_id = 1 AND remote_id = '800'");
        // The scan tracked a subtitle file of show B after the first check, so the section is checked again.
        $itemId = (int) $this->db()->querySingle('SELECT id FROM media_items WHERE media_title_id = 12 LIMIT 1');
        $this->db()->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$itemId}, '/media/ShowB/S01/b1.en.srt', 'b1.en.srt', 'srt', 1, 1, '2099-01-01 00:00:00')");
        $types = [];
        $leavesOf = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame([2], array_values(array_unique($types)), 'The section is checked, not walked.');
        self::assertSame([], $leavesOf, 'No show is read again, because Plex changed nothing since the first check read the section.');
        self::assertSame(2900, (int) $this->db()->querySingle('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'), 'The stored newest change stays the one the first check saw, although the second check listed no episode.');
    }

    /**
     * A show Plex added since the last walk is found and read although Tabularr holds no row of
     * it and Plex's list of shows gives no folder, because a batch read of the shows Plex added
     * gives their folders.
     */
    public function testAPlainScanReadsAShowPlexAddedSinceTheLastWalk(): void
    {
        [$types, $leavesOf] = $this->scanAfterShowCArrives(1950);

        self::assertSame([2], array_values(array_unique($types)), 'Only the list of shows is read, not the episodes or seasons of the section.');
        self::assertSame([620], $leavesOf, 'Only the show Plex added is read.');
        self::assertSame(1, (int) $this->db()->querySingle("SELECT COUNT(*) FROM mediaserver_files f JOIN media_files mf ON mf.id = f.media_file_id WHERE mf.file_path = '/media/ShowC/S01/c1.mkv'"), 'The new show\'s episode is decorated.');
    }

    /**
     * When Tabularr starts to track the folder of a show Plex listed long ago, no listing names
     * that show as changed, so the section is walked in full to find it.
     */
    public function testAPlainScanWalksInFullForATitleNoListedShowStandsFor(): void
    {
        [$types] = $this->scanAfterShowCArrives(100);

        self::assertContains(4, $types, 'The episodes of the whole section are walked.');
        self::assertSame(1, (int) $this->db()->querySingle("SELECT COUNT(*) FROM mediaserver_files f JOIN media_files mf ON mf.id = f.media_file_id WHERE mf.file_path = '/media/ShowC/S01/c1.mkv'"), 'The show\'s episode is decorated.');
    }

    /**
     * Reading shows one at a time costs more than a walk once they are many, so the section is
     * walked in full when reading the shows that changed costs more by the same measured costs
     * a scan's choice between reading titles and walking their libraries uses. Ten shows whose
     * count went up hold less than half of the section's episodes here, which the check would
     * read one by one without the rule.
     */
    public function testAPlainScanWalksInFullWhenReadingTheChangedShowsCostsMore(): void
    {
        $this->withRuntime = true;
        $keys = range(600, 609);
        foreach ($keys as $i => $key) {
            $this->seedEpisodeChain(20 + $i, '/media/Show' . $key, '/media/Show' . $key . '/S01/e1.mkv', 1, 1);
        }
        $this->seedEpisodeChain(40, '/media/ShowZ', '/media/ShowZ/S01/z1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->manyShowsApi($phase, $types, $leavesOf, $keys);
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        self::assertContains(4, $types, 'probe: the first scan walked the episodes');
        $phase = 2;
        $types = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertContains(4, $types, 'The episodes of the whole section are walked.');
        self::assertSame([], $leavesOf, 'No show is read one at a time.');
    }

    /**
     * A Plex with one TV section of the shows `$keys`, each with one episode Tabularr tracks at
     * `/media/Show<key>/S01/e1.mkv`, and show Z (690), which holds 700 episodes in Plex of which
     * Tabularr tracks one. Phase 2 raises the count of each show of `$keys` to 60 and moves the
     * section's stamps. `$types` collects the types of the section listings asked for, and
     * `$leavesOf` the shows read one at a time.
     *
     * @param list<int> $types
     * @param list<int> $leavesOf
     * @param list<int> $keys
     */
    private function manyShowsApi(int &$phase, array &$types, array &$leavesOf, array $keys): PlexApiClient&Stub
    {
        $show = static fn(int $key, string $path, int $count): array => [
            'ratingKey' => $key, 'type' => 'show', 'title' => 'Show ' . $key, 'leafCount' => $count, 'childCount' => 1,
            'updatedAt' => 100, 'librarySectionID' => 1, 'Location' => [['path' => $path]],
        ];
        $episode = static fn(int $show, string $file): array => [
            'ratingKey' => $show + 200, 'type' => 'episode', 'title' => 'Episode 1', 'parentRatingKey' => $show + 100,
            'grandparentRatingKey' => $show, 'parentIndex' => 1, 'index' => 1, 'librarySectionID' => 1,
            'Media' => [['id' => $show + 200, 'Part' => [['id' => $show + 200, 'file' => $file]]]],
        ];
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturnCallback(static function () use (&$phase): Result {
            return Result::successWithArray([[
                'key' => '1', 'type' => 'show', 'title' => 'Shows', 'uuid' => 'uuid-tv',
                'updatedAt' => $phase > 1 ? 2000 : 1000, 'scannedAt' => $phase > 1 ? 1900 : 900, 'contentChangedAt' => $phase > 1 ? 2000 : 1000,
                'Location' => [['id' => 1, 'path' => '/media']],
            ]]);
        });
        $api->method('getSectionItems')->willReturnCallback(static function (string $b, string $t, string $k, int $type) use (&$phase, &$types, $keys, $show, $episode): Result {
            $types[] = $type;
            $items = match ($type) {
                // Show Z holds 700 episodes in Plex, of which Tabularr tracks one, and its count never moves.
                2 => [...array_map(static fn(int $key): array => ['Location' => null] + $show($key, '/media/Show' . $key, $phase === 2 ? 60 : 1), $keys), ['Location' => null] + $show(690, '/media/ShowZ', 700)],
                3 => array_map(static fn(int $key): array => ['ratingKey' => $key + 100, 'type' => 'season', 'index' => 1, 'parentRatingKey' => $key], [...$keys, 690]),
                4 => [...array_map(static fn(int $key): array => $episode($key, '/media/Show' . $key . '/S01/e1.mkv'), $keys), $episode(690, '/media/ShowZ/S01/z1.mkv')],
                default => [],
            };

            return Result::successWithArray(['items' => $items, 'total' => count($items)]);
        });
        $api->method('getSectionItemsUpdatedSince')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));
        $api->method('getMetadata')->willReturnCallback(static function (string $b, string $t, int $ratingKey) use (&$leavesOf): Result {
            $leavesOf[] = $ratingKey;

            return Result::success('item not found for ratingKey ' . $ratingKey, LogLevel::Debug);
        });

        return $api;
    }

    /**
     * Walks the section of {@see showSectionApi()} once, then gives Tabularr a new title at
     * show C's folder and runs a plain scan in phase 4, where Plex lists show C as last updated
     * at `$showCUpdatedAt`.
     *
     * @return array{list<int>, list<int>} the listing types and the shows read one at a time on the second scan
     */
    private function scanAfterShowCArrives(int $showCUpdatedAt): array
    {
        $this->withRuntime = true;
        $this->seedEpisodeChain(11, '/media/ShowA', '/media/ShowA/S01/a1.mkv', 1, 1);
        $this->seedEpisodeChain(12, '/media/ShowB', '/media/ShowB/S01/b1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->showSectionApi($phase, $types, $leavesOf, [], $showCUpdatedAt);
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        $this->seedEpisodeChain(13, '/media/ShowC', '/media/ShowC/S01/c1.mkv', 1, 1);
        $this->db()->exec("UPDATE media_files SET created_at = '2099-01-01 00:00:00' WHERE file_path = '/media/ShowC/S01/c1.mkv'");
        $phase = 4;
        $types = [];
        $leavesOf = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        return [$types, $leavesOf];
    }

    /**
     * Scan & Update refreshes what earlier scans filled, so it still walks a Plex TV section in
     * full, as it did before the check of each show.
     */
    public function testScanAndUpdateStillWalksAPlexTvSectionInFull(): void
    {
        $this->withRuntime = true;
        $this->seedEpisodeChain(11, '/media/ShowA', '/media/ShowA/S01/a1.mkv', 1, 1);
        $this->seedEpisodeChain(12, '/media/ShowB', '/media/ShowB/S01/b1.mkv', 1, 1);
        $phase = 1;
        $types = [];
        $leavesOf = [];
        $api = $this->showSectionApi($phase, $types, $leavesOf);
        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);
        $phase = 2;
        $types = [];

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], true, false);

        self::assertContains(4, $types, 'The episodes of the whole section are walked.');
    }

    /**
     * A Plex with one TV section of two shows, A (rating key 600) and B (610), each with one
     * episode in phase 1, where phase 2 gives show A a second episode and moves the section's
     * stamps. Phase 3 moves the stamps alone, and the episodes Plex updated since then are
     * `$updated`, those of them updated after the moment asked about. Phase 4 adds show C (620)
     * with one episode, which Plex last updated at `$showCUpdatedAt`. Phase 5 moves only the
     * section's `contentChangedAt`, as Plex's scan of one folder does, and Plex lists the
     * episodes of `$updated` again. `$types` collects the types of the section listings asked for, and
     * `$leavesOf` the shows whose episodes are read one show at a time.
     *
     * @param list<int> $types
     * @param list<int> $leavesOf
     * @param list<array<string, mixed>> $updated
     */
    private function showSectionApi(int &$phase, array &$types, array &$leavesOf, array $updated = [], int $showCUpdatedAt = 1950, bool $leavesCarryStamps = false): PlexApiClient&Stub
    {
        // From phase 3 on, an episode of `$updated` carries the stamp Plex lists it with when
        // `$leavesCarryStamps` says so, as Plex gives it in every listing of the episode.
        $stamps = [];
        foreach ($leavesCarryStamps ? $updated : [] as $item) {
            $stamps[Cast::toInt($item['ratingKey'] ?? 0)] = Cast::toInt($item['updatedAt'] ?? 0);
        }
        $episode = static function (int $key, int $show, int $season, int $index, string $file) use (&$phase, $stamps): array {
            return [
                'ratingKey' => $key, 'type' => 'episode', 'title' => 'Episode ' . $index, 'parentRatingKey' => $season,
                'grandparentRatingKey' => $show, 'parentIndex' => 1, 'index' => $index, 'librarySectionID' => 1,
                'Media' => [['id' => $key, 'Part' => [['id' => $key, 'file' => $file]]]],
            ] + ($phase >= 3 && isset($stamps[$key]) ? ['updatedAt' => $stamps[$key]] : []);
        };
        // The closures read the phase by reference, because an arrow function would keep its first value.
        $episodes = static function (int $show) use (&$phase, $episode): array {
            return match (true) {
                $show === 600 && $phase === 2 => [$episode(800, 600, 700, 1, '/media/ShowA/S01/a1.mkv'), $episode(801, 600, 700, 2, '/media/ShowA/S01/a2.mkv')],
                $show === 600 => [$episode(800, 600, 700, 1, '/media/ShowA/S01/a1.mkv')],
                $show === 620 && $phase === 4 => [$episode(820, 620, 720, 1, '/media/ShowC/S01/c1.mkv')],
                $show === 610 => [$episode(810, 610, 710, 1, '/media/ShowB/S01/b1.mkv')],
                default => [],
            };
        };
        $show = static fn(int $key, string $title, string $path, int $count, int $updatedAt = 100): array => [
            'ratingKey' => $key, 'type' => 'show', 'title' => $title, 'leafCount' => $count, 'childCount' => 1,
            'updatedAt' => $updatedAt, 'librarySectionID' => 1, 'Location' => [['path' => $path]],
        ];
        $shows = static function () use (&$phase, $show, $showCUpdatedAt): array {
            $shows = [$show(600, 'Show A', '/media/ShowA', $phase === 2 ? 2 : 1), $show(610, 'Show B', '/media/ShowB', 1)];
            if ($phase === 4) {
                $shows[] = $show(620, 'Show C', '/media/ShowC', 1, $showCUpdatedAt);
            }

            return $shows;
        };

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturnCallback(static function () use (&$phase): Result {
            return Result::successWithArray([[
                'key' => '1', 'type' => 'show', 'title' => 'Shows', 'uuid' => 'uuid-tv',
                'updatedAt' => $phase > 1 ? 2000 : 1000, 'scannedAt' => $phase > 1 ? 1900 : 900, 'contentChangedAt' => $phase === 5 ? 3000 : ($phase > 1 ? 2000 : 1000),
                'Location' => [['id' => 1, 'path' => '/media']],
            ]]);
        });
        $api->method('getSectionItems')->willReturnCallback(static function (string $b, string $t, string $k, int $type) use (&$types, $episodes, $shows): Result {
            $types[] = $type;
            // Plex's list of a section's shows carries no folder, which only a read of a show gives.
            $items = match ($type) {
                4 => [...$episodes(600), ...$episodes(610), ...$episodes(620)],
                3 => [
                    ['ratingKey' => 700, 'type' => 'season', 'index' => 1, 'parentRatingKey' => 600],
                    ['ratingKey' => 710, 'type' => 'season', 'index' => 1, 'parentRatingKey' => 610],
                    ['ratingKey' => 720, 'type' => 'season', 'index' => 1, 'parentRatingKey' => 620],
                ],
                2 => array_map(static fn(array $show): array => ['Location' => null] + $show, $shows()),
                default => [],
            };

            return Result::successWithArray(['items' => $items, 'total' => count($items)]);
        });
        $api->method('getSectionItemsUpdatedSince')->willReturnCallback(static function (string $b, string $t, string $k, int $type, int $since) use (&$phase, $updated): Result {
            $items = $phase === 3 || $phase === 5 ? array_values(array_filter($updated, static fn(array $item): bool => Cast::toInt($item['updatedAt'] ?? PHP_INT_MAX) > $since)) : [];

            return Result::successWithArray(['items' => $items, 'total' => count($items)]);
        });
        $api->method('getMetadataBatch')->willReturnCallback(static function (string $b, string $t, array $keys) use ($shows): Result {
            $byKey = [];
            foreach ($shows() as $item) {
                if (in_array($item['ratingKey'], $keys, true)) {
                    $byKey[$item['ratingKey']] = $item;
                }
            }

            return Result::successWithArray($byKey);
        });
        $api->method('getMetadata')->willReturnCallback(static function (string $b, string $t, int $ratingKey) use ($shows): Result {
            foreach ($shows() as $item) {
                if ($item['ratingKey'] === $ratingKey) {
                    return Result::successWithArray($item);
                }
            }

            return Result::success('item not found for ratingKey ' . $ratingKey, LogLevel::Debug);
        });
        $api->method('getAllLeaves')->willReturnCallback(static function (string $b, string $t, int $ratingKey, int $start) use (&$leavesOf, $episodes): Result {
            if ($start === 0) {
                $leavesOf[] = $ratingKey;
            }
            $items = $start === 0 ? $episodes($ratingKey) : [];

            return Result::successWithArray(['items' => $items, 'total' => count($episodes($ratingKey)), 'section' => '1']);
        });
        $api->method('getChildren')->willReturnCallback(static fn(string $b, string $t, int $ratingKey): Result => Result::successWithArray([
            ['ratingKey' => $ratingKey + 100, 'type' => 'season', 'index' => 1, 'parentRatingKey' => $ratingKey],
        ]));

        return $api;
    }

    public function testFreshWatermarkStillWalksWhenAppTrackedNewFilesSinceLastWalk(): void
    {
        // The section is fresh in PLEX terms (identical reported tuple), but the app
        // started tracking a file under its location AFTER the last walk (a new library
        // path, or a scan registering files Plex indexed long ago). Matched-only
        // decoration happens only during a walk, so the gate must walk anyway. The
        // watermark's "new data only exists when Plex changed" assumption does not
        // cover app-side scope growth.
        $section = $this->overlappingSectionWithWatermark(1000, 900, 'uuid-a');
        $this->seedState(1, $this->reportedState($section)); // last_walked_at = $this->old
        $db = $this->db();
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (7, 1, '2001-01-01 00:00:00', '2001-01-01 00:00:00')");
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (7, '/media/Movie/movie.mkv', 'movie.mkv', 'mkv', 1, 1, '2001-01-01 00:00:00')");
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM media_files'), 'probe: file row landed');
        self::assertSame('/media/Movie/movie.mkv', $this->scalar('SELECT file_path FROM media_files LIMIT 1'), 'probe: path stored');
        self::assertTrue($this->targets()->hasLiveFilesAddedSince('/media', $this->old), 'probe: the growth signal itself');

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->expects(self::atLeastOnce())->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame(0, $stats->getSectionsFresh());
        // The completed walk re-stamps last_walked_at, so the NEXT plain scan is fresh
        // again. The growth signal does not cause perpetual walks.
        self::assertNotSame($this->old, $this->scalar('SELECT last_walked_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'));
    }

    public function testForcePassIgnoresWatermarkButStillAdvancesIt(): void
    {
        // Stored watermark equals what Plex reports (would be "fresh" for a plain scan),
        // but a force pass (respectWatermark=false) walks anyway.
        $section = $this->overlappingSectionWithWatermark(1000, 900, 'uuid-a');
        $this->seedState(1, $this->reportedState($section));

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->expects(self::atLeastOnce())->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        // sweep=true, respectWatermark=false → the force refresh.
        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], true, false);

        self::assertSame(0, $stats->getSectionsFresh());
        // last_walked_at advanced from the seeded $this->old marker.
        self::assertNotSame($this->old, $this->scalar('SELECT last_walked_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'));
    }

    public function testPartialWalkDoesNotAdvanceWatermark(): void
    {
        // A mid-section page failure must leave the watermark unstored so the next scan
        // re-walks the section.
        $section = $this->overlappingSectionWithWatermark(1000, 900, 'uuid-a');
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->method('getSectionItems')->willReturn(Result::runtimeFailure('page fetch failed', LogLevel::Warning)->withCategory('test'));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'));
    }

    public function testVanishedSectionIsPrunedFromRegistry(): void
    {
        // Registry holds sections 1 and 2; Plex now reports only section 1 → section 2's
        // watermark row is pruned (decision 7).
        $this->seedState(1, new MediaServerLibraryState('1', 'uuid-a', 'Movies', 'movie', 1000, 900, 1000));
        $this->seedState(1, new MediaServerLibraryState('2', 'uuid-b', 'Gone', 'movie', 500, 500, 500));
        self::assertSame(2, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_libraries WHERE connection_id = 1'));

        $section = $this->overlappingSectionWithWatermark(1000, 900, 'uuid-a');
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false, ['/media'], false, true);

        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_libraries WHERE connection_id = 1'));
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 2'));
    }

    // Merge scope

    /**
     * The post-walk merge covers the titles this run touched, not every title the
     * connection has ever decorated. Two titles carry mediaserver_titles rows; only one is in
     * the section the walk returns, so only that one may reach mergeTitles().
     */
    public function testMergeIsScopedToTheTitlesTheRunActuallyTouched(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->seedTitleChain(301, '/media/Movie301', '/media/Movie301/movie.mkv');
        // Title 301 was decorated by an earlier run but is NOT in this walk's listing.
        $this->db()->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
             VALUES (301, 1, 'plex', 1, 999, 'movie', '{$this->old}', '{$this->old}')",
        );

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $mergedScopes = [];
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(
            function (array $ids) use (&$mergedScopes): Result {
                $mergedScopes[] = $ids;
                return Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test');
            },
        );

        // sweep: false. A plain pass, so title 301's stale row is not swept and has no
        // other reason to be re-merged.
        $this->syncConnection($this->service($api, $merge), $this->plexConnection(), false, null, false);

        self::assertCount(1, $mergedScopes, 'The merge runs once for the connection.');
        self::assertSame([300], $mergedScopes[0], 'Only the walked title is merged.');
    }

    /**
     * A title losing its rows to the sweep has changed as surely as one that was
     * decorated, so it must be merged too, and it can only be identified BEFORE the
     * deletes run.
     */
    public function testSweptTitlesJoinTheMergeScope(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->seedTitleChain(301, '/media/Movie301', '/media/Movie301/movie.mkv');
        // Title 301 sits in the SAME section this run walks, un-restamped → swept.
        $this->db()->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
             VALUES (301, 1, 'plex', 1, 999, 'movie', '{$this->old}', '{$this->old}')",
        );

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $mergedScopes = [];
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(
            function (array $ids) use (&$mergedScopes): Result {
                $mergedScopes[] = $ids;
                return Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test');
            },
        );

        $this->syncConnection($this->service($api, $merge), $this->plexConnection(), false, null, true);

        self::assertCount(1, $mergedScopes);
        $scope = $mergedScopes[0];
        sort($scope);
        // Title 1 is setUp()'s own stale row, also in section 1. Swept, so also merged.
        self::assertSame([1, 300, 301], $scope, 'The walked title and every swept one merge.');
        self::assertSame(
            0,
            (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 301'),
            'The stale row really was swept.',
        );
    }

    // Item-level editionTitle + producer back-fill (section walk)

    public function testSectionWalkPersistsItemLevelEditionTitle(): void
    {
        // `editionTitle` rides on the ITEM (movie), never on its Media/Part. The old
        // mapper read $part['editionTitle'] and always got null. Seed a matchable movie
        // and feed a listing item carrying the edition at the item level.
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', "Director's Cut")], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        // The producer back-fill batch-fetches full metadata; no producers here.
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(1, $stats->getFiles());
        self::assertSame(
            "Director's Cut",
            $this->scalar("SELECT edition_title FROM mediaserver_files WHERE remote_file_id = 9001"),
        );
    }

    private function rowCount(string $sql): int
    {
        return (int) $this->db()->querySingle($sql);
    }

    public function testSectionWalkStoresTheFirstBilledActorsAndAllCrewFromFullMetadata(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $listing = $this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null);
        $listing['Role'] = [['tag' => 'Listing Actor']];
        $actors = [];
        $crew = [];
        $limit = SettingsRegistry::PLEX_CAST_LIMIT;
        for ($i = 0; $i < $limit + 5; $i++) {
            $actors[] = ['tag' => 'Actor ' . $i, 'tagKey' => 'actor-' . $i, 'thumb' => 'https://metadata-static.plex.tv/' . $i . '.jpg', 'role' => 'Character ' . $i];
        }
        for ($i = 0; $i < 25; $i++) {
            $crew[] = ['tag' => 'Crew ' . $i];
        }
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(['items' => $type === 1 ? [$listing] : [], 'total' => $type === 1 ? 1 : 0]),
        );
        $api->expects(self::once())->method('getMetadataBatch')->with(self::anything(), self::anything(), [500], false, false)
            ->willReturn(Result::successWithArray([500 => ['Role' => $actors, 'Director' => $crew, 'Writer' => $crew, 'Producer' => $crew]]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame($limit, $this->rowCount("SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 300 AND role_kind = 'actor'"));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM people WHERE name IN ('Listing Actor', 'Actor {$limit}', 'Actor " . ($limit + 4) . "')"));
        self::assertSame('Character ' . ($limit - 1), $this->scalar("SELECT character_name FROM media_title_people WHERE media_title_id = 300 AND role_kind = 'actor' AND sort_order = " . ($limit - 1)));
        foreach (['director', 'writer', 'producer'] as $role) {
            self::assertSame(25, $this->rowCount("SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 300 AND role_kind = '{$role}'"));
        }
        self::assertSame($limit + 75, $stats->getPeopleLinks());
        self::assertSame($limit + 75, $this->rowCount(
            'SELECT COUNT(*) FROM media_title_people mtp WHERE mtp.media_title_id = 300
                AND mtp.server_connection_id = (SELECT connection_id FROM mediaserver_titles WHERE media_title_id = 300)',
        ), 'Every credit names the Plex connection that wrote it.');
    }

    /**
     * A repeat walk over a library Plex reports unchanged writes no satellite row, credit or
     * person, in a plain scan's pass and in a refreshing one, and the refreshing pass's sweep
     * keeps every row it saw. Triggers count every write the two repeat walks make.
     */
    public function testARepeatWalkOfAnUnchangedLibraryWritesNothing(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $listing = $this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null);
        $listing['Genre'] = [['tag' => 'Drama'], ['tag' => 'War']];
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(['items' => $type === 1 ? [$listing] : [], 'total' => $type === 1 ? 1 : 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([500 => [
            'Role' => [['tag' => 'Lead', 'tagKey' => 'lead', 'role' => 'Hero'], ['tag' => 'Friend', 'tagKey' => 'friend', 'role' => 'Sidekick']],
            'Director' => [['tag' => 'Director']],
            'Rating' => [['image' => 'imdb://image.rating', 'type' => 'audience', 'value' => 7.4]],
            'Genre' => [['tag' => 'Drama'], ['tag' => 'War'], ['tag' => 'History']],
        ]]));
        $service = $this->service($api);
        $this->syncConnection($service, $this->plexConnection(), false);
        $tables = ['mediaserver_titles', 'mediaserver_files', 'media_title_people', 'people'];
        $before = array_map(fn(string $table): int => $this->rowCount("SELECT COUNT(*) FROM {$table}"), $tables);
        self::assertSame([1, 1, 3, 3], $before);
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE rating_imdb = 7.4 AND genres_json = '[\"Drama\",\"War\",\"History\"]'"), 'The pass that first finds a title writes its whole genre list.');

        $this->db()->exec('CREATE TABLE write_count (n INTEGER NOT NULL)');
        $this->db()->exec('INSERT INTO write_count (n) VALUES (0)');
        foreach ($tables as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $this->db()->exec("CREATE TRIGGER count_{$table}_{$event} AFTER {$event} ON {$table} BEGIN UPDATE write_count SET n = n + 1; END");
            }
        }
        foreach ([false, true] as $sweep) {
            $this->clock->advance(60.0);
            $this->syncConnection($service, $this->plexConnection(), false, sweep: $sweep);
        }

        self::assertSame(0, $this->rowCount('SELECT n FROM write_count'));
        self::assertSame($before, array_map(fn(string $table): int => $this->rowCount("SELECT COUNT(*) FROM {$table}"), $tables));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE rating_imdb = 7.4 AND genres_json = '[\"Drama\",\"War\",\"History\"]'"));
    }

    /**
     * A plain walk lists the whole library but fills only the titles under its scope. A title
     * outside it keeps its stored title, labels, genres, ratings and cast, and its full
     * metadata is not even read, until a refreshing pass updates it.
     */
    public function testAPlainWalkFillsItsScopeAndLeavesEveryOtherTitleToARefresh(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->seedTitleChain(301, '/media/Movie301', '/media/Movie301/movie.mkv');
        $server = new class {
            public string $version = 'Old';
            /** @var array<int, int> */
            public array $requested = [];
        };
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(function (string $b, string $t, string $k, int $type) use ($server): Result {
            $version = $server->version;
            $items = [];
            foreach ([500 => 300, 501 => 301] as $key => $titleId) {
                $item = $this->movieItemWithFile($key, "/media/Movie{$titleId}/movie.mkv", null);
                $item['title'] = "{$version} {$titleId}";
                $item['Genre'] = [['tag' => "{$version} One"], ['tag' => "{$version} Two"]];
                $items[] = $item;
            }

            return Result::successWithArray(['items' => $type === 1 ? $items : [], 'total' => $type === 1 ? 2 : 0]);
        });
        $batch = static function (string $b, string $t, array $keys) use ($server): Result {
            $version = $server->version;
            $out = [];
            foreach ($keys as $rawKey) {
                $key = \App\Core\Utils\Cast::toInt($rawKey);
                $server->requested[] = $key;
                $out[$key] = [
                    'Role' => [['tag' => "{$version} Lead {$key}", 'tagKey' => "{$version}-{$key}", 'role' => 'Hero']],
                    'Genre' => [['tag' => "{$version} One"], ['tag' => "{$version} Two"], ['tag' => "{$version} Three"]],
                    'Label' => [['tag' => "{$version} Label"]],
                    'Rating' => [['image' => 'imdb://image.rating', 'type' => 'audience', 'value' => $version === 'Old' ? 6.1 : 8.2]],
                ];
            }

            return Result::successWithArray($out);
        };
        $api->method('getMetadataBatch')->willReturnCallback($batch);
        $service = $this->service($api);
        $state = fn(int $titleId): array => array_values((array) $this->db()->querySingle(
            "SELECT t.title, t.genres_json, t.labels_json, t.rating_imdb, (SELECT GROUP_CONCAT(p.name) FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = {$titleId}) AS cast_names FROM mediaserver_titles t WHERE t.media_title_id = {$titleId}",
            true,
        ));
        $this->syncConnection($service, $this->plexConnection(), false);
        $server->version = 'New';
        $server->requested = [];
        $this->clock->advance(60.0);

        $this->syncConnection($service, $this->plexConnection(), false, scopePaths: ['/media/Movie300'], sweep: false);

        self::assertSame(['New 300', '["New One","New Two","New Three"]', '["New Label"]', 8.2, 'New Lead 500'], $state(300));
        self::assertSame(['Old 301', '["Old One","Old Two","Old Three"]', '["Old Label"]', 6.1, 'Old Lead 501'], $state(301));
        self::assertSame([500], $server->requested, 'Only the title in scope has its full metadata read.');

        $this->clock->advance(60.0);
        $this->syncConnection($service, $this->plexConnection(), false);

        self::assertSame(['New 301', '["New One","New Two","New Three"]', '["New Label"]', 8.2, 'New Lead 501'], $state(301));
    }

    /** @return list<array{string}> */
    public static function creditListingKinds(): array
    {
        return [['movie'], ['show']];
    }

    #[DataProvider('creditListingKinds')]
    public function testFailedFullMetadataBatchKeepsEveryExistingCredit(string $kind): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv', 1234);
        $this->db()->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (7001, 'Existing Person', '{$this->old}', '{$this->old}')");
        foreach (['actor', 'director', 'writer', 'producer'] as $role) {
            $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order, created_at, updated_at) VALUES (300, 7001, '{$role}', 'Existing Character', 7, '{$this->old}', '{$this->old}')");
        }
        $listing = $kind === 'movie' ? $this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null) : $this->showItem(500, 1234);
        $listing['Role'] = [['tag' => 'Listing Actor']];
        $listingType = $kind === 'movie' ? 1 : 2;
        $section = $this->overlappingSection();
        $section['type'] = $kind;
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(['items' => $type === $listingType ? [$listing] : [], 'total' => $type === $listingType ? 1 : 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::runtimeFailure('Batch failed'));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(4, $this->rowCount("SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 300 AND person_id = 7001 AND character_name = 'Existing Character' AND sort_order = 7 AND updated_at = '{$this->old}'"));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM people WHERE name = 'Listing Actor'"));
        self::assertSame(0, $stats->getPeopleLinks());
    }

    public function testThePassCacheUsesPlexKeysAndAcceptsALaterPhoto(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->db()->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES
            (7, 'Same Name', 'first-key', '{$this->old}', '{$this->old}'),
            (3, 'Same Name', 'second-key', '{$this->old}', '{$this->old}')");
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(['items' => $type === 1 ? [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)] : [], 'total' => $type === 1 ? 1 : 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([500 => ['Role' => [
            ['tag' => 'Same Name', 'tagKey' => 'first-key'],
            ['tag' => 'Same Name', 'tagKey' => 'second-key'],
            ['tag' => 'New Spelling', 'tagKey' => 'first-key', 'thumb' => 'https://metadata-static.plex.tv/later.jpg'],
        ]]]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM people'));
        self::assertSame(2, $this->rowCount("SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 300 AND role_kind = 'actor'"));
        self::assertSame('3,7', $this->scalar('SELECT GROUP_CONCAT(person_id) FROM (SELECT person_id FROM media_title_people WHERE media_title_id = 300 ORDER BY person_id)'));
        self::assertSame('https://metadata-static.plex.tv/later.jpg', $this->scalar('SELECT photo_url FROM people WHERE id = 7'));
    }

    /** An actor Plex bills twice, once per character, keeps the first billing and both characters. */
    public function testAnActorListedTwiceKeepsTheFirstBillingAndBothCharacters(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(['items' => $type === 1 ? [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)] : [], 'total' => $type === 1 ? 1 : 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([500 => ['Role' => [
            ['tag' => 'Twin Actor', 'tagKey' => 'twin', 'role' => 'Alice'],
            ['tag' => 'Twin Actor', 'tagKey' => 'twin', 'role' => 'Beth'],
            ['tag' => 'Second Actor', 'tagKey' => 'second', 'role' => 'Carol'],
        ]]]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(
            'Twin Actor:Alice / Beth:0|Second Actor:Carol:1',
            $this->scalar("SELECT GROUP_CONCAT(p.name || ':' || mtp.character_name || ':' || mtp.sort_order, '|') FROM (SELECT * FROM media_title_people WHERE media_title_id = 300 ORDER BY sort_order) mtp JOIN people p ON p.id = mtp.person_id"),
        );
        self::assertSame(2, $stats->getPeopleLinks());
    }

    public function testTargetedShowSyncStoresPhotosAndCapsTheCastWithoutABatchRequest(): void
    {
        $this->seedTitleChain(20, '/media/Show A', '/media/Show A/S01/s01e01.mkv', 1234);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', 1, 777, 'series', '{$this->old}', '{$this->old}')");
        $item = $this->showItem(777, 1234);
        $item['Role'] = [];
        $limit = SettingsRegistry::PLEX_CAST_LIMIT;
        for ($i = 0; $i < $limit + 5; $i++) {
            $item['Role'][] = ['tag' => 'Actor ' . $i, 'tagKey' => 'actor-' . $i, 'thumb' => 'https://metadata-static.plex.tv/' . $i . '.jpg', 'role' => 'Character ' . $i];
        }
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getAllLeaves')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getMetadata')->with(self::anything(), self::anything(), 777)->willReturn(Result::successWithArray($item));
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::never())->method('getMetadataBatch');

        $this->syncScopedForPaths($this->scopedService($api), ['/media/Show A'], sweep: false);

        $last = $limit - 1;
        self::assertSame($limit, $this->rowCount("SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 20 AND role_kind = 'actor'"));
        self::assertSame('Character ' . $last, $this->scalar('SELECT character_name FROM media_title_people WHERE media_title_id = 20 AND sort_order = ' . $last));
        self::assertSame('https://metadata-static.plex.tv/' . $last . '.jpg', $this->scalar("SELECT photo_url FROM people WHERE mediaserver_person_key = 'actor-{$last}'"));
    }

    public function testSectionWalkBackfillsProducersFromFullMetadata(): void
    {
        // Full metadata supplies the producers absent from the section listing.
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        // Full metadata for the matched title carries the Producer[] the listing lacked.
        $api->expects(self::atLeastOnce())->method('getMetadataBatch')
            ->with(self::anything(), self::anything(), [500])
            ->willReturn(Result::successWithArray([
                500 => ['ratingKey' => 500, 'Producer' => [['tag' => 'Jane Producer'], ['tag' => 'Sam Producer']]],
            ]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(1, $stats->getTitles());
        self::assertSame(
            2,
            (int) $this->db()->querySingle(
                "SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 300 AND role_kind = 'producer'",
            ),
            'Both producers from full metadata are linked to the matched title.',
        );
    }

    public function testSectionWalkProducerBackfillReplacesStaleProducers(): void
    {
        // A producer removed in Plex must not linger. Seed a stale producer link, then
        // sync with full metadata that lists a DIFFERENT producer.
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->db()->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (7001, 'Old Producer', '{$this->old}', '{$this->old}')");
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (300, 7001, 'producer', 0, '{$this->old}', '{$this->old}')");

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([
            500 => ['ratingKey' => 500, 'Producer' => [['tag' => 'New Producer']]],
        ]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        $producers = $this->scalar("SELECT GROUP_CONCAT(p.name) FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = 300 AND mtp.role_kind = 'producer'");
        self::assertSame('New Producer', $producers, 'The stale producer is dropped and only the current one remains.');
    }

    /**
     * Two people whose names differ only by case and who stay apart, such as two bands with
     * different MusicBrainz ids, each keep their own credit. The pass's person cache keys the
     * exact spelling, as the repository's lookup prefers it, so the first spelling the pass
     * meets cannot claim the second.
     */
    public function testThePassPersonCacheKeepsTwoCaseVariantsApart(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->db()->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES
            (7, 'NIGHTMARE', 'mb-jp', '{$this->old}', '{$this->old}'),
            (3, 'Nightmare', 'mb-us', '{$this->old}', '{$this->old}')");

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([
            500 => ['ratingKey' => 500, 'Producer' => [['tag' => 'NIGHTMARE'], ['tag' => 'Nightmare']]],
        ]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(
            '3,7',
            $this->scalar("SELECT GROUP_CONCAT(person_id) FROM (SELECT person_id FROM media_title_people WHERE media_title_id = 300 AND role_kind = 'producer' ORDER BY person_id)"),
        );
        self::assertSame(2, (int) $this->db()->querySingle('SELECT COUNT(*) FROM people'));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function sectionOrders(): iterable
    {
        yield 'lower section walked first' => [['1', '2']];
        yield 'lower section walked last' => [['2', '1']];
    }

    /**
     * One movie in two sections is two Plex items whose casts can differ, as a large library's
     * shows in two sections did. Each replaced the other's cast on every pass and left the
     * replaced people with no credit, so only the item that wins the title writes the people,
     * here the one in the lower section though its rating key is the higher.
     *
     * @param list<string> $sectionOrder
     */
    #[DataProvider('sectionOrders')]
    public function testATitleInTwoSectionsTakesItsPeopleFromTheItemThatWinsTheTitle(array $sectionOrder): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $items = [
            '1' => $this->movieWithCast(600, '/media/Movie300/movie.mkv', [['Shared Actor', 'shared'], ['Only In Low', 'low']]),
            '2' => $this->movieWithCast(500, '/media/Movie300/movie.mkv', [['Shared Actor', 'shared'], ['Only In High', 'high']]),
        ];
        $sections = array_map(fn(string $key): array => ['key' => $key, 'title' => 'Movies ' . $key] + $this->overlappingSection(), $sectionOrder);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray($sections));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(['items' => $type === 1 ? [$items[$k]] : [], 'total' => $type === 1 ? 1 : 0]),
        );
        $api->method('getMetadataBatch')->willReturnCallback(static function (string $b, string $t, array $keys) use ($items): Result {
            $batch = [];
            foreach ($keys as $key) {
                $batch[Cast::toInt($key)] = $items[$key === 600 ? '1' : '2'];
            }
            return Result::successWithArray($batch);
        });

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(
            'Shared Actor|Only In Low',
            $this->scalar("SELECT GROUP_CONCAT(p.name, '|') FROM (SELECT * FROM media_title_people WHERE media_title_id = 300 ORDER BY sort_order) mtp JOIN people p ON p.id = mtp.person_id"),
        );
        self::assertSame([0, 0], [$this->rowCount("SELECT COUNT(*) FROM people WHERE name = 'Only In High'"), $this->unlinkedPeople()]);
        self::assertSame(2, $stats->getPeopleLinks());
    }

    /** The targeted path fetches every rating key of a title and writes the people of the one that wins it. */
    public function testATargetedTitleInTwoSectionsTakesItsPeopleFromTheItemThatWinsTheTitle(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadata')->willReturnCallback(fn(string $b, string $t, int $ratingKey): Result => Result::successWithArray(
            $this->movieWithCast($ratingKey, '/media/Movie300/movie.mkv', [['Actor Of ' . $ratingKey, 'key-' . $ratingKey]]),
        ));
        $run = $this->listingRun();
        $title = $this->targetedMovie([777, 888], [777 => '2']);

        $this->service($api)->syncTargetedTitles($run, [300 => $title], new \App\Connections\Plex\Services\PlexSyncOptions());

        self::assertSame('Actor Of 888', $this->scalar('SELECT p.name FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = 300'));
        self::assertSame([0, 1], [$this->unlinkedPeople(), $run->stats->getPeopleLinks()]);
    }

    /**
     * A movie Plex matched to another work, by a TMDB id the media manager contradicts, writes
     * no people, and the people an earlier pass wrote from it go while a provider's stay.
     */
    public function testAnItemThatMatchedAnotherWorkClearsThePlexCastAndKeepsTheProviders(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->seedManagerTmdbId(300, 1401154);
        $this->db()->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (7001, 'Other Work Actor', '{$this->old}', '{$this->old}'), (7002, 'Provider Actor', '{$this->old}', '{$this->old}')");
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (300, 7001, 'actor', 0, '{$this->old}', '{$this->old}')");
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, provider_connection_id, created_at, updated_at) VALUES (300, 7002, 'actor', 0, 10, '{$this->old}', '{$this->old}')");
        $item = $this->movieWithCast(500, '/media/Movie300/movie.mkv', [['Clannad Movie Actor', 'movie']]);
        $item['Guid'] = [['id' => 'tmdb://16516']];
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(['items' => $type === 1 ? [$item] : [], 'total' => $type === 1 ? 1 : 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([500 => $item]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame('1', $this->scalar("SELECT matched_another_work FROM mediaserver_titles WHERE remote_id = '500'"));
        self::assertSame('Provider Actor', $this->scalar('SELECT GROUP_CONCAT(p.name) FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = 300'));
    }

    /** One of two items in two sections matched another work, so the other writes the people. */
    public function testATitleInTwoSectionsTakesItsPeopleFromTheItemThatMatchedIt(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->seedManagerTmdbId(300, 1401154);
        $items = [
            '1' => $this->movieWithCast(500, '/media/Movie300/movie.mkv', [['Wrong Work Actor', 'wrong']]) + ['Guid' => [['id' => 'tmdb://16516']]],
            '2' => $this->movieWithCast(600, '/media/Movie300/movie.mkv', [['Right Work Actor', 'right']]) + ['Guid' => [['id' => 'tmdb://1401154']]],
        ];
        $sections = array_map(fn(string $key): array => ['key' => $key, 'title' => 'Movies ' . $key] + $this->overlappingSection(), ['1', '2']);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray($sections));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(['items' => $type === 1 ? [$items[$k]] : [], 'total' => $type === 1 ? 1 : 0]),
        );
        $api->method('getMetadataBatch')->willReturnCallback(static function (string $b, string $t, array $keys) use ($items): Result {
            $batch = [];
            foreach ($keys as $key) {
                $batch[Cast::toInt($key)] = $items[$key === 500 ? '1' : '2'];
            }
            return Result::successWithArray($batch);
        });

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame('Right Work Actor', $this->scalar('SELECT GROUP_CONCAT(p.name) FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = 300'));
    }

    /**
     * A credit write SQLite refuses drops the title's people from the pass's cache and runs
     * once more, which resolves the person anew, so the title keeps its cast and nothing warns.
     * The person is deleted from under the pass's cache between two titles, as a sweep, a purge
     * or the merge's clear of a cast that matched another work could.
     */
    public function testACreditWriteThatFailsResolvesItsPeopleAgainAndWritesTheTitle(): void
    {
        foreach ([300, 301, 302] as $titleId) {
            $this->seedTitleChain($titleId, '/media/Movie' . $titleId, '/media/Movie' . $titleId . '/movie.mkv');
        }
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadata')->willReturnCallback(function (string $b, string $t, int $ratingKey): Result {
            if ($ratingKey === 601) {
                $db = $this->db();
                $db->exec('PRAGMA foreign_keys = OFF');
                $db->exec("DELETE FROM media_title_people WHERE person_id IN (SELECT id FROM people WHERE mediaserver_person_key = 'gone')");
                $db->exec("DELETE FROM people WHERE mediaserver_person_key = 'gone'");
            }
            return Result::successWithArray($this->movieWithCast($ratingKey, '/media/Movie' . ($ratingKey - 300) . '/movie.mkv', [['Gone Actor', 'gone']]));
        });
        $logger = new SpyLogger();
        $run = $this->listingRun();

        $this->service($api, logger: $logger)->syncTargetedTitles($run, [
            300 => $this->targetedMovie([600]),
            301 => $this->targetedMovie([601]),
            302 => $this->targetedMovie([602]),
        ], new \App\Connections\Plex\Services\PlexSyncOptions());

        self::assertSame(
            [1, 1, 'gone', 'gone'],
            [
                $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 301'),
                $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 302'),
                $this->scalar('SELECT p.mediaserver_person_key FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = 301'),
                $this->scalar('SELECT p.mediaserver_person_key FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = 302'),
            ],
        );
        self::assertSame(3, $run->stats->getPeopleLinks(), 'every title counts its credit');
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /** @return iterable<string, array{float, bool}> */
    public static function cacheAges(): iterable
    {
        yield 'within the hour' => [SettingsRegistry::PLEX_PERSON_CACHE_SECONDS - 1.0, false];
        yield 'past the hour' => [SettingsRegistry::PLEX_PERSON_CACHE_SECONDS + 1.0, true];
    }

    /**
     * A person the pass resolved an hour ago is read again, which stamps a row the sweep would
     * soon reach. The person's credit is gone by then, because a person a credit names is never
     * stamped for the sweep.
     */
    #[DataProvider('cacheAges')]
    public function testACachedPersonIsResolvedAgainOnlyAfterAnHour(float $secondsLater, bool $stamped): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $this->seedTitleChain(301, '/media/Movie301', '/media/Movie301/movie.mkv');
        $twoDaysAgo = \App\Core\Utils\DbClock::fromTimestamp(time() - 2 * 86400);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadata')->willReturnCallback(function (string $b, string $t, int $ratingKey) use ($secondsLater, $twoDaysAgo): Result {
            if ($ratingKey === 601) {
                $this->clock->advance($secondsLater);
                $this->db()->exec("UPDATE people SET updated_at = '{$twoDaysAgo}' WHERE mediaserver_person_key = 'held'");
                $this->db()->exec("DELETE FROM media_title_people WHERE person_id IN (SELECT id FROM people WHERE mediaserver_person_key = 'held')");
            }
            return Result::successWithArray($this->movieWithCast($ratingKey, '/media/Movie' . ($ratingKey - 300) . '/movie.mkv', [['Held Actor', 'held']]));
        });

        $this->service($api)->syncTargetedTitles($this->listingRun(), [
            300 => $this->targetedMovie([600]),
            301 => $this->targetedMovie([601]),
        ], new \App\Connections\Plex\Services\PlexSyncOptions());

        self::assertSame(!$stamped, $this->scalar("SELECT updated_at FROM people WHERE mediaserver_person_key = 'held'") === $twoDaysAgo);
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE p.mediaserver_person_key = 'held'"));
    }

    /**
     * A title a metadata provider credits keeps that cast through a plain scan's pass, which
     * never refreshes another source's data, and a refreshing pass replaces it with Plex's.
     * Production lost 11 TMDB credits of one series to 10 Plex credits on a plain scan.
     *
     * @param list<string> $expected
     */
    #[DataProvider('passKinds')]
    public function testAPlainPassKeepsAProvidersCastAndARefreshingPassReplacesIt(bool $refreshes, array $expected): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $people = new PeopleRepository($this->createMainDatabase(), new \App\Core\Database\SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        self::assertTrue($people->replaceProviderTitlePeople(300, 9, [
            ['name' => 'Provider Lead', 'role_kind' => 'actor', 'character_name' => 'Lead', 'provider_person_id' => '1', 'provider_photo_path' => ''],
            ['name' => 'Provider Friend', 'role_kind' => 'actor', 'character_name' => 'Friend', 'provider_person_id' => '2', 'provider_photo_path' => ''],
        ], '2026-07-10 00:00:00')->isSuccess());
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadata')->willReturn(Result::successWithArray($this->movieWithCast(600, '/media/Movie300/movie.mkv', [['Plex Lead', 'plex-lead']])));

        $this->service($api)->syncTargetedTitles($this->listingRun(sweep: $refreshes), [300 => $this->targetedMovie([600])], new \App\Connections\Plex\Services\PlexSyncOptions());

        self::assertSame(implode('|', $expected), $this->scalar("SELECT GROUP_CONCAT(name, '|') FROM (SELECT p.name FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id WHERE mtp.media_title_id = 300 ORDER BY p.name)"));
    }

    /** @return iterable<string, array{0: bool, 1: list<string>}> */
    public static function passKinds(): iterable
    {
        yield 'plain scan' => [false, ['Provider Friend', 'Provider Lead']];
        yield 'scan and update' => [true, ['Plex Lead']];
    }

    /**
     * A movie item whose one part is `$filePath`, with a part id of its own and these actors.
     *
     * @param list<array{0: string, 1: string}> $cast each actor's name and Plex key
     * @return array<string, mixed>
     */
    private function movieWithCast(int $ratingKey, string $filePath, array $cast): array
    {
        $item = $this->movieItemWithFile($ratingKey, $filePath, null);
        $item['Media'] = [['id' => $ratingKey, 'Part' => [['id' => $ratingKey * 10, 'file' => $filePath]]]];
        $item['Role'] = array_map(static fn(array $actor): array => ['tag' => $actor[0], 'tagKey' => $actor[1]], $cast);

        return $item;
    }

    /**
     * A resolved movie title for {@see PlexSyncService::syncTargetedTitles()} with these rating
     * keys, each in section 1 unless `$sections` names another.
     *
     * @param list<int> $ratingKeys
     * @param array<int, string> $sections
     * @return array{title: string, kind: string, title_path: string, remote_items: list<array{remote_id: string, library_type: string, remote_library_id: string}>}
     */
    private function targetedMovie(array $ratingKeys, array $sections = []): array
    {
        return [
            'title' => 'Movie', 'kind' => 'movie', 'title_path' => '/media/Movie',
            'remote_items' => array_map(static fn(int $key): array => ['remote_id' => (string) $key, 'library_type' => 'movie', 'remote_library_id' => $sections[$key] ?? '1'], $ratingKeys),
        ];
    }

    /** A Radarr row that holds the title's TMDB id, the reference a Plex item is judged by. */
    private function seedManagerTmdbId(int $titleId, int $tmdbId): void
    {
        $this->db()->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (90, 'radarr-90', 'Radarr', 'radarr')");
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tmdb_id, created_at, updated_at)
            VALUES ({$titleId}, 90, 'radarr', '1', {$tmdbId}, '{$this->old}', '{$this->old}')");
    }

    /** People no title or entry credit names. */
    private function unlinkedPeople(): int
    {
        return $this->rowCount('SELECT COUNT(*) FROM people p
            WHERE NOT EXISTS (SELECT 1 FROM media_title_people mtp WHERE mtp.person_id = p.id)
              AND NOT EXISTS (SELECT 1 FROM media_entry_people mep WHERE mep.person_id = p.id)');
    }

    // Full-metadata enrichment: the columns a listing can never carry
    //
    // Live against Plex 1.43.3, 0 of 100 sampled listing items carried Rating[], Label[]
    // or Collection[], while all 50 keys of one /library/metadata batch did. That is why
    // mediaserver_titles.rating_imdb/rating_tmdb/rating_rt_* were 100% NULL across every row
    // and every `labels` read `[]`.

    public function testEnrichmentFillsTheProviderRatingsTheListingCannotCarry(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        // Rating[] shape copied from a live batch response, including the RT 0–10 → 0–100
        // rescale and the critic/audience split.
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([
            500 => ['ratingKey' => 500, 'Rating' => [
                ['image' => 'imdb://image.rating', 'type' => 'audience', 'value' => 6.8],
                ['image' => 'rottentomatoes://image.rating.rotten', 'type' => 'critic', 'value' => 3.6],
                ['image' => 'rottentomatoes://image.rating.upright', 'type' => 'audience', 'value' => 6.6],
                ['image' => 'themoviedb://image.rating', 'type' => 'audience', 'value' => 6.7],
            ]],
        ]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        $row = $this->row('SELECT rating_imdb, rating_tmdb, rating_rt_critic, rating_rt_audience FROM mediaserver_titles WHERE remote_id = 500');
        self::assertSame(6.8, Cast::toFloatOrNull($row['rating_imdb'] ?? null));
        self::assertSame(6.7, Cast::toFloatOrNull($row['rating_tmdb'] ?? null));
        self::assertSame(36, Cast::toInt($row['rating_rt_critic'] ?? null));
        self::assertSame(66, Cast::toInt($row['rating_rt_audience'] ?? null));
        self::assertSame(1, $stats->getTitlesEnriched());
    }

    public function testEnrichmentFillsLabelsCollectionsAndBothLookupTables(): void
    {
        // mediaserver_collections had 0 rows and every mediaserver_titles.labels_json read '[]', because the
        // numeric tag ids the lookups need exist only on full metadata.
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([
            500 => [
                'ratingKey'  => 500,
                'Label'      => [['id' => 1534744, 'tag' => 'Drama'], ['id' => 1534750, 'tag' => 'Romance']],
                'Collection' => [['id' => 2754940, 'tag' => 'Attack on Titan Collection']],
            ],
        ]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame('["Drama","Romance"]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE remote_id = 500'));
        self::assertSame('["Attack on Titan Collection"]', $this->scalar('SELECT collections_json FROM mediaserver_titles WHERE remote_id = 500'));
        self::assertSame('Drama', $this->scalar('SELECT name FROM mediaserver_labels WHERE remote_tag_id = 1534744'));
        self::assertSame('Attack on Titan Collection', $this->scalar('SELECT name FROM mediaserver_collections WHERE remote_tag_id = 2754940'));
    }

    /**
     * The tag sync reads `labels_json` as which titles carry each Plex label. A walk writes
     * each row from the listing first, which carries no Label[] or Collection[], so the
     * stored lists stay until the enrichment writes them. A batch that fails leaves them as
     * they were, rather than reading as every label and collection removed.
     */
    public function testAFailedEnrichmentBatchKeepsTheStoredLabelsAndCollections(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $batches = [
            Result::successWithArray([500 => [
                'ratingKey'  => 500,
                'Label'      => [['id' => 1534744, 'tag' => 'Drama']],
                'Collection' => [['id' => 2754940, 'tag' => 'Attack on Titan Collection']],
            ]]),
            Result::runtimeFailure('Plex answered 503'),
        ];
        $api->method('getMetadataBatch')->willReturnCallback(static function () use (&$batches): Result {
            return array_shift($batches) ?? Result::runtimeFailure('no more batches');
        });

        $this->syncConnection($this->service($api), $this->plexConnection(), false);
        self::assertSame('["Drama"]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE remote_id = 500'));
        self::assertSame('["Attack on Titan Collection"]', $this->scalar('SELECT collections_json FROM mediaserver_titles WHERE remote_id = 500'));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);
        self::assertSame('["Drama"]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE remote_id = 500'));
        self::assertSame('["Attack on Titan Collection"]', $this->scalar('SELECT collections_json FROM mediaserver_titles WHERE remote_id = 500'));
    }

    /** A walk recounts each label's titles once the enrichment has written them. */
    public function testAWalkRecountsTheTitlesOfEachLabel(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([
            500 => ['ratingKey' => 500, 'Label' => [['id' => 1534744, 'tag' => 'Drama']]],
        ]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame('1', $this->scalar('SELECT title_count FROM mediaserver_labels WHERE remote_tag_id = 1534744'));
    }

    /**
     * Ordering guard. MetadataMergeService reads pt.rating_imdb/rating_tmdb/rating_rt_*
     * into media_titles and rating_rt_audience has NO other source, so enrichment running
     * after the merge would leave every merged rating a full run stale. The producer pass
     * sat after the merge. Harmless only because producers land in
     * media_title_people. Ratings do not have that luxury.
     */
    public function testEnrichmentLandsBeforeTheMergeReadsIt(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([
            500 => ['ratingKey' => 500, 'Rating' => [['image' => 'imdb://image.rating', 'type' => 'audience', 'value' => 7.4]]],
        ]));

        // Read the satellite at the exact moment the merge would read it.
        $ratingAtMergeTime = null;
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(
            function (array $ids) use (&$ratingAtMergeTime): Result {
                $ratingAtMergeTime = $this->scalar('SELECT rating_imdb FROM mediaserver_titles WHERE remote_id = 500');
                return Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test');
            },
        );

        $this->syncConnection($this->service($api, $merge), $this->plexConnection(), false);

        self::assertSame('7.4', $ratingAtMergeTime, 'The merge must see the enriched rating, not a NULL it will re-read next run.');
    }

    public function testCheckFilesFillsPartFlagsFromTheBatchWhichIsTheOnlyRouteThatAnswers(): void
    {
        // The old code threaded checkFiles into the LISTING routes, which Plex ignores.
        // so file_exists/file_accessible were NULL on every row of a large library no matter what the
        // "Verify file existence" checkbox said. Only the metadata batch answers.
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->expects(self::atLeastOnce())->method('getMetadataBatch')
            ->with(self::anything(), self::anything(), [500], true)
            ->willReturn(Result::successWithArray([
                500 => ['ratingKey' => 500, 'Media' => [['id' => 1, 'Part' => [
                    ['id' => 9001, 'file' => '/media/Movie300/movie.mkv', 'exists' => true, 'accessible' => true],
                ]]]],
            ]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), true);

        $row = $this->row('SELECT file_exists, file_accessible FROM mediaserver_files WHERE remote_file_id = 9001');
        self::assertSame(1, Cast::toInt($row['file_exists'] ?? null));
        self::assertSame(1, Cast::toInt($row['file_accessible'] ?? null));
        self::assertSame(1, $stats->getFilesEnriched());
    }

    public function testPartFlagsStayNullWhenCheckFilesIsOff(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        // Even if a payload carried the flags, checkFiles: false must not record them.
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([
            500 => ['ratingKey' => 500, 'Media' => [['id' => 1, 'Part' => [['id' => 9001, 'exists' => true]]]]],
        ]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame([], $this->row('SELECT file_exists FROM mediaserver_files WHERE remote_file_id = 9001 AND file_exists IS NOT NULL'));
        self::assertSame(0, $stats->getFilesEnriched());
    }

    public function testFileTimestampsAreTakenFromTheOwningItemNotHardcodedNull(): void
    {
        // Plex carries no addedAt/updatedAt on Media or Part (verified live), and
        // mapFileData bound literal null. Hence both columns 100% empty.
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $item = $this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null);
        $item['addedAt'] = 1634860800;   // 2021-10-22 00:00:00 UTC
        $item['updatedAt'] = 1634947200; // 2021-10-23 00:00:00 UTC

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$item], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $this->syncConnection($this->service($api), $this->plexConnection(), false);

        $row = $this->row('SELECT remote_added_at, remote_updated_at FROM mediaserver_files WHERE remote_file_id = 9001');
        self::assertSame('2021-10-22 00:00:00', $row['remote_added_at']);
        self::assertSame('2021-10-23 00:00:00', $row['remote_updated_at']);
    }

    /**
     * The leaf pass is the expensive one (more than ten episodes a title), so it must stay
     * off unless asked for, and the walk must not even collect its target list.
     */
    public function testLeafEnrichmentIsOffByDefault(): void
    {
        $this->seedTitleChain(300, '/media/Movie300', '/media/Movie300/movie.mkv');

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => $type === 1
                ? Result::successWithArray(['items' => [$this->movieItemWithFile(500, '/media/Movie300/movie.mkv', null)], 'total' => 1])
                : Result::successWithArray(['items' => [], 'total' => 0]),
        );
        // includeMarkers is the leaf pass's signature: it must never be requested here.
        $api->expects(self::atLeastOnce())->method('getMetadataBatch')
            ->with(self::anything(), self::anything(), self::anything(), false, false)
            ->willReturn(Result::successWithArray([]));

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(0, $stats->getEntriesEnriched());
    }

    /**
     * With the leaf pass ON, intro/credits land on mediaserver_entries. Both columns were 100%
     * NULL across every row: mapMemberData never emitted the keys at all, nothing
     * parsed Marker[], and both getMetadata() call sites hardcoded includeMarkers=false.
     */
    public function testLeafEnrichmentFillsIntroAndCreditsMarkersWhenEnabled(): void
    {
        $file = '/media/Show300/S01/s01e01.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);

        $episode = [
            'ratingKey'            => 800,
            'type'                 => 'episode',
            'title'                => 'Episode 1',
            'parentRatingKey'      => 700,
            'grandparentRatingKey' => 600,
            'parentIndex'          => 1,
            'index'                => 1,
            'Media'                => [['id' => 1, 'Part' => [['id' => 9001, 'file' => $file]]]],
        ];

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'title' => 'Shows', 'Location' => [['id' => 1, 'path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(
                $type === 4 ? ['items' => [$episode], 'total' => 1] : ['items' => [], 'total' => 0],
            ),
        );
        // Only the marker-enabled call answers. Proving the leaf pass, not the title
        // pass, is what fetched it.
        $api->method('getMetadataBatch')->willReturnCallback(
            static fn(string $b, string $t, array $keys, bool $checkFiles = false, bool $includeMarkers = false): Result
                => $includeMarkers
                    ? Result::successWithArray([800 => [
                        'ratingKey' => 800,
                        'Marker'    => [['type' => 'intro'], ['type' => 'credits']],
                    ]])
                    : Result::successWithArray([]),
        );

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false, null, true, false, null, true);

        $row = $this->row('SELECT has_intro_marker, has_credits_marker FROM mediaserver_entries WHERE remote_id = 800');
        self::assertSame(1, Cast::toInt($row['has_intro_marker'] ?? null));
        self::assertSame(1, Cast::toInt($row['has_credits_marker'] ?? null));
        self::assertSame(1, $stats->getEntriesEnriched());
    }

    // A plain scan's music pass reads the tracks under the changed album's artist folder

    /**
     * One changed album Plex has given no id for reads the tracks Plex holds under its artist
     * folder and writes that album alone. The section is never paged, and the folder's other album keeps the rows it
     * had, because its track is outside the scan's scope.
     */
    public function testAPlainScopedPassReadsTheChangedAlbumsArtistFolderAndNeverPagesTheSection(): void
    {
        $changed = '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac';
        $other = '/media/Music/M2M/The Big Room/201 - Everything You Do.flac';
        $this->seedMusicChain(400, '/media/Music/M2M/Shades of Purple', $changed, 1, 1);
        $this->seedMusicChain(401, '/media/Music/M2M/The Big Room', $other, 1, 1);

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::never())->method('getAllLeaves');
        $api->expects(self::once())->method('getSectionTracksUnderFolder')
            ->with(self::anything(), self::anything(), '2', '/media/Music/M2M/')
            ->willReturn(Result::successWithArray(['items' => [
                $this->trackItem(5001, 6001, 7001, 1, 1, $changed),
                $this->trackItem(5002, 6002, 7001, 1, 1, $other),
            ], 'total' => 2]));
        $api->method('getMetadataBatch')->willReturnCallback(fn(string $b, string $t, array $keys): Result => Result::successWithArray(match ($keys) {
            [6001] => [6001 => $this->albumItem(6001, 7001, 'M2M', 'Shades of Purple', 'Atlantic')],
            [7001] => [7001 => $this->artistItem(7001, 'M2M', ['Pop'])],
            default => [],
        }));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Music/M2M/Shades of Purple'], sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $stats->getFiles());
        self::assertSame(1, (int) $this->db()->querySingle("SELECT COUNT(*) FROM mediaserver_files f JOIN media_files m ON m.id = f.media_file_id WHERE m.file_path = '{$changed}'"));
        self::assertSame(0, (int) $this->db()->querySingle("SELECT COUNT(*) FROM mediaserver_files f JOIN media_files m ON m.id = f.media_file_id WHERE m.file_path = '{$other}'"));
        self::assertSame(['Pop'], json_decode(Cast::toString($this->scalar('SELECT genres_json FROM mediaserver_titles WHERE media_title_id = 400')), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * A scope of more albums than the read by artist folder takes, each with the Plex id the last
     * read stored, asks Plex for the albums by id, 200 at a time, and never walks the section or
     * asks about a folder. On a guest with stand-ins, 430 albums of a feed's part walked all
     * every track of the section, about 160 s, where a real Plex 1.43.6 answers 40 albums in
     * 35 to 47 ms.
     */
    public function testAScopeOfManyArtistFoldersReadsTheAlbumsByTheirPlexIds(): void
    {
        $albums = SettingsRegistry::PLEX_ALBUMS_PER_REQUEST + 1;
        $paths = [];
        $tracks = [];
        for ($i = 0; $i < $albums; $i++) {
            $titleId = 1000 + $i;
            $folder = "/media/Music/Artist {$i}/Album {$i}";
            $this->seedMusicChain($titleId, $folder, "{$folder}/01 - Song.flac", 1, 1);
            $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES ({$titleId}, 1, 'plex', 2, " . (60000 + $i) . ", 'album', '{$this->old}', '{$this->old}')");
            $paths[] = $folder;
            $tracks[(string) (60000 + $i)] = $this->trackItem(50000 + $i, 60000 + $i, 70000 + $i, 1, 1, "{$folder}/01 - Song.flac");
        }

        $asked = [];
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::never())->method('getSectionTracksUnderFolder');
        $api->method('getSectionTracksOfAlbums')->willReturnCallback(static function (string $b, string $t, string $section, array $albumKeys, int $start) use ($tracks, &$asked): Result {
            $asked[] = [$section, count($albumKeys), $start];
            $items = [];
            foreach ($albumKeys as $albumKey) {
                if (is_string($albumKey) && isset($tracks[$albumKey])) {
                    $items[] = $tracks[$albumKey];
                }
            }

            return Result::successWithArray(['items' => $items, 'total' => count($items)]);
        });
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncScopedForPaths($this->scopedService($api), $paths, sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame($albums, $stats->getFiles());
        self::assertSame([['2', SettingsRegistry::PLEX_ALBUMS_PER_REQUEST, 0], ['2', 1, 0]], $asked, 'Plex is asked for 200 albums, then the one left, and the first page is read once');
    }

    /**
     * An album Plex has not been read for yet carries the id of its album from the change feed,
     * the `parentRatingKey` of its changed track, which the read asks for. The feed's id is asked
     * for rather than an id an earlier read stored, because Plex may have given the album a new
     * one since.
     */
    public function testTheFeedsAlbumIdIsAskedForInPlaceOfAStoredOne(): void
    {
        $first = '/media/Music/311/311 (1995)/01 - Down.mp3';
        $second = '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac';
        $this->seedMusicChain(440, '/media/Music/311/311 (1995)', $first, 1, 1);
        $this->seedMusicChain(441, '/media/Music/M2M/Shades of Purple', $second, 1, 1);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (441, 1, 'plex', 2, 5999, 'album', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::never())->method('getSectionTracksUnderFolder');
        $api->expects(self::once())->method('getSectionTracksOfAlbums')
            ->with(self::anything(), self::anything(), '2', ['3487', '6001'], 0)
            ->willReturn(Result::successWithArray(['items' => [
                $this->trackItem(3488, 3487, 3329, 1, 1, $first),
                $this->trackItem(5001, 6001, 7001, 1, 1, $second),
            ], 'total' => 2]));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncScopedForPaths(
            $this->scopedService($api),
            ['/media/Music/311/311 (1995)', '/media/Music/M2M/Shades of Purple'],
            sweep: false,
            feedTitles: ['plex_main' => new MediaServerFeedTitles(
                ['/media/Music/311/311 (1995)', '/media/Music/M2M/Shades of Purple'],
                ['/media/Music/311/311 (1995)' => ['3487'], '/media/Music/M2M/Shades of Purple' => ['6001']],
            )],
        )['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(2, $stats->getFiles());
    }

    /**
     * A Plex that does not know the album filter leaves it out and lists every track of the
     * section, and one that reads it otherwise lists none of the albums. The first page of the
     * answer shows it before anything is written, and the albums are read by artist folder.
     */
    #[DataProvider('albumAnswersThatAreNotTheAlbumsAsked')]
    public function testAnAnswerThatIsNotTheAlbumsAskedForIsReadByArtistFolder(string $case): void
    {
        $changed = '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac';
        $outside = '/media/Music/Other/Album/01 - Song.mp3';
        $this->seedMusicChain(400, '/media/Music/M2M/Shades of Purple', $changed, 1, 1);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (400, 1, 'plex', 2, 6001, 'album', '{$this->old}', '{$this->old}')");
        $answer = match ($case) {
            'every track of the section' => [$this->trackItem(5001, 6001, 7001, 1, 1, $changed), $this->trackItem(8001, 8002, 8003, 1, 1, $outside)],
            default => [],
        };

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::once())->method('getSectionTracksOfAlbums')->willReturn(Result::successWithArray(['items' => $answer, 'total' => count($answer)]));
        $api->expects(self::once())->method('getSectionTracksUnderFolder')
            ->with(self::anything(), self::anything(), '2', '/media/Music/M2M/')
            ->willReturn(Result::successWithArray(['items' => [$this->trackItem(5001, 6001, 7001, 1, 1, $changed)], 'total' => 1]));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Music/M2M/Shades of Purple'], sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getFiles());
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_files'));
    }

    /** @return iterable<string, array{string}> */
    public static function albumAnswersThatAreNotTheAlbumsAsked(): iterable
    {
        yield 'every track of the section' => ['every track of the section'];
        yield 'no track' => ['no track'];
    }

    /**
     * An album asked for that no track of a later page names, as when Plex gave it a new id since
     * the last read, sends the scope to the read by artist folder, which finds the album under its
     * folder whatever its id.
     */
    public function testAnAlbumLeftOutOfTheAnswerIsReadByArtistFolder(): void
    {
        $first = '/media/Music/311/311 (1995)/01 - Down.mp3';
        $second = '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac';
        $this->seedMusicChain(440, '/media/Music/311/311 (1995)', $first, 1, 1);
        $this->seedMusicChain(441, '/media/Music/M2M/Shades of Purple', $second, 1, 1);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (440, 1, 'plex', 2, 3487, 'album', '{$this->old}', '{$this->old}')");
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (441, 1, 'plex', 2, 5999, 'album', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->method('getSectionTracksOfAlbums')->willReturn(Result::successWithArray(['items' => [$this->trackItem(3488, 3487, 3329, 1, 1, $first)], 'total' => 1]));
        $api->expects(self::exactly(2))->method('getSectionTracksUnderFolder')->willReturnCallback(fn(string $b, string $t, string $section, string $folder): Result => Result::successWithArray(['items' => match ($folder) {
            '/media/Music/311/' => [$this->trackItem(3488, 3487, 3329, 1, 1, $first)],
            default => [$this->trackItem(5001, 6001, 7001, 1, 1, $second)],
        }, 'total' => 1]));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Music/311/311 (1995)', '/media/Music/M2M/Shades of Purple'], sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(2, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_files'));
    }

    /**
     * Plex files a folder under the artist its tags name, which need not be the folder's name:
     * the lab's Plex holds the folder "6ix9ine" under the artist "Tekashi 6ix9ine". The album is
     * read all the same, because Plex is asked for the tracks under the folder's path.
     */
    public function testAnAlbumInAFolderPlexFilesUnderAnotherArtistNameIsRead(): void
    {
        $path = '/media/Music/6ix9ine/BLACKBALLED (2023)/01 - G LOCK.mp3';
        $this->seedMusicChain(410, '/media/Music/6ix9ine/BLACKBALLED (2023)', $path, 1, 1);

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::once())->method('getSectionTracksUnderFolder')
            ->with(self::anything(), self::anything(), '2', '/media/Music/6ix9ine/')
            ->willReturn(Result::successWithArray(['items' => [$this->trackItem(2740, 2730, 2729, 1, 1, $path)], 'total' => 1]));
        $api->method('getMetadataBatch')->willReturnCallback(fn(string $b, string $t, array $keys): Result => Result::successWithArray(match ($keys) {
            [2730] => [2730 => $this->albumItem(2730, 2729, 'Tekashi 6ix9ine', 'BLACKBALLED', 'Giant')],
            [2729] => [2729 => $this->artistItem(2729, 'Tekashi 6ix9ine', ['Rap'])],
            default => [],
        }));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Music/6ix9ine/BLACKBALLED (2023)'], sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $stats->getFiles());
        self::assertSame('2730', Cast::toString($this->scalar('SELECT remote_id FROM mediaserver_titles WHERE media_title_id = 410')));
        self::assertSame('Tekashi 6ix9ine', Cast::toString($this->scalar('SELECT artist_title FROM mediaserver_titles WHERE media_title_id = 410')));
    }

    /**
     * A Plex that does not know the path filter leaves it out and lists every track of the
     * section. That one list holds the tracks of both folders in the scope, so both albums are
     * written from it and Plex is not asked about the second folder.
     */
    public function testAPlexThatListsEveryTrackForOneFolderIsNotAskedAboutTheNext(): void
    {
        $first = '/media/Music/311/311 (1995)/01 - Down.mp3';
        $second = '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac';
        $outside = '/media/Music/Other/Album/01 - Song.mp3';
        $this->seedMusicChain(440, '/media/Music/311/311 (1995)', $first, 1, 1);
        $this->seedMusicChain(441, '/media/Music/M2M/Shades of Purple', $second, 1, 1);

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::once())->method('getSectionTracksUnderFolder')
            ->willReturn(Result::successWithArray(['items' => [
                $this->trackItem(3488, 3487, 3329, 1, 1, $first),
                $this->trackItem(5001, 6001, 7001, 1, 1, $second),
                $this->trackItem(8001, 8002, 8003, 1, 1, $outside),
            ], 'total' => 3]));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Music/311/311 (1995)', '/media/Music/M2M/Shades of Purple'], sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(2, $stats->getFiles());
        self::assertSame(2, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_files'));
    }

    /**
     * Plex reads a comma in a filter as "or", so the folder "2 Chainz, Lil Wayne" asked for whole
     * lists the tracks of the folder "2 Chainz" too, as the lab's Plex 1.43.5 did. The folder is
     * asked for by its longest part without a comma, the tracks outside the scope are passed
     * over, and the next folder is still asked about.
     */
    public function testAFolderWithACommaIsAskedForByItsLongestPartWithoutOne(): void
    {
        $first = '/media/Music/2 Chainz, Lil Wayne/Welcome 2 Collegrove (2023)/01 - Scene 1.mp3';
        $neighbor = '/media/Music/2 Chainz/Based on a T.R.U. Story (2012)/01 - Yuck.mp3';
        $second = '/media/Music/311/311 (1995)/01 - Down.mp3';
        $this->seedMusicChain(450, '/media/Music/2 Chainz, Lil Wayne/Welcome 2 Collegrove (2023)', $first, 1, 1);
        $this->seedMusicChain(451, '/media/Music/311/311 (1995)', $second, 1, 1);

        $asked = [];
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->method('getSectionTracksUnderFolder')->willReturnCallback(function (string $b, string $t, string $key, string $folder) use (&$asked, $first, $neighbor, $second): Result {
            $asked[] = $folder;

            return Result::successWithArray($folder === '/media/Music/311/'
                ? ['items' => [$this->trackItem(3488, 3487, 3329, 1, 1, $second)], 'total' => 1]
                : ['items' => [$this->trackItem(4081, 4080, 4059, 1, 1, $first), $this->trackItem(4129, 4128, 4059, 1, 1, $neighbor)], 'total' => 2]);
        });
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Music/2 Chainz, Lil Wayne/Welcome 2 Collegrove (2023)', '/media/Music/311/311 (1995)'], sweep: false)['plex_main'];

        self::assertSame(['/media/Music/2 Chainz', '/media/Music/311/'], $asked);
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(2, $stats->getFiles());
    }

    /**
     * When the folder "2 Chainz" and its neighbor "2 Chainz, Lil Wayne" are both in the scope, the
     * neighbor's read lists the tracks of "2 Chainz" again, and a track the read already wrote is
     * not written a second time. A folder that two folders of the scope ask for alike is asked once,
     * also when one asks for it with its trailing slash and the other without.
     */
    public function testATrackTheReadAlreadyWroteIsNotWrittenAgain(): void
    {
        $comma = '/media/Music/2 Chainz, Lil Wayne/Welcome 2 Collegrove (2023)/01 - Scene 1.mp3';
        $neighbor = '/media/Music/2 Chainz/Based on a T.R.U. Story (2012)/01 - Yuck.mp3';
        $other = '/media/Music/2 Chainz, Others/Mixtape (2010)/01 - Intro.mp3';
        $this->seedMusicChain(450, '/media/Music/2 Chainz, Lil Wayne/Welcome 2 Collegrove (2023)', $comma, 1, 1);
        $this->seedMusicChain(452, '/media/Music/2 Chainz/Based on a T.R.U. Story (2012)', $neighbor, 1, 1);
        $this->seedMusicChain(453, '/media/Music/2 Chainz, Others/Mixtape (2010)', $other, 1, 1);

        $asked = [];
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->method('getSectionTracksUnderFolder')->willReturnCallback(function (string $b, string $t, string $key, string $folder) use (&$asked, $comma, $neighbor, $other): Result {
            $asked[] = $folder;
            $tracks = $folder === '/media/Music/2 Chainz/'
                ? [$this->trackItem(4129, 4128, 4059, 1, 1, $neighbor)]
                : [$this->trackItem(4081, 4080, 4059, 1, 1, $comma), $this->trackItem(4129, 4128, 4059, 1, 1, $neighbor), $this->trackItem(4201, 4200, 4059, 1, 1, $other)];

            return Result::successWithArray(['items' => $tracks, 'total' => count($tracks)]);
        });
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        $stats = $this->syncScopedForPaths($this->scopedService($api), [
            '/media/Music/2 Chainz/Based on a T.R.U. Story (2012)',
            '/media/Music/2 Chainz, Lil Wayne/Welcome 2 Collegrove (2023)',
            '/media/Music/2 Chainz, Others/Mixtape (2010)',
        ], sweep: false)['plex_main'];

        self::assertSame(['/media/Music/2 Chainz'], $asked, 'The folder is asked for once, without its slash, whose answer holds its tracks too.');
        self::assertSame(3, $stats->getFiles(), 'Each track is written once.');
        self::assertSame(3, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_files'));
    }

    /** An album Plex has not listed yet is left for a later pass rather than walking the section. */
    public function testAnAlbumPlexHasNotListedLeavesTheSectionUnwalked(): void
    {
        $this->seedMusicChain(420, '/media/Music/New Artist/First (2026)', '/media/Music/New Artist/First (2026)/01 - One.flac', 1, 1);

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::never())->method('getAllLeaves');
        $api->expects(self::once())->method('getSectionTracksUnderFolder')
            ->with(self::anything(), self::anything(), '2', '/media/Music/New Artist/')
            ->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Music/New Artist/First (2026)'], sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(0, $stats->getTitles());
    }

    /** A scope naming the section root is every artist, which the walk serves, so it still walks. */
    public function testAScopeNamingTheSectionRootStillWalksIt(): void
    {
        $this->seedMusicChain(430, '/media/Music/M2M/Shades of Purple', '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac', 1, 1);

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->expects(self::atLeastOnce())->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $this->syncScopedForPaths($this->scopedService($api), ['/media/Music'], sweep: false);
    }

    // Music section walk (Phase G. Album-grain mapping)

    public function testMusicSectionMapsAlbumToTitleTrackToEntryAndNoVolume(): void
    {
        // Canonical music chain: album title (kind='album') → disc volume 1 → track
        // entry 1 → item → file. The file path matches the Plex track's Media/Part.
        $filePath = '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac';
        $this->seedMusicChain(400, '/media/Music/M2M/Shades of Purple', $filePath, 1, 1);

        $api = self::createStub(PlexApiClient::class);
        $api->method('getLabelCatalog')->willReturn(Result::successWithArray([['key' => '31', 'title' => 'Road Trip'], ['key' => '32', 'title' => 'Vinyl']]));
        $api->method('getLabeledAlbumKeys')->willReturn(Result::successWithArray([6001, 6999]));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([6001 => ['ratingKey' => '6001', 'Label' => [['tag' => 'Road Trip']]]]));
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => match ($type) {
                10 => Result::successWithArray(['items' => [$this->trackItem(5001, 6001, 7001, 1, 1, $filePath)], 'total' => 1]),
                8  => Result::successWithArray(['items' => [$this->artistItem(7001, 'M2M', ['Pop', 'Dance-Pop'])], 'total' => 1]),
                9  => Result::successWithArray(['items' => [$this->albumItem(6001, 7001, 'M2M', 'Shades of Purple', 'Atlantic')], 'total' => 1]),
                default => Result::successWithArray(['items' => [], 'total' => 0]),
            },
        );

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        // One album title, one track member, one file, and ZERO groups: Plex has no
        // disc object, so a music walk never writes mediaserver_volumes.
        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $stats->getMembers());
        self::assertSame(1, $stats->getFiles());
        self::assertSame(0, $stats->getGroups());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_volumes'));

        // The ALBUM lands in mediaserver_titles (NOT the artist), library_type='album', with the
        // artist denormalized onto artist_title/_remote_id, the artist's genres stamped on, and
        // the album's own labels, which only the album's full metadata carries.
        $row = $this->row('SELECT media_title_id, remote_id, library_type, title, studio, artist_title, artist_remote_id, genres_json AS genres, labels_json FROM mediaserver_titles WHERE media_title_id = 400');
        self::assertSame('["Road Trip"]', Cast::toString($row['labels_json'] ?? null));
        self::assertSame(400, Cast::toInt($row['media_title_id'] ?? null));
        self::assertSame(6001, Cast::toInt($row['remote_id'] ?? null));
        self::assertSame('album', Cast::toString($row['library_type'] ?? null));
        self::assertSame('Shades of Purple', Cast::toString($row['title'] ?? null));
        self::assertSame('Atlantic', Cast::toString($row['studio'] ?? null));
        self::assertSame('M2M', Cast::toString($row['artist_title'] ?? null));
        self::assertSame(7001, Cast::toInt($row['artist_remote_id'] ?? null));
        self::assertSame(['Pop', 'Dance-Pop'], json_decode(Cast::toString($row['genres'] ?? null), true, 512, JSON_THROW_ON_ERROR));

        // The track lands in mediaserver_entries with disc→volume_number, track→entry_number.
        $entry = $this->row('SELECT volume_number, entry_number, remote_id FROM mediaserver_entries');
        self::assertSame(1, Cast::toInt($entry['volume_number'] ?? null));
        self::assertSame(1, Cast::toInt($entry['entry_number'] ?? null));
        self::assertSame(5001, Cast::toInt($entry['remote_id'] ?? null));
    }

    /**
     * An album's labels come from reads beside the listing, so when Plex cannot answer them the
     * walk keeps the labels the album's row holds, rather than reading the listing's silence as
     * every label taken off. When Plex answers with no labeled album, the album has none.
     */
    public function testAnAlbumKeepsItsLabelsWhenTheyCannotBeReadAndLosesThemWhenPlexListsNone(): void
    {
        $filePath = '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac';
        $this->seedMusicChain(400, '/media/Music/M2M/Shades of Purple', $filePath, 1, 1);
        $labeled = Result::runtimeFailure('HTTP 500 from Plex', LogLevel::Warning);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getLabelCatalog')->willReturn(Result::successWithArray([['key' => '31', 'title' => 'Road Trip']]));
        $api->method('getLabeledAlbumKeys')->willReturnCallback(static function () use (&$labeled): Result {
            return $labeled;
        });
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => match ($type) {
                10 => Result::successWithArray(['items' => [$this->trackItem(5001, 6001, 7001, 1, 1, $filePath)], 'total' => 1]),
                9  => Result::successWithArray(['items' => [$this->albumItem(6001, 7001, 'M2M', 'Shades of Purple', 'Atlantic')], 'total' => 1]),
                default => Result::successWithArray(['items' => [], 'total' => 0]),
            },
        );
        $service = $this->service($api);
        $this->syncConnection($service, $this->plexConnection(), false);
        $this->db()->exec("UPDATE mediaserver_titles SET labels_json = '[\"Road Trip\"]' WHERE media_title_id = 400");

        $failed = $this->syncConnection($service, $this->plexConnection(), false);
        self::assertSame('["Road Trip"]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE media_title_id = 400'));
        self::assertSame(1, $failed->getPagesFailed(), 'The sync says that a read failed, so it keeps the library unread and reads it again.');

        $labeled = Result::successWithArray([]);
        $read = $this->syncConnection($service, $this->plexConnection(), false);
        self::assertSame('[]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE media_title_id = 400'));
        self::assertSame(0, $read->getPagesFailed());
    }

    /**
     * Plex names an album among those that carry a label, and its full metadata read answers
     * without it, which is a read that did not finish rather than an album without labels, so
     * the album keeps the labels its row holds.
     */
    public function testALabeledAlbumTheMetadataReadLeavesOutKeepsItsLabels(): void
    {
        $filePath = '/media/Music/M2M/Shades of Purple/101 - Never Let You Go.flac';
        $this->seedMusicChain(400, '/media/Music/M2M/Shades of Purple', $filePath, 1, 1);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getLabelCatalog')->willReturn(Result::successWithArray([['key' => '31', 'title' => 'Road Trip']]));
        $api->method('getLabeledAlbumKeys')->willReturn(Result::successWithArray([6001]));
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => match ($type) {
                10 => Result::successWithArray(['items' => [$this->trackItem(5001, 6001, 7001, 1, 1, $filePath)], 'total' => 1]),
                9  => Result::successWithArray(['items' => [$this->albumItem(6001, 7001, 'M2M', 'Shades of Purple', 'Atlantic')], 'total' => 1]),
                default => Result::successWithArray(['items' => [], 'total' => 0]),
            },
        );
        $service = $this->service($api);
        $this->syncConnection($service, $this->plexConnection(), false);
        $this->db()->exec("UPDATE mediaserver_titles SET labels_json = '[\"Road Trip\"]' WHERE media_title_id = 400");

        $this->syncConnection($service, $this->plexConnection(), false);

        self::assertSame('["Road Trip"]', $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE media_title_id = 400'));
    }

    /**
     * God of High School's shape: `02 - Instrumental` is tagged track 1 and Plex says track 2.
     * The walk attaches Plex's row to the song's own track, the tag step then sees every server
     * agree with the file name, and the song and its Plex row end on track 2.
     */
    public function testATrackPlexNumbersAsItsFileNameMovesThereWithItsRow(): void
    {
        $filePath = '/media/Music/Joshua/God of High School/02 - Instrumental.flac';
        $this->seedMusicChain(400, '/media/Music/Joshua/God of High School', $filePath, 1, 1);
        $old = $this->old;
        $this->db()->exec("INSERT INTO mediainfo_music_tags (media_file_id, part_position, track_position, track_title, created_at, updated_at)
            SELECT id, 1, 1, 'Instrumental', '{$old}', '{$old}' FROM media_files");

        $api = self::createStub(PlexApiClient::class);
        $api->method('getLabelCatalog')->willReturn(Result::successWithArray([]));
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => match ($type) {
                10 => Result::successWithArray(['items' => [$this->trackItem(5001, 6001, 7001, 1, 2, $filePath)], 'total' => 1]),
                8  => Result::successWithArray(['items' => [$this->artistItem(7001, 'Joshua', [])], 'total' => 1]),
                9  => Result::successWithArray(['items' => [$this->albumItem(6001, 7001, 'Joshua', 'God of High School', 'Label')], 'total' => 1]),
                default => Result::successWithArray(['items' => [], 'total' => 0]),
            },
        );

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(1, $stats->getMembers(), 'The track row is written rather than skipped.');
        self::assertSame('1.2', $this->scalar('SELECT mv.number || \'.\' || me.number FROM media_entry_items mei
            JOIN media_entries me ON me.id = mei.media_entry_id JOIN media_volumes mv ON mv.id = me.media_volume_id'));
        self::assertSame($this->scalar('SELECT media_entry_id FROM media_entry_items'), $this->scalar('SELECT media_entry_id FROM mediaserver_entries'));
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM media_entries'), 'No empty track is left behind.');
    }

    /** The artist pass keeps the sweep and watermark available when its write lock is refused. */
    public function testReadOnlyArtistPassDoesNotFailWhenWriteTransactionIsRefused(): void
    {
        $path = '/media/Music/Album/track.flac';
        $this->seedMusicChain(400, '/media/Music/Album', $path, 1, 1);
        $this->db()->exec("UPDATE mediaserver_titles SET remote_library_id = 2, library_type = 'album'");
        $section = $this->musicSection();
        $section['updatedAt'] = 1000;
        $activeType = 0;
        $api = self::createStub(PlexApiClient::class);
        $api->method('getLabelCatalog')->willReturn(Result::successWithArray([]));
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->method('getSectionItems')->willReturnCallback(
            function (string $base, string $token, string $sectionKey, int $type) use ($path, &$activeType): Result {
                $activeType = $type;
                return Result::successWithArray([
                    'items' => [match ($type) {
                        10 => $this->trackItem(5001, 6001, 7001, 1, 1, $path),
                        8 => $this->artistItem(7001, 'Artist', ['Pop']),
                        9 => $this->albumItem(6001, 7001, 'Artist', 'Album', 'Studio'),
                        default => self::fail('Unexpected Plex music item type: ' . $type),
                    }],
                    'total' => 1,
                ]);
            },
        );
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(
            static function (callable $work) use (&$activeType): mixed {
                return $activeType === 8 ? null : $work();
            },
        );

        $stats = $this->syncConnection($this->service($api, null, $transaction), $this->plexConnection(), false);

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $stats->getFiles());
        self::assertSame(1, $stats->getMembers());
        self::assertSame(1, $stats->getSwept());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 1'));
        self::assertSame(1000, (int) $this->db()->querySingle('SELECT remote_updated_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 2'));
        self::assertSame(['Pop'], json_decode($this->scalar('SELECT genres_json FROM mediaserver_titles WHERE media_title_id = 400'), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testMusicSectionSkipsAlbumWithNoTrackedTrack(): void
    {
        // A track whose file the app does not track → matched-only guardrail 9: no
        // mediaserver_files/entries, and the album pass finds no matched title so writes nothing.
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->musicSection()]));
        $api->method('getSectionItems')->willReturnCallback(
            fn(string $b, string $t, string $k, int $type): Result => match ($type) {
                10 => Result::successWithArray(['items' => [$this->trackItem(5001, 6001, 7001, 1, 1, '/media/Music/Untracked/Album/101 - x.flac')], 'total' => 1]),
                9  => Result::successWithArray(['items' => [$this->albumItem(6001, 7001, 'Someone', 'Some Album', 'Label')], 'total' => 1]),
                8  => Result::successWithArray(['items' => [$this->artistItem(7001, 'Someone', ['Rock'])], 'total' => 1]),
                default => Result::successWithArray(['items' => [], 'total' => 0]),
            },
        );

        $stats = $this->syncConnection($this->service($api), $this->plexConnection(), false);

        self::assertSame(0, $stats->getTitles());
        self::assertSame(0, $stats->getMembers());
        self::assertSame(1, $stats->getUnmatchedFiles());
        self::assertSame(0, (int) $this->db()->querySingle("SELECT COUNT(*) FROM mediaserver_titles WHERE library_type = 'album'"));
    }

    // Targeted scoped sync

    public function testScopedScanWithResolvedTitleUsesTargetedFetchNotSectionWalk(): void
    {
        // One in-scope show, already synced (stored remote_id) → targeted fetch.
        $this->seedTitleChain(20, '/media/Show A', '/media/Show A/S01/s01e01.mkv', 1234);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', 1, 777, 'series', '{$this->old}', '{$this->old}')");
        $this->seedState(1, new MediaServerLibraryState('1', 'uuid-a', 'Shows', 'show', 1, 1, 1));

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([[
            'key' => '1', 'uuid' => 'uuid-a', 'type' => 'show', 'title' => 'Television',
            'Location' => [['id' => 1, 'path' => '/media']],
        ]]));
        // The targeted endpoints ARE called with the stored remote_id.
        $api->expects(self::atLeastOnce())->method('getAllLeaves')
            ->with(self::anything(), self::anything(), 777)
            ->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->expects(self::atLeastOnce())->method('getChildren')
            ->with(self::anything(), self::anything(), 777)
            ->willReturn(Result::successWithArray([]));
        $api->expects(self::atLeastOnce())->method('getMetadata')
            ->with(self::anything(), self::anything(), 777)
            ->willReturn(Result::successWithArray($this->showItem(777, 1234)));
        // The section walk is never used.
        $api->expects(self::never())->method('getSectionItems');

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Show A'], sweep: true);
        $stats = $stats['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getTitles(), 'The title was fetched via the targeted path.');
        self::assertSame('Television', $this->scalar('SELECT title FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 1'));
    }

    public function testScopedScanWithUnresolvedTitleFallsBackToSectionWalk(): void
    {
        // One in-scope title with NO stored remote_id → unresolved → section walk.
        $this->seedTitleChain(20, '/media/Show A', '/media/Show A/S01/s01e01.mkv');

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        // The section walk IS used (fallback).
        $api->expects(self::atLeastOnce())->method('getSectionItems')
            ->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        // The targeted endpoints are NOT used.
        $api->expects(self::never())->method('getAllLeaves');

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Show A'], sweep: false);
        $stats = $stats['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
    }

    /**
     * One unresolved title no longer poisons the whole connection.
     *
     * A scope holding an already-synced show and a brand-new one took the section
     * walk for BOTH. The fast path switched itself off on new content. Now the
     * synced title is fetched by rating_key while the walk runs only for the newcomer,
     * and only over the section that actually contains it.
     */
    public function testAnUnresolvedTitleSplitsRatherThanForcingEveryoneIntoTheWalk(): void
    {
        // Resolved: already synced, lives under /media/Synced.
        $this->seedTitleChain(20, '/media/Synced', '/media/Synced/S01/s01e01.mkv', 1234);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', 1, 777, 'series', '{$this->old}', '{$this->old}')");
        // Unresolved: never synced, lives under /media/Fresh.
        $this->seedTitleChain(21, '/media/Fresh', '/media/Fresh/S01/s01e01.mkv');

        $walkedSectionKeys = [];
        $api = $this->createMock(PlexApiClient::class);
        // Two sections: one covering each title. Only the newcomer's may be walked.
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'title' => 'Synced', 'Location' => [['id' => 1, 'path' => '/media/Synced']]],
            ['key' => '2', 'type' => 'show', 'title' => 'Fresh', 'Location' => [['id' => 2, 'path' => '/media/Fresh']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(
            static function (string $b, string $t, string $sectionKey) use (&$walkedSectionKeys): Result {
                // Collected as a LIST, not as array keys: PHP coerces a numeric-string
                // key to int, which would quietly change what this asserts.
                if (!in_array($sectionKey, $walkedSectionKeys, true)) {
                    $walkedSectionKeys[] = $sectionKey;
                }
                return Result::successWithArray(['items' => [], 'total' => 0]);
            },
        );
        // The targeted endpoints ARE used, for the resolved title's rating key.
        $api->expects(self::atLeastOnce())->method('getAllLeaves')
            ->with(self::anything(), self::anything(), 777)
            ->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->method('getMetadata')->willReturn(Result::successWithArray($this->showItem(777, 1234)));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Synced', '/media/Fresh'], sweep: false)['plex_main'];

        self::assertSame(['2'], $walkedSectionKeys, 'only the section holding the unresolved title is walked');
        self::assertSame(1, $stats->getSectionsOutOfScope(), 'the already-synced section is counted as out of scope, not silently skipped');
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getTitles(), 'the resolved title was still decorated, via the targeted path');
    }

    public function testTargetedForcePassSweepsStaleTitleRows(): void
    {
        // One resolved title, plus a stale mediaserver_entries row for it (remote_id Plex
        // will not return) → the force sweep must delete it. The show carries a tmdb
        // guid matching title 20 so the title row IS re-stamped (survives the sweep).
        $this->seedTitleChain(20, '/media/Show A', '/media/Show A/S01/s01e01.mkv', 1234);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', 1, 777, 'series', '{$this->old}', '{$this->old}')");
        // Stale entry row (updated_at = old, not restamped this run).
        $entryId = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 20 LIMIT 1');
        $this->db()->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, 1, 'plex', 1, 99999, '{$this->old}', '{$this->old}')");
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_entries'));

        $api = self::createStub(PlexApiClient::class);
        $api->method('getAllLeaves')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->method('getMetadata')->willReturn(Result::successWithArray($this->showItem(777, 1234)));

        // Force pass (sweep = true).
        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Show A'], sweep: true);
        $stats = $stats['plex_main'];

        self::assertGreaterThan(0, $stats->getSwept(), 'The force pass swept the stale entry row.');
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_entries'), 'The stale entry row was deleted.');

        // Re-seed and run a PLAIN pass (sweep = false) → it must NOT sweep.
        $this->db()->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, 1, 'plex', 1, 99999, '{$this->old}', '{$this->old}')");
        $api2 = self::createStub(PlexApiClient::class);
        $api2->method('getAllLeaves')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api2->method('getChildren')->willReturn(Result::successWithArray([]));
        $api2->method('getMetadata')->willReturn(Result::successWithArray($this->showItem(777, 1234)));
        $plainStats = $this->syncScopedForPaths($this->scopedService($api2), ['/media/Show A'], sweep: false);
        $plainStats = $plainStats['plex_main'];
        self::assertSame(0, $plainStats->getSwept(), 'A plain targeted pass never sweeps.');
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_entries'), 'The stale row survives the plain pass.');
    }

    /** A gone movie is located by its folder without paging the section. */
    public function testAPlainPassLocatesAMovieWhoseStoredItemIsGone(): void
    {
        $this->seedTitleChain(30, '/media/Movie A (2020)', '/media/Movie A (2020)/Movie A (p4).mkv', 4321);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (30, 1, 'plex', 1, 4552, 'movie', '{$this->old}', '{$this->old}')");

        $this->db()->exec("UPDATE media_titles SET title = 'Movie A', kind = 'movie' WHERE id = 30");
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->expects(self::once())->method('getMetadata')->willReturn(Result::success('item not found for ratingKey 4552', LogLevel::Debug));
        $terms = [];
        $api->expects(self::exactly(2))->method('findTitlesByTitle')
            ->willReturnCallback(static function (string $base, string $token, string $section, int $type, string $term) use (&$terms): Result {
                $terms[] = [$section, $type, $term];
                return Result::successWithArray([]);
            });
        $api->expects(self::never())->method('getSectionItems');

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Movie A (2020)'], sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        // The name, then its longest word, because the name found nothing.
        self::assertSame([['1', 1, 'Movie A'], ['1', 1, 'Movie']], $terms);
    }

    /** A force pass sweeps the gone item's rows and walks nothing for it. */
    public function testAForcePassSweepsAGoneItemWithoutWalking(): void
    {
        $this->seedTitleChain(30, '/media/Movie A (2020)', '/media/Movie A (2020)/Movie A (p4).mkv', 4321);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (30, 1, 'plex', 1, 4552, 'movie', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->method('getMetadata')->willReturn(Result::success('item not found for ratingKey 4552', LogLevel::Debug));
        $api->expects(self::never())->method('getSectionItems');

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Movie A (2020)'], sweep: true)['plex_main'];

        self::assertSame(1, $stats->getSwept());
    }

    /** A gone title retains its stored section for the force sweep and requests no descendants. */
    #[DataProvider('goneTargetedKinds')]
    public function testATargeted404RecordsGoneAndLetsTheForcePassSweep(string $kind): void
    {
        $this->seedTargetedTitleKind($kind);
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(2))->method('get')
            ->willReturn(['status' => 404, 'body' => '<html>Not Found</html>', 'error' => null]);
        $logger = new SpyLogger();
        $api = $this->targetedHttpClient($http, $logger);
        $api->expects(self::never())->method('getAllLeaves');
        $api->expects(self::never())->method('getChildren');
        $api->expects(self::never())->method('getSectionItems');
        $api->expects(self::never())->method('getMetadataBatch');
        $service = $this->scopedService($api, $logger);
        $run = $this->listingRun();
        $fetched = $service->syncTargetedTitles($run, [1 => [
            'title' => 'Movie', 'kind' => $kind, 'title_path' => '/media/Movie',
            'remote_items' => [['remote_id' => '99', 'library_type' => $kind, 'remote_library_id' => '1']],
        ]], new \App\Connections\Plex\Services\PlexSyncOptions());

        self::assertSame([1], $run->stats->getGoneTitleIds());
        self::assertSame([1 => ['99']], $run->stats->getGoneRemoteIds(), 'the gone rating key, whose row a plain pass removes');
        self::assertSame(0, $run->stats->getPagesFailed());
        self::assertSame([['media_title_id' => 1, 'remote_library_id' => '1']], $fetched);

        $stats = $this->syncScopedForPaths($service, ['/media/Movie'], sweep: true)['plex_main'];

        self::assertSame([0, 1], [$stats->getPagesFailed(), $stats->getSwept()]);
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM media_titles'));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
    }

    /**
     * A 404 from a Plex that then fails the request for its identity is no answer that the
     * rating key is gone, because a Plex that is starting or going down can answer 404 for
     * everything, so the item counts as a failed request and its row stays.
     */
    #[DataProvider('goneTargetedKinds')]
    public function testATargeted404FromAPlexThatFailsItsIdentityIsNoGoneTitle(string $kind): void
    {
        $this->seedTargetedTitleKind($kind);
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::atLeastOnce())->method('get')->willReturn(['status' => 404, 'body' => '<html>Not Found</html>', 'error' => null]);
        $logger = new SpyLogger();
        $api = $this->targetedHttpClient($http, $logger);
        $api->expects(self::atLeastOnce())->method('getIdentity')->willReturn(Result::runtimeFailure('Plex did not answer.'));
        $api->method('getAllLeaves')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $service = $this->scopedService($api, $logger);
        $run = $this->listingRun();

        $service->syncTargetedTitles($run, [1 => [
            'title' => 'Movie', 'kind' => $kind, 'title_path' => '/media/Movie',
            'remote_items' => [['remote_id' => '99', 'library_type' => $kind, 'remote_library_id' => '1']],
        ]], new \App\Connections\Plex\Services\PlexSyncOptions());

        self::assertSame([], $run->stats->getGoneRemoteIds());
        self::assertSame(1, $run->stats->getPagesFailed());

        $this->syncScopedForPaths($service, ['/media/Movie'], sweep: false);

        self::assertSame(1, (int) $this->db()->querySingle("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = '99'"), 'a plain pass keeps the row');
    }

    /** @return iterable<string, array{string}> */
    public static function goneTargetedKinds(): iterable
    {
        yield 'movie' => ['movie'];
        yield 'show' => ['series'];
    }

    /**
     * Failed title reads preserve stale rows and report the skipped sweep.
     * @param array{status: int, body: string, error: ?string} $response
     */
    #[DataProvider('failedTargetedMetadataResponses')]
    public function testATargetedMetadataFailureStillPreventsTheForceSweep(string $kind, array $response): void
    {
        $this->seedTargetedTitleKind($kind);
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(2))->method('get')->willReturn($response);
        $logger = new SpyLogger();
        $api = $this->targetedHttpClient($http, $logger);
        $api->method('getAllLeaves')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->expects(self::never())->method('getSectionItems');
        $service = $this->scopedService($api, $logger);
        $run = $this->listingRun();
        $fetched = $service->syncTargetedTitles($run, [1 => [
            'title' => 'Movie', 'kind' => $kind, 'title_path' => '/media/Movie',
            'remote_items' => [['remote_id' => '99', 'library_type' => $kind, 'remote_library_id' => '1']],
        ]], new \App\Connections\Plex\Services\PlexSyncOptions());

        self::assertSame([], $run->stats->getGoneTitleIds());
        self::assertSame(1, $run->stats->getPagesFailed());
        self::assertSame([], $fetched);

        $stats = $this->syncScopedForPaths($service, ['/media/Movie'], sweep: true)['plex_main'];

        self::assertSame([1, 0], [$stats->getPagesFailed(), $stats->getSwept()]);
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertContains(
            'Tabularr could not finish 1 of the requests for the titles it read from Plex by themselves in this run, so it removed nothing it could not check, and it did not mark those titles as read, so a later read of them asks Plex again.',
            $logger->messagesAt(LogLevel::Warning),
        );
    }

    /** @return iterable<string, array{string, array{status: int, body: string, error: ?string}}> */
    public static function failedTargetedMetadataResponses(): iterable
    {
        foreach (['movie', 'series'] as $kind) {
            yield $kind . ' unauthorized' => [$kind, ['status' => 401, 'body' => 'Unauthorized', 'error' => null]];
            yield $kind . ' server error' => [$kind, ['status' => 500, 'body' => 'Server error', 'error' => null]];
            yield $kind . ' timeout' => [$kind, ['status' => 0, 'body' => '', 'error' => 'Operation timed out']];
        }
    }

    /** Adds a scoped file to the stored title so the pipeline selects it for targeting. */
    private function seedTargetedTitleKind(string $kind): void
    {
        $db = $this->db();
        $db->exec("UPDATE mediaserver_titles SET library_type = '{$kind}' WHERE media_title_id = 1");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (1, 1, '/media/Movie/movie.mkv', 'movie.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
    }

    /** Keeps the metadata request real while substituting the other Plex endpoints. */
    private function targetedHttpClient(HttpClient $http, LoggerInterface $logger): PlexApiClient&\PHPUnit\Framework\MockObject\MockObject
    {
        return $this->getMockBuilder(PlexApiClient::class)
            ->setConstructorArgs([$logger, $http])
            ->onlyMethods(['getIdentity', 'getFolderWatchStatus', 'getSections', 'getAllLeaves', 'getChildren', 'getSectionItems', 'getMetadataBatch', 'getSectionEpisodeOrder'])
            ->getMock();
    }

    /**
     * Fifty-one one-file titles that make up their whole section cost about 15 s to fetch by
     * id and under a tenth of a second to walk, so the section is walked.
     */
    public function testTitlesDearerToFetchThanTheirSectionWalkFallBackToTheWalk(): void
    {
        $this->fixtureLibrarySizes = true;
        for ($i = 0; $i < 51; $i++) {
            $titleId = 100 + $i;
            $this->seedTitleChain($titleId, "/media/Show{$i}", "/media/Show{$i}/s01e01.mkv", 2000 + $i);
            $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES ({$titleId}, 1, 'plex', 1, {$titleId}00, 'series', '{$this->old}', '{$this->old}')");
        }

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        $api->expects(self::atLeastOnce())->method('getSectionItems')
            ->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->expects(self::never())->method('getAllLeaves');

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media'], sweep: false);
        // getSectionItems was called (fallback). The section walk ran, not the targeted
        // path. The mock's expects(self::never()) on getAllLeaves is verified at teardown.
        self::assertArrayHasKey('plex_main', $stats);
    }

    public function testTargetedTitleFetchFailureExcludesItFromSweep(): void
    {
        // One resolved title whose getAllLeaves fetch fails → pagesFailed > 0, the
        // title is excluded from the swept set (no mass-delete on partial fetch).
        $this->seedTitleChain(20, '/media/Show A', '/media/Show A/S01/s01e01.mkv', 1234);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', 1, 777, 'series', '{$this->old}', '{$this->old}')");
        $entryId = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 20 LIMIT 1');
        $this->db()->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, 1, 'plex', 1, 99999, '{$this->old}', '{$this->old}')");

        $api = self::createStub(PlexApiClient::class);
        $api->method('getAllLeaves')->willReturn(Result::runtimeFailure('leaves fetch failed', LogLevel::Warning)->withCategory('test'));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->method('getMetadata')->willReturn(Result::successWithArray($this->showItem(777, 1234)));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Show A'], sweep: true);
        $stats = $stats['plex_main'];

        self::assertGreaterThan(0, $stats->getPagesFailed(), 'The failed fetch incremented pagesFailed.');
        self::assertSame(0, $stats->getSwept(), 'A partial fetch excludes the title from the sweep.');
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_entries'), 'The stale row survives the partial run.');
    }

    /**
     * A show in two sections has a rating key in each. A force pass fetches both, and each
     * section loses only the stale rows its own fetch did not restamp.
     */
    public function testATargetedForcePassFetchesEveryRatingKeyOfATitleInTwoSections(): void
    {
        $this->seedTitleChain(20, '/media/Documentary', '/media/Documentary/S01/s01e01.mkv', 1234);
        $entryId = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 20 LIMIT 1');
        foreach ([[4, 777], [5, 888]] as [$section, $ratingKey]) {
            $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', '{$section}', '{$ratingKey}', 'series', '{$this->old}', '{$this->old}')");
            // An episode Plex dropped from this section.
            $this->db()->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, 1, 'plex', '{$section}', '{$section}9999', '{$this->old}', '{$this->old}')");
        }

        $leafKeys = [];
        $api = self::createStub(PlexApiClient::class);
        $api->method('getAllLeaves')->willReturnCallback(static function (string $b, string $t, int $ratingKey) use (&$leafKeys): Result {
            $leafKeys[] = $ratingKey;
            return Result::successWithArray(['items' => [], 'total' => 0]);
        });
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->method('getMetadata')->willReturnCallback(fn(string $b, string $t, int $ratingKey): Result => Result::successWithArray(
            ['librarySectionID' => $ratingKey === 777 ? 4 : 5] + $this->showItem($ratingKey, 1234),
        ));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Documentary'], sweep: true)['plex_main'];

        self::assertSame([777, 888], $leafKeys, 'both sections are fetched, in section order');
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(2, $stats->getSwept(), 'one dropped episode in each section');
        self::assertSame(
            [['4', '777'], ['5', '888']],
            $this->rows("SELECT remote_library_id, remote_id FROM mediaserver_titles WHERE media_title_id = 20 ORDER BY remote_library_id"),
            'the title keeps its row in both sections',
        );
    }

    /**
     * A new series Plex holds in two sections is located in both on a plain pass, and the
     * quick read writes its row in each, so the title lists both libraries before any walk.
     */
    public function testAPlainPassLocatesANewSeriesInBothSectionsAndWritesARowInEach(): void
    {
        $this->seedTitleChain(20, '/media/Documentary', '/media/Documentary/S01/s01e01.mkv', 1234);
        $this->db()->exec("UPDATE media_titles SET title = 'Documentary', kind = 'series' WHERE id = 20");
        $keys = [4 => 888, 5 => 777];
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray(array_map(
            static fn(int $section): array => ['key' => (string) $section, 'type' => 'show', 'title' => 'TV ' . $section, 'Location' => [['id' => $section, 'path' => '/media']]],
            array_keys($keys),
        )));
        $api->method('findTitlesByTitle')->willReturnCallback(static fn(string $b, string $t, string $section): Result => Result::successWithArray(
            [['ratingKey' => $keys[(int) $section], 'title' => 'Documentary']],
        ));
        $api->method('getAllLeaves')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->method('getMetadata')->willReturnCallback(fn(string $b, string $t, int $ratingKey): Result => Result::successWithArray(
            ['librarySectionID' => array_search($ratingKey, $keys, true), 'Location' => [['path' => '/media/Documentary']]] + $this->showItem($ratingKey, 1234),
        ));
        $api->method('getSectionItems')->willReturn(Result::runtimeFailure('a plain pass walks no section'));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Documentary'], sweep: false)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(
            [['4', '888'], ['5', '777']],
            $this->rows("SELECT remote_library_id, remote_id FROM mediaserver_titles WHERE media_title_id = 20 ORDER BY remote_library_id"),
        );
    }

    /**
     * A failed fetch of one rating key leaves the other's rows restamped and sweeps nothing,
     * so the section that failed keeps every row.
     */
    public function testAFailedFetchOfOneSectionKeepsBothSectionsRows(): void
    {
        $this->seedTitleChain(20, '/media/Documentary', '/media/Documentary/S01/s01e01.mkv', 1234);
        foreach ([[4, 777], [5, 888]] as [$section, $ratingKey]) {
            $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', '{$section}', '{$ratingKey}', 'series', '{$this->old}', '{$this->old}')");
        }

        $api = self::createStub(PlexApiClient::class);
        $api->method('getAllLeaves')->willReturnCallback(static fn(string $b, string $t, int $ratingKey): Result => $ratingKey === 888
            ? Result::runtimeFailure('leaves fetch failed', LogLevel::Warning)->withCategory('test')
            : Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->method('getMetadata')->willReturnCallback(fn(string $b, string $t, int $ratingKey): Result => Result::successWithArray(
            ['librarySectionID' => $ratingKey === 777 ? 4 : 5] + $this->showItem($ratingKey, 1234),
        ));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Documentary'], sweep: true)['plex_main'];

        self::assertGreaterThan(0, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(2, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 20'));
    }

    /**
     * A show item Plex returns without `librarySectionID` writes its rows under the stored
     * section rather than blanking it, so the sweep still knows which section it covered.
     */
    public function testAShowWithNoSectionIdKeepsItsStoredSection(): void
    {
        $this->seedTitleChain(20, '/media/Show A', '/media/Show A/S01/s01e01.mkv', 1234);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', '6', '777', 'series', '{$this->old}', '{$this->old}')");
        $entryId = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 20 LIMIT 1');
        $this->db()->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, 1, 'plex', '6', '99999', '{$this->old}', '{$this->old}')");

        $showItem = $this->showItem(777, 1234);
        unset($showItem['librarySectionID']);
        $api = self::createStub(PlexApiClient::class);
        $api->method('getAllLeaves')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $api->method('getChildren')->willReturn(Result::successWithArray([]));
        $api->method('getMetadata')->willReturn(Result::successWithArray($showItem));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Show A'], sweep: true)['plex_main'];

        self::assertSame('6', $this->scalar("SELECT remote_library_id FROM mediaserver_titles WHERE remote_id = '777'"));
        self::assertSame(1, $stats->getSwept(), 'the stale entry of the stored section');
    }

    /** A movie Plex no longer has is swept from its stored section. */
    public function testAMovieGoneFromPlexIsSweptFromItsStoredSection(): void
    {
        $this->seedTitleChain(20, '/media/Movie A', '/media/Movie A/movie.mkv');
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', '3', '555', 'movie', '{$this->old}', '{$this->old}')");

        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadata')->willReturn(Result::success('gone', LogLevel::Debug)->withCategory('test'));

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Movie A'], sweep: true)['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getSwept());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 20'));
    }

    /**
     * The rows of a query as lists of strings.
     *
     * @return list<list<string>>
     */
    private function rows(string $sql): array
    {
        $result = $this->db()->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): string => Cast::toString($value), $row);
        }

        return $rows;
    }

    public function testScopedScanWithNullSectionTypeFallsBackToSectionWalk(): void
    {
        // One in-scope movie with a stored remote_id but a NULL library_type (a legacy
        // row, or an item Plex omitted the type for). It must be treated as UNresolved.
        // targeted fetch cannot route it (no movie-vs-hierarchical signal) and guessing
        // hierarchical would drop the title's mediaserver_files refresh. So the connection
        // falls back to the section walk, exactly like a never-synced title.
        $this->seedTitleChain(20, '/media/Movie A', '/media/Movie A/movie.mkv', 1234);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (20, 1, 'plex', 1, 777, NULL, '{$this->old}', '{$this->old}')");

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->overlappingSection()]));
        // The section walk IS used (fallback).
        $api->expects(self::atLeastOnce())->method('getSectionItems')
            ->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        // The targeted endpoints are NOT used.
        $api->expects(self::never())->method('getAllLeaves');
        $api->expects(self::never())->method('getMetadata');

        $stats = $this->syncScopedForPaths($this->scopedService($api), ['/media/Movie A'], sweep: false);
        $stats = $stats['plex_main'];

        self::assertSame(0, $stats->getPagesFailed());
    }

    /**
     * Seeds the canonical identity chain for a title (title → volume → entry → item → file),
     * mirroring the repository test's helper so resolveInScopeTitles() resolves it.
     * When a $tmdbId is given it is stamped on the title so the show's Guid matches it.
     */
    private function seedTitleChain(int $titleId, string $titlePath, string $filePath, ?int $tmdbId = null): void
    {
        $db = $this->db();
        $old = $this->old;
        $tmdbClause = $tmdbId !== null ? ", tmdb_id" : '';
        $tmdbValue = $tmdbId !== null ? ", {$tmdbId}" : '';
        $db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at{$tmdbClause}) VALUES ({$titleId}, 'Show {$titleId}', '{$titlePath}', '{$old}', '{$old}'{$tmdbValue})");
        $db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$titleId}, 1, '{$old}', '{$old}')");
        $db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ((SELECT id FROM media_volumes WHERE media_title_id = {$titleId} LIMIT 1), {$titleId}, 1, '{$old}', '{$old}')");
        $db->exec("INSERT INTO media_items (media_title_id, part_number, created_at, updated_at) VALUES ({$titleId}, 1, '{$old}', '{$old}')");
        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ((SELECT id FROM media_items WHERE media_title_id = {$titleId} LIMIT 1), '{$filePath}', '{$filename}', '{$ext}', 1, 1, '{$old}')");
    }

    /**
     * Seeds a canonical MUSIC chain: album title (kind='album') → disc volume → track
     * entry → item → file, WITH the media_entry_items link (which resolveFileTarget and
     * MediaServerSatelliteWriter::selectCanonicalEntry() need to attach the mediaserver_entries row to its entry).
     */
    private function seedMusicChain(int $titleId, string $albumPath, string $filePath, int $disc, int $track): void
    {
        $db = $this->db();
        $old = $this->old;
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$titleId}, 'Album {$titleId}', '{$albumPath}', 'album', '{$old}', '{$old}')");
        $db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$titleId}, {$disc}, '{$old}', '{$old}')");
        $volumeId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$volumeId}, {$titleId}, {$track}, '{$old}', '{$old}')");
        $entryId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_items (media_title_id, part_number, created_at, updated_at) VALUES ({$titleId}, 1, '{$old}', '{$old}')");
        $itemId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$itemId}, {$titleId}, 1, '{$old}')");
        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$itemId}, '{$filePath}', '{$filename}', '{$ext}', 1, 1, '{$old}')");
    }

    /**
     * Seeds a canonical SHOW chain. Show title → season volume → episode entry → item →
     * file. WITH the media_entry_items link that {@see PlexSyncService} needs to attach a
     * mediaserver_entries row to its entry (the same link {@see seedMusicChain()} documents).
     */
    /**
     * A show's title data goes to the library Plex scanned, not to whichever title carries the
     * same id.
     *
     * `resolveTitleIdByGuids()` matches `media_titles` on tmdb, tvdb or imdb with no path
     * clause, so it answers with any title in the database holding that id, and it was asked
     * before the ids the walk discovered from the show's own leaves. In the lab Plex's two
     * `56 Days` shows both bound to the app's F1 title, a family Plex has never scanned,
     * because F1's folder is the one carrying `{tvdb-443312}`, and the tag-less title Plex does
     * hold received nothing.
     *
     * Here title 500 carries the tag and holds no file Plex listed, and title 300 is the one
     * whose episode Plex is walking.
     */
    public function testAShowBindsToTheTitleItsOwnFilesResolveAndNotToTheTaggedOne(): void
    {
        $file = '/media/Show300/S01/s01e01.mkv';
        $this->seedEpisodeChain(300, '/media/Show300', $file, 1, 1);
        $this->db()->exec(
            "INSERT INTO media_titles (id, title, title_path, tvdb_id, created_at, updated_at)
             VALUES (500, 'Show 500', '/media/Show500', 443312, '{$this->old}', '{$this->old}')",
        );

        $stats = $this->syncConnection($this->service($this->showApi($file, 443312)), $this->plexConnection(), false);

        self::assertSame(1, $stats->getTitles());
        self::assertSame(
            300,
            (int) $this->db()->querySingle(
                "SELECT media_title_id FROM mediaserver_titles WHERE service = 'plex' AND remote_id = '600'",
            ),
            'The leaf Plex listed names title 300; title 500 merely carries the tvdb id.',
        );
    }

    /** With no leaf resolved, the guid is still what binds the show. */
    public function testAShowWhoseFilesTheAppDoesNotTrackStillBindsByItsGuid(): void
    {
        $this->db()->exec(
            "INSERT INTO media_titles (id, title, title_path, tvdb_id, created_at, updated_at)
             VALUES (500, 'Show 500', '/media/Show500', 443312, '{$this->old}', '{$this->old}')",
        );

        $stats = $this->syncConnection($this->service($this->showApi('/media/Untracked/s01e01.mkv', 443312)), $this->plexConnection(), false);

        self::assertSame(1, $stats->getTitles());
        self::assertSame(
            500,
            (int) $this->db()->querySingle(
                "SELECT media_title_id FROM mediaserver_titles WHERE service = 'plex' AND remote_id = '600'",
            ),
        );
    }

    /**
     * The guid binds only a title under a path that names the server. Title 500 carries the
     * tvdb id under a folder no path naming Plex holds, so the show writes no row.
     */
    public function testAShowWhoseGuidNamesATitleOutsideTheServersPathsWritesNoRow(): void
    {
        $this->db()->exec(
            "INSERT INTO media_titles (id, title, title_path, tvdb_id, created_at, updated_at)
             VALUES (500, 'Show 500', '/other/Show500', 443312, '{$this->old}', '{$this->old}')",
        );

        $stats = $this->syncConnection($this->service($this->showApi('/media/Untracked/s01e01.mkv', 443312)), $this->plexConnection(), false);

        self::assertSame(0, $stats->getTitles());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /**
     * Two copies of one show carry the same tvdb id, and only one sits under a path that
     * names the server. The guid binds the show to that copy, whatever the row order.
     */
    public function testAShowWhoseGuidNamesTwoCopiesBindsToTheOneUnderTheServersPaths(): void
    {
        $this->db()->exec(
            "INSERT INTO media_titles (id, title, title_path, tvdb_id, created_at, updated_at)
             VALUES (500, 'Show 500', '/other/Show', 443312, '{$this->old}', '{$this->old}'),
                    (501, 'Show 501', '/media/Show', 443312, '{$this->old}', '{$this->old}')",
        );

        $stats = $this->syncConnection($this->service($this->showApi('/media/Untracked/s01e01.mkv', 443312)), $this->plexConnection(), false);

        self::assertSame(1, $stats->getTitles());
        self::assertSame(501, (int) $this->db()->querySingle("SELECT media_title_id FROM mediaserver_titles WHERE remote_id = '600'"));
    }

    /**
     * A show section holding one show, rating key 600, and its one episode under it.
     *
     * @return PlexApiClient&Stub
     */
    private function showApi(string $filePath, int $tvdbId): PlexApiClient
    {
        $episode = [
            'ratingKey'            => 800,
            'type'                 => 'episode',
            'title'                => 'Episode 1',
            'parentRatingKey'      => 700,
            'grandparentRatingKey' => 600,
            'parentIndex'          => 1,
            'index'                => 1,
            'Media'                => [['id' => 1, 'Part' => [['id' => 9001, 'file' => $filePath]]]],
        ];
        $show = [
            'ratingKey' => 600,
            'type'      => 'show',
            'title'     => 'The Show',
            'Guid'      => [['id' => 'tvdb://' . $tvdbId]],
        ];

        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'title' => 'Shows', 'Location' => [['id' => 1, 'path' => '/media']]],
        ]));
        $api->method('getSectionItems')->willReturnCallback(
            static fn(string $b, string $t, string $k, int $type): Result => Result::successWithArray(
                match ($type) {
                    4 => ['items' => [$episode], 'total' => 1],
                    2 => ['items' => [$show], 'total' => 1],
                    default => ['items' => [], 'total' => 0],
                },
            ),
        );
        $api->method('getMetadataBatch')->willReturn(Result::successWithArray([]));

        return $api;
    }

    private function seedEpisodeChain(int $titleId, string $titlePath, string $filePath, int $season, int $episode): void
    {
        $db = $this->db();
        $old = $this->old;
        $db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES ({$titleId}, 'Show {$titleId}', '{$titlePath}', '{$old}', '{$old}')");
        $db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$titleId}, {$season}, '{$old}', '{$old}')");
        $volumeId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$volumeId}, {$titleId}, {$episode}, '{$old}', '{$old}')");
        $entryId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_items (media_title_id, part_number, created_at, updated_at) VALUES ({$titleId}, 1, '{$old}', '{$old}')");
        $itemId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$itemId}, {$titleId}, 1, '{$old}')");
        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$itemId}, '{$filePath}', '{$filename}', '{$ext}', 1, 1, '{$old}')");
    }

    /**
     * A music section (type=artist) whose location overlaps the mocked app library_path.
     *
     * @return array<string, mixed>
     */
    private function musicSection(): array
    {
        return ['key' => '2', 'type' => 'artist', 'title' => 'Music', 'Location' => [['id' => 2, 'path' => '/media/Music']]];
    }

    /**
     * A Plex track (type=10) listing item: parentRatingKey = album, grandparentRatingKey
     * = artist, parentIndex = disc, index = track number, with one Media/Part file.
     *
     * @return array<string, mixed>
     */
    private function trackItem(int $ratingKey, int $albumKey, int $artistKey, int $disc, int $track, string $filePath): array
    {
        return [
            'ratingKey'             => $ratingKey,
            'type'                  => 'track',
            'title'                 => 'Track ' . $track,
            'index'                 => $track,
            'parentIndex'           => $disc,
            'parentRatingKey'       => $albumKey,
            'grandparentRatingKey'  => $artistKey,
            'Media'                 => [['id' => 1, 'Part' => [['id' => 8000 + $ratingKey, 'file' => $filePath]]]],
        ];
    }

    /**
     * A Plex album (type=9) listing item: parentRatingKey/parentTitle carry the artist,
     * studio carries the label. Album listings omit Genre[] (the artist supplies it).
     *
     * @return array<string, mixed>
     */
    private function albumItem(int $ratingKey, int $artistKey, string $artistName, string $title, string $studio): array
    {
        return [
            'ratingKey'             => $ratingKey,
            'type'                  => 'album',
            'parentRatingKey'       => $artistKey,
            'parentTitle'           => $artistName,
            'title'                 => $title,
            'studio'                => $studio,
            'year'                  => 2000,
            'originallyAvailableAt' => '2000-03-27',
            'guid'                  => 'plex://album/' . $ratingKey,
        ];
    }

    /**
     * A Plex artist (type=8) listing item carrying a Genre[] tag array.
     *
     * @param list<string> $genres
     * @return array<string, mixed>
     */
    private function artistItem(int $ratingKey, string $title, array $genres): array
    {
        return [
            'ratingKey' => $ratingKey,
            'type'      => 'artist',
            'title'     => $title,
            'Genre'     => array_map(static fn(string $g): array => ['tag' => $g], $genres),
        ];
    }

    /**
     * A movie listing item with one Media/Part whose file resolves to a seeded chain.
     * `editionTitle` sits at the ITEM level (as Plex returns it), and the item carries
     * NO Producer[] array. Exactly what the trimmed section listing looks like.
     *
     * @return array<string, mixed>
     */
    private function movieItemWithFile(int $ratingKey, string $filePath, ?string $editionTitle): array
    {
        $item = [
            'ratingKey' => $ratingKey,
            'type'      => 'movie',
            'title'     => 'Movie ' . $ratingKey,
            'Media'     => [['id' => 1, 'Part' => [['id' => 9001, 'file' => $filePath]]]],
        ];
        if ($editionTitle !== null) {
            $item['editionTitle'] = $editionTitle;
        }
        return $item;
    }

    /**
     * A minimal show-level item Plex returns from GET /library/metadata/{rk}. When a
     * $tmdbId is given the item carries a matching Guid so it resolves to the title.
     *
     * @return array<string, mixed>
     */
    private function showItem(int $ratingKey, ?int $tmdbId = null): array
    {
        $item = ['ratingKey' => $ratingKey, 'type' => 'show', 'title' => 'Show', 'librarySectionID' => 1];
        if ($tmdbId !== null) {
            $item['Guid'] = [['id' => 'tmdb://' . $tmdbId]];
        }
        return $item;
    }

    /**
     * A service whose ConnectionRegistry yields the plex connection (so
     * syncScopedForPaths iterates it), reusing the real repo on the temp DB.
     */
    private function scopedService(PlexApiClient&Stub $api, ?LoggerInterface $logger = null): PlexSyncService
    {
        $api->method('getFolderWatchStatus')->willReturn(Result::successWithObject(\App\Connections\Registry\FolderWatchStatus::Unknown));
        $api->method('getIdentity')->willReturn(Result::successWithString('server-machine-id'));
        $api->method('getSections')->willReturn(Result::successWithArray([]));
        $api->method('getSectionEpisodeOrder')->willReturn(Result::successWithString(''));

        $logger ??= self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $libDb = $this->createMainDatabase();

        $connection = $this->plexConnection();
        $connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $connectionRegistry->expects(self::atLeastOnce())->method('getEnabledConnections')->with('plex')->willReturn([$connection]);
        $connectionRegistry->method('buildConnectionBaseUrl')->willReturn('http://plex.local:32400');

        $libraryPathCache = self::createStub(LibraryPathCache::class);
        $libraryPathCache->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray([['path' => '/media', 'media_type' => 'show', 'title_depth' => 1, 'media_server_connection_ids' => [1]]]));

        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test'));


        return $this->buildService($libDb, $api, $connectionRegistry, $libraryPathCache, $merge, $this->passthroughWriteTransaction($libDb, $factory, $logger), logger: $logger);
    }

    /**
     * The service with the real pipeline, writer and repositories on `$libDb`, and the given
     * collaborators at its edges. The page transaction must hold the same connection the
     * repositories write through, or its BEGIN blocks their writes.
     */
    private function buildService(
        MainDatabase          $libDb,
        PlexApiClient         $api,
        ConnectionRegistry    $connectionRegistry,
        LibraryPathCache      $libraryPathCache,
        MetadataMergeService  $merge,
        MediaWriteTransaction $transaction,
        ?\App\MediaServer\FolderWatchStatusStore $folderWatch = null,
        ?LoggerInterface $logger = null,
        ?\App\MediaServer\ProviderSetup\ProviderPrimaryLibraries $providerPrimary = null,
        ?\App\MediaServer\ProviderSetup\ProviderAgentLibraries $providerAgent = null,
        ?\App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient $agentClient = null,
    ): PlexSyncService {
        $logger ??= self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $resultHandler = new ResultHandler($logger);
        $titles = new MediaServerTitleRepository($libDb, $factory, $logger);
        $entries = new MediaServerEntryRepository($libDb, $factory, $logger);
        $files = new MediaServerFileRepository($libDb, $factory, $logger);
        $targets = $this->fixtureLibrarySizes
            ? new MediaServerTargetRepository($libDb, $factory, $logger, self::createStub(ScanExclusionPolicyFactory::class))
            : new LargeLibraryTargetRepository($libDb, $factory, $logger, self::createStub(ScanExclusionPolicyFactory::class));
        $sweeps = new MediaServerSweepRepository($libDb, $factory, $logger);
        $connectionRepository = new ConnectionRepository($libDb, $factory, $logger, $sweeps, new \App\Connections\Registry\ConnectionDataClearRepository($libDb, $logger, $factory));

        $pipeline = new MediaServerSyncPipeline(
            $connectionRegistry,
            $connectionRepository,
            $libraryPathCache,
            new MediaServerLibraryRepository($libDb, $factory, $logger),
            $sweeps,
            $targets,
            $merge,
            $resultHandler,
            $logger,
            self::unmatchedSyncsStub(),
            self::owedReadsStub(),
            new \App\Library\Identity\MusicTagIdentityRefiner($libDb, $factory, new \App\Library\Identity\MediaIdentityRepository($libDb, $logger, $factory), $transaction, $logger),
            new \App\MediaServer\Repositories\MediaServerTagRepository($libDb, $factory, $logger),
            self::createStub(\App\MediaServer\MediaServerPause::class),
        );
        $service = new PlexSyncService(
            $api,
            new MediaServerSatelliteWriter(
                $titles,
                new MediaServerVolumeRepository($libDb, $factory, $logger),
                $entries,
                $files,
                $targets,
                new \App\MediaServer\Repositories\MediaServerAnotherWorkRepository($libDb, $factory, $logger, new \App\Library\Identity\PeopleRepository($libDb, $factory, $logger), self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class), new \App\Library\Merge\MediaTitleOwedMergeRepository($libDb, $logger, $factory, new \App\Library\Owed\OwedWorkLedger($libDb, $logger, $factory))),
                $transaction,
                $resultHandler,
                $logger,
                new \Tests\Support\MediaServer\NoKeptOrderReads(),
                new \Tests\Support\MediaServer\NoLeftFolders(),
                sleeper: static function (int $seconds): void {},
            ),
            $titles,
            $entries,
            $files,
            new MediaServerTagRepository($libDb, $factory, $logger),
            $targets,
            new PeopleRepository($libDb, $factory, $logger),
            $connectionRepository,
            $resultHandler,
            $folderWatch ?? self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            $this->clock,
            $providerPrimary ?? self::createStub(\App\MediaServer\ProviderSetup\ProviderPrimaryLibraries::class),
            new \App\Connections\Plex\ProviderSetup\PlexProviderAgentLibraries($agentClient ?? self::agentClient([], [])),
            $providerAgent ?? self::createStub(\App\MediaServer\ProviderSetup\ProviderAgentLibraries::class),
            new MediaServerLibraryRepository($libDb, $factory, $logger),
            $this->sameShow ?? self::createStub(\App\MediaServer\EpisodeOrders\SameShowCheck::class),
        );
        $this->pipelines[$service] = $pipeline;

        return $service;
    }

    /**
     * A real {@see MediaWriteTransaction} over the test's own SQLite connection, so the
     * page-scoped write boundary the walk now opens runs BEGIN and COMMIT here
     * instead of being stubbed away. A passthrough mock would hide an unbalanced
     * transaction, which is precisely the failure mode worth catching.
     */
    private function passthroughWriteTransaction(
        MainDatabase $libDb,
        SqliteRunnerFactory $factory,
        LoggerInterface $logger,
    ): MediaWriteTransaction {

        return new MediaWriteTransaction($libDb, $logger, $factory);
    }

    /**
     * A movie section whose location overlaps the mocked app library_path (`/media`).
     *
     * @return array<string, mixed>
     */
    private function overlappingSection(): array
    {
        return ['key' => '1', 'type' => 'movie', 'title' => 'Movies', 'Location' => [['id' => 1, 'path' => '/media']]];
    }

    /**
     * The overlapping movie section plus the freshness attributes Plex reports on
     * `/library/sections` (raw epoch seconds + uuid).
     *
     * @return array<string, mixed>
     */
    private function overlappingSectionWithWatermark(int $updatedAt, int $scannedAt, string $uuid): array
    {
        return [
            'key' => '1', 'type' => 'movie', 'title' => 'Movies', 'uuid' => $uuid,
            'updatedAt' => $updatedAt, 'scannedAt' => $scannedAt, 'contentChangedAt' => $updatedAt,
            'Location' => [['id' => 1, 'path' => '/media']],
        ];
    }

    // The music split

    public function testExcludeSkipsAnArtistSectionWithoutFetching(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->artistSection()]));
        $api->expects(self::never())->method('getSectionItems');

        $stats = $this->syncWithMusicMode($api, MusicSectionMode::Exclude);

        self::assertSame(1, $stats->getSectionsSkipped());
        self::assertSame(0, $stats->getTitles());
    }

    public function testOnlyWalksTheArtistSectionAndSkipsTheMovieSection(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            $this->overlappingSection(),
            $this->artistSection(),
        ]));
        $api->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncWithMusicMode($api, MusicSectionMode::Only);

        self::assertSame(1, $stats->getSectionsSkipped(), 'the movie section must be held back under Only');
    }

    public function testIncludeIsTheUnchangedDefaultAndWalksMusic(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$this->artistSection()]));
        $api->expects(self::atLeastOnce())->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncWithMusicMode($api, MusicSectionMode::Include);

        self::assertSame(0, $stats->getSectionsSkipped());
    }

    /**
     * Why the filter is per SECTION. A held-back section must keep its watermark, or
     * the next scan reads it as fresh and never re-walks. Turning a crash between the
     * waves into permanently stale music data.
     */
    public function testAnExcludedArtistSectionLeavesItsWatermarkUntouched(): void
    {
        $section = $this->artistSectionWithWatermark(1000, 900, 'uuid-music');
        $this->seedState(1, $this->reportedState($section));
        $before = $this->scalar('SELECT remote_content_changed_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 2');
        self::assertNotSame('', $before, 'the seeded watermark must be readable for this test to mean anything');

        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([$section]));
        $api->expects(self::never())->method('getSectionItems');

        $this->syncWithMusicMode($api, MusicSectionMode::Exclude);

        self::assertSame(
            $before,
            $this->scalar('SELECT remote_content_changed_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = 2'),
            'a held-back section must not be stamped — the next scan has to walk it.',
        );
    }

    /** @return array<string, mixed> */
    private function artistSection(): array
    {
        return ['key' => '2', 'type' => 'artist', 'title' => 'Music', 'Location' => [['id' => 2, 'path' => '/media']]];
    }

    /** @return array<string, mixed> */
    private function artistSectionWithWatermark(int $updatedAt, int $scannedAt, string $uuid): array
    {
        return [
            'key' => '2', 'type' => 'artist', 'title' => 'Music', 'uuid' => $uuid,
            'updatedAt' => $updatedAt, 'scannedAt' => $scannedAt, 'contentChangedAt' => $updatedAt,
            'Location' => [['id' => 2, 'path' => '/media']],
        ];
    }

    private function syncWithMusicMode(PlexApiClient&Stub $api, MusicSectionMode $musicSections): MediaServerSyncStats
    {
        return $this->syncConnection(
            $this->service($api),
            $this->plexConnection(),
            false,
            ['/media'],
            false,
            false,
            null,
            false,
            $musicSections,
        );
    }

    /**
     * Walks one connection through {@see MediaServerSync}, with the arguments the adapter's
     * own `syncConnection()` took before that entry point moved there.
     *
     * @param list<string>|null $scopePaths
     */
    private function syncConnection(
        PlexSyncService       $service,
        Connection            $connection,
        bool                  $checkFiles = false,
        ?array                $scopePaths = null,
        bool                  $sweep = true,
        bool                  $respectWatermark = false,
        ?WorkProgressListener $progress = null,
        bool                  $enrichLeaves = false,
        MusicSectionMode      $musicSections = MusicSectionMode::Include,
        ?MediaServerSyncStatistics $statistics = null,
    ): MediaServerSyncStats {
        $sync = new MediaServerSync(
            $this->pipelines[$service],
            new MediaServerAdapters(['plex' => $service]),
            self::createStub(LoggerInterface::class),
            $statistics,
        );

        return $sync->syncConnection($connection, new MediaServerSyncRequest(
            sweep: $sweep,
            respectWatermark: $respectWatermark,
            checkFiles: $checkFiles,
            enrichLeaves: $enrichLeaves,
            musicSections: $musicSections,
            progress: $progress,
        ), $scopePaths);
    }

    private function libraries(): MediaServerLibraryRepository
    {
        return new MediaServerLibraryRepository($this->createMainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function targets(): MediaServerTargetRepository
    {
        return new MediaServerTargetRepository($this->createMainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ScanExclusionPolicyFactory::class));
    }

    /** Seeds a stored watermark and asserts the write succeeded. */
    private function seedState(int $connectionId, MediaServerLibraryState $state): void
    {
        self::assertTrue($this->libraries()->upsertLibraryState($connectionId, MediaServerService::from('plex'), $state, $this->old)->isSuccess());
    }

    /**
     * The reported {@see MediaServerLibraryState} for a raw section array, asserted non-null.
     *
     * @param array<string, mixed> $section
     */
    private function reportedState(array $section): MediaServerLibraryState
    {
        $state = MediaServerLibraryState::fromPlexSection($section);
        self::assertNotNull($state);
        return $state;
    }

    private function scalar(string $sql): string
    {
        $value = $this->db()->querySingle($sql);
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Fetches one row as an associative array (empty when the query yields no row).
     *
     * @return array<string, mixed>
     */
    private function row(string $sql): array
    {
        $result = $this->db()->query($sql);
        if ($result === false) {
            return [];
        }
        $row = $result->fetchArray(SQLITE3_ASSOC);
        return is_array($row) ? $row : [];
    }

    // Helpers

    /**
     * `$transaction` overrides the real passthrough boundary. Pass a mock whose `run()`
     * returns null to simulate a writer lock the run cannot acquire.
     */
    /**
     * @param list<array{id: int, identifier: string, uri: string}> $providers
     * @param list<\App\Connections\Plex\ProviderSetup\PlexMetadataAgent> $agents
     */
    private static function agentClient(array $providers, array $agents): \App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient
    {
        $client = self::createStub(\App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient::class);
        $client->method('providers')->willReturn(Result::successWithArray($providers));
        $client->method('agents')->willReturn(Result::successWithArray($agents));

        return $client;
    }

    private function service(PlexApiClient&Stub $api, ?MetadataMergeService $merge = null, ?MediaWriteTransaction $transaction = null, ?\App\MediaServer\FolderWatchStatusStore $folderWatch = null, ?LoggerInterface $logger = null, ?\App\MediaServer\ProviderSetup\ProviderPrimaryLibraries $providerPrimary = null, ?\App\MediaServer\ProviderSetup\ProviderAgentLibraries $providerAgent = null, ?\App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient $agentClient = null): PlexSyncService
    {
        $api->method('getFolderWatchStatus')->willReturn(Result::successWithObject(\App\Connections\Registry\FolderWatchStatus::Unknown));
        $api->method('getIdentity')->willReturn(Result::successWithString('server-machine-id'));
        // A library of series names no order of its own unless the test says one.
        $api->method('getSectionEpisodeOrder')->willReturn(Result::successWithString(''));

        $logger ??= self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $libDb = $this->createMainDatabase();

        $connectionRegistry = self::createStub(ConnectionRegistry::class);
        $connectionRegistry->method('buildConnectionBaseUrl')->willReturn('http://plex.local:32400');

        // The app tracks one library path, `/media`; the overlappingSection() location
        // sits under it, the non-overlapping test's does not.
        $libraryPathCache = self::createStub(LibraryPathCache::class);
        $libraryPathCache->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray([['path' => '/media', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [1]]]));

        // When a stale row survives the sweep, affectedTitleIds() is non-empty and the
        // merge runs; give the mock a real Result to return. A test that needs to assert
        // on the merge (e.g. "never called when nothing walked") passes its own mock.
        if ($merge === null) {
            $merge = self::createStub(MetadataMergeService::class);
            $merge->method('mergeTitles')->willReturn(Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test'));
        }


        return $this->buildService($libDb, $api, $connectionRegistry, $libraryPathCache, $merge, $transaction ?? $this->passthroughWriteTransaction($libDb, $factory, $logger), $folderWatch, $logger, $providerPrimary, $providerAgent, $agentClient);
    }

    private function plexConnection(): Connection
    {
        return new Connection('plex_main', 'Plex', 'plex', true, 'plex.local', 32400, false, '', 'tok', '');
    }

    private function db(): SqliteConnection
    {
        return $this->createMainDatabase()->getDb();
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->createMainDatabase(), self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        $main = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        if ($this->withRuntime) {
            // Every connection of the test attaches the same runtime file, as the app's connection does.
            self::assertTrue($main->getDb()->exec("ATTACH DATABASE '" . str_replace("'", "''", $this->tempDir . '/runtime.db') . "' AS runtime"));
            (new \App\Core\Database\Schema\RuntimeSchema())->ensure($main->getDb());
        }

        return $main;
    }

    private static function unmatchedSyncsStub(): \App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository
    {
        $misses = self::createStub(\App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository::class);
        $misses->method('recordMiss')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $misses->method('clear')->willReturn(\App\Core\Models\Result::successWithInt(0));

        return $misses;
    }

    private static function owedReadsStub(): \App\MediaServer\Repositories\MediaServerOwedReadRepository
    {
        $owedReads = self::createStub(\App\MediaServer\Repositories\MediaServerOwedReadRepository::class);
        $owedReads->method('answered')->willReturn(Result::successWithArray([]));
        $owedReads->method('forgetConnection')->willReturn(\App\Core\Models\Result::successWithInt(0));

        return $owedReads;
    }

    /**
     * The scan's scoped pass over `$service`, through {@see MediaServerSync}, with the arguments
     * the adapter's own entry point took before the scan reached it through the port.
     *
     * @param list<string> $scopePaths
     * @param array<string, MediaServerFeedTitles> $feedTitles
     * @return array<string, MediaServerSyncStats>
     */
    private function syncScopedForPaths(
        PlexSyncService       $service,
        array                 $scopePaths,
        bool                  $sweep,
        bool                  $checkFiles = false,
        bool                  $respectWatermark = false,
        ?WorkProgressListener $progress = null,
        MusicSectionMode      $musicSections = MusicSectionMode::Include,
        ?DeferredMerge        $deferredMerge = null,
        array                 $feedTitles = [],
    ): array {
        $sync = new MediaServerSync(
            $this->pipelines[$service],
            new MediaServerAdapters(['plex' => $service]),
            self::createStub(LoggerInterface::class),
        );

        return $sync->syncScopedForPaths(MediaServerService::from('plex'), $scopePaths, new MediaServerSyncRequest(
            sweep: $sweep,
            respectWatermark: $respectWatermark,
            checkFiles: $checkFiles,
            musicSections: $musicSections,
            progress: $progress,
            deferredMerge: $deferredMerge,
            feedTitles: $feedTitles,
        ));
    }
}
