<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Services;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilyChangeFeed;
use App\Connections\Jellyfin\Services\JellyfinFamilyIdentityRefresher;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Repositories\MediaServerVolumeRepository;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerAdapters;
use App\MediaServer\Sync\MediaServerSatelliteWriter;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\Sync\MediaServerWalkCover;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\LargeLibraryTargetRepository;
use Tests\Support\MigrationStates;
use Tests\Support\RecordingWorkProgress;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Outcome tests for the Jellyfin-family walk.
 *
 * Real satellite/connection repositories on a temp database; only the HTTP adapter is
 * stubbed, so the guardrails these cover (matched-only decoration, the partial-run sweep
 * guard, the freshness gate) are exercised for real rather than mocked into existence.
 *
 * The Emby cases at the bottom are not a copy of the Jellyfin ones: they assert the
 * things that would break if the single shared walk had been quietly Jellyfin-shaped.
 * The derived `service` stamp, Emby's `mediasource_<id>` file key, and the two services
 * coexisting on one title. Everything they do NOT re-assert is deliberate; re-testing the
 * shared body per service would be a fence anchored on a copy.
 */
#[AllowMockObjectsWithoutExpectations]
final class JellyfinFamilySyncServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string LIBRARY_ID = 'b0b6c93c185f583dbfc39c45b4e17951';

    /** The newest file the server reports in the music tests, 2026-08-05T09:00:00Z. */
    private const int NEWEST_CREATED = 1785920400;

    private string $tempDir;
    private string $old = '2000-01-01 00:00:00';

    /** Latched by {@see recentDate()} on first use. See the note there. */
    private ?string $recentDate = null;

    /**
     * ONE MainDatabase for the whole test. Every component must share it.
     *
     * Handing each collaborator its own instance opens a separate SQLite3 connection to
     * the same file, and the writer lock one holds then blocks the next inside its retry
     * policy: the test does not fail, it HANGS. Production shares a single instance via
     * the container, so sharing here is also the more faithful setup.
     */
    private ?MainDatabase $mainDatabase = null;

    /** @var \WeakMap<JellyfinFamilySyncService, MediaServerSyncPipeline> the pipeline each built service runs on */
    private \WeakMap $pipelines;

    protected function setUp(): void
    {
        $this->pipelines = new \WeakMap();
        $this->tempDir = $this->createTemporaryDirectory('jfsync');
        $this->runMigration();

        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'jellyfin_main', 'Jellyfin', 'jellyfin')");
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'emby_main', 'Emby', 'emby')");
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Movie', '/media/Movies/Movie', 'movie', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '{$this->old}', '{$this->old}')");
        // `directory` is a GENERATED column and file_extension/file_size/file_mtime are
        // NOT NULL. An insert that names the first or omits the rest fails silently and
        // the whole match path then reads as "the app does not track this file".
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (1, 1, '/media/Movies/Movie/movie.mkv', 'movie.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        // A tracked album + one of its tracks, for the music walk.
        // `kind` is 'album'. The canonical value {@see \App\Config\Model\MediaKind::titleKind()}
        // maps a `music` library path to. The scoped music pass selects on it.
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'An Album', '/media/Music/An Artist/An Album', 'album', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (2, 2, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (2, 2, '/media/Music/An Artist/An Album/01 A Track.flac', '01 A Track.flac', 'flac', 2048, 1700000000, '{$this->old}')");
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    // Guardrail 9: decorate the app's library, never mirror the server

    public function testAMatchedMovieWritesTitleAndFileRows(): void
    {
        $api = $this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]);

        $stats = $this->syncAll($api);

        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $stats->getFiles());
        self::assertSame(0, $stats->getUnmatchedFiles());
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE service = 'jellyfin' AND remote_id = 'jf-1'"));
        // A 32-hex id must survive as TEXT. An int cast anywhere in the chain
        // would store 0 and collide every Jellyfin title onto one row.
        self::assertSame(self::LIBRARY_ID, $this->scalar("SELECT remote_library_id FROM mediaserver_titles WHERE service = 'jellyfin'"));
    }

    /**
     * A walk that refreshes reads the cast and crew of each title it wrote, by ID and with no
     * other field, and writes them as this connection's credits: each person with the role, the
     * character, the billing, and the address of the photo on this connection.
     */
    public function testAWalkWritesTheCastOfEachTitleItWrote(): void
    {
        $api = $this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]);
        $asked = [];
        $api->method('getPeopleByIds')->willReturnCallback(static function (string $b, string $t, array $ids) use (&$asked): Result {
            $asked[] = $ids;

            return Result::successWithArray(['jf-1' => ['Id' => 'jf-1', 'People' => [
                ['Name' => 'Ava Stone', 'Id' => 'p1', 'Role' => 'Captain', 'Type' => 'Actor', 'PrimaryImageTag' => 'abc123'],
                ['Name' => 'Ben Hale', 'Id' => 'p2', 'Role' => 'Pilot', 'Type' => 'Actor'],
                ['Name' => 'Cleo Park', 'Id' => 'p3', 'Type' => 'Director'],
            ]]]);
        });

        $this->syncAll($api);

        self::assertSame([['jf-1']], $asked);
        $rows = $this->db()->query(
            'SELECT p.name, c.role_kind, c.character_name, c.sort_order, c.server_connection_id, c.provider_connection_id, p.photo_url, p.mediaserver_person_key
               FROM media_title_people c JOIN people p ON p.id = c.person_id WHERE c.media_title_id = 1 ORDER BY c.role_kind, c.sort_order',
        );
        self::assertNotFalse($rows);
        $credits = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $credits[] = $row;
        }
        self::assertSame([
            ['name' => 'Ava Stone', 'role_kind' => 'actor', 'character_name' => 'Captain', 'sort_order' => 0, 'server_connection_id' => 1, 'provider_connection_id' => null, 'photo_url' => 'jellyfin://jellyfin_main/Items/p1/Images/Primary?tag=abc123', 'mediaserver_person_key' => null],
            ['name' => 'Ben Hale', 'role_kind' => 'actor', 'character_name' => 'Pilot', 'sort_order' => 1, 'server_connection_id' => 1, 'provider_connection_id' => null, 'photo_url' => null, 'mediaserver_person_key' => null],
            ['name' => 'Cleo Park', 'role_kind' => 'director', 'character_name' => null, 'sort_order' => 0, 'server_connection_id' => 1, 'provider_connection_id' => null, 'photo_url' => null, 'mediaserver_person_key' => null],
        ], $credits);
    }

    /**
     * A plain pass reads the cast only of a title that shows none yet. A title that shows Plex's
     * cast keeps it, and the server is not asked, because asking costs and refreshing is Scan &
     * Update's job. The credits of Plex stay whole in a refresh too, beside Jellyfin's own.
     */
    public function testAPlainPassAsksNoCastOfATitleThatShowsOneAndARefreshKeepsPlexs(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex_main', 'Plex', 'plex')");
        $db->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES (50, 'Dana Fox', '9001', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order, server_connection_id, created_at, updated_at)
                   VALUES (1, 50, 'actor', 'Medic', 0, 3, '{$this->old}', '{$this->old}')");
        $api = $this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]);
        $asked = 0;
        $api->method('getPeopleByIds')->willReturnCallback(static function () use (&$asked): Result {
            $asked++;

            return Result::successWithArray(['jf-1' => ['Id' => 'jf-1', 'People' => [['Name' => 'Ava Stone', 'Id' => 'p1', 'Role' => 'Captain', 'Type' => 'Actor']]]]);
        });

        $this->syncConnection($this->service($api), $this->connection(), ['/media/Movies'], false);
        self::assertSame(0, $asked, 'a plain pass asks nothing of a title that shows a cast');

        $this->syncAll($api);
        self::assertSame(1, $asked);
        self::assertSame(
            'Ava Stone:1,Dana Fox:3',
            $this->scalar('SELECT GROUP_CONCAT(p.name || \':\' || c.server_connection_id, \',\') FROM (SELECT * FROM media_title_people ORDER BY person_id DESC) c JOIN people p ON p.id = c.person_id WHERE c.media_title_id = 1'),
        );
    }

    /**
     * A movie whose file the app does not track gets NO satellite row at all. The sync
     * decorates the library, it never mirrors Jellyfin.
     */
    public function testAnUntrackedMovieProducesNoRows(): void
    {
        $api = $this->apiWithMovies([$this->movieItem('jf-2', '/media/Movies/Unknown/other.mkv')]);

        $stats = $this->syncAll($api);

        self::assertSame(0, $stats->getTitles());
        self::assertSame(0, $stats->getFiles());
        self::assertSame(1, $stats->getUnmatchedFiles());
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE service = 'jellyfin'"));
    }

    /**
     * A movie whose video a library scan found gone keeps its title row while the server still
     * lists the movie, because the row records that the server holds the title, which the request
     * after the scan reads to send the server a library scan of the movie's folder alone. A pass
     * that refreshes finds no tracked file under the item, and the title its stored row names keeps
     * the row. A row of an item the server no longer lists still goes.
     */
    public function testARefreshKeepsTheRowOfAMovieTheServerStillListsAfterItsVideoWentAway(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, title, created_at, updated_at)
                   VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-1', 'movie', 'A Movie', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-dropped', 'movie', '{$this->old}', '{$this->old}')");
        $db->exec("UPDATE media_files SET deleted_at = '{$this->old}' WHERE id = 1");

        $stats = $this->syncAll($this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]), sweep: true);

        self::assertSame(1, $stats->getUnmatchedFiles(), 'the video is gone, so the file matches nothing');
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'jf-1' AND media_title_id = 1"), 'the server still lists the movie');
        self::assertNotSame($this->old, $this->scalar("SELECT updated_at FROM mediaserver_titles WHERE remote_id = 'jf-1'"), 'the pass wrote the row again');
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'jf-dropped'"), 'the server no longer lists that item');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM media_titles WHERE id = 1'));
    }

    /**
     * A series whose every episode a library scan found gone, as when its folder went, keeps its
     * title row while the server still lists the series, also when it is the only series of its
     * library, so no episode of the library matched. A series the server no longer lists loses its
     * row as before.
     */
    public function testARefreshKeepsTheRowOfASeriesTheServerStillListsAfterItsEpisodesWentAway(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1'], leafCount: 1);
        $this->seedShow(4, 'series-b', ['ep-b1'], leafCount: 1);
        $this->db()->exec('UPDATE media_files SET deleted_at = \'' . $this->old . '\' WHERE id IN (301, 401)');
        $calls = [];
        $api = $this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $calls);

        $this->syncConnection($this->service($api), $this->connection(), null, true, false, null, true);

        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'series-a' AND media_title_id = 3"), 'the server still lists the series');
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'series-b'"), 'the server no longer lists that series');
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM media_titles WHERE id IN (3, 4)'));
    }

    /**
     * `library_type` is the title kind of the item's MediaKind. A Series lands as the series
     * title kind, which Plex writes too and `MediaServerWinningRow::kindMatchCase()` matches.
     * A wrong value is invisible to every other test: rows still write, counts still match,
     * and only the kind tiebreak silently stops seeing Jellyfin and Emby series.
     */
    public function testASeriesWritesTheSeriesTitleKind(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (3, 3, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Shows', 'CollectionType' => 'tvshows',
            'Locations' => ['/media/Movies'],
        ]]));
        $episode = [
            'Id'           => 'ep-1',
            'Type'         => 'Episode',
            'Name'         => 'Pilot',
            'Path'         => '/media/Movies/Show/S01E01.mkv',
            'MediaSources' => [['Id' => 'ep-1', 'Path' => '/media/Movies/Show/S01E01.mkv']],
            'SeriesId'     => 'series-1',
            'SeasonId'     => 'season-1',
        ];
        $series = ['Id' => 'series-1', 'Type' => 'Series', 'Name' => 'Show'];
        $api->method('getItems')->willReturnCallback(
            static fn(string $b, string $t, string $p, array $types, int $start): Result => Result::successWithArray([
                'items' => $start === 0 ? match ($types[0] ?? '') {
                    'Episode' => [$episode],
                    'Series'  => [$series],
                    default   => [],
                } : [],
                'total' => in_array($types[0] ?? '', ['Episode', 'Series'], true) ? 1 : 0,
            ]),
        );

        $this->syncAll($api);

        self::assertSame(
            'series',
            $this->scalar("SELECT library_type FROM mediaserver_titles WHERE service = 'jellyfin' AND remote_id = 'series-1'"),
            'a Series row must carry the series title kind',
        );
    }

    /**
     * Two series folders the server matched to one show share a presentation key, and Jellyfin
     * then lists and fetches only one of them to a request that names a user, as it did on lab
     * guest 1095 for 007: Road to a Million and 100 Cooks, both matched to Catfish: The TV Show.
     * Each folder's episodes still name their own series, so each series is read by its ID with no
     * user and each title gets its row.
     */
    public function testSeriesThatShareAPresentationKeyEachGetTheirTitleRow(): void
    {
        $db = $this->db();
        $episodes = [];
        $series = [];
        foreach ([3 => 'Road', 4 => 'Cooks'] as $id => $name) {
            $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$name}', '/media/Movies/{$name}', 'series', '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, {$id}, '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                       VALUES ({$id}, {$id}, '/media/Movies/{$name}/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
            $episodes[] = [
                'Id'           => "ep-{$id}",
                'Type'         => 'Episode',
                'Name'         => 'Pilot',
                'Path'         => "/media/Movies/{$name}/S01E01.mkv",
                'MediaSources' => [['Id' => "ep-{$id}", 'Path' => "/media/Movies/{$name}/S01E01.mkv"]],
                'SeriesId'     => "series-{$id}",
                'SeasonId'     => "season-{$id}",
            ];
            $series["series-{$id}"] = ['Id' => "series-{$id}", 'Type' => 'Series', 'Name' => 'Another Show', 'PresentationUniqueKey' => 'shared-key'];
        }

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Shows', 'CollectionType' => 'tvshows',
            'Locations' => ['/media/Movies'],
        ]]));
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music, ?string $bound, ?string $userId) use ($episodes, $series): Result {
                $listed = match ($types[0] ?? '') {
                    'Episode' => $episodes,
                    'Series'  => $userId === null ? array_values($series) : [$series['series-3']],
                    default   => [],
                };

                return Result::successWithArray(['items' => $start === 0 ? $listed : [], 'total' => count($listed)]);
            },
        );
        $api->method('getItemsByIds')->willReturnCallback(
            static function (string $b, string $t, array $ids, bool $music = false, ?string $userId = null) use ($series): Result {
                $asked = array_values(array_filter($series, static fn(string $id): bool => in_array($id, $ids, true), ARRAY_FILTER_USE_KEY));

                return Result::successWithArray($userId === null ? $asked : array_slice($asked, 0, 1));
            },
        );

        $this->syncAll($api);

        self::assertSame(
            '3,4',
            $this->scalar("SELECT GROUP_CONCAT(media_title_id) FROM (SELECT media_title_id FROM mediaserver_titles WHERE service = 'jellyfin' AND library_type = 'series' ORDER BY media_title_id)"),
            'each series folder gets its title row, though the server lists one of the two to a user',
        );
    }

    /** A library whose Locations do not overlap any app library_path is never walked. */
    public function testALibraryWithNoAppOverlapIsSkippedWithoutFetching(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Elsewhere', 'CollectionType' => 'movies',
            'Locations' => ['/somewhere/else'],
        ]]));
        $api->expects(self::never())->method('getItems');

        $stats = $this->syncAll($api);

        self::assertSame(1, $stats->getSectionsSkipped());
        self::assertSame(0, $stats->getTitles());
    }

    /** An unsupported collection type (boxsets/photos/books) is skipped, not guessed at. */
    public function testAnUnsupportedCollectionTypeIsSkippedWithoutFetching(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Home Videos', 'CollectionType' => 'homevideos',
            'Locations' => ['/media/Movies'],
        ]]));
        $api->expects(self::never())->method('getItems');

        $stats = $this->syncAll($api);

        self::assertSame(1, $stats->getSectionsSkipped());
    }

    // Partial-run sweep guard

    /**
     * A failed page fetch must NOT trigger the stale sweep: rows the server still has
     * went un-stamped, and sweeping on that basis would mass-delete real data.
     */
    public function testAFailedPageSkipsTheStaleSweep(): void
    {
        // A satellite row stamped long ago. A sweep of this library would delete it.
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                           VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'stale-1', 'movie', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getItems')->willReturn(Result::runtimeFailure('page fetch exploded', LogLevel::Warning)->withCategory('test'));

        $stats = $this->syncAll($api, sweep: true);

        self::assertGreaterThan(0, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'stale-1'"),
            'a partial run must never sweep',
        );
    }

    /**
     * A page that times out once and then answers is asked for once more, so Jellyfin's and
     * Emby's runs end whole, the sweep runs, and the title is read.
     */
    public function testAPageThatTimesOutOnceIsAskedAgainAndTheRunEndsWhole(): void
    {
        foreach ([null, $this->embyConnection()] as $connection) {
            $item = $connection === null ? $this->movieItem('m1', '/media/Movies/Movie/movie.mkv') : $this->embyMovieItem('m1', '/media/Movies/Movie/movie.mkv');
            $asked = 0;
            $api = $this->createMock(JellyfinFamilyApiClient::class);
            $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
            $api->method('getLibraries')->willReturn($this->librariesPayload());
            $api->method('getItems')->willReturnCallback(
                static function (string $b, string $t, string $p, array $types, int $start) use ($item, &$asked): Result {
                    $asked++;

                    return $asked === 1
                        ? Result::runtimeFailure('Operation timed out after 30001 milliseconds with 0 bytes received', LogLevel::Warning)->withCategory('test')
                        : Result::successWithArray(['items' => $start === 0 ? [$item] : [], 'total' => 1]);
                },
            );

            $stats = $connection === null ? $this->syncAll($api, sweep: true) : $this->syncConnection($this->service($api, $connection), $connection);

            self::assertSame(0, $stats->getPagesFailed(), $connection === null ? 'Jellyfin' : 'Emby');
            self::assertSame(1, $stats->getTitles(), $connection === null ? 'Jellyfin' : 'Emby');
        }
    }

    // Freshness gate

    /**
     * An unchanged probe skips the walk entirely. The gate keeps a plain scan a
     * one-minute scan (docs/LIBRARY_SCAN_CONTRACT.md).
     */
    public function testAnUnchangedProbeSkipsTheWalk(): void
    {
        $probe = '2026-08-04T11:05:47.3144007Z';
        $this->seedLibraryState((int) strtotime($probe));

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Cinema',
            'CollectionType' => 'movies',
            'Locations'      => ['/media/Movies'],
        ]]));
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString($probe));
        $api->expects(self::never())->method('getItems');

        $stats = $this->syncScoped($api, respectWatermark: true);

        self::assertSame(1, $stats->getSectionsFresh());
        self::assertSame(0, $stats->getTitles());
        self::assertSame('Cinema', $this->scalar('SELECT title FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * An owed read's library mark is the newest item's `DateCreated` and the scan stamp, read with
     * no walk. The scan stamp is the end of the last completed library scan task, read once per
     * run, the newest item, and the library's item count, because a refresh of one library or a
     * path scan runs no task and leaves only a changed library behind.
     */
    public function testTheLibraryMarkIsTheProbeReadWithoutAWalk(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Cinema',
            'CollectionType' => 'movies',
            'Locations'      => ['/media/Movies'],
        ]]));
        $api->expects(self::once())->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-04T11:05:47Z'));
        $api->expects(self::once())->method('getLibraryScanEndedAt')->willReturn(Result::successWithString('2026-08-05T02:00:00.0000000Z'));
        $api->expects(self::once())->method('probeLibraryTotal')->with(self::anything(), self::anything(), self::LIBRARY_ID, ['Movie'])
            ->willReturn(Result::successWithArray(['total' => 7, 'server_time' => 1786000000]));
        $api->expects(self::never())->method('getItems');
        $service = $this->service($api);
        $sync = new MediaServerSync($this->pipelines[$service], new MediaServerAdapters(['jellyfin' => $service]), self::createStub(LoggerInterface::class));

        $marks = $sync->libraryMarks($this->connection(), ['/media/Movies/Movie']);

        $newest = (int) strtotime('2026-08-04T11:05:47Z');
        self::assertSame([self::LIBRARY_ID => [
            'mark'            => '|||' . $newest . '|2026-08-05T02:00:00.0000000Z|' . $newest . '|7',
            'scan'            => '2026-08-05T02:00:00.0000000Z|' . $newest . '|7',
            'title_paths'     => ['/media/Movies/Movie'],
            'walked_through'  => null,
            'walked_mark'     => '',
            'state_read'      => true,
        ]], $marks, 'The mark carries the newest entry the probe read, and no walk stored a scan time.');
    }

    /**
     * A server that never ran its library scan task, or whose count probe failed, still gives the
     * parts it can, so a library whose items changed counts a scan.
     */
    public function testAScanStampKeepsThePartsTheServerGives(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Cinema',
            'CollectionType' => 'movies',
            'Locations'      => ['/media/Movies'],
        ]]));
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-04T11:05:47Z'));
        $api->method('getLibraryScanEndedAt')->willReturn(Result::success('the library scan has not completed.', LogLevel::Debug));
        $api->method('probeLibraryTotal')->willReturn(Result::runtimeFailure('timed out'));
        $service = $this->service($api);
        $sync = new MediaServerSync($this->pipelines[$service], new MediaServerAdapters(['jellyfin' => $service]), self::createStub(LoggerInterface::class));

        $marks = $sync->libraryMarks($this->connection(), ['/media/Movies/Movie']);

        self::assertSame('|' . strtotime('2026-08-04T11:05:47Z') . '|', $marks[self::LIBRARY_ID]['scan'] ?? null);
    }

    /**
     * SF2. A probe that fails gives no library state, so an owed read can tell it from a
     * library that holds no entry, and the scan task is not read for it.
     */
    public function testAFailedProbeGivesAnOwedReadNoLibraryState(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Cinema',
            'CollectionType' => 'movies',
            'Locations'      => ['/media/Movies'],
        ]]));
        $api->method('getNewestItemCreatedAt')->willReturn(Result::runtimeFailure('timed out'));
        $api->expects(self::never())->method('getLibraryScanEndedAt');
        $service = $this->service($api);
        $sync = new MediaServerSync($this->pipelines[$service], new MediaServerAdapters(['jellyfin' => $service]), self::createStub(LoggerInterface::class));

        $marks = $sync->libraryMarks($this->connection(), ['/media/Movies/Movie']);

        self::assertSame([self::LIBRARY_ID => ['mark' => '', 'scan' => '', 'title_paths' => ['/media/Movies/Movie'], 'walked_through' => null, 'walked_mark' => '', 'state_read' => false]], $marks);
    }

    /** A newer item on the server moves the probe, so the library is re-walked. */
    public function testANewerItemMakesTheLibraryStale(): void
    {
        $this->seedLibraryState((int) strtotime('2026-08-04T11:05:47Z'));

        $api = $this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-05T09:00:00.0000000Z'));

        $stats = $this->syncScoped($api, respectWatermark: true);

        self::assertSame(0, $stats->getSectionsFresh());
        self::assertSame(1, $stats->getTitles());
    }

    /**
     * A FAILED probe must walk, not skip. Without this the sync would compare two
     * all-null stamp tuples, find them equal, and pin the library to "fresh" forever.
     * A library that could then never gain satellite rows, with no error anywhere.
     */
    public function testAFailedProbeWalksInsteadOfReadingAsFresh(): void
    {
        $this->seedLibraryState(null);

        $api = $this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::runtimeFailure('probe failed', LogLevel::Warning)->withCategory('test'));

        $stats = $this->syncScoped($api, respectWatermark: true);

        self::assertSame(0, $stats->getSectionsFresh(), 'no signal must never read as fresh');
        self::assertSame(1, $stats->getTitles());
    }

    /** A force pass never probes at all. It always walks. */
    public function testAForcePassDoesNotProbe(): void
    {
        $this->seedLibraryState((int) strtotime('2026-08-04T11:05:47Z'));

        $api = $this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]);
        $api->expects(self::never())->method('getNewestItemCreatedAt');

        $stats = $this->syncAll($api);

        self::assertSame(1, $stats->getTitles());
    }

    // harness

    // Music: the two-pass album grain

    /**
     * The album pass links `MusicAlbum.Id` back to the tracks written by the track pass
     * through the in-memory `$titleIdByAlbumId` map, and writes ONE
     * `library_type = 'album'` title row carrying the denormalized album artist.
     *
     * This covers the only path that a live walk never proved. The
     * 2026-08-06 music walk completed its track pass (every entry, every file,
     * 0 unmatched) and then died in the album pass on a stale-process error, so the
     * album half had ZERO end-to-end evidence. It is also the half that cannot be
     * retried cheaply: `$titleIdByAlbumId` is built during the track pass and lives only
     * in memory, so re-running the album pass means re-walking every track (~2.4 h).
     * That asymmetry is exactly why it belongs in a test rather than in a live walk.
     */
    public function testTheAlbumPassLinksAlbumsToTracksByAlbumId(): void
    {
        $api = $this->apiWithMusic(
            tracks: [$this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac')],
            albums: [$this->albumItem('alb-1')],
        );

        $stats = $this->syncConnection($this->service($api), $this->connection());

        // The track pass's job HERE is to match the file and seed $titleIdByAlbumId.
        // It does not also attach a `mediaserver_entries` row, because that needs the
        // app's own music identity chain (a media_volume + a media_entry whose number
        // matches `IndexNumber`. See selectCanonicalEntry()), which this fixture does
        // not build. That half already has live proof: the 2026-08-06 walk wrote 293,000
        // entries and files with 0 unmatched. What it never proved is below.
        self::assertSame(1, $stats->getFiles(), 'the track pass must match the file');
        self::assertSame(1, $stats->getTitles(), 'the album pass must write the title');
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE service = 'jellyfin' AND library_type = 'album' AND remote_id = 'alb-1'"));
        // The album row hangs off the TRACK's resolved title. That is the link that the
        // failed live walk never got to exercise.
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE library_type = 'album' AND media_title_id = 2"));
        self::assertSame('An Artist', $this->scalar("SELECT artist_title FROM mediaserver_titles WHERE library_type = 'album'"));
        self::assertSame('art-1', $this->scalar("SELECT artist_remote_id FROM mediaserver_titles WHERE library_type = 'album'"));
    }

    /**
     * The trap: on Emby a track's `ParentId` is its physical folder, not
     * its album. A `ParentId`-based link looks perfect on Jellyfin (where the two agree)
     * and silently writes ZERO albums on Emby. Here they deliberately disagree, so only
     * an `AlbumId` implementation can pass.
     */
    public function testTheAlbumLinkSurvivesParentIdDisagreeingWithAlbumIdAsOnEmby(): void
    {
        $track = $this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac');
        $track['ParentId'] = 'a-folder-node-that-is-not-the-album';

        $stats = $this->syncConnection($this->service($this->apiWithMusic(tracks: [$track], albums: [$this->albumItem('alb-1')])), $this->connection());

        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE library_type = 'album' AND remote_id = 'alb-1'"));
    }

    /**
     * Emby took 30.7 s for a 500-album page that asked for `ChildCount` and
     * `RecursiveItemCount` under a user context, and 0.58 s without them. A full track pass has
     * seen every track, so the album pass leaves both out and writes the tracks it counted.
     * The second track of the album has no local file, and it still counts, because the
     * server's count is of what the server holds.
     */
    public function testAFullMusicWalkCountsAlbumTracksItselfAndSkipsTheServerCounts(): void
    {
        $albumPassAsksForCounts = null;
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Music', 'CollectionType' => 'music', 'Locations' => ['/media/Music'],
        ]]));
        $tracks = [
            $this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac'),
            $this->trackItem('trk-2', 'alb-1', '/media/Music/An Artist/An Album/02 Not On Disk.flac'),
            $this->trackItem('trk-3', 'alb-2', '/media/Music/Someone Else/Elsewhere/01 Other.flac'),
        ];
        $api->method('getItems')->willReturnCallback(
            function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music = false, ?string $since = null, ?string $user = null, array $artists = [], bool $childCounts = true) use ($tracks, &$albumPassAsksForCounts): Result {
                $isAlbumPass = in_array('MusicAlbum', $types, true);
                if ($isAlbumPass) {
                    $albumPassAsksForCounts = $childCounts;
                }
                $items = $isAlbumPass ? [$this->albumItem('alb-1')] : $tracks;

                return Result::successWithArray(['items' => $start === 0 ? $items : [], 'total' => count($items)]);
            },
        );

        $this->syncConnection($this->service($api), $this->connection());

        self::assertFalse($albumPassAsksForCounts, 'the album pages must not ask the server to count children');
        self::assertSame(2, $this->intScalar("SELECT leaf_count FROM mediaserver_titles WHERE remote_id = 'alb-1'"));
        self::assertSame(2, $this->intScalar("SELECT child_count FROM mediaserver_titles WHERE remote_id = 'alb-1'"));
    }

    /**
     * A track pass that lost a page has not seen every track, so its tally would undercount.
     * The album pass then asks the server for the counts, slow and right.
     */
    public function testAMusicWalkWithAFailedTrackPageAsksTheServerForAlbumCounts(): void
    {
        $albumPassAsksForCounts = null;
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Music', 'CollectionType' => 'music', 'Locations' => ['/media/Music'],
        ]]));
        $track = $this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac');
        $api->method('getItems')->willReturnCallback(
            function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music = false, ?string $since = null, ?string $user = null, array $artists = [], bool $childCounts = true) use ($track, &$albumPassAsksForCounts): Result {
                if (in_array('MusicAlbum', $types, true)) {
                    $albumPassAsksForCounts = $childCounts;
                    $album = $this->albumItem('alb-1') + ['ChildCount' => 12, 'RecursiveItemCount' => 12];

                    return Result::successWithArray(['items' => $start === 0 ? [$album] : [], 'total' => 1]);
                }
                if ($start > 0) {
                    return Result::runtimeFailure('page 2 timed out');
                }
                $page = [$track];
                for ($n = 1; $n < $limit; $n++) {
                    $page[] = $this->trackItem('other-' . $n, 'alb-other', '/elsewhere/' . $n . '.flac');
                }

                return Result::successWithArray(['items' => $page, 'total' => 1000]);
            },
        );

        $this->syncConnection($this->service($api), $this->connection());

        self::assertTrue($albumPassAsksForCounts);
        self::assertSame(12, $this->intScalar("SELECT leaf_count FROM mediaserver_titles WHERE remote_id = 'alb-1'"));
    }

    /**
     * A track listing that moves in both walks of a music library is read on to its end in the
     * second walk, and the album pass still runs after it. That track pass did not see a listing
     * that held still, so its tally may be off, and the album pass asks the server for the counts.
     */
    public function testAMusicWalkWhoseTracksMoveTwiceStillReadsItsAlbumsWithTheServerCounts(): void
    {
        $albumPassAsksForCounts = null;
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Music', 'CollectionType' => 'music', 'Locations' => ['/media/Music'],
        ]]));
        $tracks = [$this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac')];
        for ($n = 1; $n < 700; $n++) {
            $tracks[] = $this->trackItem('other-' . $n, 'alb-other', '/elsewhere/' . $n . '.flac');
        }
        $api->method('getItems')->willReturnCallback(
            function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music = false, ?string $since = null, ?string $user = null, array $artists = [], bool $childCounts = true) use (&$tracks, &$albumPassAsksForCounts): Result {
                if (in_array('MusicAlbum', $types, true)) {
                    $albumPassAsksForCounts = $childCounts;
                    $album = $this->albumItem('alb-1') + ['ChildCount' => 12, 'RecursiveItemCount' => 12];

                    return Result::successWithArray(['items' => $start === 0 ? [$album] : [], 'total' => 1]);
                }
                if ($start > 0) {
                    array_splice($tracks, 1, 1);
                }

                return Result::successWithArray(['items' => array_slice($tracks, $start, $limit), 'total' => count($tracks)]);
            },
        );

        $stats = $this->syncConnection($this->service($api), $this->connection());

        self::assertSame([1, 2], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
        self::assertTrue($albumPassAsksForCounts, 'The album pass runs after the second walk and asks the server for the counts.');
        self::assertSame(12, $this->intScalar("SELECT leaf_count FROM mediaserver_titles WHERE remote_id = 'alb-1'"));
    }

    // Walk progress: the line the dashboard shows for the ~35 minutes

    /**
     * The reported failure: a walk of a large music library reports its progress in LIBRARIES, so
     * a single music library moves the counter 0 → 1 and then says nothing for ~35
     * minutes. That is indistinguishable from a hung scan, and users read it as one.
     *
     * The fix is a nested `note()` per page. Asserted here on the real walk rather than on
     * the formatter alone, because the formatter was never the part that was missing.
     * The CALL was, and only an end-to-end run proves the page loop makes it.
     */
    public function testTheMusicWalkReportsItemProgressPerPageNotOncePerLibrary(): void
    {
        $progress = new RecordingWorkProgress();

        // A total far larger than the returned page, so the emitted line has to carry a
        // real denominator. A double whose total equals its page count would let a
        // hard-coded "1 of 1" pass.
        $api = $this->apiWithMusic(
            tracks: [$this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac')],
            albums: [$this->albumItem('alb-1')],
            reportedTotal: 1200,
        );

        $this->syncConnection($this->service($api), $this->connection(), progress: $progress);

        self::assertContains('Music: 500 of 1,200 tracks', $progress->lines, 'the page loop must name the library, the count and the grain');
        // Each page after the first starts on the last track already read, so it brings 499 new ones.
        self::assertContains('Music: 999 of 1,200 tracks', $progress->lines, 'progress must move per PAGE, not once per library');
        // The same count travels beside each page's line, for the count cell of the scan's checklist.
        $counts = array_values(array_filter($progress->noteCounts));
        self::assertContains('500 of 1,200 tracks', array_map(static fn(\App\Core\Progress\ProgressCount $count): string => $count->figure(), $counts));
        self::assertSame(['Music'], array_values(array_unique(array_map(static fn(\App\Core\Progress\ProgressCount $count): string => $count->label, $counts))));
    }

    /**
     * The uncountable tail. Both of these run after the page counter has stopped moving and
     * each takes minutes at music scale; without their own note they inherit the walk's
     * last line and the scan reads as frozen at 100 % of its pages.
     */
    public function testThePostWalkTailNamesItselfInsteadOfInheritingTheLastPageLine(): void
    {
        $progress = new RecordingWorkProgress();

        $api = $this->apiWithMusic(
            tracks: [$this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac')],
            albums: [$this->albumItem('alb-1')],
        );

        $this->syncConnection($this->service($api), $this->connection(), progress: $progress);

        self::assertContains('Music: counting items on the server', $progress->lines);
        self::assertContains('forgetting the items the server no longer lists', $progress->lines);
        self::assertContains('merging metadata', $progress->lines);
        // ...and stops naming it once it is done, because a note is sticky and would
        // otherwise ride the rest of the phase. (The per-chunk counter is not visible
        // here: this test mocks MetadataMergeService, so nothing drives the chunk
        // callback. MergeProgressTest pins that half.)
        self::assertSame('', $progress->lines[count($progress->lines) - 1], 'the merge clears its label when it finishes');
    }

    /** An album none of whose tracks the app tracks gets no title row (matched-only). */
    public function testAnAlbumWithNoTrackedTrackWritesNoTitle(): void
    {
        $api = $this->apiWithMusic(
            tracks: [$this->trackItem('trk-9', 'alb-9', '/media/Music/Someone Else/Other/01 x.flac')],
            albums: [$this->albumItem('alb-9')],
        );

        $stats = $this->syncConnection($this->service($api), $this->connection());

        self::assertSame(0, $stats->getTitles());
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE library_type = 'album'"));
    }

    /**
     * An album whose every track a library scan found gone keeps its title row while the server
     * still lists the album, also when no track of the library matched, and the row of an album
     * the server no longer lists goes.
     */
    public function testARefreshKeepsTheRowOfAnAlbumTheServerStillListsAfterItsTracksWentAway(): void
    {
        $db = $this->db();
        $db->exec("UPDATE media_files SET deleted_at = '{$this->old}' WHERE id = 2");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (2, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'alb-1', 'album', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (2, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'alb-dropped', 'album', '{$this->old}', '{$this->old}')");
        $api = $this->apiWithMusic(
            tracks: [$this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac')],
            albums: [$this->albumItem('alb-1')],
        );

        $this->syncConnection($this->service($api), $this->connection());

        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'alb-1' AND media_title_id = 2"), 'the server still lists the album');
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'alb-dropped'"), 'the server no longer lists that album');
    }

    /**
     * The page loop must send the BAR something, not just the line. A phase counts
     * libraries, so a large music library is one motionless unit; the note's
     * fraction is the only thing that moves the percent during the tens of minutes it
     * takes to cross.
     */
    public function testTheMusicWalkTellsTheBarHowFarThroughTheLibraryItIs(): void
    {
        $progress = new RecordingWorkProgress();
        $api = $this->apiWithMusic(
            tracks: [$this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac')],
            albums: [$this->albumItem('alb-1')],
            reportedTotal: 1200,
        );

        $this->syncConnection($this->service($api), $this->connection(), progress: $progress);

        $pageFractions = [];
        foreach ($progress->lines as $index => $line) {
            if (str_contains($line, ' of 1,200 tracks')) {
                $pageFractions[] = $progress->fractions[$index];
            }
        }
        self::assertNotSame([], $pageFractions, 'the paged walk must emit page lines');
        self::assertEqualsWithDelta(500 / 1200, $pageFractions[0], 0.0001);
        self::assertEqualsWithDelta(999 / 1200, $pageFractions[1], 0.0001);
        foreach ($pageFractions as $fraction) {
            self::assertLessThanOrEqual(1.0, $fraction, 'the overshooting last page must be clamped');
        }
    }

    // Artist-scoped music pass

    /**
     * The 87-minute regression. A scan that touched one artist folder must fetch that
     * artist's tracks, not enumerate the library.
     *
     * Measured on a production server 2026-08-11: seeding a music library spent 87 of the
     * scan's 90 minutes walking every track on Jellyfin and Emby to keep the few in
     * scope. The same work Plex did in 79 seconds. Unlike the incremental walk, this
     * narrowing needs no prior state, which is what makes it available on the run that
     * costs the most.
     *
     * The unfiltered listing is the discriminator: a scoped pass must never make one.
     */
    public function testAScopedMusicPassFiltersByArtistInsteadOfWalkingTheLibrary(): void
    {
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertSame(1, $stats->getTitles(), 'the album in scope is decorated');
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE library_type = 'album' AND media_title_id = 2"));
        $audioCalls = array_values(array_filter($calls, static fn(array $c): bool => $c['types'] === ['Audio']));
        self::assertCount(1, $audioCalls);
        self::assertSame(['art-1'], $audioCalls[0]['artists'], 'the track listing carries the artist filter');
        self::assertSame(
            [],
            array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] === [])),
            'no unfiltered listing may be made once the scoped pass is taken',
        );
    }

    /**
     * A listing by album artist leaves out a track the server credits to another album artist,
     * as Emby does for the two tracks with a guest artist on NEED by 3OH!3, so the album comes
     * back short of a track. The pass reads that album once more by its own id, which writes the
     * track's row, and the library is not walked.
     */
    public function testAnAlbumThatComesBackShortOfATrackIsReadByItsOwnId(): void
    {
        $this->insertGuestTrack();
        $calls = [];
        $api = $this->apiWithAGuestTrack($calls, albumReadListsIt: true);

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('emby'),
            ['/media/Music/An Artist'],
            sweep: false,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertContains(['parent' => 'alb-1', 'types' => ['Audio'], 'artists' => []], $calls, 'the short album is read by its own id');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files WHERE media_file_id = 22'), 'the guest track holds a row');
        self::assertSame([], array_values(array_filter($calls, static fn(array $c): bool => $c['parent'] === self::LIBRARY_ID && $c['artists'] === [])), 'the library is not walked');
        self::assertSame(1, $stats->getSectionsFresh(), 'the scoped pass stands');
    }

    /**
     * An album whose files are all newer than the server's last scan is not required to come
     * back, but when the server lists it anyway, as Emby listed nine of NEED's eleven tracks
     * on guest 723, the server has read the folder, so a track no newer than a track it listed
     * is short too, and the album is read by its own id.
     */
    public function testANewAlbumTheServerListedShortOfATrackIsReadByItsOwnId(): void
    {
        $this->insertGuestTrack();
        $this->db()->exec('UPDATE media_files SET file_mtime = ' . (self::NEWEST_CREATED + 60) . ' WHERE id IN (2, 22)');
        $calls = [];
        $api = $this->apiWithAGuestTrack($calls, albumReadListsIt: true);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-05T09:00:00Z'));

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('emby'),
            ['/media/Music/An Artist'],
            sweep: false,
            respectWatermark: true,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertContains(['parent' => 'alb-1', 'types' => ['Audio'], 'artists' => []], $calls, 'the short album is read by its own id');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files WHERE media_file_id = 22'), 'the guest track holds a row');
        self::assertSame(1, $stats->getSectionsFresh(), 'the scoped pass stands');
    }

    /** An album still short of a track after its own read sends the library to the full walk. */
    public function testAnAlbumStillShortAfterItsOwnReadWalksTheLibrary(): void
    {
        $this->insertGuestTrack();
        $calls = [];
        $api = $this->apiWithAGuestTrack($calls, albumReadListsIt: false);

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('emby'),
            ['/media/Music/An Artist'],
            sweep: false,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertCount(1, array_values(array_filter($calls, static fn(array $c): bool => $c['parent'] === self::LIBRARY_ID && $c['artists'] === [] && $c['types'] === ['Audio'])), 'the library is walked in full');
        self::assertSame(0, $stats->getSectionsFresh());
    }

    /** A second track of the fixture's album, whose server credits it to a guest artist. */
    private function insertGuestTrack(): void
    {
        $this->db()->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (22, 2, '/media/Music/An Artist/An Album/02 With A Guest.flac', '02 With A Guest.flac', 'flac', 2048, 1700000000, '{$this->old}')");
    }

    /**
     * A server whose listing by album artist leaves out the album's second track, and whose
     * listing under the album lists it when `$albumReadListsIt` holds.
     *
     * @param list<array{parent: string, types: list<string>, artists: list<string>}> $calls
     */
    private function apiWithAGuestTrack(array &$calls, bool $albumReadListsIt): JellyfinFamilyApiClient&MockObject
    {
        $first = $this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac');
        $guest = $this->trackItem('trk-2', 'alb-1', '/media/Music/An Artist/An Album/02 With A Guest.flac');
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Music',
            'CollectionType' => 'music',
            'Locations'      => ['/media/Music'],
        ]]));
        $api->method('findArtistsByName')->willReturn(Result::successWithArray([['id' => 'art-1', 'name' => 'An Artist', 'path' => null]]));
        // The server answers a track asked for by its ID with the album that holds it.
        $api->method('getItemsByIds')->willReturnCallback(
            fn(string $b, string $t, array $ids): Result => Result::successWithArray(in_array('trk-1', $ids, true) ? [$first] : [$this->albumItem('alb-1')]),
        );
        $api->method('getItems')->willReturnCallback(
            function (string $b, string $t, string $parent, array $types, int $start, int $limit, bool $music = false, ?string $minDate = null, ?string $userId = null, array $albumArtistIds = []) use (&$calls, $first, $guest, $albumReadListsIt): Result {
                if ($start === 0) {
                    $calls[] = ['parent' => $parent, 'types' => array_values($types), 'artists' => array_values($albumArtistIds)];
                }
                $items = match (true) {
                    in_array('MusicAlbum', $types, true) => [$this->albumItem('alb-1')],
                    $parent === 'alb-1' => $albumReadListsIt ? [$first, $guest] : [$first],
                    default => [$first],
                };

                return Result::successWithArray(['items' => $start === 0 ? $items : [], 'total' => count($items)]);
            },
        );

        return $api;
    }

    /**
     * The album grain must come back BY ID, never by paging the album listing.
     *
     * Two reasons. Paging 4,600 albums to find the handful in scope
     * costs more than the track fetch it follows; and Emby's album items are VIRTUAL.
     * They carry no `Path`. So a listing pass has nothing to match them to the app's
     * folders with. Fetching the ids the track pass collected sidesteps both.
     */
    public function testTheScopedPassFetchesItsAlbumsByIdRatherThanPagingTheAlbumGrain(): void
    {
        $calls = [];
        $byIds = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']], $byIds);

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            fullWalk: false,
        );

        self::assertSame([['alb-1']], $byIds, 'the album pass resolves the ids the track pass collected');
        self::assertSame(
            [],
            array_values(array_filter($calls, static fn(array $c): bool => in_array('MusicAlbum', $c['types'], true))),
            'the album grain must never be paged on a scoped pass',
        );
    }

    /**
     * The guard that makes the whole path safe. The filter is TAG-based and the scope
     * is FOLDER-based, so an album credited to somebody other than its folder's artist,
     * or one hanging off a duplicate artist entity, as Emby's two "Sharon Cuneta" did.
     * Comes back missing with an HTTP 200 and nothing downstream notices.
     *
     * So the pass declares the titles it must return with, and anything short falls back
     * to the full walk rather than leaving an album undecorated.
     */
    public function testAScopedPassThatMissesAnInScopeAlbumFallsBackToTheFullWalk(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (5, 'Missed', '/media/Music/An Artist/Missed', 'album', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (5, 5, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (5, 5, '/media/Music/An Artist/Missed/01 Gone.flac', '01 Gone.flac', 'flac', 2048, 1700000000, '{$this->old}')");

        $calls = [];
        // The scoped fetch answers with only ONE of the two albums in scope.
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            fullWalk: false,
        )['jellyfin_main'];

        $unfiltered = array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] === [] && $c['types'] === ['Audio']));
        self::assertCount(1, $unfiltered, 'the uncovered album forces the full walk');
        self::assertSame(0, $stats->getSectionsFresh(), 'a pass that fell back has not left the library fresh');
    }

    /**
     * An album whose files all came after the server's last scan of the library cannot be on
     * the server yet, so the pass leaves it out of the albums it must come home with rather
     * than walking the whole library for it at every scan until the server scans it. The scan
     * time here is the newest file the server reports, and the album's files are half an hour
     * older than it, inside the hour the clock margin allows.
     */
    public function testANewAlbumTheServerHasNotScannedLeavesTheScopedPassStanding(): void
    {
        $this->insertAlbum(5, '/media/Music/An Artist/New Album', [self::NEWEST_CREATED - 1800, self::NEWEST_CREATED + 60]);
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-05T09:00:00Z'));

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            respectWatermark: true,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertSame(
            [],
            array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] === [])),
            'a new album the server has not scanned does not send the library to the full walk',
        );
        self::assertSame(1, $stats->getSectionsFresh(), 'the scoped pass stands');
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 5'), 'the new album is not decorated until the server lists it');
    }

    /**
     * A new album whose folder the server's change feed named is one the server has scanned, so
     * when the read of its folder's artist does not bring it back, the server credits it to
     * another artist and the library is walked at once, rather than an hour later when the album
     * counts as old. A feed that named another folder leaves the pass standing.
     */
    #[DataProvider('feedsNamingTheAlbum')]
    public function testANewAlbumTheFeedNamedThatDoesNotComeBackWalksTheLibrary(string $named, int $walks): void
    {
        $this->insertAlbum(5, '/media/Music/An Artist/New Album', [self::NEWEST_CREATED - 1800, self::NEWEST_CREATED + 60]);
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-05T09:00:00Z'));

        $this->syncConnection(
            $this->service($api),
            $this->connection(),
            ['/media/Music/An Artist'],
            sweep: false,
            respectWatermark: true,
            fullWalk: false,
            cover: new MediaServerWalkCover([$named]),
        );

        $unfiltered = array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] === [] && $c['types'] === ['Audio']));
        self::assertCount($walks, $unfiltered);
    }

    /** @return iterable<string, array{string, int}> */
    public static function feedsNamingTheAlbum(): iterable
    {
        yield 'the feed named the album' => ['/media/Music/An Artist/New Album', 1];
        yield 'the feed named another album' => ['/media/Music/Other Artist/Other Album', 0];
    }

    /**
     * An album older than the server's last scan that the scoped fetch does not bring back is
     * one the server dropped or credits to another artist, so the library is walked in full.
     * An album with one file older than the scan time counts as old, because that file was in
     * the folder when the server scanned.
     *
     * @return iterable<string, array{list<int>}>
     */
    public static function albumsOlderThanTheScan(): iterable
    {
        yield 'every file older than the scan less the margin' => [[self::NEWEST_CREATED - 7200]];
        yield 'one new file beside an old one' => [[self::NEWEST_CREATED - 7200, self::NEWEST_CREATED + 60]];
    }

    /**
     * @param list<int> $mtimes
     */
    #[DataProvider('albumsOlderThanTheScan')]
    public function testAMissingAlbumOlderThanTheServersLastScanStillWalksTheLibrary(array $mtimes): void
    {
        $this->insertAlbum(5, '/media/Music/An Artist/Old Album', $mtimes);
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-05T09:00:00Z'));

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            respectWatermark: true,
            fullWalk: false,
        );

        $unfiltered = array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] === [] && $c['types'] === ['Audio']));
        self::assertCount(1, $unfiltered, 'the missing older album forces the full walk');
    }

    /**
     * A new artist folder has no artist on a server that has not scanned it, and that alone
     * walked the library. When every album under the folder is newer than the server's last
     * scan, the folder is passed over, and the artists the server holds are still read.
     */
    public function testANewArtistFolderWithOnlyNewAlbumsIsPassedOverRatherThanWalked(): void
    {
        $this->insertAlbum(5, '/media/Music/New Artist/First Album', [self::NEWEST_CREATED + 60]);
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-05T09:00:00Z'));

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist', '/media/Music/New Artist'],
            sweep: false,
            respectWatermark: true,
            fullWalk: false,
        )['jellyfin_main'];

        $audio = array_values(array_filter($calls, static fn(array $c): bool => $c['types'] === ['Audio']));
        self::assertCount(1, $audio, 'one track listing is made');
        self::assertSame(['art-1'], $audio[0]['artists'], 'and it reads only the artist the server holds');
        self::assertSame(1, $stats->getSectionsFresh());
    }

    /**
     * A scope that names only a new artist leaves no artist to read, and a listing with no
     * artist filter would be the whole library, so the pass reads nothing.
     */
    public function testAScopeOfOnlyANewArtistReadsNoListing(): void
    {
        $this->insertAlbum(5, '/media/Music/New Artist/First Album', [self::NEWEST_CREATED + 60]);
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::successWithString('2026-08-05T09:00:00Z'));

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/New Artist'],
            sweep: false,
            respectWatermark: true,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertSame([], $calls, 'no listing is made');
        self::assertSame(1, $stats->getSectionsFresh());
    }

    /**
     * A new album's files are newer than the server's last scan only when the server gives a
     * scan time. A probe that failed gives none, so the missing album walks the library.
     */
    public function testWithNoScanTimeAMissingNewAlbumStillWalksTheLibrary(): void
    {
        $this->insertAlbum(5, '/media/Music/An Artist/New Album', [self::NEWEST_CREATED + 60]);
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::runtimeFailure('timed out'));

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            respectWatermark: true,
            fullWalk: false,
        );

        $unfiltered = array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] === [] && $c['types'] === ['Audio']));
        self::assertCount(1, $unfiltered);
    }

    /**
     * A probe that failed leaves the scan time the library's last complete walk stored, so a
     * new album still waits when the walk stored a time.
     */
    public function testAFailedProbeTakesTheScanTimeTheLastWalkStored(): void
    {
        $this->seedLibraryState(self::NEWEST_CREATED);
        $this->insertAlbum(5, '/media/Music/An Artist/New Album', [self::NEWEST_CREATED + 60]);
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->method('getNewestItemCreatedAt')->willReturn(Result::runtimeFailure('timed out'));

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            respectWatermark: true,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertSame([], array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] === [])));
        self::assertSame(1, $stats->getSectionsFresh());
    }

    /**
     * An album title under `$titlePath` with one live file per mtime.
     *
     * @param list<int> $mtimes
     */
    private function insertAlbum(int $id, string $titlePath, array $mtimes): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($id, 'Album $id', '$titlePath', 'album', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ($id, $id, '{$this->old}', '{$this->old}')");
        foreach ($mtimes as $n => $mtime) {
            $fileId = $id * 100 + $n;
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                       VALUES ($fileId, $id, '$titlePath/0$n Track.flac', '0$n Track.flac', 'flac', 2048, $mtime, '{$this->old}')");
        }
    }

    /**
     * A targeted batch that returns NONE of its ids is the server contradicting
     * itself, and must fail the page rather than pass for "nothing to write".
     *
     * This is the hole the Emby album defect fell through. Every id in the batch came
     * from tracks the same pass had just fetched, yet `/Items?Ids=…` answered HTTP 200
     * with zero items. So the album loop wrote nothing, `pages_failed` stayed at 0, and
     * the coverage check passed because it proves the TRACKS arrived. The pass logged
     * "261 albums … no full walk needed" and left Emby without a single album row.
     *
     * The client-side retry fixes the specific server behavior; this is the guard that
     * catches the next one. Note it is zero-of-N only. A SHORT batch really can mean an
     * item was deleted between passes.
     */
    public function testAnAlbumFetchThatReturnsNoneOfItsIdsFallsBackInsteadOfClaimingSuccess(): void
    {
        $calls = [];
        $byIds = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']], $byIds, albumsResolve: false);

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertSame([['alb-1']], $byIds, 'the album ids were asked for');
        self::assertGreaterThan(0, $stats->getPagesFailed(), 'an empty targeted batch is a failed page');
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE library_type = 'album'"),
            'and the fallback walk is what recovers the album row the scoped pass never wrote',
        );
        self::assertSame(0, $stats->getSectionsFresh(), 'a pass that wrote no album may not report the library fresh');
        $unfiltered = array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] === [] && $c['types'] === ['Audio']));
        self::assertCount(1, $unfiltered, 'the failed page forces the full walk');
    }

    /**
     * A folder the server has no artist for resolves to no filter term, so its albums
     * would simply be absent from the fetch. Failing at resolution costs one request; the
     * coverage check would otherwise reach the same conclusion after paying for a listing.
     */
    public function testAnUnresolvableArtistFolderWalksWithoutAttemptingAScopedFetch(): void
    {
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, []);

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            fullWalk: false,
        );

        self::assertSame(
            [],
            array_values(array_filter($calls, static fn(array $c): bool => $c['artists'] !== [])),
            'no scoped listing is attempted when a folder resolved to nothing',
        );
        self::assertCount(1, array_values(array_filter($calls, static fn(array $c): bool => $c['types'] === ['Audio'])));
    }

    /**
     * Emby mints an artist entity per credited string and had TWO named "Sharon
     * Cuneta"; the folder's album hung off the second, so filtering on one of them lost a
     * 20-track album from an otherwise exact fetch. Every entity sharing the name has to
     * reach the filter.
     */
    public function testEveryArtistEntitySharingTheFolderNameReachesTheFilter(): void
    {
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['956965', '961055']]);

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: false,
            fullWalk: false,
        );

        $audio = array_values(array_filter($calls, static fn(array $c): bool => $c['types'] === ['Audio']));
        self::assertSame(['956965', '961055'], $audio[0]['artists']);
    }

    /**
     * An artist folder whose name is all digits still reaches the lookup as a STRING.
     *
     * The scoped pass deduplicates folder names by using them as array KEYS, and PHP turns
     * an all-digit key into an int on the way in: "311" and "415" -- both real artists, and
     * both in the lab's music tree -- come back out of array_keys() as int(311) and
     * int(415). The next call takes `string $name`, so under strict_types the whole
     * Jellyfin and Emby phase died on a TypeError that is caught upstream and logged as
     * "phase failed (continuing scan)". Nothing else reports it: the scan says it
     * succeeded, every media-server row is missing, and it reads as a server that answered
     * nothing.
     *
     * Measured against a real Jellyfin on 2026-09-05, in a library holding "311" and "415".
     */
    public function testAnAllDigitArtistFolderReachesTheLookupAsAString(): void
    {
        $database = $this->db();
        $database->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'A Digit Album', '/media/Music/311/A Digit Album', 'album', '{$this->old}', '{$this->old}')");
        $database->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (3, 3, '{$this->old}', '{$this->old}')");
        $database->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Music/311/A Digit Album/01 A Track.flac', '01 A Track.flac', 'flac', 2048, 1700000000, '{$this->old}')");

        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['311' => ['art-311']]);

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/311'],
            sweep: false,
            fullWalk: false,
        );

        // The lookup's own parameter is `string $name`, so an int argument does not reach
        // this assertion at all: it throws where production threw. Reaching it, with the
        // artist id on the listing, is the proof that the name arrived intact.
        $audio = array_values(array_filter($calls, static fn(array $c): bool => $c['types'] === ['Audio']));
        self::assertSame(['art-311'], $audio[0]['artists'], 'the digit folder resolved and filtered');
    }

    /**
     * A deep refresh exists to re-read a library in full and sweep what the server no
     * longer has. Narrowing it would leave nothing that ever reconciles.
     */
    public function testADeepRefreshIsNeverNarrowedToArtists(): void
    {
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->expects(self::never())->method('findArtistsByName');

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: true,
            fullWalk: true,
        );

        self::assertCount(1, array_values(array_filter($calls, static fn(array $c): bool => $c['types'] === ['Audio'] && $c['artists'] === [])));
    }

    /**
     * A scope that names the library ROOT is "all of them", which is a walk. Enumerating
     * the artist grain to discover what lives there would cost more than the walk it is
     * trying to avoid.
     */
    public function testAScopeNamingTheLibraryRootWalksInstead(): void
    {
        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);
        $api->expects(self::never())->method('findArtistsByName');

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music'],
            sweep: false,
            fullWalk: false,
        );

        self::assertCount(
            1,
            array_values(array_filter($calls, static fn(array $c): bool => $c['types'] === ['Audio'] && $c['artists'] === [])),
            'the library root walks: an unfiltered track listing, and the album grain paged behind it',
        );
    }

    /**
     * A scoped pass saw a SLICE of its library, so it may not claim the library was seen
     * in full: no `last_walked_at`, no incremental baseline, and. The one that would
     * destroy data. No place in the sweep scope, which would delete every satellite row
     * the filter legitimately skipped.
     */
    public function testAScopedPassNeitherSweepsNorClaimsTheLibraryWasFullySeen(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, created_at, updated_at)
                   VALUES (1, 'jellyfin', '" . self::LIBRARY_ID . "', 'Music', 'music', '{$this->old}', '{$this->old}', '{$this->old}')");
        // A satellite row the scoped pass will not touch: the sweep would delete it.
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'stale-1', 'album', '{$this->old}', '{$this->old}')");

        $calls = [];
        $api = $this->apiWithScopedMusic($calls, ['An Artist' => ['art-1']]);

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist'],
            sweep: true,
            fullWalk: false,
        )['jellyfin_main'];

        self::assertSame(0, $stats->getSwept(), 'a filtered pass never sweeps');
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'stale-1'"));
        self::assertSame(
            $this->old,
            $this->scalar('SELECT last_walked_at FROM mediaserver_libraries WHERE connection_id = 1'),
            'last_walked_at still means "last seen IN FULL"',
        );
    }

    /**
     * A music API double for the SCOPED path: it answers the artist lookup from a map, and
     * records every listing call so a test can prove which shape was used.
     *
     * The track payload is filtered by the artist ids the caller sends, which is what makes
     * a coverage shortfall expressible. An album whose artist was never resolved simply
     * does not come back, exactly as the live servers behave.
     *
     * @param list<array{types: list<string>, artists: list<string>}> $calls filled in order
     * @param array<array-key, list<string>> $artistsByFolder folder name => server artist ids
     * (array-key, not string: PHP stores an all-digit folder name such as "311"
     * under an INT key, which is the whole subject of
     * {@see testAnAllDigitArtistFolderReachesTheLookupAsAString})
     * @param list<list<string>> $byIds filled with each `getItemsByIds` batch
     * @param bool $albumsResolve false = the targeted album fetch answers HTTP 200 with an
     * EMPTY list, which is what Emby does for `MusicAlbum` in a user context
     */
    private function apiWithScopedMusic(array &$calls, array $artistsByFolder, array &$byIds = [], bool $albumsResolve = true): JellyfinFamilyApiClient&MockObject
    {
        $tracks = [$this->trackItem('trk-1', 'alb-1', '/media/Music/An Artist/An Album/01 A Track.flac')];

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Music',
            'CollectionType' => 'music',
            'Locations'      => ['/media/Music'],
        ]]));
        $api->method('findArtistsByName')->willReturnCallback(
            static function (string $b, string $t, string $lib, string $name) use ($artistsByFolder): Result {
                $ids = $artistsByFolder[$name] ?? [];

                return Result::successWithArray(array_map(
                    static fn(string $id): array => ['id' => $id, 'name' => $name, 'path' => null],
                    $ids,
                ));
            },
        );
        $api->method('getItemsByIds')->willReturnCallback(
            function (string $b, string $t, array $ids) use (&$byIds, $albumsResolve): Result {
                $byIds[] = array_values($ids);

                return Result::successWithArray($albumsResolve ? [$this->albumItem('alb-1')] : []);
            },
        );
        $api->method('getItems')->willReturnCallback(
            function (
                string  $b,
                string  $t,
                string  $p,
                array   $types,
                int     $start,
                int     $limit,
                bool    $music = false,
                ?string $minDate = null,
                ?string $userId = null,
                array   $albumArtistIds = [],
            ) use ($tracks, &$calls): Result {
                if ($start === 0) {
                    $calls[] = ['types' => $types, 'artists' => array_values($albumArtistIds)];
                }
                $items = in_array('MusicAlbum', $types, true) ? [$this->albumItem('alb-1')] : $tracks;

                return Result::successWithArray([
                    'items' => $start === 0 ? $items : [],
                    'total' => count($items),
                ]);
            },
        );

        return $api;
    }

    /**
     * A type-aware API double: the music walk asks for `Audio` first and `MusicAlbum`
     * second, and the two passes must see DIFFERENT payloads. A stub that answers both
     * with the same list would let a broken pass look correct.
     *
     * @param list<array<string, mixed>> $tracks
     * @param list<array<string, mixed>> $albums
     */
    private function apiWithMusic(array $tracks, array $albums, ?int $reportedTotal = null): JellyfinFamilyApiClient&MockObject
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Music',
            'CollectionType' => 'music',
            'Locations'      => ['/media/Music'],
        ]]));
        // The track pass may hold more tracks than the fixture names, so a test can exercise a
        // multi-page walk without writing 1,200 fixture rows. The rest are tracks outside the
        // library's paths, which write nothing.
        $listing = $tracks;
        for ($n = count($tracks); $reportedTotal !== null && $n < $reportedTotal; $n++) {
            $listing[] = $this->trackItem('other-' . $n, 'alb-other', '/elsewhere/' . $n . '.flac');
        }
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $p, array $types, int $start, int $limit) use ($listing, $albums): Result {
                $items = in_array('MusicAlbum', $types, true) ? $albums : $listing;

                return Result::successWithArray(['items' => array_slice($items, $start, $limit), 'total' => count($items)]);
            },
        );

        return $api;
    }

    /** @return array<string, mixed> */
    private function trackItem(string $id, string $albumId, string $path): array
    {
        return [
            'Id'                => $id,
            'Type'              => 'Audio',
            'SortName'          => $id,
            'Name'              => 'A Track',
            'AlbumId'           => $albumId,
            'ParentId'          => $albumId,
            'IndexNumber'       => 1,
            'ParentIndexNumber' => 1,
            'Path'              => $path,
            'MediaSources'      => [['Id' => $id, 'Path' => $path]],
        ];
    }

    /** @return array<string, mixed> */
    private function albumItem(string $id): array
    {
        return [
            'Id'             => $id,
            'Type'           => 'MusicAlbum',
            'SortName'       => $id,
            'Name'           => 'An Album',
            'ProductionYear' => 2001,
            'Genres'         => ['Rock'],
            'AlbumArtists'   => [['Name' => 'An Artist', 'Id' => 'art-1']],
            'ImageTags'      => ['Primary' => 'abc'],
        ];
    }

    // The same walk, driven as Emby

    /**
     * The `service` discriminator is DERIVED from the connection, so an Emby connection
     * through the shared walk stamps `emby`, and leaves the Jellyfin rows untouched.
     *
     * One sync service writes for two services, and the failure it guards against (every Emby row landing under
     * `service = 'jellyfin'`) is invisible to every other test, which would still pass.
     */
    public function testAnEmbyConnectionStampsEmbyRows(): void
    {
        $items = [$this->embyMovieItem('218242', '/media/Movies/Movie/movie.mkv')];
        $orders = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getItems')->willReturnCallback(
            static function (mixed ...$args) use ($items, &$orders): Result {
                $orders[] = $args[11] ?? null;

                return Result::successWithArray(['items' => $args[4] === 0 ? $items : [], 'total' => count($items)]);
            },
        );

        $stats = $this->syncConnection($this->service($api, $this->embyConnection()), $this->embyConnection());

        self::assertNotSame([], $orders);
        self::assertSame([], array_values(array_filter($orders, static fn(mixed $order): bool => $order !== JellyfinFamilyApiClient::WALK_ORDER_EMBY)));

        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE service = 'emby' AND remote_id = '218242'"));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE service = 'jellyfin'"));
        // ...and against connection 2, not the Jellyfin one that happens to be seeded first.
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE service = 'emby' AND connection_id = 2"));
    }

    /**
     * Emby's `MediaSources[].Id` is `mediasource_<itemId>`, not the item ID. It is
     * the satellite's `remote_file_id`, so it must survive verbatim. A mapper that
     * "helpfully" fell back to the item id would collide every source of a multi-version
     * title onto one row.
     */
    public function testEmbyMediaSourceIdIsStoredVerbatim(): void
    {
        $api = $this->apiWithMovies([$this->embyMovieItem('218242', '/media/Movies/Movie/movie.mkv')]);

        $this->syncConnection($this->service($api, $this->embyConnection()), $this->embyConnection());

        self::assertSame('mediasource_218242', $this->scalar("SELECT remote_file_id FROM mediaserver_files WHERE service = 'emby'"));
    }

    /**
     * Emby shows a request that names a user only one of the items that share a
     * `PresentationUniqueKey`, while the count Tabularr asks before a walk names no user and
     * counts them all. On lab guest 608 Emby counted 1,186 episodes of a TV library and listed 1,179
     * for the administrator, because eight episodes of one show share a key. A walk that named
     * the user saw fewer items than the count every time, so it never recorded the count and
     * every plain pass walked the library in full. The walk of movies reads with no user, as
     * the count does, so it sees both movies here and records the count of 2.
     */
    public function testAnEmbyWalkReadsTheMoviesThatShareAPresentationKeyAndRecordsTheCount(): void
    {
        $movies = [
            ['PresentationUniqueKey' => 'p-tmdb-Movie-30709'] + $this->embyMovieItem('7301', '/media/Movies/Movie/movie.mkv'),
            ['PresentationUniqueKey' => 'p-tmdb-Movie-30709'] + $this->embyMovieItem('7302', '/elsewhere/Other/other.mkv'),
        ];
        $users = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('probeLibraryTotal')->willReturn(Result::successWithArray(['total' => 2, 'server_time' => 1786009999]));
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music, ?string $bound, ?string $userId) use ($movies, &$users): Result {
                $users[] = $userId;
                $listed = $userId === null ? $movies : [$movies[0]];

                return Result::successWithArray(['items' => $start === 0 ? $listed : [], 'total' => count($listed)]);
            },
        );

        $this->syncConnection($this->service($api, $this->embyConnection()), $this->embyConnection(), sweep: false);

        self::assertSame(2, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 2'), 'The walk saw both movies the server counts, so it records the count.');
        self::assertSame([null], array_values(array_unique($users)), 'Emby lists movies with no user, as it counts them.');
    }

    /** Jellyfin lists and counts the same items with or without a user, so its walk keeps the user. */
    public function testAJellyfinWalkStillListsMoviesForTheAdministrator(): void
    {
        $users = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItems')->willReturnCallback(
            function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music, ?string $bound, ?string $userId) use (&$users): Result {
                $users[] = $userId;

                return Result::successWithArray(['items' => $start === 0 ? [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')] : [], 'total' => 1]);
            },
        );

        $this->syncConnection($this->service($api), $this->connection());

        self::assertSame(['admin-id'], array_values(array_unique($users)));
    }

    /**
     * A movie batch fetched by id on Emby names no user, because Emby returns one movie of two
     * that share a key when the request names one, and the other would be taken for gone.
     */
    public function testATargetedEmbyMovieBatchNamesNoUser(): void
    {
        $this->db()->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
             VALUES (1, 2, 'emby', '" . self::LIBRARY_ID . "', '7301', 'movie', '{$this->old}', '{$this->old}')",
        );
        $users = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItemsByIds')->willReturnCallback(
            function (string $b, string $t, array $ids, bool $music, ?string $userId) use (&$users): Result {
                $users[] = $userId;

                return Result::successWithArray([$this->embyMovieItem('7301', '/media/Movies/Movie/movie.mkv')]);
            },
        );

        $stats = $this->syncScopedForPaths(
            $this->service($api, $this->embyConnection()),
            MediaServerService::from('emby'),
            ['/media/Movies/Movie'],
            sweep: true,
        )['emby_main'];

        self::assertSame([null], $users);
        self::assertSame(0, $stats->getPagesFailed());
    }

    /**
     * The two services are independent VIEWS of one title, not
     * competitors for one row. Syncing both leaves one satellite row each on the same
     * `media_title_id`, which is what makes "Plex dominant, Jellyfin fills the gaps"
     * expressible at all.
     */
    public function testBothServicesHoldTheSameTitleSideBySide(): void
    {
        $this->syncConnection($this->service($this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')])), $this->connection());
        $this->syncConnection($this->service($this->apiWithMovies([$this->embyMovieItem('218242', '/media/Movies/Movie/movie.mkv')]), $this->embyConnection()), $this->embyConnection());

        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 1'));
        self::assertSame(
            'emby,jellyfin',
            $this->scalar("SELECT GROUP_CONCAT(service) FROM (SELECT service FROM mediaserver_titles WHERE media_title_id = 1 ORDER BY service)"),
        );
    }

    /**
     * A Plex connection routed here is a wiring bug, and it must produce NOTHING rather
     * than a walk with the wrong client. The failure mode a hardwired enum case could
     * not have caught, because it would have stamped `jellyfin` on Plex's data.
     */
    public function testAConnectionOutsideTheFamilyIsRefusedWithoutFetching(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::never())->method('getLibraries');
        $plex = new Connection('plex_main', 'Plex', 'plex', true, 'plex.test', 32400, false, '', 'key', '');

        $stats = $this->syncConnection($this->service($api, $plex), $plex);

        self::assertSame(0, $stats->getTitles());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    // Targeted fetch: a known title costs a handful of requests, not a walk

    /**
     * The 5m 18s regression. A scoped pass over a directory whose title is already
     * synced must fetch that title by id and never open the library listing at all.
     *
     * `getLibraries` is the discriminator: it is the first call of every walk, so
     * asserting it is never made proves the walk did not merely finish early. It never
     * started. Before the targeted path existed, this scope walked Emby's entire TV
     * library to decorate one show.
     */
    public function testAResolvedTitleIsFetchedByIdWithoutWalkingTheLibrary(): void
    {
        $this->seedSyncedMovie('jf-1');
        $this->seedLibraryState(null);

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Cinema', 'CollectionType' => 'movies',
            'Locations' => ['/media/Movies'],
        ]]));
        $api->expects(self::once())->method('getItemsByIds')
            ->with(self::anything(), self::anything(), ['jf-1'])
            ->willReturn(Result::successWithArray([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]));

        $statsByConnection = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Movie'],
            sweep: true,
        );
        $stats = $statsByConnection['jellyfin_main'];

        self::assertSame(1, $stats->getTitles(), 'the title was decorated via the targeted path');
        self::assertSame(1, $stats->getFiles());
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(
            'A Movie',
            $this->scalar("SELECT title FROM mediaserver_titles WHERE service = 'jellyfin' AND remote_id = 'jf-1'"),
            'the targeted fetch writes the same satellite row the walk would have',
        );
        // The stored library_id must survive: the walk reads it from the container it is
        // walking, and the targeted path has only the satellite row to read it from.
        self::assertSame(
            self::LIBRARY_ID,
            $this->scalar("SELECT remote_library_id FROM mediaserver_titles WHERE service = 'jellyfin' AND remote_id = 'jf-1'"),
        );
        self::assertSame('Cinema', $this->scalar('SELECT title FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /** A gone movie is located by its folder on a plain pass. */
    public function testAPlainPassLocatesAMovieWhoseStoredItemIsGone(): void
    {
        $this->seedSyncedMovie('jf-1');
        $this->seedLibraryState(null);

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Cinema', 'CollectionType' => 'movies',
            'Locations' => ['/media/Movies'],
        ]]));
        $api->expects(self::once())->method('getItemsByIds')
            ->with(self::anything(), self::anything(), ['jf-1'])
            ->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('findTitlesByName')
            ->with(self::anything(), self::anything(), self::LIBRARY_ID, 'Movie', 'Movie')
            ->willReturn(Result::successWithArray([]));
        $api->expects(self::never())->method('getItems');

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Movie'],
            sweep: false,
        )['jellyfin_main'];

        self::assertSame(0, $stats->getPagesFailed());
    }

    /**
     * Emby's remote ids are NUMERIC strings, and PHP silently coerces a numeric-string
     * array key to int. `array_keys()` of a map keyed by remote id delivered an Emby id
     * to the client as an int, and `trim(int)` under strict_types blew up with a
     * TypeError, invisibly to PHPStan. `assertSame` (not `with()`, which compares
     * loosely) is what pins the ids to actual strings.
     */
    public function testAnEmbyNumericMovieIdReachesTheClientAsAString(): void
    {
        $this->seedSyncedMovie('218242');

        $captured = null;
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getItemsByIds')->willReturnCallback(
            function (string $baseUrl, string $token, array $ids) use (&$captured): Result {
                $captured = $ids;
                return Result::successWithArray([$this->movieItem('218242', '/media/Movies/Movie/movie.mkv')]);
            },
        );

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Movie'],
            sweep: true,
        )['jellyfin_main'];

        self::assertSame(['218242'], $captured, 'the id must stay a string end to end — no array-key int coercion');
        self::assertSame(1, $stats->getTitles());
        self::assertSame(0, $stats->getPagesFailed());
    }

    /**
     * Jellyfin 12.4 can file an episode under one series item while its season belongs to
     * another, so the listing of seasons under the episode's series leaves the season out. The
     * season is then read by its ID, and its row gets the season's number, as on lab guest 692,
     * where three seasons had no number before. When the read by ID does not answer the season
     * either, as Jellyfin did for one of the three on that guest, the row takes the season number
     * its episodes give.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('seasonReadsById')]
    public function testASeasonTheSeasonListingLeavesOutIsReadByIdForItsNumber(bool $answersById, ?string $title): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3, 3, 3, 1, '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'series-1', 'series', '{$this->old}', '{$this->old}')");

        $askedById = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItemsByIds')->willReturnCallback(static function (string $b, string $t, array $ids) use (&$askedById, $answersById): Result {
            $askedById[] = $ids;

            return Result::successWithArray(match (true) {
                $ids === ['series-1'] => [['Id' => 'series-1', 'Type' => 'Series', 'Name' => 'Show']],
                $answersById => [['Id' => 'season-other', 'Type' => 'Season', 'Name' => 'Season 1', 'IndexNumber' => 1]],
                default => [],
            });
        });
        $api->method('getItems')->willReturnCallback(static function (string $b, string $t, string $parentId, array $types, int $start): Result {
            $episode = [
                'Id' => 'ep-1', 'Type' => 'Episode', 'Name' => 'Pilot', 'IndexNumber' => 1, 'ParentIndexNumber' => 1,
                'Path' => '/media/Movies/Show/S01E01.mkv', 'MediaSources' => [['Id' => 'ep-1', 'Path' => '/media/Movies/Show/S01E01.mkv']],
                'SeriesId' => 'series-1', 'SeasonId' => 'season-other',
            ];
            $items = $start === 0 ? match ($types[0] ?? '') {
                'Episode' => [$episode],
                // The series lists a season of its own, and not the one its episode names.
                'Season' => [['Id' => 'season-1', 'Type' => 'Season', 'Name' => 'Season 2', 'IndexNumber' => 2]],
                default => [],
            } : [];

            return Result::successWithArray(['items' => $items, 'total' => $start === 0 ? count($items) : 0]);
        });

        $stats = $this->syncScopedForPaths($this->service($api), MediaServerService::from('jellyfin'), ['/media/Movies/Show'], sweep: true)['jellyfin_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame([['series-1'], ['season-other']], $askedById, 'the series, then the season its listing left out');
        self::assertSame(1, $this->intScalar("SELECT volume_number FROM mediaserver_volumes WHERE remote_id = 'season-other'"));
        self::assertSame($title, $this->scalar("SELECT title FROM mediaserver_volumes WHERE remote_id = 'season-other'"));
    }

    /** @return array<string, array{bool, string|null}> */
    public static function seasonReadsById(): array
    {
        return [
            'the read by ID answers the season' => [true, 'Season 1'],
            'the read by ID does not answer it, so its episodes give the number' => [false, null],
        ];
    }

    /**
     * Jellyfin's media segments fill the episode's Has Intro Marker and Has Credits Marker, an
     * Intro segment the first and an Outro one the second, once a plugin makes segments. The
     * episode is asked once, so the next pass keeps the answer and asks nothing. A server with no
     * segment provider is never asked about an episode, and neither is Emby, so their markers
     * stay empty.
     *
     * @param list<string> $providers
     * @param list<int|null> $markers the intro and credits markers after the first pass
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('segmentServers')]
    public function testAnEpisodesMarkersComeFromJellyfinsMediaSegmentsOnce(string $type, array $providers, int $segmentReads, array $markers): void
    {
        $this->seedShowWithOneEpisode($type === 'emby' ? 2 : 1, $type);
        $segmentsAsked = 0;
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItemsByIds')->willReturn(Result::successWithArray([['Id' => 'series-1', 'Type' => 'Series', 'Name' => 'Show']]));
        $api->method('getItems')->willReturnCallback(static function (string $b, string $t, string $parentId, array $types, int $start): Result {
            $items = $start === 0 ? match ($types[0] ?? '') {
                'Episode' => [[
                    'Id' => 'ep-1', 'Type' => 'Episode', 'Name' => 'Pilot', 'IndexNumber' => 1, 'ParentIndexNumber' => 1,
                    'Path' => '/media/Movies/Show/S01E01.mkv', 'MediaSources' => [['Id' => 'ep-1', 'Path' => '/media/Movies/Show/S01E01.mkv']],
                    'SeriesId' => 'series-1', 'SeasonId' => 'season-1',
                ]],
                'Season' => [['Id' => 'season-1', 'Type' => 'Season', 'Name' => 'Season 1', 'IndexNumber' => 1]],
                default => [],
            } : [];

            return Result::successWithArray(['items' => $items, 'total' => $start === 0 ? count($items) : 0]);
        });
        $api->method('getMediaSegmentProviders')->willReturn(Result::successWithArray($providers));
        $api->method('getMediaSegmentTypes')->willReturnCallback(static function (string $b, string $t, string $itemId) use (&$segmentsAsked): Result {
            $segmentsAsked++;

            return Result::successWithArray($itemId === 'ep-1' ? ['Intro'] : []);
        });
        $service = $this->service($api, $type === 'emby' ? $this->embyConnection() : $this->connection());

        $this->syncScopedForPaths($service, MediaServerService::from($type), ['/media/Movies/Show'], sweep: true);
        $first = $segmentsAsked;
        $this->syncScopedForPaths($service, MediaServerService::from($type), ['/media/Movies/Show'], sweep: true);

        self::assertSame($segmentReads, $first, 'the segments the first pass asked for');
        self::assertSame($markers, [
            $this->db()->querySingle("SELECT has_intro_marker FROM mediaserver_entries WHERE remote_id = 'ep-1'"),
            $this->db()->querySingle("SELECT has_credits_marker FROM mediaserver_entries WHERE remote_id = 'ep-1'"),
        ]);
        self::assertSame($first, $segmentsAsked, 'the second pass keeps the answer and asks nothing');
    }

    /** @return iterable<string, array{string, list<string>, int, list<int|null>}> */
    public static function segmentServers(): iterable
    {
        yield 'a Jellyfin with a segment provider' => ['jellyfin', ['Chapter Segments Provider'], 1, [1, 0]];
        yield 'a Jellyfin with no segment provider' => ['jellyfin', [], 0, [null, null]];
        yield 'an Emby' => ['emby', ['Chapter Segments Provider'], 0, [null, null]];
    }

    /**
     * A plain scan's walk of a TV library asks for the media segments of the shows the scan found
     * or changed, which are the titles under its scope paths, and of no other show, because the
     * episodes of every other show keep their empty columns for Scan & Update, as
     * docs/LIBRARY_SCAN_CONTRACT.md "A pass writes only what changed" says. Without that, the
     * first plain scan after an update that walks a large library would send Jellyfin a
     * request an episode for one new episode. A pass that refreshes asks about every show.
     */
    public function testAPlainWalkAsksForTheSegmentsOfTheShowsInItsScopeAlone(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1'], leafCount: 1);
        $this->seedShow(4, 'series-b', ['ep-b1', 'ep-b2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 3, lastWalkedAt: $this->recentDate());
        $asked = [];
        $calls = [];
        $api = $this->apiWithShows(probedTotal: 3, shows: ['series-a' => ['ep-a1'], 'series-b' => ['ep-b1', 'ep-b2']], calls: $calls);
        $api->method('getMediaSegmentProviders')->willReturn(Result::successWithArray(['Chapter Segments Provider']));
        $api->method('getMediaSegmentTypes')->willReturnCallback(static function (string $b, string $t, string $itemId) use (&$asked): Result {
            $asked[] = $itemId;

            return Result::successWithArray([]);
        });
        $service = $this->service($api);

        $this->syncConnection($service, $this->connection(), ['/media/Movies/Show3'], false, false, null, false);

        self::assertSame(['ep-a1'], $asked, 'the plain pass asks about the show in its scope alone');
        self::assertNull($this->db()->querySingle("SELECT has_intro_marker FROM mediaserver_entries WHERE remote_id = 'ep-b1'"), 'the other show keeps its empty column');

        $this->syncConnection($service, $this->connection(), null, true, false, null, true);

        self::assertSame(['ep-a1', 'ep-a1', 'ep-b1', 'ep-b2'], $asked, 'a pass that refreshes asks about every show left, and again about the episode answered with no segment');
    }

    /**
     * Jellyfin makes an episode's segments when its Media Segment Scan reaches the episode, which
     * can be after Tabularr asked, so an episode answered with neither segment is asked again by a
     * pass that refreshes, which is Scan & Update, and a plain pass keeps the answer. An episode
     * answered with a segment is not asked again.
     */
    public function testAPassThatRefreshesAsksAgainAboutAnEpisodeAnsweredWithNoSegment(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1', 'ep-a2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());
        $asked = [];
        $segmentsMade = new \ArrayObject(['made' => false]);
        $calls = [];
        $api = $this->apiWithShows(probedTotal: 2, shows: ['series-a' => ['ep-a1', 'ep-a2']], calls: $calls);
        $api->method('getMediaSegmentProviders')->willReturn(Result::successWithArray(['Chapter Segments Provider']));
        $api->method('getMediaSegmentTypes')->willReturnCallback(static function (string $b, string $t, string $itemId) use (&$asked, $segmentsMade): Result {
            $asked[] = $itemId;

            return Result::successWithArray($itemId === 'ep-a2' || $segmentsMade['made'] === true ? ['Intro', 'Outro'] : []);
        });
        $service = $this->service($api);

        $this->syncConnection($service, $this->connection(), ['/media/Movies/Show3'], false, false, null, false);
        $segmentsMade['made'] = true;
        $this->syncConnection($service, $this->connection(), ['/media/Movies/Show3'], false, false, null, false);

        self::assertSame(['ep-a1', 'ep-a2'], $asked, 'a plain pass keeps the answers');
        self::assertSame(0, $this->db()->querySingle("SELECT has_intro_marker FROM mediaserver_entries WHERE remote_id = 'ep-a1'"));

        $this->syncConnection($service, $this->connection(), null, true, false, null, true);

        self::assertSame(['ep-a1', 'ep-a2', 'ep-a1'], $asked, 'the pass that refreshes asks again about the episode that had no segment');
        self::assertSame([1, 1], [
            $this->db()->querySingle("SELECT has_intro_marker FROM mediaserver_entries WHERE remote_id = 'ep-a1'"),
            $this->db()->querySingle("SELECT has_credits_marker FROM mediaserver_entries WHERE remote_id = 'ep-a1'"),
        ]);
    }

    /**
     * A server that fails the segment request of every episode is asked about a few and then not
     * again in that pass, because each request costs as much as one that succeeds, and the
     * episodes keep their empty columns for the next pass.
     */
    public function testAPassStopsAskingForSegmentsAfterAFewFailuresInARow(): void
    {
        $episodes = ['ep-1', 'ep-2', 'ep-3', 'ep-4', 'ep-5', 'ep-6', 'ep-7', 'ep-8'];
        $this->seedShow(3, 'series-a', $episodes, leafCount: count($episodes));
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: count($episodes), lastWalkedAt: $this->recentDate());
        $asked = [];
        $calls = [];
        $api = $this->apiWithShows(probedTotal: count($episodes), shows: ['series-a' => $episodes], calls: $calls);
        $api->method('getMediaSegmentProviders')->willReturn(Result::successWithArray(['Chapter Segments Provider']));
        $api->method('getMediaSegmentTypes')->willReturnCallback(static function (string $b, string $t, string $itemId) use (&$asked): Result {
            $asked[] = $itemId;

            return Result::runtimeFailure('HTTP 500');
        });

        $this->syncConnection($this->service($api), $this->connection(), null, true, false, null, true);

        self::assertCount(\App\Connections\Jellyfin\Services\JellyfinFamilySyncService::SEGMENT_FAILURES_IN_A_ROW, $asked);
        self::assertSame(count($episodes), $this->intScalar('SELECT COUNT(*) FROM mediaserver_entries WHERE has_intro_marker IS NULL'));
    }

    private function seedShowWithOneEpisode(int $connectionId, string $type): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3, 3, 3, 1, '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, {$connectionId}, '{$type}', '" . self::LIBRARY_ID . "', 'series-1', 'series', '{$this->old}', '{$this->old}')");
    }

    /**
     * A targeted show is three requests: its episodes, its seasons, and the series item.
     * Each parented on the SERIES id, never the library id. Passing the library id here
     * is what a copy of the walk would do, and it would fetch the whole library back.
     */
    public function testATargetedShowFetchesOnlyItsOwnChildren(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        // The item→entry link lives in media_entry_items, NOT a column on media_items.
        // without it resolveFileTarget yields a null volume and the episode is skipped as
        // having no unique canonical entry.
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3, 3, 3, 1, '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'series-1', 'series', '{$this->old}', '{$this->old}')");

        $parentIds = [];
        $pageUserIds = [];
        $targetedUserId = null;
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItemsByIds')->willReturnCallback(
            static function (string $b, string $t, array $ids, bool $music, ?string $userId) use (&$targetedUserId): Result {
                $targetedUserId = $userId;

                return Result::successWithArray([[
                    'Id' => 'series-1',
                    'Type' => 'Series',
                    'Name' => 'Show',
                    'PresentationUniqueKey' => 'show-unique-key',
                    'DateModified' => '2026-08-08T10:11:12.0000000Z',
                    'Tags' => ['anime', 'psychological'],
                    'RemoteTrailers' => [['Url' => 'https://example.test/trailer']],
                    'LocalTrailerCount' => 0,
                    'ChildCount' => 1,
                    'RecursiveItemCount' => 1,
                ]]);
            },
        );
        $api->method('getItems')->willReturnCallback(
            static function (
                string $b,
                string $t,
                string $parentId,
                array $types,
                int $start,
                int $limit,
                bool $music,
                ?string $bound,
                ?string $userId,
            ) use (&$parentIds, &$pageUserIds): Result {
                $parentIds[] = $parentId;
                $pageUserIds[] = $userId;
                $episode = [
                    'Id'           => 'ep-1',
                    'Type'         => 'Episode',
                    'Name'         => 'Pilot',
                    'IndexNumber'  => 1,
                    'Path'         => '/media/Movies/Show/S01E01.mkv',
                    'MediaSources' => [['Id' => 'ep-1', 'Path' => '/media/Movies/Show/S01E01.mkv']],
                    'SeriesId'     => 'series-1',
                    'SeasonId'     => 'season-1',
                    'PresentationUniqueKey' => 'episode-unique-key',
                    'DateModified' => '2026-08-08T10:12:13.0000000Z',
                    'Chapters'     => [['StartPositionTicks' => 0, 'Name' => 'Chapter 1']],
                    'Trickplay'    => [],
                ];
                $season = [
                    'Id' => 'season-1',
                    'Type' => 'Season',
                    'Name' => 'Season 1',
                    'PresentationUniqueKey' => 'season-unique-key',
                    'DateModified' => '2026-08-08T10:13:14.0000000Z',
                ];

                return Result::successWithArray([
                    'items' => $start === 0 ? match ($types[0] ?? '') {
                        'Episode' => [$episode],
                        'Season'  => [$season],
                        default   => [],
                    } : [],
                    'total' => in_array($types[0] ?? '', ['Episode', 'Season'], true) ? 1 : 0,
                ]);
            },
        );

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Show'],
            sweep: true,
        )['jellyfin_main'];

        self::assertSame(['series-1', 'series-1'], $parentIds, 'children are parented on the SERIES id, never the library id');
        self::assertSame(['admin-id', 'admin-id'], $pageUserIds, 'child listings need the administrator context that exposes counts');
        self::assertSame('admin-id', $targetedUserId, 'targeted parent metadata needs the same user context');
        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $stats->getMembers(), 'the episode became a mediaserver_entries row');
        self::assertSame(1, $stats->getGroups(), 'the season became a mediaserver_volumes row');
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(
            'series',
            $this->scalar("SELECT library_type FROM mediaserver_titles WHERE service = 'jellyfin' AND remote_id = 'series-1'"),
        );
        self::assertSame('show-unique-key', $this->scalar("SELECT guid FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame('["anime","psychological"]', $this->scalar("SELECT labels_json FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame(1, $this->intScalar("SELECT has_trailer FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame(1, $this->intScalar("SELECT leaf_count FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame(1, $this->intScalar("SELECT child_count FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame('2026-08-08 10:11:12', $this->scalar("SELECT remote_updated_at FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame('episode-unique-key', $this->scalar("SELECT guid FROM mediaserver_entries WHERE remote_id = 'ep-1'"));
        self::assertSame('media', $this->scalar("SELECT chapter_source FROM mediaserver_entries WHERE remote_id = 'ep-1'"));
        self::assertSame('2026-08-08 10:12:13', $this->scalar("SELECT remote_updated_at FROM mediaserver_entries WHERE remote_id = 'ep-1'"));
        self::assertSame('season-unique-key', $this->scalar("SELECT guid FROM mediaserver_volumes WHERE remote_id = 'season-1'"));
        self::assertSame('2026-08-08 10:13:14', $this->scalar("SELECT remote_updated_at FROM mediaserver_volumes WHERE remote_id = 'season-1'"));
        self::assertSame(0, $this->intScalar("SELECT has_preview_thumbnails FROM mediaserver_files WHERE remote_id = 'ep-1'"));
        self::assertSame('2026-08-08 10:12:13', $this->scalar("SELECT remote_updated_at FROM mediaserver_files WHERE remote_id = 'ep-1'"));
    }

    /**
     * Emby folds the episodes that share a `PresentationUniqueKey` into one when a request names
     * a user, so a targeted show lists its episodes with no user, as the walk does. The seasons
     * and the series keep the administrator, because their child counts need one.
     */
    public function testATargetedEmbyShowListsItsEpisodesWithNoUser(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        // The item→entry link lives in media_entry_items, NOT a column on media_items.
        // without it resolveFileTarget yields a null volume and the episode is skipped as
        // having no unique canonical entry.
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3, 3, 3, 1, '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, 2, 'emby', '" . self::LIBRARY_ID . "', 'series-1', 'series', '{$this->old}', '{$this->old}')");

        $parentIds = [];
        $pageUserIds = [];
        $targetedUserId = null;
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItemsByIds')->willReturnCallback(
            static function (string $b, string $t, array $ids, bool $music, ?string $userId) use (&$targetedUserId): Result {
                $targetedUserId = $userId;

                return Result::successWithArray([[
                    'Id' => 'series-1',
                    'Type' => 'Series',
                    'Name' => 'Show',
                    'PresentationUniqueKey' => 'show-unique-key',
                    'DateModified' => '2026-08-08T10:11:12.0000000Z',
                    'Tags' => ['anime', 'psychological'],
                    'RemoteTrailers' => [['Url' => 'https://example.test/trailer']],
                    'LocalTrailerCount' => 0,
                    'ChildCount' => 1,
                    'RecursiveItemCount' => 1,
                ]]);
            },
        );
        $api->method('getItems')->willReturnCallback(
            static function (
                string $b,
                string $t,
                string $parentId,
                array $types,
                int $start,
                int $limit,
                bool $music,
                ?string $bound,
                ?string $userId,
            ) use (&$parentIds, &$pageUserIds): Result {
                $parentIds[] = $parentId;
                $pageUserIds[] = [$types, $userId];
                $episode = [
                    'Id'           => 'ep-1',
                    'Type'         => 'Episode',
                    'Name'         => 'Pilot',
                    'IndexNumber'  => 1,
                    'Path'         => '/media/Movies/Show/S01E01.mkv',
                    'MediaSources' => [['Id' => 'ep-1', 'Path' => '/media/Movies/Show/S01E01.mkv']],
                    'SeriesId'     => 'series-1',
                    'SeasonId'     => 'season-1',
                    'PresentationUniqueKey' => 'episode-unique-key',
                    'DateModified' => '2026-08-08T10:12:13.0000000Z',
                    'Chapters'     => [['StartPositionTicks' => 0, 'Name' => 'Chapter 1']],
                    'Trickplay'    => [],
                ];
                $season = [
                    'Id' => 'season-1',
                    'Type' => 'Season',
                    'Name' => 'Season 1',
                    'PresentationUniqueKey' => 'season-unique-key',
                    'DateModified' => '2026-08-08T10:13:14.0000000Z',
                ];

                return Result::successWithArray([
                    'items' => $start === 0 ? match ($types[0] ?? '') {
                        'Episode' => [$episode],
                        'Season'  => [$season],
                        default   => [],
                    } : [],
                    'total' => in_array($types[0] ?? '', ['Episode', 'Season'], true) ? 1 : 0,
                ]);
            },
        );

        $stats = $this->syncScopedForPaths(
            $this->service($api, $this->embyConnection()),
            MediaServerService::from('emby'),
            ['/media/Movies/Show'],
            sweep: true,
        )['emby_main'];

        self::assertSame([[['Episode'], null], [['Season'], 'admin-id']], $pageUserIds, 'Emby lists episodes with no user and seasons with the administrator, whose counts they carry.');
        self::assertSame('admin-id', $targetedUserId, 'The series keeps the user, because its counts need one.');
        self::assertSame(1, $stats->getMembers(), 'The episode became a mediaserver_entries row.');
        self::assertSame(0, $stats->getPagesFailed());
    }

    /** A new title is located while its synced neighbor is fetched by its stored id. */
    public function testANewTitleIsLocatedWhileItsSyncedNeighborIsTargeted(): void
    {
        $this->seedSyncedMovie('jf-1');
        // A second tracked movie that has never been synced for this connection.
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (4, 'New', '/media/Movies/New', 'movie', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (4, 4, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (4, 4, '/media/Movies/New/new.mkv', 'new.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::exactly(2))->method('getItemsByIds')
            ->willReturnCallback(fn(string $base, string $token, array $ids): Result => Result::successWithArray([
                $ids === ['jf-1'] ? $this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv') : $this->movieItem('jf-new', '/media/Movies/New/new.mkv'),
            ]));
        // Once to price a walk of the library against the search, which a library this size
        // loses, and once by the search itself.
        $api->expects(self::exactly(2))->method('getLibraries')->willReturn($this->librariesPayload());
        $api->expects(self::once())->method('findTitlesByName')->willReturn(Result::successWithArray([
            $this->movieItem('jf-new', '/media/Movies/New/new.mkv'),
        ]));
        $api->expects(self::never())->method('getItems');

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Movie', '/media/Movies/New'],
            sweep: false,
        )['jellyfin_main'];

        self::assertSame(2, $stats->getTitles());
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'jf-1'"));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'jf-new'"));
    }

    /**
     * A read in the first minutes after a scan request finds the new series with no
     * episodes, measured at +75 s on Jellyfin and +2 min on Emby. It writes no file row, so
     * the owed reads stay, and a later read lists the episodes and ends them.
     */
    public function testASeriesListedBeforeItsEpisodesIsCompletedByTheNextRead(): void
    {
        // The fixture binds /media/Movies as its one video library path.
        $path = '/media/Movies/Scrubs (2026) (2026) {tvdb-465690}';
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (6, 'Scrubs (2026)', '{$path}', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (6, 6, '{$this->old}', '{$this->old}')");
        foreach ([61 => 'S01E01.mkv', 62 => 'S01E02.mkv'] as $fileId => $name) {
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                       VALUES ({$fileId}, 6, '{$path}/{$name}', '{$name}', 'mkv', 1024, 1700000000, '{$this->old}')");
        }
        $server = new \stdClass();
        $server->episodesListed = false;
        $episode = static fn(string $id, string $name): array => [
            'Id' => $id, 'Type' => 'Episode', 'Name' => $name, 'IndexNumber' => (int) substr($name, 4, 2), 'ParentIndexNumber' => 1,
            'Path' => $path . '/' . $name, 'MediaSources' => [['Id' => $id, 'Path' => $path . '/' . $name]],
            'SeriesId' => 'new', 'SeasonId' => 'season-new',
        ];
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'tv', 'Name' => 'TV', 'CollectionType' => 'tvshows', 'Locations' => ['/media/Movies']]]));
        $api->method('findTitlesByName')->willReturn(Result::successWithArray([['Id' => 'new', 'Name' => 'Scrubs', 'Path' => $path]]));
        $api->method('getItemsByIds')->willReturn(Result::successWithArray([['Id' => 'new', 'Type' => 'Series', 'Name' => 'Scrubs', 'Path' => $path]]));
        $api->method('getItems')->willReturnCallback(static function (string $b, string $t, string $parentId, array $types) use ($server, $episode): Result {
            $items = $server->episodesListed !== true ? [] : match ($types[0] ?? '') {
                'Episode' => [$episode('ep-1', 'S01E01.mkv'), $episode('ep-2', 'S01E02.mkv')],
                'Season'  => [['Id' => 'season-new', 'Type' => 'Season', 'Name' => 'Season 1', 'IndexNumber' => 1]],
                default   => [],
            };
            return Result::successWithArray(['items' => $items, 'total' => count($items)]);
        });
        $service = $this->service($api);
        $listed = fn(): int => $this->rowCount('SELECT COUNT(*) FROM mediaserver_files WHERE media_file_id IN (61, 62) AND connection_id = 1');

        $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [$path], sweep: false);
        self::assertSame(0, $listed(), 'a series with no episodes lists no file, so both reads stay pending');

        $server->episodesListed = true;
        $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [$path], sweep: false);
        self::assertSame(2, $listed(), 'the next read lists both files, which ends their owed reads');
    }

    // The targeted sweep guard
    //
    // The guard between a failed fetch and a mass delete. Before this block every
    // branch of it escaped mutation: `pagesFailed > 0` could become `>= 0` (the force
    // pass never sweeps again. Dead rows accumulate for ever) or `< 0` (it sweeps on a
    // PARTIAL fetch, which is the mass delete the guard exists to prevent), `!$sweep`
    // could lose its negation (a plain scan sweeps and a force pass does not), and the
    // per-title `pagesFailed === $pagesFailedBefore` ledger could invert. The existing
    // failure test could not see any of them, because a run whose ONLY title failed
    // sweeps nothing either way: its clean set is empty, so the last `elseif` refuses
    // regardless. Telling the branches apart needs a run that legitimately DOES sweep,
    // and a partial run that has a cleanly-fetched title in it.

    /**
     * A clean targeted force pass sweeps the rows its own titles no longer have, and
     * nothing else.
     *
     * Kills `JellyfinFamilySyncService:492:GreaterThan` (`> 0` → `>= 0`, i.e. always
     * skip), `:500:NotIdentical`, `:503:Ternary`, `:433:Identical` and `:434:Foreach_`
     * (the movie batch's clean-set ledger).
     */
    public function testACleanTargetedForcePassSweepsOnlyTheTitlesItFetched(): void
    {
        $this->seedSyncedMovie('jf-1');
        // A second file under the SAME title whose satellite row the server no longer
        // answers for. The row the sweep is supposed to remove.
        $db = $this->db();
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (5, 1, '/media/Movies/Movie/deleted-extra.mkv', 'deleted-extra.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
                   VALUES (5, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-gone', 'jf-gone', '{$this->old}', '{$this->old}')");
        // An out-of-scope title that is ALSO stale for this connection. A title-scoped
        // sweep must not reach it: it was never fetched, so nothing says its rows are gone.
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (4, 'Elsewhere', '/media/Movies/Elsewhere', 'movie', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (4, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-elsewhere', 'movie', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getItemsByIds')->willReturn(
            Result::successWithArray([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]),
        );

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Movie'],
            sweep: true,
        )['jellyfin_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getSwept(), 'the one row the fetch did not re-stamp');
        self::assertSame(
            0,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"),
            'the stale row of a cleanly fetched title is swept',
        );
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-1'"),
            're-stamped rows survive their own sweep',
        );
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'jf-elsewhere'"),
            'a title outside the targeted set is never swept, however stale it looks',
        );
    }

    /**
     * One failed title stops the sweep for the WHOLE run, including the titles that were
     * fetched cleanly beside it.
     *
     * Kills `JellyfinFamilySyncService:492:GreaterThanNegotiation` (`> 0` → `< 0`, which
     * never skips): the movie is in the clean set, so a run that ignored the failure
     * would delete its un-re-stamped row while the show's data was still unknown.
     */
    public function testOneFailedTargetedTitleStopsTheSweepForTheCleanOnesToo(): void
    {
        $this->seedSyncedMovie('jf-1');
        $db = $this->db();
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (5, 1, '/media/Movies/Movie/deleted-extra.mkv', 'deleted-extra.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
                   VALUES (5, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-gone', 'jf-gone', '{$this->old}', '{$this->old}')");
        // A synced show in the same scope whose episode listing fails.
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (3, 3, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'series-1', 'series', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getItemsByIds')->willReturn(
            Result::successWithArray([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]),
        );
        $api->method('getItems')->willReturn(Result::runtimeFailure('episode listing failed'));

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Movie', '/media/Movies/Show'],
            sweep: true,
        )['jellyfin_main'];

        self::assertGreaterThan(0, $stats->getPagesFailed(), 'the show listing failed');
        self::assertSame(0, $stats->getSwept(), 'a partial run sweeps nothing at all');
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"),
            'the cleanly fetched movie keeps its un-re-stamped row when the run failed elsewhere',
        );
    }

    /**
     * The plain pass never sweeps, even when every fetch succeeded. The same run as
     * {@see testACleanTargetedForcePassSweepsOnlyTheTitlesItFetched} with `sweep: false`.
     *
     * Kills `JellyfinFamilySyncService:498:LogicalNot` (`!$sweep` → `$sweep`), which
     * swaps the two passes: a scan's incremental pass would delete, and the force refresh
     * that is meant to reconcile would stop.
     */
    public function testATargetedPlainPassNeverSweepsThoughEveryFetchSucceeded(): void
    {
        $this->seedSyncedMovie('jf-1');
        $db = $this->db();
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (5, 1, '/media/Movies/Movie/deleted-extra.mkv', 'deleted-extra.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
                   VALUES (5, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-gone', 'jf-gone', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getItemsByIds')->willReturn(
            Result::successWithArray([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]),
        );

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Movie'],
            sweep: false,
        )['jellyfin_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"),
            'a plain pass leaves the reconciliation to the force refresh',
        );
    }

    /**
     * The show branch keeps its own clean-set ledger, three requests further along than
     * the movie batch's.
     *
     * Kills `JellyfinFamilySyncService:484:Identical` (`===` → `!==`), which files a
     * cleanly fetched show as failed. So the force pass that just re-read the whole
     * series sweeps nothing, and the episode the server dropped keeps its row for ever.
     */
    public function testACleanTargetedShowJoinsTheSweptSet(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (3, 3, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        // The episode the server has already dropped: still tracked locally, still
        // carrying last run's satellite row.
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (6, 3, '/media/Movies/Show/S01E02.mkv', 'S01E02.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'series-1', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
                   VALUES (6, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'ep-2', 'ep-2', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getItemsByIds')->willReturn(Result::successWithArray([[
            'Id' => 'series-1', 'Type' => 'Series', 'Name' => 'Show',
        ]]));
        $api->method('getItems')->willReturnCallback(
            static fn(string $b, string $t, string $parentId, array $types, int $start): Result => Result::successWithArray([
                'items' => $start === 0 && ($types[0] ?? '') === 'Episode' ? [[
                    'Id'           => 'ep-1',
                    'Type'         => 'Episode',
                    'Name'         => 'Pilot',
                    'IndexNumber'  => 1,
                    'Path'         => '/media/Movies/Show/S01E01.mkv',
                    'MediaSources' => [['Id' => 'ep-1', 'Path' => '/media/Movies/Show/S01E01.mkv']],
                    'SeriesId'     => 'series-1',
                    'SeasonId'     => 'season-1',
                ]] : [],
                'total' => ($types[0] ?? '') === 'Episode' ? 1 : 0,
            ]),
        );

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Show'],
            sweep: true,
        )['jellyfin_main'];

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getSwept(), 'the dropped episode row');
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-2'"));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-1'"));
    }

    /**
     * A series whose episodes the server lists differently while a targeted read pages through
     * them, because an episode before the page's end left, is read once more rather than failed,
     * so the force pass still sweeps the episode the server dropped and writes the episode on the
     * second page. One whose list changes in both reads is read on to the end of its list, so the
     * episode on the second page is written too, but it is a failed page and sweeps nothing.
     */
    public function testATargetedShowWhoseEpisodesMoveOnceIsReadAgainAndStillSweeps(): void
    {
        foreach ([1 => [0, 1, 1], 2 => [1, 0, 1]] as $moves => [$failed, $swept, $written]) {
            $db = $this->db();
            foreach (['mediaserver_files', 'mediaserver_titles', 'media_files', 'media_items', 'media_titles'] as $table) {
                $db->exec('DELETE FROM ' . $table);
            }
            $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (3, 3, '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                       VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                       VALUES (6, 3, '/media/Movies/Show/S01E02.mkv', 'S01E02.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
            $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                       VALUES (3, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'series-1', 'series', '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
                       VALUES (6, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'ep-2', 'ep-2', '{$this->old}', '{$this->old}')");

            // A page of episodes Tabularr does not track, then the one it does, on the second page.
            $episodes = [];
            for ($n = 0; $n < SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE + 5; $n++) {
                $episodes[] = ['Id' => 'other-' . $n, 'Type' => 'Episode', 'Name' => 'Other', 'SeriesId' => 'series-1', 'SeasonId' => 'season-1'];
            }
            $episodes[] = [
                'Id' => 'ep-1', 'Type' => 'Episode', 'Name' => 'Pilot', 'IndexNumber' => 1,
                'Path' => '/media/Movies/Show/S01E01.mkv', 'MediaSources' => [['Id' => 'ep-1', 'Path' => '/media/Movies/Show/S01E01.mkv']],
                'SeriesId' => 'series-1', 'SeasonId' => 'season-1',
            ];
            $firstPages = 0;
            $api = $this->createMock(JellyfinFamilyApiClient::class);
            $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
            $api->method('getItemsByIds')->willReturn(Result::successWithArray([['Id' => 'series-1', 'Type' => 'Series', 'Name' => 'Show']]));
            $api->method('getItems')->willReturnCallback(
                static function (string $b, string $t, string $parentId, array $types, int $start, int $size) use (&$episodes, &$firstPages, $moves): Result {
                    if (($types[0] ?? '') !== 'Episode') {
                        return Result::successWithArray(['items' => [], 'total' => 0]);
                    }
                    $page = Result::successWithArray(['items' => array_slice($episodes, $start, $size), 'total' => count($episodes)]);
                    if ($start === 0 && ++$firstPages <= $moves) {
                        array_splice($episodes, 7, 1);
                    }

                    return $page;
                },
            );

            $stats = $this->syncScopedForPaths(
                $this->service($api),
                MediaServerService::from('jellyfin'),
                ['/media/Movies/Show'],
                sweep: true,
            )['jellyfin_main'];

            self::assertSame([$failed, $moves], [$stats->getPagesFailed(), $stats->getListingsMoved()], $moves . ' move(s)');
            self::assertSame($swept, $stats->getSwept(), $moves . ' move(s): the dropped episode row');
            self::assertSame($written, $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-1'"), $moves . ' move(s): the episode on the second page');
        }
    }

    /**
     * A title whose folder two libraries share holds a series in each. A force pass fetches
     * both series, and each library loses only its own dropped episode.
     */
    public function testATargetedShowInTwoLibrariesFetchesAndSweepsEachLibrary(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (3, 3, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (6, 3, '/media/Movies/Show/S01E02.mkv', 'S01E02.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        foreach ([[self::LIBRARY_ID, 'series-1', 'ep-2'], ['library-b', 'series-2', 'ep-b2']] as [$library, $seriesId, $droppedId]) {
            $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                       VALUES (3, 1, 'jellyfin', '{$library}', '{$seriesId}', 'series', '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
                       VALUES (6, 1, 'jellyfin', '{$library}', '{$droppedId}', '{$droppedId}', '{$this->old}', '{$this->old}')");
        }

        $episodeParents = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getItemsByIds')->willReturnCallback(static fn(string $b, string $t, array $ids): Result => Result::successWithArray([[
            'Id' => $ids[0], 'Type' => 'Series', 'Name' => 'Show',
        ]]));
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $parentId, array $types, int $start) use (&$episodeParents): Result {
                $isEpisodes = ($types[0] ?? '') === 'Episode';
                if ($isEpisodes && $start === 0) {
                    $episodeParents[] = $parentId;
                }
                $episodeId = $parentId === 'series-1' ? 'ep-1' : 'ep-b1';

                return Result::successWithArray([
                    'items' => $start === 0 && $isEpisodes ? [[
                        'Id'           => $episodeId,
                        'Type'         => 'Episode',
                        'Name'         => 'Pilot',
                        'IndexNumber'  => 1,
                        'Path'         => '/media/Movies/Show/S01E01.mkv',
                        'MediaSources' => [['Id' => $episodeId, 'Path' => '/media/Movies/Show/S01E01.mkv']],
                        'SeriesId'     => $parentId,
                        'SeasonId'     => 'season-' . $parentId,
                    ]] : [],
                    'total' => $isEpisodes ? 1 : 0,
                ]);
            },
        );

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Show'],
            sweep: true,
        )['jellyfin_main'];

        self::assertSame(['series-1', 'series-2'], $episodeParents, 'both series are fetched, in library order');
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(2, $stats->getSwept(), 'one dropped episode in each library');
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id IN ('ep-2', 'ep-b2')"));
        self::assertSame(2, $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id IN ('ep-1', 'ep-b1')"));
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 3'));
    }

    /** A failed targeted fetch excludes its title from the sweep rather than deleting rows. */
    public function testATargetedFetchFailureSkipsTheSweep(): void
    {
        $this->seedSyncedMovie('jf-1');

        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getItemsByIds')->willReturn(Result::runtimeFailure('boom'));

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Movie'],
            sweep: true,
        )['jellyfin_main'];

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept(), 'a partial targeted run must never sweep');
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'jf-1'"),
            'the pre-existing satellite row survives a failed fetch',
        );
    }

    /**
     * A show read by its ID asks for the series first, so a series Jellyfin no longer holds is
     * recorded gone and its row goes, and its episodes and seasons are not asked for, because
     * Jellyfin answers a listing under a parent ID it does not hold with HTTP 400.
     */
    public function testATargetedShowJellyfinNoLongerHoldsIsRecordedGoneWithoutListingItsChildren(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3, 3, 3, 1, '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'series-gone', 'series', '{$this->old}', '{$this->old}')");

        $listed = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItemsByIds')->willReturn(Result::successWithArray([]));
        $api->method('getItems')->willReturnCallback(static function (string $b, string $t, string $parentId, array $types) use (&$listed): Result {
            $listed[] = Cast::toString($types[0] ?? '') . ' under ' . $parentId;

            return Result::invalidArgumentFailure('Jellyfin at 127.0.0.1:8096 answered with an error of its own. HTTP 400 Error processing request.', LogLevel::Warning);
        });

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Show'],
            sweep: false,
        )['jellyfin_main'];

        self::assertSame([], $listed);
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'series-gone'"));
    }

    /** @return iterable<string, array{int}> */
    public static function refusals(): iterable
    {
        foreach ([400, 401, 403, 404] as $status) {
            yield 'HTTP ' . $status => [$status];
        }
    }

    /**
     * A show whose reads the server refuses for any other reason than that it no longer holds it,
     * such as a wrong API key (401 or 403), a path a proxy does not know (404), or a request it
     * cannot parse (400), keeps its row and counts its pages as failed, so the run does not mark it
     * read, because only the server's own answer to the read of the series by its ID, an empty one,
     * says the series is gone.
     */
    #[DataProvider('refusals')]
    public function testAShowWhoseReadsAreRefusedKeepsItsRowAndIsNotRead(int $status): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3, 3, 3, 1, '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'series-held', 'series', '{$this->old}', '{$this->old}')");
        $line = 'Jellyfin at 127.0.0.1:8096 refused the request. HTTP ' . $status;

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->method('getItemsByIds')->willReturn(Result::runtimeFailure($line, LogLevel::Warning));
        $api->method('getItems')->willReturn(Result::invalidArgumentFailure($line, LogLevel::Warning));

        $stats = $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Movies/Show'],
            sweep: false,
        )['jellyfin_main'];

        self::assertGreaterThan(0, $stats->getPagesFailed());
        self::assertSame([], $stats->getGoneTitleIds());
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'series-held'"));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM media_titles WHERE id = 3'));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM media_files WHERE id = 3 AND deleted_at IS NULL'));
    }

    /** Music is not targetable. An album scope still takes the library walk. */
    public function testAMusicScopeIsNotTargeted(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (2, 1, 'jellyfin', 'music-lib', 'album-1', 'album', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::never())->method('getItemsByIds');
        $api->expects(self::once())->method('getLibraries')->willReturn(Result::successWithArray([]));

        $this->syncScopedForPaths(
            $this->service($api),
            MediaServerService::from('jellyfin'),
            ['/media/Music/An Artist/An Album'],
            sweep: false,
        );
    }

    /**
     * Seeds an already-synced satellite row for the movie the fixture tracks, so a scoped
     * pass sees it as resolvable and takes the targeted path.
     */
    private function seedSyncedMovie(string $remoteId): void
    {
        $this->db()->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
             VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', '{$remoteId}', 'movie', '{$this->old}', '{$this->old}')",
        );
    }

    /**
     * An Emby-shaped movie payload: numeric-string ids, `mediasource_<itemId>` source id,
     * and no `LocationType`. The three Emby divergences that reach the write path.
     *
     * @return array<string, mixed>
     */
    private function embyMovieItem(string $id, string $path): array
    {
        return [
            'Id'             => $id,
            'Type'           => 'Movie',
            'SortName'       => $id,
            'Name'           => 'A Movie',
            'ProductionYear' => 1999,
            'DateCreated'    => '2026-08-04T11:05:47.3144007Z',
            'Path'           => $path,
            'MediaSources'   => [['Id' => 'mediasource_' . $id, 'Path' => $path, 'Name' => 'a movie file']],
            'ImageTags'      => ['Primary' => 'abc'],
            'ProviderIds'    => ['Tmdb' => '30709'],
        ];
    }

    /** @param list<array<string, mixed>> $items */
    private function apiWithMovies(array $items): JellyfinFamilyApiClient&MockObject
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getItems')->willReturnCallback(
            static fn(string $b, string $t, string $p, array $types, int $start, mixed ...$rest): Result => Result::successWithArray([
                'items' => $start === 0 ? self::etagsWhenAsked($items, $rest[7] ?? false) : [],
                'total' => count($items),
            ]),
        );

        return $api;
    }

    /**
     * The items as a server answers a page: with each item's `Etag` only when the page asked for
     * it, which is getItems()' thirteenth argument.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function etagsWhenAsked(array $items, mixed $asked): array
    {
        return $asked === true ? $items : array_map(static function (array $item): array {
            unset($item['Etag']);
            return $item;
        }, $items);
    }

    // The music split

    public function testExcludeSkipsAMusicLibraryWithoutFetching(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->musicLibrariesPayload());
        $api->expects(self::never())->method('getItems');

        $stats = $this->syncWithMusicMode($api, MusicSectionMode::Exclude);

        self::assertSame(1, $stats->getSectionsSkipped());
        self::assertSame(0, $stats->getTitles());
    }

    public function testOnlyWalksTheMusicLibraryAndSkipsTheRest(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['ItemId' => 'lib-movies', 'Name' => 'Movies', 'CollectionType' => 'movies', 'Locations' => ['/media/Movies']],
            ['ItemId' => self::LIBRARY_ID, 'Name' => 'Music', 'CollectionType' => 'music', 'Locations' => ['/media/Music']],
        ]));
        $api->method('getItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncWithMusicMode($api, MusicSectionMode::Only, ['/media/Movies', '/media/Music']);

        self::assertSame(1, $stats->getSectionsSkipped(), 'the movie library must be held back under Only');
    }

    public function testIncludeIsTheUnchangedDefaultAndWalksMusic(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->musicLibrariesPayload());
        $api->expects(self::atLeastOnce())->method('getItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));

        $stats = $this->syncWithMusicMode($api, MusicSectionMode::Include);

        self::assertSame(0, $stats->getSectionsSkipped());
    }

    /**
     * The reason this filter is per LIBRARY and not per title. A skipped library must
     * leave its freshness watermark exactly as it was: stamp it here and the next scan's
     * incremental pass reads "unchanged" and never revisits, so anything wave 2 failed to
     * do survives indefinitely instead of being retried.
     */
    public function testAnExcludedMusicLibraryLeavesItsWatermarkUntouched(): void
    {
        $this->seedMusicLibraryState((int) strtotime('2026-08-04T11:05:47Z'));
        $before = $this->intScalar(
            "SELECT remote_content_changed_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = '" . self::LIBRARY_ID . "'",
        );
        self::assertNotNull($before, 'the seeded watermark must be readable for this test to mean anything');

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->musicLibrariesPayload());
        $api->expects(self::never())->method('getItems');

        $this->syncWithMusicMode($api, MusicSectionMode::Exclude);

        self::assertSame(
            $before,
            $this->intScalar(
                "SELECT remote_content_changed_at FROM mediaserver_libraries WHERE connection_id = 1 AND remote_library_id = '" . self::LIBRARY_ID . "'",
            ),
            'a held-back library must not be stamped — the next scan has to walk it.',
        );
    }

    public function testAnExcludedMusicLibraryIsNeverSwept(): void
    {
        // A satellite row a sweep of this library would delete. The library is skipped,
        // so it never joins the sweep scope.
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                           VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'stale-music', 'album', '{$this->old}', '{$this->old}')");

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->musicLibrariesPayload());

        $this->syncWithMusicMode($api, MusicSectionMode::Exclude, sweep: true);

        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'stale-music'"),
            'a library that was never walked must not be swept.',
        );
    }

    /** @return Result<list<array<array-key, mixed>>> */
    private function musicLibrariesPayload(): Result
    {
        return Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Music',
            'CollectionType' => 'music',
            'Locations'      => ['/media/Music'],
        ]]);
    }

    private function seedMusicLibraryState(?int $contentChangedAt): void
    {
        $result = $this->libraries()->upsertLibraryState(
            1,
            MediaServerService::from('jellyfin'),
            new MediaServerLibraryState(self::LIBRARY_ID, null, 'Music', 'music', null, null, $contentChangedAt),
            $this->old,
        );
        self::assertTrue($result->isSuccess(), 'seeding the watermark must succeed: ' . $result->getMessage());
    }

    /** @param list<string>|null $scopePaths */
    private function syncWithMusicMode(
        JellyfinFamilyApiClient&Stub $api,
        MusicSectionMode                   $musicSections,
        ?array                             $scopePaths = ['/media/Music'],
        bool                               $sweep = false,
    ): \App\MediaServer\Support\MediaServerSyncStats {
        return $this->syncConnection(
            $this->service($api),
            $this->connection(),
            $scopePaths,
            $sweep,
            false,
            null,
            true,
            $musicSections,
        );
    }

    /** @return Result<list<array<array-key, mixed>>> */
    private function librariesPayload(): Result
    {
        return Result::successWithArray([[
            'ItemId'         => self::LIBRARY_ID,
            'Name'           => 'Movies',
            'CollectionType' => 'movies',
            'Locations'      => ['/media/Movies'],
        ]]);
    }

    /** @return array<string, mixed> */
    private function movieItem(string $id, string $path): array
    {
        return [
            'Id'             => $id,
            'Type'           => 'Movie',
            'SortName'       => $id,
            'Name'           => 'A Movie',
            'ProductionYear' => 1999,
            'DateCreated'    => '2026-08-04T11:05:47.3144007Z',
            'Path'           => $path,
            'MediaSources'   => [['Id' => $id, 'Path' => $path, 'Name' => 'a movie file']],
            'ImageTags'      => ['Primary' => 'abc'],
            'ProviderIds'    => ['Tmdb' => '30709'],
        ];
    }

    // Incremental walk

    /**
     * THE regression test for hard invariant 1: a filtered walk must never sweep.
     *
     * A filtered walk re-stamps only the items the server said changed. If its library
     * reached the sweep scope, `sweepStale()` would delete every satellite row the
     * filter legitimately skipped, every row of a large music library, and the
     * precedence merge would then blank the canonical columns those rows fed. The sweep
     * is enabled here (`$sweep = true`, i.e. the force pass) precisely so the test fails
     * if the append to `$walkedLibraryIds` ever moves out of the full-walk branch.
     *
     * It pins the other half of invariant 5 at the same time: `last_walked_at` still
     * means "last seen IN FULL", and a filtered walk that advanced it would suppress
     * the app-scope coverage check that catches newly tracked files outside the filter.
     */
    public function testAnIncrementalWalkNeitherSweepsNorClaimsAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());
        // A satellite row from an earlier walk that this run's filter will NOT return.
        // It is exactly what a wrongly-scoped sweep would destroy.
        $this->db()->exec(
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
             VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-old', 'jf-old', '{$this->old}', '{$this->old}')",
        );

        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: []);
        $stats = $this->syncIncremental($api, sweep: true);

        self::assertSame(
            1,
            $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-old'"),
            'the sweep must not touch rows a FILTERED walk deliberately did not re-fetch',
        );
        self::assertSame(0, $stats->getSwept());
        self::assertSame(
            $this->recentDate(),
            $this->scalar('SELECT last_walked_at FROM mediaserver_libraries WHERE connection_id = 1'),
            'only a FULL walk may claim the library was seen in full',
        );
    }

    /** A clean incremental walk advances its own two columns, and only those. */
    public function testACleanIncrementalWalkAdvancesTheBaseline(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [], serverTime: 1786009999);
        $this->syncIncremental($api);

        self::assertSame(
            1786009999,
            $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'),
            'the new watermark is the server clock read BEFORE the walk',
        );
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A filtered walk that proved itself read every item the server saved since the last walk that
     * covered the library began, and that walk read every item saved before it, so the filtered
     * walk answered every change of the library up to its own start. The pass notes the library's
     * folders as it notes those of a whole walk, which Get Recent Changes from Managers and
     * Servers relies on to read the library at most once a run. Measured on the lab on 2026-12-08,
     * where Jellyfin listed 60 movies saved since the cursor and the filtered walk read all 60.
     */
    public function testAProvenFilteredWalkNotesItsLibraryAsAWholeWalkDoes(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $stats = $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds));

        self::assertNotContains(null, $bounds, 'The library is not walked in full.');
        self::assertSame(['/media/Movies'], $stats->walkedFolders());
    }

    /**
     * A filtered walk that leaves items the server has not saved yet for the next run read every
     * item the server had saved, and an item it has not saved is in no change the server lists
     * until it saves it, which is after the walk began, so the pass notes the library as it notes
     * a proven filtered walk, and a later part of the same run does not read it again.
     */
    public function testAFilteredWalkThatWaitsForUnsavedItemsNotesItsLibrary(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $stats = $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 2, items: [], bounds: $bounds, newest: [
            ['Id' => 'jf-unsaved', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000900)],
            ['Id' => 'jf-old', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1785000000)],
        ]));

        self::assertNotContains(null, $bounds, 'The library is not walked in full.');
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The stored count stays for the next run.');
        self::assertSame(['/media/Movies'], $stats->walkedFolders());
    }

    /**
     * The bound that goes out is the stored watermark MINUS the overlap margin, while
     * the tally compares against the RAW one.
     *
     * Sending the raw watermark would drop anything written to the server during the
     * previous walk, plus anything inside the host-to-host clock skew. Both silent
     * losses. Baking the margin into the STORED value instead would feed the margin back
     * into the addition count and inflate the expected total on every subsequent run.
     */
    public function testTheOutgoingBoundCarriesTheOverlapMarginButTheStoredWatermarkDoesNot(): void
    {
        $watermark = 1786000000;
        $this->seedIncrementalBaseline(watermark: $watermark, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds);
        $this->syncIncremental($api);

        self::assertSame(
            gmdate('Y-m-d\TH:i:s.000\Z', $watermark - SettingsRegistry::MEDIASERVER_INCREMENTAL_WALK_OVERLAP_SECONDS),
            $bounds[0] ?? null,
        );
    }

    /**
     * The deletion check. A library that lost an item cannot be reconciled, so it falls
     * back to a full walk AND sweeps, which is the only way a removal ever reaches the
     * satellite tables, since `MinDateLastSaved` cannot report one.
     */
    public function testACountShortfallFallsBackToAFullWalkAndSweeps(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 5, lastWalkedAt: $this->recentDate());
        $this->db()->exec(
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
             VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-gone', 'jf-gone', '{$this->old}', '{$this->old}')",
        );

        // Stored 5, no additions returned, but the server now reports 4 → one was deleted.
        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 4, items: [], bounds: $bounds);
        $stats = $this->syncIncremental($api, sweep: true);

        self::assertContains(null, $bounds, 'the fallback walk must go out UNFILTERED');
        self::assertSame(
            0,
            $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"),
            'the full-walk fallback is what lets the sweep remove a deleted item',
        );
        self::assertGreaterThan(0, $stats->getSwept());
    }

    /**
     * An addition balances the equation: stored 1 + 1 new = the 2 the server now reports,
     * so nothing was deleted and the filtered result stands.
     */
    public function testAnAdditionReconcilesInsteadOfTriggeringAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 2,
            // array_merge, not `+`: the union operator keeps the LEFT side's key, so the
            // fixture's own DateCreated would win and this "addition" would tally as an
            // edit. The reconciliation would then fail for the wrong reason.
            items: [array_merge($this->movieItem('jf-new', '/media/Movies/Movie/movie.mkv'), ['DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000500)])],
            bounds: $bounds,
        );
        $this->syncIncremental($api);

        self::assertNotContains(null, $bounds, 'a reconciled walk must never re-walk unfiltered');
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-new'"));
    }

    /**
     * Jellyfin writes a new item's row before it saves the item, so for a while the library's
     * count holds an item that a listing filtered by `MinDateLastSaved` does not return. When
     * the items the count holds over the stored count and the new items are exactly the items
     * created since the last read that the filtered walk did not return, the movie library is
     * not walked in full, and the stored count stays, so the next run reads the items once the
     * server saved them.
     */
    public function testItemsTheServerHasNotSavedYetWaitForTheNextRunInsteadOfAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 3, items: [
            array_merge($this->movieItem('jf-saved', '/media/Movies/Movie/movie.mkv'), ['DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000400)]),
        ], bounds: $bounds, newest: [
            ['Id' => 'jf-unsaved', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000900)],
            ['Id' => 'jf-saved', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000400)],
            ['Id' => 'jf-old', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1785000000)],
        ]);
        $this->syncIncremental($api);

        self::assertNotContains(null, $bounds, 'The library is not walked in full.');
        self::assertSame(1786000000, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'), 'The stored watermark stays.');
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The stored count stays.');
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-saved'"), 'The item the filtered walk returned is written.');
    }

    /**
     * The server dates an item by its file and writes its row later, so a file that arrived just
     * before the stored count was taken can be missing from that count with a `DateCreated`
     * before the watermark. Such an item inside the filtered walk's overlap still counts as one
     * the server has not saved yet.
     */
    public function testAnUnsavedItemDatedJustBeforeTheLastReadAlsoWaits(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 2, items: [], bounds: $bounds, newest: [
            ['Id' => 'jf-unsaved', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000000 - 100)],
            ['Id' => 'jf-old', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1785000000)],
        ]);
        $this->syncIncremental($api);

        self::assertNotContains(null, $bounds, 'The library is not walked in full.');
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The stored count stays.');
    }

    /**
     * An unsaved item the stored count already held is named too, so the library waits when the
     * unsaved items are at least as many as the items the count holds over, not only exactly as
     * many.
     */
    public function testMoreUnsavedItemsThanTheCountHoldsOverStillWait(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 2, items: [], bounds: $bounds, newest: [
            ['Id' => 'jf-unsaved-new', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000900)],
            ['Id' => 'jf-unsaved-counted', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000000 - 60)],
        ]);
        $this->syncIncremental($api);

        self::assertNotContains(null, $bounds, 'The library is not walked in full.');
        self::assertSame(1786000000, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'), 'The stored watermark stays.');
    }

    /**
     * An item the count holds that is older than the last read is not one the server has yet to
     * save, so the count does not add up and the library is walked in full, as before.
     */
    public function testACountTheUnsavedItemsDoNotExplainStillWalksInFull(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 3, items: [], bounds: $bounds, newest: [
            ['Id' => 'jf-unsaved', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1786000900)],
            ['Id' => 'jf-old', 'DateCreated' => gmdate('Y-m-d\TH:i:s\Z', 1785000000)],
        ]);
        $this->syncIncremental($api);

        self::assertContains(null, $bounds, 'The library is walked in full.');
    }

    /**
     * Jellyfin and Emby date an item by its file's modified time, which an import by Sonarr or
     * Radarr keeps, so an item moved in with an old file time carries a `DateCreated` older than
     * the watermark. Its file row, first stored after the baseline was recorded, says the server
     * did not hold it then, so it is an addition and the filtered walk stands.
     */
    public function testAnItemMovedInWithAnOldFileTimeReconcilesInsteadOfTriggeringAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 2,
            items: [array_merge($this->movieItem('jf-moved', '/media/Movies/Movie/movie.mkv'), ['DateCreated' => '2024-01-01T00:00:00.0000000Z'])],
            bounds: $bounds,
        );
        $this->syncIncremental($api);

        self::assertNotContains(null, $bounds, 'an item moved in with an old file time must not send the library to a full walk');
        self::assertSame(2, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * An item with an old `DateCreated` whose file row was stored before the baseline was
     * recorded was among the items the baseline counted, so saving it again is no addition.
     */
    public function testAnOldItemStoredBeforeTheBaselineIsNoAddition(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());
        $this->db()->exec(
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
             VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-old', 'jf-old', '{$this->old}', '{$this->old}')",
        );

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 2,
            items: [array_merge($this->movieItem('jf-old', '/media/Movies/Movie/movie.mkv'), ['DateCreated' => '2024-01-01T00:00:00.0000000Z'])],
            bounds: $bounds,
        );
        $this->syncIncremental($api);

        self::assertContains(null, $bounds, 'an item the baseline counted cannot balance a count that grew');
    }

    /**
     * Emby gives a file a new media source id when the file changes, so a movie whose file was
     * touched in place gets a new file row in the walk that reads it. Its title row, keyed by the
     * item's own id, was stored before the baseline was recorded, so the item is no addition and
     * the filtered walk stands.
     */
    public function testAnOldItemWhoseFileRowWasStoredAgainIsNoAddition(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());
        $this->db()->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at)
             VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-old', '{$this->old}', '{$this->old}')",
        );

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 1,
            items: [array_merge($this->movieItem('jf-old', '/media/Movies/Movie/movie.mkv'), ['DateCreated' => '2024-01-01T00:00:00.0000000Z'])],
            bounds: $bounds,
        );
        $this->syncIncremental($api);

        self::assertNotContains(null, $bounds, 'an item whose title row predates the baseline is an edit, whatever its file row says');
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-old'"));
    }

    /**
     * An item moved in with an old file time used to count as nothing, so it balanced the
     * count of an item the server removed, and the removed item's row stayed. Counted as an
     * addition, it leaves the count one short, and the full walk removes the row.
     */
    public function testAnItemMovedInWithAnOldFileTimeNoLongerHidesARemovedItem(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());
        $this->db()->exec(
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
             VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-gone', 'jf-gone', '{$this->old}', '{$this->old}')",
        );

        // The baseline counted jf-gone and one item Tabularr does not track. The server removed
        // jf-gone and took in jf-moved, so it still counts 2.
        $bounds = [];
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 2,
            items: [array_merge($this->movieItem('jf-moved', '/media/Movies/Movie/movie.mkv'), ['DateCreated' => '2024-01-01T00:00:00.0000000Z'])],
            bounds: $bounds,
        );
        $this->syncIncremental($api, sweep: true);

        self::assertContains(null, $bounds, 'the count is one short once the moved-in item counts, so the library is walked in full');
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"));
    }

    /**
     * No stored baseline means a full walk, and a SWEEPING full walk seeds one
     * (invariant 3). The sweep is what makes the pair's claim true: "as of T the library
     * held exactly N items and our rows match them" requires stale rows to be gone.
     */
    public function testAMissingBaselineWalksInFullAndASweepingWalkSeedsOne(): void
    {
        $bounds = [];
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 1,
            items: [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')],
            bounds: $bounds,
            serverTime: 1786009999,
        );
        $this->syncIncremental($api, sweep: true);

        self::assertContains(null, $bounds, 'with nothing to resume from, the walk must be unfiltered');
        self::assertSame(1786009999, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A sweepless full walk that saw every item the server counts and left no row a sweep
     * would delete seeds the absent baseline. A first scan's pass is that walk, and without
     * the seed the next pass walks the whole library again.
     */
    public function testASweeplessFullWalkThatSawEverythingSeedsTheAbsentBaseline(): void
    {
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 1,
            items: [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')],
            serverTime: 1786009999,
        );
        $this->syncIncremental($api);

        self::assertSame(1786009999, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A sweepless walk that saw fewer items than the server counts proves nothing about the
     * rows it did not see, so the baseline stays absent.
     */
    public function testASweeplessFullWalkShortOfTheServerTotalSeedsNoBaseline(): void
    {
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 2,
            items: [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')],
            serverTime: 1786009999,
        );
        $logger = new \Tests\Support\Logging\SpyLogger();
        $this->syncConnection($this->service($api, logger: $logger), $this->connection(), null, false, false, null, false);

        self::assertNull($this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
        self::assertCount(1, array_filter(
            $logger->messagesAt(LogLevel::Info),
            static fn(string $message): bool => str_contains($message, 'the walk saw 1 item and the server counted 2 items before it'),
        ), 'the refusal names both numbers it compared');
    }

    /**
     * A row this run did not re-stamp is one a sweep would delete. Seeding past it would
     * absorb that deletion into the baseline, and no later pass would sweep it.
     */
    public function testASweeplessFullWalkWithARowLeftUnsweptSeedsNoBaseline(): void
    {
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                           VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'gone-1', 'movie', '{$this->old}', '{$this->old}')");
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 1,
            items: [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')],
            serverTime: 1786009999,
        );
        $this->syncIncremental($api);

        self::assertNull(
            $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'),
            'only a sweep may settle a row the server no longer lists',
        );
    }

    /**
     * The absorption hole this preservation closes: a deletion detected by a
     * SWEEPLESS pass (count mismatch → full walk, but no sweep) must stay detectable.
     *
     * If the sweepless fallback re-seeded the baseline from its own probe, the new pair
     * would describe the post-deletion library. The next FORCE pass would reconcile
     * cleanly, walk incrementally, and never sweep the dead satellite rows. Production
     * hits this shape routinely: the library watcher triggers plain scans all day, so a
     * server-side deletion is usually seen first by a pass that is not allowed to sweep.
     * Preserving the stored pair keeps the arithmetic broken until the sweeping pass
     * re-detects the loss, full-walks, sweeps, and only then re-seeds.
     */
    public function testASweeplessCountMismatchFallbackPreservesTheStoredBaseline(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 5, lastWalkedAt: $this->recentDate());

        // Stored 5, server now reports 4. A deletion. The sweepless pass full-walks…
        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 4, items: [], bounds: $bounds);
        $stats = $this->syncIncremental($api);

        self::assertContains(null, $bounds, 'the mismatch must still trigger the full-walk fallback');
        self::assertSame(0, $stats->getSwept(), 'a plain pass never sweeps');
        // …but the baseline still describes the PRE-deletion library, so the next
        // sweeping pass re-detects the mismatch and gets to sweep.
        self::assertSame(1786000000, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
        self::assertSame(5, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A probe that could not read the server's clock writes NULL, not our own time
     * (invariant 2). A watermark in the wrong clock domain is wrong by the skew.
     * Invisibly, and forever after it is stored.
     */
    public function testAProbeWithoutAServerClockLeavesTheBaselineNull(): void
    {
        $api = $this->apiWithIncrementalWalk(
            probedTotal: 1,
            items: [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')],
            serverTime: null,
        );
        // sweep: true. The seeding path is the sweeping pass, so that is where the
        // "NULL, not our clock" rule has to hold.
        $this->syncIncremental($api, sweep: true);

        self::assertNull($this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /** The deep tier re-reads everything, however healthy the baseline looks. */
    public function testTheDeepTierIgnoresAValidBaseline(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds);
        $this->syncConnection($this->service($api), $this->connection(), null, true, false, null, true);

        self::assertContains(null, $bounds, 'the deep tier must bypass the watermark entirely');
    }

    /** An old full-walk timestamp no longer turns ordinary Scan & Update into a hidden deep pass. */
    public function testAnOldFullWalkRemainsIncrementalUntilTheVisibleDeepTierRuns(): void
    {
        $this->seedIncrementalBaseline(
            watermark: 1786000000,
            entryTotal: 1,
            lastWalkedAt: '2020-01-01 00:00:00',
        );

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds);
        $this->syncIncremental($api, sweep: true);

        self::assertNotContains(null, $bounds, 'ordinary Scan & Update must not hide an age-triggered full walk');
    }

    /**
     * A failed page mid-incremental means the filtered result proves nothing, so the
     * library falls back to a full walk. The same rule a full walk already follows.
     */
    public function testAFailedPageDuringAnIncrementalWalkFallsBackToAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());

        $bounds = [];
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('probeLibraryTotal')->willReturn(Result::successWithArray(['total' => 1, 'server_time' => 1786009999]));
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music, ?string $bound) use (&$bounds): Result {
                $bounds[] = $bound;

                return $bound !== null
                    ? Result::runtimeFailure('filtered page exploded', LogLevel::Warning)->withCategory('test')
                    : Result::successWithArray(['items' => [], 'total' => 0]);
            },
        );

        $this->syncIncremental($api);

        self::assertContains(null, $bounds, 'a failed filtered page must be followed by a full walk');
        self::assertSame(
            1786000000,
            $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'),
            'a run with a failed page may not advance anything',
        );
    }

    /**
     * The coverage check: a file the app started tracking after the last full walk,
     * whose server item is OLD, is invisible to every future `MinDateLastSaved` window.
     * Matched-only decoration happens during a walk, so without this the file would never
     * gain satellite rows at all.
     */
    public function testAnUndecoratedNewlyTrackedFileForcesAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        // Tracked now, long after `last_walked_at`, and with no satellite row.
        $this->db()->exec(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (9, 1, '/media/Movies/Movie/late.mkv', 'late.mkv', 'mkv', 1024, 1700000000, '" . gmdate('Y-m-d H:i:s') . "')",
        );

        $bounds = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds);
        $this->syncIncremental($api);

        self::assertContains(null, $bounds, 'an undecorated newly-tracked file must trigger a full walk');
    }

    /**
     * A subtitle, an NFO file, and an image never get a row from a media server, so a new one
     * beside a video the server already lists sends no proven filtered walk to the full walk.
     */
    public function testANewSubtitleNfoOrImageFileDoesNotForceAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        foreach (['srt', 'nfo', 'jpg'] as $index => $extension) {
            $this->seedNewlyTrackedFile(20 + $index, 'late.' . $extension, 1700000000);
        }

        $bounds = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds));

        self::assertNotContains(null, $bounds, 'A file that never gets a server row cannot ask for a full walk.');
        self::assertSame(1786009999, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A file written after the library's stored watermark, by more than the clock margin, cannot
     * be an item the server saved before that watermark, and the filtered walk lists everything
     * saved since, so the file sends no proven filtered walk to the full walk.
     */
    public function testAFileWrittenAfterTheStoredWatermarkDoesNotForceAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        $this->seedNewlyTrackedFile(9, 'late.mkv', 1786000000 + SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS + 1);

        $bounds = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds));

        self::assertNotContains(null, $bounds, 'The server cannot have saved the file before the watermark.');
        self::assertSame(1786009999, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A file whose modified time is not past the stored watermark by more than the clock margin
     * may be one the server saved before the watermark, as a file moved in with an old modified
     * time is, and so may a file whose modified time lies in the future, which no clock wrote
     * truthfully. Each still sends the library to the full walk.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modifiedTimesThatProveNothing')]
    public function testAFileThatMayBeOldOnTheServerStillForcesAFullWalk(int $mtime): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        $this->seedNewlyTrackedFile(9, 'late.mkv', $mtime);

        $bounds = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds));

        self::assertContains(null, $bounds, 'The file may be an item the server saved before the watermark.');
    }

    /** @return iterable<string, array{int}> */
    public static function modifiedTimesThatProveNothing(): iterable
    {
        yield 'written years before the watermark' => [1500000000];
        yield 'written one second before the watermark' => [1786000000 - 1];
        yield 'written inside the clock margin after the watermark' => [1786000000 + SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS];
        yield 'dated a year in the future' => [time() + 365 * 86400];
    }

    /**
     * A scan that read the server's change feed up to the present hands the walk a cover, and a
     * new file whose title the feed did not name is one the server has not scanned yet, which no
     * walk can find. It waits for the feed to name it and sends no proven filtered walk to the
     * full walk, whatever its modified time.
     */
    public function testAFileTheFeedDidNotNameDoesNotForceAFullWalk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        $this->seedNewlyTrackedFile(9, 'late.mkv', 1500000000);

        $bounds = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds), new MediaServerWalkCover(['/media/Other']));

        self::assertNotContains(null, $bounds, 'A file the feed did not name is not on the server yet.');
        self::assertSame(1786009999, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * The feed cannot speak for three kinds of file, so each keeps the check as it is without a
     * cover: a file under a title the feed named, a file under a title the pass walks without
     * having asked the server about it, and a file of a library the scan fills for the first time.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('coversThatKeepTheCheck')]
    public function testAFileTheFeedCannotSpeakForStillForcesAFullWalk(MediaServerWalkCover $cover): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        $this->seedNewlyTrackedFile(9, 'late.mkv', 1500000000);

        $bounds = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds), $cover);

        self::assertContains(null, $bounds, 'The server may have held the file before the watermark.');
    }

    /** @return iterable<string, array{MediaServerWalkCover}> */
    public static function coversThatKeepTheCheck(): iterable
    {
        yield 'a title the feed named' => [new MediaServerWalkCover(['/media/Movies/Movie'])];
        yield 'a title the pass did not ask about' => [new MediaServerWalkCover([], ['/media/Movies/Movie'])];
        yield 'a library the scan fills for the first time' => [new MediaServerWalkCover([], [], ['/media'])];
    }

    /**
     * A file under a title the feed named still follows the modified time rule, so one written
     * after the watermark sends no proven filtered walk to the full walk.
     */
    public function testAFileTheFeedNamedKeepsTheModifiedTimeRule(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        $this->seedNewlyTrackedFile(9, 'late.mkv', 1786000000 + SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS + 1);

        $bounds = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $bounds), new MediaServerWalkCover(['/media/Movies/Movie']));

        self::assertNotContains(null, $bounds);
    }

    /**
     * A proven filtered walk whose listing started after Tabularr tracked a file, read from a
     * watermark the file was written after, and found no item for it has proven the server had
     * not scanned the file. The proof lasts until the server lists the file, so the next walk,
     * whose watermark the first one moved past the file's modified time, does not read the library
     * in full for it. The file here is tracked in the same second the walk starts, as a scan
     * tracks its new files and walks at once.
     */
    public function testAFileAProvenWalkFoundAbsentDoesNotForceAFullWalkWhenTheWatermarkPassesIt(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        $this->seedNewlyTrackedFile(9, 'late.mkv', 1786000000 + SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS + 1);

        $first = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $first, serverTime: 1786009999));
        self::assertNotContains(null, $first);
        self::assertSame(1786009999, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'), 'The first walk moves the watermark past the file.');

        $second = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $second, serverTime: 1786019999));

        self::assertNotContains(null, $second, 'The first walk proved the server had not scanned the file, and every walk since lists what it saves.');
    }

    /**
     * Only a walk whose listing started after Tabularr tracked the file proves anything, because
     * a listing already under way may have passed the file's item before Tabularr tracked it.
     * Such a file keeps the rule of the watermark the walk read from, so once a later walk's
     * watermark passes it, that walk reads the library in full.
     */
    public function testAFileTrackedWhileTheListingRanKeepsTheWatermarkRule(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);

        $first = [];
        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $first, serverTime: 1786009999, onPage: function (): void {
            $this->seedNewlyTrackedFile(9, 'late.mkv', 1786000000 + SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS + 1);
        });
        $this->syncIncremental($api);
        self::assertNotContains(null, $first);

        $second = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $second, serverTime: 1786019999));

        self::assertContains(null, $second, 'No walk that started after Tabularr tracked the file has proven it absent.');
    }

    /**
     * A file whose modified time moves back before the watermark of the walk that proved it absent
     * may be an item the server saved long ago, so the proof no longer holds and the file sends the
     * library to the full walk, which lists it or leaves it as the server has it.
     */
    public function testAFileRewrittenWithAnOldModifiedTimeLosesItsProof(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->old);
        $this->seedNewlyTrackedFile(9, 'late.mkv', 1786000000 + SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS + 1);
        $first = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $first, serverTime: 1786009999));
        self::assertNotContains(null, $first);

        self::assertTrue($this->db()->exec('UPDATE media_files SET file_mtime = 1500000000 WHERE id = 9'));
        $second = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 1, items: [], bounds: $second, serverTime: 1786019999));

        self::assertContains(null, $second);
    }

    /** A live file under the movie library that Tabularr tracked just now and that holds no server row. */
    private function seedNewlyTrackedFile(int $id, string $filename, int $mtime): void
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        self::assertTrue($this->db()->exec(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$id}, 1, '/media/Movies/Movie/{$filename}', '{$filename}', '{$extension}', 1024, {$mtime}, '" . gmdate('Y-m-d H:i:s') . "')",
        ));
    }

    // Counts that heal, sweeps the count check earns, and listings that move

    /**
     * A clean full walk replaces a stored count it proved, not only an absent one. A large library's TV
     * Shows held a stored count of 92,772 while the server counted 92,783, with nothing removed,
     * and every run of Get Recent Changes from Managers and Servers walked it in full because the
     * stored count could change only on a pass that sweeps. Here the stored count says 1, the
     * server holds 2, and the second item is an old one the filtered walk lists as an edit, so the
     * count check fails once, the full walk sees both, and the next run's filtered walk passes.
     * The tracked item's file row was stored before the baseline, so it is no item moved in.
     */
    public function testACleanFullWalkReplacesTheStoredCountAndTheNextFilteredWalkPasses(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1, lastWalkedAt: $this->recentDate());
        $this->db()->exec(
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
             VALUES (1, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'jf-1', 'jf-1', '{$this->old}', '{$this->old}')",
        );
        $items = [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv'), $this->movieItem('jf-2', '/elsewhere/Other/other.mkv')];

        $bounds = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 2, items: $items, bounds: $bounds, serverTime: 1786009999));

        self::assertContains(null, $bounds, 'The count check sends the library to the full walk once.');
        self::assertSame(2, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The walk that saw both items replaces the stored count.');
        self::assertSame(1786009999, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));

        $next = [];
        $this->syncIncremental($this->apiWithIncrementalWalk(probedTotal: 2, items: $items, bounds: $next, serverTime: 1786019999));

        self::assertNotContains(null, $next, 'The next filtered walk adds up and needs no full walk.');
    }

    /**
     * A large library's Anime Shows lost episodes on the server, so its full walk left rows of items the
     * server no longer lists, and only a sweep may settle them. When the count check starts that
     * full walk and the walk sees every item, Get Recent Changes from Managers and Servers removes
     * those rows in the same run and records the count, as docs/LIBRARY_SCAN_CONTRACT.md says. A
     * stale row of another library stays, because the walk did not see that library.
     */
    public function testAFullWalkTheCountCheckStartedSweepsItsLibraryWhenThePassAsks(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());
        $this->seedStaleFile(10, self::LIBRARY_ID, 'jf-gone');
        $this->seedStaleFile(11, 'another-library', 'jf-elsewhere');

        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')], serverTime: 1786009999);
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"), 'The row of the item the server removed is gone.');
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-elsewhere'"), 'A library the walk did not see keeps its rows.');
        self::assertSame(1, $stats->getSwept());
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'With the row removed, the count is recorded.');
        self::assertSame(0, $stats->getPagesFailed());
    }

    /** A pass that does not ask for it keeps the stale row and the stored count, as before. */
    public function testAFullWalkTheCountCheckStartedKeepsItsRowsWhenThePassDoesNotAsk(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());
        $this->seedStaleFile(10, self::LIBRARY_ID, 'jf-gone');

        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')], serverTime: 1786009999);
        $stats = $this->syncIncremental($api);

        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"));
        self::assertSame(0, $stats->getSwept());
        self::assertSame(2, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A full walk that the count check did not start, here one with no stored count to check,
     * sweeps nothing on a pass that does not sweep, even when the pass asks, because nothing
     * said the stored rows had fallen behind the server.
     */
    public function testAFullWalkWithNoStoredCountSweepsNothingOnAPassThatDoesNotSweep(): void
    {
        $this->seedStaleFile(10, self::LIBRARY_ID, 'jf-gone');

        $api = $this->apiWithIncrementalWalk(probedTotal: 1, items: [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')], serverTime: 1786009999);
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"));
        self::assertSame(0, $stats->getSwept());
        self::assertNull($this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A filtered listing that holds more than half of the library goes to the full walk after
     * its first page, rather than reading all of it and then walking the library in full anyway.
     * Here 700 of 1,200 items were saved again, which took two filtered pages before.
     */
    public function testAFilteredListingOfMostOfTheLibraryGoesToTheFullWalkAfterOnePage(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 1200, lastWalkedAt: $this->recentDate());
        $library = [];
        for ($n = 0; $n < 1200; $n++) {
            $library[] = $this->movieItem('jf-' . $n, '/elsewhere/' . $n . '/movie.mkv');
        }

        $requests = [];
        $api = $this->apiWithListing(1200, static function (?string $bound, int $start, int $limit) use ($library, &$requests): array {
            $requests[] = [$bound === null ? 'full' : 'filtered', $start];
            $items = $bound === null ? $library : array_slice($library, 0, 700);

            return ['items' => array_slice($items, $start, $limit), 'total' => count($items)];
        });
        $stats = $this->syncIncremental($api);

        self::assertSame([['filtered', 0]], array_values(array_filter($requests, static fn(array $request): bool => $request[0] === 'filtered')), 'One page of the filtered listing, not two.');
        self::assertSame([['full', 0], ['full', 498], ['full', 997]], array_values(array_filter($requests, static fn(array $request): bool => $request[0] === 'full')));
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1200, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * Jellyfin removed twelve episodes of Anime Shows between two pages of the production run's
     * full walk, which counted as a failed page and made the run Completed with errors. A
     * listing that moves once now walks the library once more and fails nothing.
     */
    public function testAFullWalkWhoseListingMovesOnceWalksTheLibraryAgainAndFailsNothing(): void
    {
        $listing = [$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')];
        for ($n = 0; $n < 700; $n++) {
            $listing[] = $this->movieItem('other-' . $n, '/elsewhere/' . $n . '/movie.mkv');
        }
        $moves = 1;
        $starts = [];
        $api = $this->apiWithListing(689, static function (?string $bound, int $start, int $limit) use (&$listing, &$moves, &$starts): array {
            $starts[] = $start;
            if ($start > 0 && $moves > 0) {
                $moves--;
                array_splice($listing, 10, 12);
            }

            return ['items' => array_slice($listing, $start, $limit), 'total' => count($listing)];
        });
        $stats = $this->syncIncremental($api);

        self::assertSame([0, 498, 0, 498], $starts, 'The walk stops at the page that moved and reads the library once more.');
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getListingsMoved());
        self::assertSame(689, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The second walk saw every item and records the count.');
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-1'"));
    }

    /**
     * Jellyfin 10.11 returns the items that share a sort name in another order on each page, which
     * the lab measured on 2026-11-29 with 1,201 tracks of one name: the walk found another item
     * at the start of a page on every run, so a Music library like that failed a page on every
     * scan and was never read in full. The walk asks the server to sort by sort name and checks
     * the listing by it, so it reads such a library once, with no move and no failed page.
     */
    public function testAFullWalkReadsALibraryWhoseTiedItemsComeInAnotherOrderOnEachPage(): void
    {
        $listing = [];
        for ($n = 0; $n < 200; $n++) {
            $listing[] = ['SortName' => sprintf('a %03d', $n)] + $this->movieItem('first-' . $n, '/elsewhere/a' . $n . '/movie.mkv');
        }
        for ($n = 0; $n < 299; $n++) {
            $listing[] = ['SortName' => 'tied'] + $this->movieItem('tie-' . $n, '/elsewhere/t' . $n . '/movie.mkv');
        }
        $listing[] = ['SortName' => 'tied'] + $this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv');
        for ($n = 0; $n < 200; $n++) {
            $listing[] = ['SortName' => sprintf('z %03d', $n)] + $this->movieItem('last-' . $n, '/elsewhere/z' . $n . '/movie.mkv');
        }
        $orders = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('probeLibraryTotal')->willReturn(Result::successWithArray(['total' => 700, 'server_time' => 1786009999]));
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music = false, ?string $bound = null, ?string $user = null, array $artists = [], bool $counts = true, ?string $sortBy = null) use ($listing, &$orders): Result {
                $orders[] = $sortBy;
                // The tied items come in an order that depends on where the page ends.
                $tied = array_values(array_filter($listing, static fn(array $item): bool => $item['SortName'] === 'tied'));
                usort($tied, static fn(array $x, array $y): int => strcmp(md5(Cast::toString($x['Id']) . ($start + $limit)), md5(Cast::toString($y['Id']) . ($start + $limit))));
                $ordered = [...array_slice($listing, 0, 200), ...$tied, ...array_slice($listing, 500)];

                return Result::successWithArray(['items' => array_slice($ordered, $start, $limit), 'total' => 700]);
            },
        );
        $stats = $this->syncIncremental($api);

        self::assertSame([0, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
        self::assertSame([JellyfinFamilyApiClient::WALK_ORDER], array_values(array_unique($orders)), 'Jellyfin is asked to sort by sort name, and not by Id, which it ignores');
        self::assertSame(700, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The walk saw every item once and records the count.');
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-1'"));
    }

    /**
     * A Jellyfin library of 3,000 items that share one sort name, more than a page of 8 MB holds at
     * 4,000 bytes an item, is read in full and counted, because Jellyfin is asked to sort them by
     * name and date added as well, and the walk checks its pages by all three. Only the items
     * that share all three come back in another order on each page, as the lab measured on
     * guest 1008 with 6,998 tracks of one sort name that a walk by sort name alone left partial.
     */
    public function testAJellyfinWalkReadsARunOfOneSortNameLongerThanAPageHolds(): void
    {
        $listing = [];
        for ($n = 0; $n < 3000; $n++) {
            $listing[] = ['SortName' => 'tied', 'Name' => sprintf('Track %04d', $n)] + $this->movieItem('tie-' . $n, '/elsewhere/t' . $n . '/movie.mkv');
        }
        $listing[] = ['SortName' => 'tied', 'Name' => 'Track 0042'] + $this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv');
        $orders = [];
        $api = $this->apiServingSortedPages($listing, $orders, static fn(array $item, string $sortBy): array => [
            $item['SortName'],
            $item['Name'],
            str_contains($sortBy, 'DateCreated') ? $item['DateCreated'] : '',
        ]);
        $stats = $this->syncIncremental($api);

        self::assertSame([0, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
        self::assertSame([JellyfinFamilyApiClient::WALK_ORDER], array_values(array_unique($orders)));
        self::assertSame('SortName,Name,DateCreated', JellyfinFamilyApiClient::WALK_ORDER);
        self::assertSame(3001, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The walk saw every item once and records the count.');
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-1'"));
    }

    /**
     * An Emby library of 3,000 items that share one sort name and one name is read in full, because
     * Emby sorts by the item id after the sort name, so no two items tie and the walk never grows
     * a page past what 8 MB holds.
     */
    public function testAnEmbyWalkReadsARunOfOneSortNameLongerThanAPageHolds(): void
    {
        $listing = [];
        for ($n = 0; $n < 3000; $n++) {
            $listing[] = ['SortName' => 'tied'] + $this->embyMovieItem(sprintf('%d', 500000 + $n), '/elsewhere/t' . $n . '/movie.mkv');
        }
        $listing[] = ['SortName' => 'tied'] + $this->embyMovieItem('218242', '/media/Movies/Movie/movie.mkv');
        $orders = [];
        $api = $this->apiServingSortedPages($listing, $orders, static fn(array $item, string $sortBy): array => [$item['SortName'], $item['Id']]);
        $stats = $this->syncConnection($this->service($api, $this->embyConnection()), $this->embyConnection(), null, false, false, null, false);

        self::assertSame([0, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
        self::assertSame([JellyfinFamilyApiClient::WALK_ORDER_EMBY], array_values(array_unique($orders)));
        self::assertSame(3001, $this->intScalar('SELECT MAX(walked_entry_total) FROM mediaserver_libraries'));
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = '218242'"));
    }

    /**
     * A server that sorts the listing by the key `$sortKey` gives an item for the order asked, and
     * returns the items that share it in another order on each page, as Jellyfin 10.11 does. Each
     * page says it read 4,000 bytes an item, so a page of more than about 2,000 items passes 8 MB.
     *
     * @param list<array<string, mixed>> $listing
     * @param list<string|null> $orders the orders the walk asked for
     * @param callable(array<string, mixed>, string): list<mixed> $sortKey
     */
    private function apiServingSortedPages(array $listing, array &$orders, callable $sortKey): JellyfinFamilyApiClient&MockObject
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('probeLibraryTotal')->willReturn(Result::successWithArray(['total' => count($listing), 'server_time' => 1786009999]));
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music = false, ?string $bound = null, ?string $user = null, array $artists = [], bool $counts = true, ?string $sortBy = null) use ($listing, &$orders, $sortKey): Result {
                $orders[] = $sortBy;
                $sorted = $listing;
                usort($sorted, static fn(array $x, array $y): int => ($sortKey($x, (string) $sortBy) <=> $sortKey($y, (string) $sortBy))
                    ?: strcmp(md5(Cast::toString($x['Id']) . ($start + $limit)), md5(Cast::toString($y['Id']) . ($start + $limit))));
                $items = array_slice($sorted, $start, $limit);

                return Result::successWithArray(['items' => $items, 'total' => count($listing), 'bytes' => 4000 * count($items)]);
            },
        );

        return $api;
    }

    /** A listing that moves in both walks of one library counts as one failed page. */
    public function testAFullWalkWhoseListingMovesTwiceCountsAsAFailedPage(): void
    {
        $listing = [];
        for ($n = 0; $n < 700; $n++) {
            $listing[] = $this->movieItem('other-' . $n, '/elsewhere/' . $n . '/movie.mkv');
        }
        $api = $this->apiWithListing(700, static function (?string $bound, int $start, int $limit) use (&$listing): array {
            if ($start > 0) {
                array_splice($listing, 0, 1);
            }

            return ['items' => array_slice($listing, $start, $limit), 'total' => count($listing)];
        });
        $stats = $this->syncIncremental($api);

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(2, $stats->getListingsMoved());
        self::assertNull($this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A listing that moves in both walks of one library is read on to its end in the second
     * walk, so an item past the second move is still read, and the walk counts one failed page,
     * so nothing is removed and no count is recorded. The one movie Tabularr holds is the last
     * item of the listing, which only a walk that goes on past the move reaches.
     */
    public function testAFullWalkWhoseListingMovesTwiceReadsTheRestOfTheLibrary(): void
    {
        $listing = [];
        for ($n = 0; $n < 699; $n++) {
            $listing[] = $this->movieItem('other-' . $n, '/elsewhere/' . $n . '/movie.mkv');
        }
        $listing[] = $this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv');
        $this->seedStaleFile(10, self::LIBRARY_ID, 'jf-gone');
        $starts = [];
        $api = $this->apiWithListing(700, static function (?string $bound, int $start, int $limit) use (&$listing, &$starts): array {
            $starts[] = $start;
            if ($start > 0) {
                array_splice($listing, 0, 1);
            }

            return ['items' => array_slice($listing, $start, $limit), 'total' => count($listing)];
        });
        $stats = $this->syncIncremental($api);

        self::assertSame([0, 498, 0, 498], $starts);
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-1'"), 'The movie past the second move is read.');
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"), 'Nothing is removed.');
        self::assertSame([1, 2, 0], [$stats->getPagesFailed(), $stats->getListingsMoved(), $stats->getSwept()]);
        self::assertNull($this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'No count is recorded.');
    }

    /**
     * Two items that change places during a full walk, one already read and one not yet read,
     * leave the item at the page boundary where it was, as two renames do on Jellyfin and Emby.
     * The walk then reads one item twice and passes over the other, and it has still read as many
     * items as the server counts. The item read twice shows the pager that the listing moved, so
     * the library is read once more, the item passed over is read, and its row, which the server
     * still lists, is not removed. {@see \Tests\Unit\MediaServer\Support\IncrementalWalkTallyTest}
     * holds the count check's own guard, which counts each id once.
     */
    public function testAFullWalkThatReadOneItemTwiceAndMissedAnotherRemovesNothing(): void
    {
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 701, lastWalkedAt: $this->recentDate());
        $this->seedStaleFile(10, self::LIBRARY_ID, 'jf-moved');
        $listing = [];
        for ($n = 0; $n < 700; $n++) {
            $listing[] = $this->movieItem('other-' . $n, '/elsewhere/' . $n . '/movie.mkv');
        }
        $listing[600] = $this->movieItem('jf-moved', '/media/Movies/Movie/jf-moved.mkv');
        $swapped = false;
        $api = $this->apiWithListing(700, static function (?string $bound, int $start, int $limit) use (&$listing, &$swapped): array {
            if ($bound !== null) {
                return ['items' => [], 'total' => 0];
            }
            if ($start > 0 && !$swapped) {
                $swapped = true;
                [$listing[100], $listing[600]] = [$listing[600], $listing[100]];
            }

            return ['items' => array_slice($listing, $start, $limit), 'total' => count($listing)];
        });
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertTrue($swapped, 'The two items changed places between the pages of the full walk.');
        self::assertSame(1, $stats->getListingsMoved(), 'The item read twice shows that the listing moved, though the item at the boundary stayed where it was.');
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-moved'"), 'The row of the item the first walk passed over stays, because the server still lists it.');
        self::assertSame(0, $stats->getSwept());
        self::assertSame(700, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The second walk read every item and records the count.');
    }

    /**
     * A library removed on the server is never walked again, so a sweep of the walked libraries
     * never reaches its rows, and they would keep the server's details for files the server no
     * longer holds. A pass that sweeps reads the server's whole list of libraries, so a library
     * missing from it is gone, and its rows go with its registry row.
     */
    public function testASweepRemovesTheRowsOfALibraryTheServerNoLongerLists(): void
    {
        $this->seedRemovedLibrary();
        $stats = $this->syncConnection($this->service($this->apiWithOneHeldMovie()), $this->connection(), null, true);

        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"), 'The row of the removed library goes.');
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_libraries WHERE remote_library_id = 'lib-gone'"));
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-here'"), 'The row of the library the server still lists stays.');
        self::assertSame(1, $stats->getSwept());
    }

    /** A pass that does not sweep removes no row, so a removed library's rows wait for one that does. */
    public function testAPassThatDoesNotSweepKeepsTheRowsOfARemovedLibrary(): void
    {
        $this->seedRemovedLibrary();
        $this->syncConnection($this->service($this->apiWithOneHeldMovie()), $this->connection(), null, false);

        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"));
    }

    /**
     * A server that answers with no library at all is more likely starting or refusing the key
     * than emptied, so no row is removed on its word.
     */
    public function testASweepOfAServerThatListsNoLibraryRemovesNoRow(): void
    {
        $this->seedRemovedLibrary();
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([]));
        $this->syncConnection($this->service($api), $this->connection(), null, true);

        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'jf-gone'"));
    }

    /** A registry row and a file row of the library `lib-gone`, which the server no longer lists. */
    private function seedRemovedLibrary(): void
    {
        $result = $this->libraries()->upsertLibraryState(
            1,
            MediaServerService::from('jellyfin'),
            new MediaServerLibraryState('lib-gone', null, 'Old Movies', 'movies', null, null, null),
            $this->old,
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $this->seedStaleFile(11, 'lib-gone', 'jf-gone');
    }

    /** A server that lists the one library Movies, which holds the movie `jf-here`. */
    private function apiWithOneHeldMovie(): JellyfinFamilyApiClient&MockObject
    {
        $this->db()->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                           VALUES (12, 1, '/media/Movies/Movie/jf-here.mkv', 'jf-here.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $listing = [$this->movieItem('jf-here', '/media/Movies/Movie/jf-here.mkv')];

        return $this->apiWithListing(1, static fn(?string $bound, int $start, int $limit): array => $bound === null
            ? ['items' => array_slice($listing, $start, $limit), 'total' => 1]
            : ['items' => [], 'total' => 0]);
    }

    /**
     * A server whose listing answers each page from `$page`, called with the request's
     * MinDateLastSaved bound, its start, and its limit.
     *
     * @param callable(?string, int, int): array{items: list<array<string, mixed>>, total: int} $page
     */
    private function apiWithListing(int $probedTotal, callable $page): JellyfinFamilyApiClient&MockObject
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('probeLibraryTotal')->willReturn(Result::successWithArray(['total' => $probedTotal, 'server_time' => 1786009999]));
        $api->method('getItems')->willReturnCallback(
            static fn(string $b, string $t, string $p, array $types, int $start, int $limit, bool $music, ?string $bound): Result => Result::successWithArray($page($bound, $start, $limit)),
        );

        return $api;
    }

    // The check of each show, docs/LIBRARY_SCAN_CONTRACT.md "A differing count reads only the shows that differ".

    /**
     * A TV library whose count differs lists its shows with their counts and reads again only
     * the show whose count differs from Tabularr's rows, never the whole library. Show B lost an
     * episode on the server, so its row goes on a pass that asks for it, and with every show
     * adding up the library's count is recorded, so the next run's filtered walk passes.
     */
    public function testADifferingCountReadsOnlyTheShowThatDiffersAndRecordsTheCount(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1'], leafCount: 1);
        $this->seedShow(4, 'series-b', ['ep-b1', 'ep-b2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 3, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 2, shows: ['series-a' => ['ep-a1'], 'series-b' => ['ep-b1']], calls: $calls);
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertNotContains('full walk', $calls, 'No listing of the whole library goes out unfiltered.');
        self::assertContains('shows of the library', $calls);
        self::assertContains('Episode under series-b', $calls);
        self::assertNotContains('Episode under series-a', $calls, 'A show whose count matches is not read again.');
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-b2'"), 'The row of the episode the server removed is gone.');
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_entries WHERE remote_id = 'ep-b2'"));
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-a1'"));
        self::assertSame(2, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
        self::assertSame(1786009999, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));
        self::assertSame(0, $stats->getPagesFailed());

        $next = [];
        $this->syncConnection($this->service($this->apiWithShows(probedTotal: 2, shows: ['series-a' => ['ep-a1'], 'series-b' => ['ep-b1']], calls: $next, serverTime: 1786019999)), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);
        self::assertNotContains('shows of the library', $next, 'The next run adds up without a check of each show.');
    }

    /**
     * The check of each show runs after a filtered walk that read every item the server saved
     * since the last read, whole, and reads again the shows whose count differs, so it answered
     * every change the server lists in the library up to its start, and the pass notes the library
     * as it notes a proven filtered walk. Get Recent Changes from Managers and Servers then reads
     * the library once in a run however many parts name it.
     */
    public function testACheckOfEachShowNotesItsLibrary(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1'], leafCount: 1);
        $this->seedShow(4, 'series-b', ['ep-b1', 'ep-b2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 3, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 2, shows: ['series-a' => ['ep-a1'], 'series-b' => ['ep-b1']], calls: $calls);
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertContains('shows of the library', $calls, 'probe: the library was checked show by show');
        self::assertNotContains('full walk', $calls);
        self::assertSame(['/media/Movies'], $stats->walkedFolders());
    }

    /**
     * A walk for Get Recent Changes from Managers and Servers keeps the change key of each movie it
     * read, its id and etag as the change feed spells them, so a later part of the run counts a
     * change the walk read as seen and leaves a later save of the movie to the next run. A pass for
     * anything else keeps no key, so a plain scan of a large library pays nothing for them.
     */
    public function testAWalkForRecentChangesKeepsTheKeyOfEachItemItRead(): void
    {
        $movie = $this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv') + ['Etag' => 'etag-1'];
        $kept = $this->syncConnection($this->service($this->apiWithMovies([$movie])), $this->connection(), keepsReadKeys: true);

        self::assertTrue($kept->readKeys()->holds(JellyfinFamilyChangeFeed::changeKey('jf-1', 'etag-1')), 'The walk keeps the key of the movie it read.');
        self::assertFalse($kept->readKeys()->holds(JellyfinFamilyChangeFeed::changeKey('jf-1', 'etag-2')), 'A later save of the movie is no version the walk read.');

        $plain = $this->syncConnection($this->service($this->apiWithMovies([$movie])), $this->connection());
        self::assertSame(0, $plain->readKeys()->count(), 'A pass for anything else keeps no key.');
    }

    /**
     * The check of each show reads again the episodes of a show whose count differs, so it keeps
     * the key of each of them as a walk does, and a later part of Get Recent Changes counts the
     * change of such an episode as seen.
     */
    public function testACheckOfEachShowKeepsTheKeyOfEachEpisodeItRead(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1'], leafCount: 1);
        $this->seedShow(4, 'series-b', ['ep-b1', 'ep-b2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 3, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 2, shows: ['series-a' => ['ep-a1'], 'series-b' => ['ep-b1']], calls: $calls);
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true, keepsReadKeys: true);

        self::assertContains('Episode under series-b', $calls, 'probe: the check read series-b again');
        self::assertTrue($stats->readKeys()->holds(JellyfinFamilyChangeFeed::changeKey('ep-b1', 'etag-ep-b1')));
    }

    /**
     * A show that changed in the last minutes waits for the next run, but the filtered walk before
     * the check already read every item of it the server saved, and the episodes it adds or loses
     * are no change the server lists, so the pass still notes the library, and the stored count
     * stays, so the next run checks the show again.
     */
    public function testACheckOfEachShowWithAShowThatWaitsStillNotesItsLibrary(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1', 'ep-a2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $calls, changedAt: ['series-a' => 1786009999 - 60]);
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertNotContains('Episode under series-a', $calls, 'probe: the show waited');
        self::assertSame(2, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The stored count stays.');
        self::assertSame(['/media/Movies'], $stats->walkedFolders());
    }

    /**
     * A file Tabularr's own scan found deleted lost its server rows then, so its show already
     * matches the server's lower count and needs no read of the server at all.
     */
    public function testAShowThatLostOnlyAFileTabularrFoundDeletedNeedsNoRead(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1', 'ep-a2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());
        $this->db()->exec("UPDATE media_files SET deleted_at = '{$this->old}', deleted_reason = 'missing' WHERE id = 302");
        $this->db()->exec('DELETE FROM mediaserver_files WHERE media_file_id = 302');

        $calls = [];
        $this->syncConnection($this->service($this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $calls)), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertSame(['libraries', 'count', 'filtered walk', 'shows of the library'], array_values(array_unique($calls)), 'The listing of the shows is the only read past the filtered walk.');
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A show that changed in the last few minutes is not read, because the server may still be
     * reading it, and the stored count stays, so the next run checks the library again and
     * reads the show then.
     */
    public function testAShowThatChangedInTheLastMinutesWaitsForTheNextRun(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1', 'ep-a2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $calls, changedAt: ['series-a' => 1786009999 - 60]);
        $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertNotContains('Episode under series-a', $calls);
        self::assertNotContains('full walk', $calls);
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-a2'"));
        self::assertSame(2, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'), 'The stored count stays.');
        self::assertSame(1786000000, $this->intScalar('SELECT remote_saved_watermark FROM mediaserver_libraries WHERE connection_id = 1'));

        $next = [];
        $this->syncConnection($this->service($this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $next, serverTime: 1786019999, changedAt: ['series-a' => 1786009999 - 60])), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);
        self::assertContains('Episode under series-a', $next, 'The next run reads the show that waited.');
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-a2'"));
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /** A show the server no longer lists is asked for by its id, and its rows go. */
    public function testAShowTheServerNoLongerListsIsAskedForByItsIdAndItsRowsGo(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1'], leafCount: 1);
        $this->seedShow(4, 'series-b', ['ep-b1'], leafCount: 1);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());

        $calls = [];
        $this->syncConnection($this->service($this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $calls)), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertContains('series-b by its id', $calls);
        self::assertNotContains('full walk', $calls);
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'series-b'"));
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-b1'"));
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * Jellyfin answers a listing under a parent ID it no longer holds with HTTP 400, measured on
     * 10.11.11 and 12.4.0, so a show it no longer lists is asked for by its ID alone. Its rows go
     * and the library's count is recorded, where listing its episodes and seasons failed two pages,
     * kept the rows, and every later run asked for them again.
     */
    public function testAShowJellyfinNoLongerHoldsIsAskedForByItsIdAloneAndItsRowsGo(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1'], leafCount: 1);
        $this->seedShow(4, 'series-b', ['ep-b1'], leafCount: 1);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $calls, refusesParentsItDoesNotHold: true);
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertContains('series-b by its id', $calls);
        self::assertNotContains('Episode under series-b', $calls);
        self::assertNotContains('Season under series-b', $calls);
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'series-b'"));
        self::assertSame(0, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-b1'"));
        self::assertSame(1, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * A pass that removes no rows reads the show that differs and keeps its rows and the stored
     * count, because recording the count over a row the server no longer holds would hide it.
     */
    public function testAPassThatRemovesNoRowsKeepsTheStoredCount(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1', 'ep-a2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());

        $calls = [];
        $this->syncConnection($this->service($this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $calls)), $this->connection(), null, false, false, null, false);

        self::assertContains('Episode under series-a', $calls);
        self::assertNotContains('full walk', $calls);
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE remote_id = 'ep-a2'"));
        self::assertSame(2, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /**
     * The shows whose count differs here hold more than a page of episodes and more than half of
     * the library's, so the library is walked in full, which then costs about as much as reading
     * them one by one.
     */
    public function testShowsThatHoldMostOfTheLibraryWalkItInFull(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1', 'ep-a2', 'ep-a3'], leafCount: 3);
        $this->seedShow(4, 'series-b', ['ep-b1'], leafCount: 1);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 701, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 700, shows: ['series-a' => ['ep-a1', 'ep-a2'], 'series-b' => ['ep-b1']], calls: $calls, listedCounts: ['series-a' => 600, 'series-b' => 100]);
        $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertContains('full walk', $calls);
        self::assertNotContains('Episode under series-a', $calls);
    }

    /**
     * A file Tabularr tracked after the last full walk, with an old file time and no server row,
     * may be an episode the server read before Tabularr tracked it, so its show is read again
     * even though the server's count of the show is the one Tabularr last stored. Only that
     * show and the one whose count differs are read, never the whole library.
     */
    public function testAFileTrackedSinceTheLastWalkWithoutAServerRowReadsOnlyItsShow(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1', 'ep-a2'], leafCount: 3);
        $this->seedShow(4, 'series-b', ['ep-b1', 'ep-b2'], leafCount: 2);
        $this->seedShow(5, 'series-c', ['ep-c1'], leafCount: 1);
        $now = gmdate('Y-m-d H:i:s');
        $db = $this->db();
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (303, 3, 3, 3, '{$now}', '{$now}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (303, 3, 1, '{$now}', '{$now}')");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (303, 303, 3, 1, '{$now}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (303, 303, '/media/Movies/Show3/S01E03.mkv', 'S01E03.mkv', 'mkv', 1024, 1700000000, '{$now}')");
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 6, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 5, shows: ['series-a' => ['ep-a1', 'ep-a2', 'ep-a3'], 'series-b' => ['ep-b1'], 'series-c' => ['ep-c1']], calls: $calls);
        $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertNotContains('full walk', $calls, 'A new file without a server row reads its own show, not the whole library.');
        self::assertContains('Episode under series-a', $calls);
        self::assertContains('Episode under series-b', $calls);
        self::assertNotContains('Episode under series-c', $calls);
        self::assertSame(1, $this->intScalar("SELECT COUNT(*) FROM mediaserver_files WHERE media_file_id = 303 AND remote_id = 'ep-a3'"));
        self::assertSame(5, $this->intScalar('SELECT walked_entry_total FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /** With no administrator to count as, the server gives no count of each show, so the library is walked in full. */
    public function testWithNoAdministratorTheLibraryIsWalkedInFull(): void
    {
        $this->seedShow(3, 'series-a', ['ep-a1', 'ep-a2'], leafCount: 2);
        $this->seedIncrementalBaseline(watermark: 1786000000, entryTotal: 2, lastWalkedAt: $this->recentDate());

        $calls = [];
        $api = $this->apiWithShows(probedTotal: 1, shows: ['series-a' => ['ep-a1']], calls: $calls, administrator: false);
        $this->syncConnection($this->service($api), $this->connection(), null, false, false, null, false, sweepsAfterCountCheck: true);

        self::assertContains('full walk', $calls);
        self::assertNotContains('shows of the library', $calls);
    }

    /**
     * A show of a series library, title `$titleId` in `/media/Movies/Show<id>`, with one season
     * and an episode, a file, and this server's file and entry rows for each episode id, the
     * server's row of the series in the library, and `$leafCount` as the count it gave.
     *
     * @param list<string> $episodeIds
     */
    private function seedShow(int $titleId, string $seriesId, array $episodeIds, ?int $leafCount): void
    {
        $db = $this->db();
        $folder = '/media/Movies/Show' . $titleId;
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$titleId}, 'Show {$titleId}', '{$folder}', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$titleId}, {$titleId}, 1, '{$this->old}', '{$this->old}')");
        foreach ($episodeIds as $i => $episodeId) {
            $id = $titleId * 100 + $i + 1;
            $number = $i + 1;
            $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, {$titleId}, {$titleId}, {$number}, '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES ({$id}, {$titleId}, 1, '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, {$titleId}, 1, '{$this->old}')");
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                       VALUES ({$id}, {$id}, '{$folder}/S01E0{$number}.mkv', 'S01E0{$number}.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
            $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
                       VALUES ({$id}, 1, 'jellyfin', '" . self::LIBRARY_ID . "', '{$episodeId}', '{$episodeId}', '{$this->old}', '{$this->old}')");
            $db->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at)
                       VALUES ({$id}, 1, 'jellyfin', '" . self::LIBRARY_ID . "', '{$episodeId}', '{$this->old}', '{$this->old}')");
        }
        $leaf = $leafCount === null ? 'NULL' : (string) $leafCount;
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, leaf_count, created_at, updated_at)
                   VALUES ({$titleId}, 1, 'jellyfin', '" . self::LIBRARY_ID . "', '{$seriesId}', 'series', {$leaf}, '{$this->old}', '{$this->old}')");
    }

    /**
     * A server with one TV library whose shows hold `$shows`, each a series id and its episode
     * ids, whose filtered walk lists nothing, and which says in `$calls` what each request read.
     * Show `seriesN` holds title N's files, `/media/Movies/ShowN/S01E0k.mkv` for its k-th episode.
     *
     * @param array<string, list<string>> $shows
     * @param list<string> $calls
     * @param array<string, int> $changedAt when each show last changed, else long ago
     * @param array<string, int> $listedCounts the count the listing gives a show, else its episodes
     * @param bool $refusesParentsItDoesNotHold whether a listing under a show it does not hold answers
     *        HTTP 400, as Jellyfin does, rather than an empty page, as Emby does
     */
    private function apiWithShows(int $probedTotal, array $shows, array &$calls, int $serverTime = 1786009999, array $changedAt = [], bool $administrator = true, array $listedCounts = [], bool $refusesParentsItDoesNotHold = false): JellyfinFamilyApiClient&MockObject
    {
        $titleOf = static fn(string $seriesId): int => ['series-a' => 3, 'series-b' => 4, 'series-c' => 5][$seriesId];
        $episode = static fn(string $seriesId, string $episodeId): array => [
            'Id'           => $episodeId,
            'Type'         => 'Episode',
            'Name'         => $episodeId,
            'IndexNumber'  => (int) substr($episodeId, -1),
            'Path'         => '/media/Movies/Show' . $titleOf($seriesId) . '/S01E0' . substr($episodeId, -1) . '.mkv',
            'MediaSources' => [['Id' => $episodeId, 'Path' => '/media/Movies/Show' . $titleOf($seriesId) . '/S01E0' . substr($episodeId, -1) . '.mkv']],
            'SeriesId'     => $seriesId,
            'SeasonId'     => 'season-' . $seriesId,
            'Etag'         => 'etag-' . $episodeId,
        ];
        $series = static fn(string $seriesId): array => [
            'Id' => $seriesId, 'Type' => 'Series', 'Name' => 'Show ' . $titleOf($seriesId),
            'Path' => '/media/Movies/Show' . $titleOf($seriesId),
            'ChildCount' => 1, 'RecursiveItemCount' => count($shows[$seriesId] ?? []),
        ];

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturnCallback(static function () use (&$calls): Result {
            $calls[] = 'libraries';

            return Result::successWithArray([['ItemId' => self::LIBRARY_ID, 'Name' => 'Shows', 'CollectionType' => 'tvshows', 'Locations' => ['/media/Movies']]]);
        });
        $api->method('getAdministratorUserId')->willReturn($administrator ? Result::successWithString('admin-id') : Result::runtimeFailure('no administrator'));
        $api->method('probeLibraryTotal')->willReturnCallback(static function () use (&$calls, $probedTotal, $serverTime): Result {
            $calls[] = 'count';

            return Result::successWithArray(['total' => $probedTotal, 'server_time' => $serverTime]);
        });
        $api->method('getSeriesCounts')->willReturnCallback(static function (string $b, string $t, string $libraryId, string $userId, int $start) use (&$calls, $shows, $changedAt, $titleOf, $listedCounts): Result {
            $calls[] = 'shows of the library';
            $items = [];
            foreach ($shows as $seriesId => $episodeIds) {
                $items[] = [
                    'Id' => $seriesId,
                    'Path' => '/media/Movies/Show' . $titleOf($seriesId),
                    'RecursiveItemCount' => $listedCounts[$seriesId] ?? count($episodeIds),
                    'DateLastMediaAdded' => gmdate('Y-m-d\TH:i:s.0000000\Z', $changedAt[$seriesId] ?? 1700000000),
                ];
            }

            return Result::successWithArray(['items' => $start === 0 ? $items : [], 'total' => count($items)]);
        });
        $api->method('getItemsByIds')->willReturnCallback(static function (string $b, string $t, array $ids) use (&$calls, $shows, $series): Result {
            $out = [];
            foreach (array_map(Cast::toString(...), $ids) as $id) {
                $calls[] = $id . ' by its id';
                if (isset($shows[$id])) {
                    $out[] = $series($id);
                }
            }

            return Result::successWithArray($out);
        });
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $parentId, array $types, int $start, int $limit, bool $music, ?string $bound, mixed ...$rest) use (&$calls, $shows, $episode, $series, $refusesParentsItDoesNotHold): Result {
                $type = Cast::toString($types[0] ?? '');
                if ($refusesParentsItDoesNotHold && $parentId !== self::LIBRARY_ID && !isset($shows[$parentId])) {
                    $calls[] = $type . ' under ' . $parentId;

                    return Result::invalidArgumentFailure('Jellyfin at 127.0.0.1:8096 answered with an error of its own. GET /Items?ParentId=' . $parentId . ': HTTP 400 Error processing request.', LogLevel::Warning);
                }
                if ($parentId === self::LIBRARY_ID) {
                    $calls[] = $bound === null ? 'full walk' : 'filtered walk';
                    if ($bound !== null) {
                        return Result::successWithArray(['items' => [], 'total' => 0]);
                    }
                    $items = [];
                    foreach ($shows as $seriesId => $episodeIds) {
                        foreach ($episodeIds as $episodeId) {
                            $items[] = match ($type) {
                                'Episode' => $episode($seriesId, $episodeId),
                                'Season'  => ['Id' => 'season-' . $seriesId, 'Type' => 'Season', 'Name' => 'Season 1'],
                                default   => $series($seriesId),
                            };
                        }
                    }
                    $items = self::etagsWhenAsked(array_values(array_unique($items, SORT_REGULAR)), $rest[4] ?? false);

                    return Result::successWithArray(['items' => $start === 0 ? $items : [], 'total' => count($items)]);
                }
                $calls[] = $type . ' under ' . $parentId;
                $items = $type === 'Episode'
                    ? self::etagsWhenAsked(array_map(static fn(string $id): array => $episode($parentId, $id), $shows[$parentId] ?? []), $rest[4] ?? false)
                    : (isset($shows[$parentId]) ? [['Id' => 'season-' . $parentId, 'Type' => 'Season', 'Name' => 'Season 1']] : []);

                return Result::successWithArray(['items' => $start === 0 ? $items : [], 'total' => count($items)]);
            },
        );

        return $api;
    }

    /** A file row of an item this run will not list, in the named library. */
    private function seedStaleFile(int $mediaFileId, string $libraryId, string $remoteId): void
    {
        $this->db()->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                           VALUES ({$mediaFileId}, 1, '/media/Movies/Movie/{$remoteId}.mkv', '{$remoteId}.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $this->db()->exec(
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at)
             VALUES ({$mediaFileId}, 1, 'jellyfin', '{$libraryId}', '{$remoteId}', '{$remoteId}', '{$this->old}', '{$this->old}')",
        );
    }

    /**
     * @param list<array<string, mixed>> $items items the FILTERED pass returns
     * @param list<string|null> $bounds filled with the MinDateLastSaved of every page request
     */
    /**
     * @param list<array<string, mixed>> $items
     * @param list<?string> $bounds
     * @param ?\Closure(): void $onPage runs once, at the first page of the filtered listing
     * @param list<array<string, mixed>> $newest the library's newest items by `DateCreated`
     */
    private function apiWithIncrementalWalk(int $probedTotal, array $items, array &$bounds = [], ?int $serverTime = 1786009999, ?\Closure $onPage = null, array $newest = []): JellyfinFamilyApiClient&MockObject
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('getNewestCreatedItems')->willReturn(Result::successWithArray($newest));
        $api->method('probeLibraryTotal')->willReturn(
            Result::successWithArray(['total' => $probedTotal, 'server_time' => $serverTime]),
        );
        $api->method('getItems')->willReturnCallback(
            static function (string $b, string $t, string $p, array $types, int $start, int $limit, bool $music, ?string $bound) use ($items, &$bounds, &$onPage): Result {
                $bounds[] = $bound;
                if ($bound !== null && $onPage !== null) {
                    $once = $onPage;
                    $onPage = null;
                    $once();
                }
                // The filtered pass returns the changed items; a full (unfiltered) walk
                // returns them too, so the fallback still writes what the server has.
                $page = $start === 0 ? $items : [];

                return Result::successWithArray(['items' => $page, 'total' => count($items)]);
            },
        );

        return $api;
    }

    private function syncIncremental(JellyfinFamilyApiClient&Stub $api, ?MediaServerWalkCover $cover = null, bool $sweep = false): \App\MediaServer\Support\MediaServerSyncStats
    {
        return $this->syncConnection($this->service($api), $this->connection(), null, $sweep, false, null, false, cover: $cover);
    }

    /**
     * A recent full-walk timestamp for incremental-baseline fixtures, read from the wall
     * clock ONCE per test.
     *
     * A test that seeds `last_walked_at` with this and then asserts the column still
     * holds it calls this twice, ~15ms apart. Recomputing `time()` on the second call
     * made the two disagree by one second whenever a whole-second tick landed in that
     * window. The flake that failed
     * `testAnIncrementalWalkNeitherSweepsNorClaimsAFullWalk` in a full suite run and then
     * passed on re-run. Latching the value removes the clock from the comparison
     * entirely; the fixture only needs *a* recent timestamp, not a fresh one.
     */
    private function recentDate(): string
    {
        return $this->recentDate ??= gmdate('Y-m-d H:i:s', time() - 3600);
    }

    private function seedIncrementalBaseline(int $watermark, int $entryTotal, string $lastWalkedAt): void
    {
        $this->db()->exec(
            "INSERT INTO mediaserver_libraries
                (connection_id, service, remote_library_id, uuid, title, library_type,
                 remote_updated_at, remote_scanned_at, remote_content_changed_at,
                 last_walked_at, remote_saved_watermark, walked_entry_total, created_at, updated_at)
             VALUES (1, 'jellyfin', '" . self::LIBRARY_ID . "', NULL, 'Movies', 'movies',
                 NULL, NULL, NULL, '{$lastWalkedAt}', {$watermark}, {$entryTotal}, '{$this->old}', '{$this->old}')",
        );
    }

    private function seedLibraryState(?int $contentChangedAt): void
    {
        $result = $this->libraries()->upsertLibraryState(
            1,
            MediaServerService::from('jellyfin'),
            new MediaServerLibraryState(self::LIBRARY_ID, null, 'Movies', 'movies', null, null, $contentChangedAt),
            $this->old,
        );
        self::assertTrue($result->isSuccess(), 'seeding the watermark must succeed: ' . $result->getMessage());
    }

    private function syncAll(JellyfinFamilyApiClient&MockObject $api, bool $sweep = true): \App\MediaServer\Support\MediaServerSyncStats
    {
        $stats = $this->syncConnection($this->service($api), $this->connection(), null, $sweep);

        return $stats;
    }

    private function syncScoped(JellyfinFamilyApiClient&MockObject $api, bool $respectWatermark): \App\MediaServer\Support\MediaServerSyncStats
    {
        return $this->syncConnection($this->service($api), $this->connection(), ['/media/Movies'], false, $respectWatermark);
    }

    /**
     * Walks one connection through {@see MediaServerSync}, with the arguments the adapter's
     * own `syncConnection()` took before that entry point moved there.
     *
     * @param list<string>|null $scopePaths
     */
    private function syncConnection(
        JellyfinFamilySyncService $service,
        Connection                $connection,
        ?array                    $scopePaths = null,
        bool                      $sweep = true,
        bool                      $respectWatermark = false,
        ?WorkProgressListener     $progress = null,
        bool                      $fullWalk = true,
        MusicSectionMode          $musicSections = MusicSectionMode::Include,
        bool                      $sweepsAfterCountCheck = false,
        ?MediaServerWalkCover     $cover = null,
        bool                      $keepsReadKeys = false,
    ): MediaServerSyncStats {
        $sync = new MediaServerSync(
            $this->pipelines[$service],
            new MediaServerAdapters(['jellyfin' => $service, 'emby' => $service]),
            self::createStub(LoggerInterface::class),
        );

        return $sync->syncConnection($connection, new MediaServerSyncRequest(
            sweep: $sweep,
            respectWatermark: $respectWatermark,
            fullWalk: $fullWalk,
            musicSections: $musicSections,
            progress: $progress,
            sweepsAfterCountCheck: $sweepsAfterCountCheck,
            walkCovers: $cover === null ? [] : [$connection->id => $cover],
            keepsReadKeys: $keepsReadKeys,
        ), $scopePaths);
    }

    private function connection(): Connection
    {
        return new Connection('jellyfin_main', 'Jellyfin', 'jellyfin', true, 'jellyfin.test', 8096, false, '', 'key', '');
    }

    private function embyConnection(): Connection
    {
        return new Connection('emby_main', 'Emby', 'emby', true, 'emby.test', 8097, false, '', 'key', '');
    }

    private function service(JellyfinFamilyApiClient&Stub $api, ?Connection $connection = null, ?MediaWriteTransaction $transaction = null, ?JellyfinFamilyIdentityRefresher $identity = null, ?LoggerInterface $logger = null, ?\App\MediaServer\FolderWatchStatusStore $folderWatch = null): JellyfinFamilySyncService
    {
        $connection ??= $this->connection();

        // Every library walk now opens with an unfiltered count probe. `Result` is final, so a
        // bare double cannot invent a return value for it, and a test that says
        // nothing about the probe is a test about walk mechanics, whose intended
        // behavior is the "no usable baseline → walk in full" path. Declining here
        // gives them exactly that.
        //
        // Registered AFTER the caller has configured its own expectations, so PHPUnit's
        // first-matching-rule order leaves a test that DOES stub probeLibraryTotal in
        // control of it.
        $api->method('probeLibraryTotal')->willReturn(
            Result::runtimeFailure('no count probe configured for this case', LogLevel::Debug)->withCategory('test'),
        );
        $api->method('getAdministratorUserId')->willReturn(
            Result::success('no administrator user configured for this case', LogLevel::Debug)->withCategory('test'),
        );
        $api->method('getLibraries')->willReturn(Result::successWithArray([]));
        // A server with no segment provider, whose episodes' markers stay empty.
        $api->method('getMediaSegmentProviders')->willReturn(Result::successWithArray([]));
        // A server that answers no item's people, so a title's credits stay as they are.
        $api->method('getPeopleByIds')->willReturn(Result::successWithArray([]));

        $logger ??= self::createStub(LoggerInterface::class);
        $mainDatabase = $this->createMainDatabase();

        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([$connection]);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://' . $connection->address . ':' . $connection->port);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => $key === $connection->id ? $connection : null);

        // ConnectionRepository is final. Use the real one against the seeded row.
        $connectionRepository = new ConnectionRepository($mainDatabase, new SqliteRunnerFactory(), $logger, new MediaServerSweepRepository($mainDatabase, new SqliteRunnerFactory(), $logger), new \App\Connections\Registry\ConnectionDataClearRepository($mainDatabase, $logger, new SqliteRunnerFactory()));

        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0));

        $factory = new SqliteRunnerFactory();
        $resultHandler = new ResultHandler($logger);
        $titles = new MediaServerTitleRepository($mainDatabase, $factory, $logger);
        $libraries = new MediaServerLibraryRepository($mainDatabase, $factory, $logger);
        $targets = new LargeLibraryTargetRepository($mainDatabase, $factory, $logger, self::createStub(ScanExclusionPolicyFactory::class));

        $pipeline = new MediaServerSyncPipeline(
            $registry,
            $connectionRepository,
            // Mocked rather than real: the guardrail-9 gate only needs the app's paths,
            // and the real cache would drag VersionedCache's storage into every test.
            $this->libraryPathCache(),
            $libraries,
            new MediaServerSweepRepository($mainDatabase, $factory, $logger),
            $targets,
            $merge,
            $resultHandler,
            $logger,
            self::unmatchedSyncsStub(),
            self::owedReadsStub(),
            new \App\Library\Identity\MusicTagIdentityRefiner($mainDatabase, $factory, new \App\Library\Identity\MediaIdentityRepository($mainDatabase, $logger, $factory), new \App\Library\Files\MediaWriteTransaction($mainDatabase, $logger, $factory), $logger),
            new \App\MediaServer\Repositories\MediaServerTagRepository($mainDatabase, $factory, $logger),
            self::createStub(\App\MediaServer\MediaServerPause::class),
        );
        $service = new JellyfinFamilySyncService(
            $api,
            new MediaServerSatelliteWriter(
                $titles,
                new MediaServerVolumeRepository($mainDatabase, $factory, $logger),
                new MediaServerEntryRepository($mainDatabase, $factory, $logger),
                new MediaServerFileRepository($mainDatabase, $factory, $logger),
                $targets,
                new \App\MediaServer\Repositories\MediaServerAnotherWorkRepository($mainDatabase, $factory, $logger, new \App\Library\Identity\PeopleRepository($mainDatabase, $factory, $logger), self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class), new \App\Library\Merge\MediaTitleOwedMergeRepository($mainDatabase, $logger, $factory, new \App\Library\Owed\OwedWorkLedger($mainDatabase, $logger, $factory))),
                $transaction ?? new MediaWriteTransaction($mainDatabase, $logger, $factory),
                $resultHandler,
                $logger,
                new \Tests\Support\MediaServer\NoKeptOrderReads(),
                new \Tests\Support\MediaServer\NoLeftFolders(),
                sleeper: static function (int $seconds): void {},
            ),
            $titles,
            $libraries,
            $targets,
            // Mocked: identity discovery is a best-effort probe the walk fires and ignores,
            // and it owns its own coverage in JellyfinFamilyIdentityRefresherTest.
            $identity ?? self::createStub(JellyfinFamilyIdentityRefresher::class),
            $resultHandler,
            $logger,
            $folderWatch ?? self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            new MediaServerSweepRepository($mainDatabase, $factory, $logger),
            new MediaServerEntryRepository($mainDatabase, $factory, $logger),
            new \App\Library\Identity\PeopleRepository($mainDatabase, $factory, $logger),
            $registry,
        );
        $this->pipelines[$service] = $pipeline;

        return $service;
    }

    private function libraryPathCache(): LibraryPathCache&Stub
    {
        $cache = self::createStub(LibraryPathCache::class);
        $cache->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray([
            ['path' => '/media/Movies', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [1, 2]],
            // Music is title_depth 2. The TITLE is the album (`<artist>/<album>`), which
            // is what makes a track's file resolve to its album's media_title_id.
            ['path' => '/media/Music', 'media_type' => 'music', 'title_depth' => 2, 'media_server_connection_ids' => [1, 2]],
        ]));

        return $cache;
    }

    private function libraries(): MediaServerLibraryRepository
    {
        return new MediaServerLibraryRepository($this->createMainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function rowCount(string $sql): int
    {
        return (int) $this->db()->querySingle($sql);
    }

    private function scalar(string $sql): ?string
    {
        $value = $this->db()->querySingle($sql);

        return is_string($value) ? $value : null;
    }

    /**
     * INTEGER columns need their own reader: {@see scalar()} nulls anything SQLite hands
     * back as an int, so a watermark or a COUNT(*) read through it silently looks absent.
     */
    private function intScalar(string $sql): ?int
    {
        $value = $this->db()->querySingle($sql);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : null);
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
        // The coverage check reads the file absences runtime.db keeps, as it does in production.
        self::assertTrue($this->db()->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new \App\Core\Database\Schema\RuntimeSchema())->ensure($this->db());
    }

    private function createMainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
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

    /** Each walk resolves its own user policy, and confirmServer() records the identity once. */
    public function testWalkSessionsResolveUserPolicyPerPassAndKeepTheFullWalkDefault(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getAdministratorUserId')->willReturnOnConsecutiveCalls(
            Result::successWithString('first-admin'),
            Result::successWithString('second-admin'),
            Result::runtimeFailure('user lookup unavailable'),
        );
        $identity = $this->createMock(JellyfinFamilyIdentityRefresher::class);
        $identity->expects(self::once())->method('refresh')->with(1, 'http://host', 'token');
        $service = $this->service($api, identity: $identity);
        $run = $this->adapterRun();
        $service->confirmServer($run);
        $first = $service->openWalk($run, new \App\Connections\Jellyfin\Services\JellyfinFamilySyncOptions());
        $second = $service->openWalk($run, new \App\Connections\Jellyfin\Services\JellyfinFamilySyncOptions(false));
        $failed = $service->openWalk($run, new \App\Connections\Jellyfin\Services\JellyfinFamilySyncOptions());
        self::assertSame([true, 'first-admin'], [$first->fullWalk, $first->userId]);
        self::assertSame([false, 'second-admin'], [$second->fullWalk, $second->userId]);
        self::assertSame([true, null], [$failed->fullWalk, $failed->userId]);
        self::assertSame(0, $run->stats->getPagesFailed());
    }

    /**
     * The listing of a library that holds series, also one that mixes them with movies, says which provider
     * it reads its episodes from, by the sources the server has installed, and a movie library asks for none. A request that fails says nothing, so the stored
     * provider stays.
     */
    public function testASeriesLibrarySaysWhichProviderItReadsItsEpisodesFrom(): void
    {
        $shows = ['ItemId' => 'a', 'Name' => 'Shows', 'CollectionType' => 'tvshows', 'Locations' => ['/tv'], 'LibraryOptions' => ['TypeOptions' => []]];
        $movies = ['ItemId' => 'b', 'Name' => 'Movies', 'CollectionType' => 'movies', 'Locations' => ['/m']];
        $listed = function (array $libraries, Result $sources, int $asked, string $service = 'jellyfin'): array {
            $api = $this->createMock(JellyfinFamilyApiClient::class);
            $api->expects(self::exactly($asked))->method('getEpisodeSources')->willReturn($sources);
            $api->method('getLibraries')->willReturn(Result::successWithArray($libraries));

            return array_map(static fn(\App\MediaServer\Sync\MediaServerLibrary $library): ?string => $library->listingState?->episodeOrder, $this->service($api)->listLibraries($this->adapterRun(service: $service))->getValue());
        };

        self::assertSame(['tmdb', null], $listed([$shows, $movies], Result::successWithArray(['TheMovieDb' => true]), 1));
        self::assertSame(['tvdb'], $listed([$shows], Result::successWithArray(['TheTVDB' => true, 'TheMovieDb' => false]), 1));
        // An Emby library that chooses no source asks none, whatever Emby's list calls enabled by default.
        $sources = Result::successWithArray(['TheTVDB' => true, 'TheMovieDb' => true]);
        self::assertSame([null], $listed([$shows], $sources, 1, 'emby'));
        $chosen = ['LibraryOptions' => ['TypeOptions' => [['Type' => 'Episode', 'MetadataFetchers' => ['TheMovieDb'], 'MetadataFetcherOrder' => ['TheTVDB', 'TheMovieDb']]]]];
        self::assertSame(['tmdb'], $listed([$chosen + $shows], $sources, 1, 'emby'));
        self::assertSame([null], $listed([$shows], Result::dependencyFailure('No answer.'), 1));
        self::assertSame([null], $listed([$movies], Result::successWithArray(['TheMovieDb' => true]), 0));
        foreach ([null, '', 'mixed'] as $type) {
            self::assertSame(['tmdb'], $listed([['CollectionType' => $type] + $shows], Result::successWithArray(['TheMovieDb' => true]), 1), 'A library of series and movies.');
        }
    }

    /** Libraries retain every usable location and normalize their id and collection type. */
    public function testLibraryMappingKeepsMultipleLocations(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => ' library ', 'Name' => 'Movies', 'CollectionType' => ' MOVIES ',
            'Locations' => [' /first ', '   ', '/second'],
        ]]));
        $result = $this->service($api)->listLibraries($this->adapterRun());
        self::assertTrue($result->isSuccess());
        self::assertSame([LogLevel::Debug, 'Listed 1 Jellyfin library.'], [$result->getLogLevel(), $result->getMessage()]);
        $library = $result->getValue()[0];
        self::assertSame('library', $library->id);
        self::assertSame('movies', $library->type);
        self::assertSame(MediaKind::Movie, $library->kind);
        self::assertSame(['/first', '/second'], $library->locations);
    }

    /**
     * FABLE-SCAN 1. Jellyfin 12.4 listed every library with no ID on guest 676, so a scan read
     * nothing from it and still recorded each library as filled. A library of a kind Tabularr
     * reads that comes with no ID makes the list a failed page that names the library, and a
     * library of a kind Tabularr does not read is passed over with or without an ID.
     */
    public function testALibraryListedWithNoIdMakesTheListAFailedPage(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'Movies', 'CollectionType' => 'movies', 'Locations' => ['/media/Videos/Movies']],
            ['ItemId' => 'abc', 'Name' => 'TV Shows', 'CollectionType' => 'tvshows', 'Locations' => ['/media/Series']],
            ['Name' => 'Photos', 'CollectionType' => 'homevideos', 'Locations' => ['/media/Photos']],
        ]));

        $result = $this->service($api)->listLibraries($this->adapterRun());

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertStringContainsString('1 library with no ID: "Movies"', $result->getMessage());
        self::assertStringNotContainsString('Photos', $result->getMessage());

        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['ItemId' => 'abc', 'Name' => 'TV Shows', 'CollectionType' => 'tvshows', 'Locations' => ['/media/Series']],
            ['Name' => 'Photos', 'CollectionType' => 'homevideos', 'Locations' => ['/media/Photos']],
        ]));
        self::assertTrue($this->service($api)->listLibraries($this->adapterRun())->isSuccess(), 'a library Tabularr does not read may come with no ID');
    }

    /** A failed targeted batch does not prevent later batches from being fetched. */
    public function testTargetedBatchesContinueAfterFailureAndReportProgress(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $batches = [];
        $api->expects(self::exactly(2))->method('getItemsByIds')->willReturnCallback(
            static function (string $base, string $token, array $ids, bool $music, ?string $user) use (&$batches): Result {
                self::assertFalse($music);
                $batches[] = $ids;
                return count($batches) === 1 ? Result::runtimeFailure('first batch fails') : Result::successWithArray([]);
            },
        );
        $resolved = [];
        for ($id = 1; $id <= 51; $id++) {
            $resolved[$id] = ['title' => null, 'kind' => null, 'title_path' => null, 'remote_items' => [['remote_id' => (string) $id, 'remote_library_id' => 'library', 'library_type' => 'movie']]];
        }
        $advances = [];
        $progress = $this->createMock(\App\Core\Progress\WorkProgressListener::class);
        $progress->expects(self::exactly(4))->method('advance')->willReturnCallback(
            static function (int $done, int $total, string $detail) use (&$advances): void {
                $advances[] = [$done, $total, $detail];
            },
        );
        $run = $this->adapterRun($progress);
        $fetched = $this->service($api)->syncTargetedTitles($run, $resolved, new \App\Connections\Jellyfin\Services\JellyfinFamilySyncOptions());
        self::assertSame([array_map(strval(...), range(1, 50)), ['51']], $batches);
        self::assertSame([['media_title_id' => 51, 'remote_library_id' => 'library']], $fetched);
        self::assertSame(1, $run->stats->getPagesFailed());
        self::assertSame([[0, 51, 'titles'], [0, 51, 'titles'], [50, 51, 'titles'], [51, 51, 'finishing up']], $advances);
    }

    /** A movie page whose transaction fails cannot be claimed as fetched or swept. */
    public function testMovieWriteFailureCountsAgainstTheWalkAndTargetedFetch(): void
    {
        $this->seedSyncedMovie('jf-1');
        $api = $this->apiWithMovies([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]);
        $api->method('getItemsByIds')->willReturn(Result::successWithArray([$this->movieItem('jf-1', '/media/Movies/Movie/movie.mkv')]));
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturn(null);
        $service = $this->service($api, transaction: $transaction);
        $stats = $this->syncConnection($service, $this->connection());
        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = 'jf-1'"));
        $run = $this->adapterRun();
        self::assertSame([], $service->syncTargetedTitles($run, [1 => ['title' => null, 'kind' => null, 'title_path' => null, 'remote_items' => [[
            'remote_id' => 'jf-1', 'remote_library_id' => self::LIBRARY_ID, 'library_type' => 'movie',
        ]]]], new \App\Connections\Jellyfin\Services\JellyfinFamilySyncOptions()));
        self::assertSame(1, $run->stats->getPagesFailed());
    }

    /** Adapter probes use a fresh run with independent counters. */
    public function testLocateSearchUsesOnlyTheMeasuredFamilyFilters(): void
    {
        $urls = [];
        $http = $this->createMock(\App\Core\Http\HttpClient::class);
        $http->expects(self::exactly(2))->method('get')->willReturnCallback(static function (string $url) use (&$urls): array {
            $urls[] = $url;
            $body = str_contains($url, '/Library/VirtualFolders')
                ? [['ItemId' => 'tv', 'Name' => 'TV', 'CollectionType' => 'tvshows', 'Locations' => ['/media/TV']]]
                : ['Items' => [['Id' => 'scrubs', 'Name' => 'Scrubs', 'Path' => '/media/TV/Scrubs (2026)']], 'TotalRecordCount' => 1];
            return ['body' => json_encode($body, JSON_THROW_ON_ERROR), 'status' => 200, 'error' => ''];
        });
        $real = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturnCallback($real->getLibraries(...));
        $api->method('findTitlesByName')->willReturnCallback($real->findTitlesByName(...));

        $located = $this->service($api)->locateTitles($this->adapterRun(), [7 => ['title' => 'Scrubs', 'kind' => 'series', 'title_path' => '/media/TV/Scrubs (2026)']]);

        self::assertSame('scrubs', $located[7][0]['remote_id']);
        parse_str((string) parse_url($urls[1], PHP_URL_QUERY), $query);
        self::assertSame(['ParentId' => 'tv', 'Recursive' => 'true', 'IncludeItemTypes' => 'Series', 'searchTerm' => 'Scrubs', 'Fields' => 'Path,ProviderIds', 'Limit' => '50'], $query);
        self::assertArrayNotHasKey('AnyProviderIdEquals', $query);
        self::assertArrayNotHasKey('Path', $query);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('locateSeriesNames')]
    public function testFamilySeriesNamesLocateByTheirMappedFolder(string $type, string $remoteName): void
    {
        $connection = new Connection($type . '_main', $type, $type, true, 'host', 8096, false, '', 'key', '', [
            ['remote' => '/srv/TV', 'local' => '/wrong'],
            ['remote' => '/srv/TV', 'local' => '/media/TV'],
        ]);
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getLibraries')->willReturn(Result::successWithArray([
            ['ItemId' => 'tv', 'CollectionType' => 'tvshows', 'Locations' => ['/srv/TV']],
            ['ItemId' => 'movies', 'CollectionType' => 'movies', 'Locations' => ['/srv/TV']],
            ['ItemId' => 'outside', 'CollectionType' => 'tvshows', 'Locations' => ['/elsewhere']],
        ]));
        $api->expects(self::once())->method('findTitlesByName')->with(self::anything(), self::anything(), 'tv', 'Series', 'Scrubs')
            ->willReturn(Result::successWithArray([['Id' => '2026', 'Name' => $remoteName, 'Path' => '/srv/TV/Scrubs (2026)/']]));
        $run = \App\MediaServer\Sync\MediaServerSyncRun::start($connection, 1, MediaServerService::from($type), 'http://host', 'key', new MediaServerSyncStats(), new \App\Core\Progress\NullWorkProgress(), null, false, false, MusicSectionMode::Exclude, ['/media'], new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()));

        self::assertSame([7 => [['remote_id' => '2026', 'library_type' => 'series', 'remote_library_id' => 'tv']]], $this->service($api, $connection)->locateTitles($run, [7 => ['title' => 'Scrubs', 'kind' => 'series', 'title_path' => '/media/TV/Scrubs (2026)']]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function locateSeriesNames(): iterable
    {
        yield 'Jellyfin' => ['jellyfin', 'Scrubs'];
        yield 'Emby' => ['emby', 'Scrubs (2026)'];
    }

    /**
     * A title that carries provider ids, as a scan over selected paths hands it, is searched for
     * on Emby by those ids in the libraries over its folder first, and the name is not searched
     * once an id found the folder.
     */
    public function testLocateSearchesTheProviderIdsBeforeTheName(): void
    {
        $urls = [];
        $http = $this->createMock(\App\Core\Http\HttpClient::class);
        $http->expects(self::exactly(2))->method('get')->willReturnCallback(static function (string $url) use (&$urls): array {
            $urls[] = $url;
            $body = str_contains($url, '/Library/VirtualFolders')
                ? [['ItemId' => 'anime', 'Name' => 'Anime', 'CollectionType' => 'tvshows', 'Locations' => ['/media/Anime']]]
                : ['Items' => [['Id' => 'nine', 'Name' => 'Cyborg 009-1', 'Path' => '/media/Anime/009-1 (2006) {tvdb-80814}', 'ProviderIds' => ['Tvdb' => '80814']]], 'TotalRecordCount' => 1];
            return ['body' => json_encode($body, JSON_THROW_ON_ERROR), 'status' => 200, 'error' => ''];
        });
        $real = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturnCallback($real->getLibraries(...));
        $api->method('findTitlesByProviderIds')->willReturnCallback($real->findTitlesByProviderIds(...));
        $api->expects(self::never())->method('findTitlesByName');

        $located = $this->service($api)->locateTitles($this->adapterRun(service: 'emby'), [7 => ['title' => '009-1', 'kind' => 'series', 'title_path' => '/media/Anime/009-1 (2006) {tvdb-80814}', 'provider_ids' => ['tvdb' => '80814']]]);

        self::assertSame([7 => [['remote_id' => 'nine', 'library_type' => 'series', 'remote_library_id' => 'anime']]], $located);
        parse_str((string) parse_url($urls[1], PHP_URL_QUERY), $query);
        self::assertSame(['ParentId' => 'anime', 'Recursive' => 'true', 'IncludeItemTypes' => 'Series', 'AnyProviderIdEquals' => 'Tvdb.80814', 'Fields' => 'Path,ProviderIds', 'Limit' => '50'], $query);
    }

    /** An id that finds no item in the title's folder leaves the title to the name search. */
    public function testLocateSearchesTheNameWhenNoProviderIdFindsTheFolder(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'tv', 'CollectionType' => 'tvshows', 'Locations' => ['/media/TV']]]));
        $api->expects(self::once())->method('findTitlesByProviderIds')->with(self::anything(), self::anything(), 'tv', 'Series', ['Tvdb.1', 'Tmdb.2'])
            ->willReturn(Result::successWithArray([['Id' => 'other', 'Path' => '/media/TV/Another Show', 'ProviderIds' => ['Tvdb' => '1']]]));
        $api->expects(self::once())->method('findTitlesByName')->willReturn(Result::successWithArray([['Id' => 'scrubs', 'Path' => '/media/TV/Scrubs (2026)']]));

        $located = $this->service($api)->locateTitles($this->adapterRun(service: 'emby'), [7 => ['title' => 'Scrubs', 'kind' => 'series', 'title_path' => '/media/TV/Scrubs (2026)', 'provider_ids' => ['tvdb' => '1', 'tmdb' => '2']]]);

        self::assertSame('scrubs', $located[7][0]['remote_id']);
    }

    public function testLocateRejectsTheOldFolderAndTheOtherSeries(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'tv', 'CollectionType' => 'tvshows', 'Locations' => ['/media']]]));
        $api->method('findTitlesByName')->willReturn(Result::successWithArray([
            ['Id' => 'old', 'Name' => 'Scrubs', 'Path' => '/media/TV-MAIN-4K/Scrubs (2026) {tvdb-465690}'],
            ['Id' => '2001', 'Name' => 'Scrubs (2001)', 'Path' => '/media/TV-MAIN/Scrubs (2001) {tvdb-76156}'],
        ]));

        self::assertSame([], $this->service($api)->locateTitles($this->adapterRun(), [7 => ['title' => 'Scrubs', 'kind' => 'series', 'title_path' => '/media/TV-MAIN/Scrubs (2026) (2026) {tvdb-465690}']]));
    }

    public function testLocateMovieUsesItsFilesFolder(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getLibraries')->willReturn($this->librariesPayload());
        $api->expects(self::once())->method('findTitlesByName')->with(self::anything(), self::anything(), self::LIBRARY_ID, 'Movie', 'The Matrix')
            ->willReturn(Result::successWithArray([['Id' => 'matrix', 'Path' => '/media/Movies/The Matrix/movie.mkv']]));

        self::assertSame([7 => [['remote_id' => 'matrix', 'library_type' => 'movie', 'remote_library_id' => self::LIBRARY_ID]]], $this->service($api)->locateTitles($this->adapterRun(), [7 => ['title' => 'The Matrix', 'kind' => 'movie', 'title_path' => '/media/Movies/The Matrix']]));
    }

    /**
     * A film kept loose in the path, or in a folder that holds several films, is its own title, so
     * its title path is its file and the item's own file locates it. Its folder is no title, and a
     * film in a folder of its own beside it does not answer for the loose one.
     */
    public function testLocateMovieKeptLooseUsesItsOwnFile(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('findTitlesByName')->willReturn(Result::successWithArray([
            ['Id' => 'loose', 'Path' => '/media/Movies/Alien (1979).mkv'],
            ['Id' => 'folder', 'Path' => '/media/Movies/Alien (1979)/Alien (1979).mkv'],
            ['Id' => 'trilogy', 'Path' => '/media/Movies/Trilogy/Back to the Future (1985).mkv'],
        ]));

        self::assertSame([
            7 => [['remote_id' => 'loose', 'library_type' => 'movie', 'remote_library_id' => self::LIBRARY_ID]],
            8 => [['remote_id' => 'trilogy', 'library_type' => 'movie', 'remote_library_id' => self::LIBRARY_ID]],
            9 => [['remote_id' => 'folder', 'library_type' => 'movie', 'remote_library_id' => self::LIBRARY_ID]],
        ], $this->service($api)->locateTitles($this->adapterRun(), [
            7 => ['title' => 'Alien', 'kind' => 'movie', 'title_path' => '/media/Movies/Alien (1979).mkv'],
            8 => ['title' => 'Back to the Future', 'kind' => 'movie', 'title_path' => '/media/Movies/Trilogy/Back to the Future (1985).mkv'],
            9 => ['title' => 'Alien', 'kind' => 'movie', 'title_path' => '/media/Movies/Alien (1979)'],
        ]));
    }

    /** Emby's provider id search places a loose film by its own file too. */
    public function testLocateMovieKeptLooseByItsProviderId(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('findTitlesByProviderIds')->willReturn(Result::successWithArray([
            ['Id' => 'loose', 'Path' => '/media/Movies/Alien (1979).mkv', 'ProviderIds' => ['Tmdb' => '348']],
        ]));
        $api->expects(self::never())->method('findTitlesByName');

        self::assertSame(
            [7 => [['remote_id' => 'loose', 'library_type' => 'movie', 'remote_library_id' => self::LIBRARY_ID]]],
            $this->service($api)->locateTitles($this->adapterRun(service: 'emby'), [7 => ['title' => 'Alien', 'kind' => 'movie', 'title_path' => '/media/Movies/Alien (1979).mkv', 'tmdb_id' => 348]]),
        );
    }

    public function testTwoAcceptedLocateCandidatesAreAmbiguous(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('findTitlesByName')->willReturn(Result::successWithArray([
            ['Id' => 'one', 'Path' => '/media/Movies/The Matrix/a.mkv'],
            ['Id' => 'two', 'Path' => '/media/Movies/The Matrix/b.mkv'],
        ]));
        $logger = new \Tests\Support\Logging\SpyLogger();

        self::assertSame([], $this->service($api, logger: $logger)->locateTitles($this->adapterRun(), [7 => ['title' => 'The Matrix', 'kind' => 'movie', 'title_path' => '/media/Movies/The Matrix']]));
        self::assertCount(1, array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Notice && is_string($entry['message']) && str_contains($entry['message'], 'ambiguous')));
    }

    public function testAFailedLocateSearchCountsAsAFailedPage(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn($this->librariesPayload());
        $api->method('findTitlesByName')->willReturn(Result::runtimeFailure('HTTP 503'));
        $run = $this->adapterRun();

        self::assertSame([], $this->service($api)->locateTitles($run, [7 => ['title' => 'Movie', 'kind' => 'movie', 'title_path' => '/media/Movies/Movie']]));
        self::assertSame(1, $run->stats->getPagesFailed());
    }

    /** Jellyfin names the 2026 series "Scrubs", so the year the app's title carries finds nothing. */
    public function testAYearInTheTitleIsLeftOutOfTheSearch(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'tv', 'CollectionType' => 'tvshows', 'Locations' => ['/media']]]));
        $api->expects(self::once())->method('findTitlesByName')->with(self::anything(), self::anything(), 'tv', 'Series', 'Scrubs')
            ->willReturn(Result::successWithArray([['Id' => 'new', 'Name' => 'Scrubs', 'Path' => '/media/TV-MAIN/Scrubs (2026) (2026) {tvdb-465690}']]));

        self::assertSame(
            [7 => [['remote_id' => 'new', 'library_type' => 'series', 'remote_library_id' => 'tv']]],
            $this->service($api)->locateTitles($this->adapterRun(), [7 => ['title' => 'Scrubs (2026)', 'kind' => 'series', 'title_path' => '/media/TV-MAIN/Scrubs (2026) (2026) {tvdb-465690}']]),
        );
    }

    /** The server's own punctuation can differ, so the name before it is searched next. */
    public function testTheNameBeforeAColonOrDashIsSearchedWhenTheWholeNameFindsNoFolder(): void
    {
        $terms = [];
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'tv', 'CollectionType' => 'tvshows', 'Locations' => ['/media']]]));
        $api->method('findTitlesByName')->willReturnCallback(static function (string $base, string $token, string $library, string $type, string $term) use (&$terms): Result {
            $terms[] = $term;
            return Result::successWithArray($term === 'Star Trek'
                ? [['Id' => 'tng', 'Path' => '/media/Star Trek - The Next Generation (1987)'], ['Id' => 'pic', 'Path' => '/media/Star Trek - Picard (2020)']]
                : []);
        });

        self::assertSame(
            [7 => [['remote_id' => 'pic', 'library_type' => 'series', 'remote_library_id' => 'tv']]],
            $this->service($api)->locateTitles($this->adapterRun(), [7 => ['title' => 'Star Trek - Picard', 'kind' => 'series', 'title_path' => '/media/Star Trek - Picard (2020)']]),
        );
        self::assertSame(['Star Trek - Picard', 'Star Trek'], $terms);
    }

    /**
     * A server that matches a term as a substring of its own name, as the lab's Jellyfin 10.11.11
     * does, finds a title whose folder name lost the server's colon, slash, or apostrophe by one
     * of the name's words. A show of the same name in another folder is found by the same words
     * and never taken, and a title whose folder the server does not hold is located nowhere.
     */
    public function testATitleWhoseFolderNameLostThePunctuationIsFoundByItsWordsAndOnlyAtItsFolder(): void
    {
        $held = [
            ['Id' => 'musical', 'Name' => '13: The Musical', 'Path' => '/media/13 The Musical (2022)'],
            ['Id' => 'lone-star', 'Name' => '9-1-1: Lone Star', 'Path' => '/media/9-1-1 - Lone Star (2020)'],
            ['Id' => 'other-lone-star', 'Name' => 'Lone Star', 'Path' => '/media/Lone Star (1996)'],
            ['Id' => 'egg', 'Name' => "Angel's Egg", 'Path' => '/media/Angels Egg (1985)'],
        ];
        $terms = [];
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'tv', 'CollectionType' => 'tvshows', 'Locations' => ['/media']]]));
        $api->method('findTitlesByName')->willReturnCallback(static function (string $base, string $token, string $library, string $type, string $term) use (&$terms, $held): Result {
            $terms[] = $term;
            return Result::successWithArray(array_values(array_filter($held, static fn(array $item): bool => str_contains(mb_strtolower($item['Name']), mb_strtolower($term)))));
        });

        $located = $this->service($api)->locateTitles($this->adapterRun(), [
            1 => ['title' => '13 The Musical', 'kind' => 'series', 'title_path' => '/media/13 The Musical (2022)'],
            2 => ['title' => '9-1-1 - Lone Star', 'kind' => 'series', 'title_path' => '/media/9-1-1 - Lone Star (2020)'],
            3 => ['title' => 'Angels Egg', 'kind' => 'series', 'title_path' => '/media/Angels Egg (1985)'],
            4 => ['title' => 'Lone Star', 'kind' => 'series', 'title_path' => '/media/Lone Star (2031)'],
        ]);

        self::assertSame([
            1 => [['remote_id' => 'musical', 'library_type' => 'series', 'remote_library_id' => 'tv']],
            2 => [['remote_id' => 'lone-star', 'library_type' => 'series', 'remote_library_id' => 'tv']],
            3 => [['remote_id' => 'egg', 'library_type' => 'series', 'remote_library_id' => 'tv']],
        ], $located);
        self::assertSame(['13 The Musical', 'Musical', '9-1-1 - Lone Star', '9-1-1', 'Angels Egg', 'Angels', 'Egg', 'Lone Star', 'Lone', 'Star'], $terms);
    }

    /**
     * Emby answers `AnyProviderIdEquals` with the items that hold the id, so a title whose name
     * differs from Emby's is placed by its TMDB id before any name search, and only at its folder.
     */
    public function testEmbyPlacesATitleByItsTmdbIdBeforeItsName(): void
    {
        $held = [
            ['Id' => 'quest', 'Name' => 'Galaxy Quest', 'Path' => '/media/Galaxy Quest Original (1999)/Galaxy Quest.mkv', 'ProviderIds' => ['Tmdb' => '926']],
            ['Id' => 'elsewhere', 'Name' => 'Galaxy Quest', 'Path' => '/media/Somewhere Else (1999)/Galaxy Quest.mkv', 'ProviderIds' => ['Tmdb' => '927']],
        ];
        $asked = [];
        $terms = [];
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'films', 'CollectionType' => 'movies', 'Locations' => ['/media']]]));
        $api->method('findTitlesByProviderIds')->willReturnCallback(static function (string $base, string $token, string $library, string $type, array $ids) use (&$asked, $held): Result {
            $asked = [...$asked, ...$ids];
            return Result::successWithArray(array_values(array_filter($held, static fn(array $item): bool => in_array('Tmdb.' . $item['ProviderIds']['Tmdb'], $ids, true))));
        });
        $api->method('findTitlesByName')->willReturnCallback(static function (string $base, string $token, string $library, string $type, string $term) use (&$terms): Result {
            $terms[] = $term;
            return Result::successWithArray([]);
        });

        $located = $this->service($api)->locateTitles($this->adapterRun(service: 'emby'), [
            1 => ['title' => 'Galaxy Quest Original', 'kind' => 'movie', 'title_path' => '/media/Galaxy Quest Original (1999)', 'tmdb_id' => 926],
            2 => ['title' => 'Not Here', 'kind' => 'movie', 'title_path' => '/media/Not Here (1999)', 'tmdb_id' => 927],
        ]);

        self::assertSame([1 => [['remote_id' => 'quest', 'library_type' => 'movie', 'remote_library_id' => 'films']]], $located);
        self::assertSame(['Tmdb.926', 'Tmdb.927'], $asked);
        self::assertSame(['Not Here', 'Here', 'Not'], $terms, 'the id found the first title, and the item the id gave for the second is in another folder, so it is searched by name');
    }

    /**
     * Jellyfin ignores `AnyProviderIdEquals` and returns its whole library, so it is never asked,
     * and an Emby answer whose item holds another id, as such an answer would, places nothing.
     */
    public function testOnlyEmbyIsAskedByIdAndAnAnswerHoldingAnotherIdPlacesNothing(): void
    {
        $everything = [['Id' => 'wrong', 'Name' => 'Wrong', 'Path' => '/media/Galaxy Quest Original (1999)/x.mkv', 'ProviderIds' => ['Tmdb' => '5']]];
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'films', 'CollectionType' => 'movies', 'Locations' => ['/media']]]));
        $byId = 0;
        $api->method('findTitlesByProviderIds')->willReturnCallback(static function () use (&$byId, $everything): Result {
            $byId++;
            return Result::successWithArray($everything);
        });
        $api->method('findTitlesByName')->willReturn(Result::successWithArray([]));
        $titles = [1 => ['title' => 'Galaxy Quest Original', 'kind' => 'movie', 'title_path' => '/media/Galaxy Quest Original (1999)', 'tmdb_id' => 926]];

        self::assertSame([], $this->service($api)->locateTitles($this->adapterRun(), $titles));
        self::assertSame(0, $byId, 'Jellyfin is never asked by id');
        self::assertSame([], $this->service($api)->locateTitles($this->adapterRun(service: 'emby'), $titles));
        self::assertSame(1, $byId);
    }

    /** A full page proves the match it holds and cannot prove an absence. */
    #[\PHPUnit\Framework\Attributes\DataProvider('fullSearchPages')]
    public function testAFullSearchPageLocatesOnlyTheFolderItShowsAndClaimsNoAbsence(bool $folderOnThePage): void
    {
        $items = array_map(static fn(int $n): array => ['Id' => 'other-' . $n, 'Path' => '/media/Other ' . $n], range(1, 50));
        if ($folderOnThePage) {
            $items[49] = ['Id' => 'it', 'Path' => '/media/It'];
        }
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'tv', 'CollectionType' => 'tvshows', 'Locations' => ['/media']]]));
        $api->method('findTitlesByName')->willReturn(Result::successWithArray($items));
        $logger = new \Tests\Support\Logging\SpyLogger();
        $run = $this->adapterRun();

        self::assertSame(
            $folderOnThePage ? [7 => [['remote_id' => 'it', 'library_type' => 'series', 'remote_library_id' => 'tv']]] : [],
            $this->service($api, logger: $logger)->locateTitles($run, [7 => ['title' => 'It', 'kind' => 'series', 'title_path' => '/media/It']]),
        );
        self::assertSame(0, $run->stats->getPagesFailed());
        self::assertCount($folderOnThePage ? 0 : 1, array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Info && is_string($entry['message']) && str_contains($entry['message'], 'not proven absent')));
    }

    /** @return iterable<string, array{bool}> */
    public static function fullSearchPages(): iterable
    {
        yield 'folder absent from the page' => [false];
        yield 'folder on the page' => [true];
    }

    /**
     * A folder Jellyfin sends with a NUL byte names no file, so the title is not located there,
     * and the refusal is logged once at Warning though two libraries hold the folder.
     */
    public function testAServerPathWithANulByteLocatesNothingAndIsLoggedOnce(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['ItemId' => 'a', 'CollectionType' => 'tvshows', 'Locations' => ['/media']],
            ['ItemId' => 'b', 'CollectionType' => 'tvshows', 'Locations' => ['/media']],
        ]));
        $api->method('findTitlesByName')->willReturn(Result::successWithArray([['Id' => 'show', 'Path' => "/media/Sh\0ow"]]));
        $refusals = new \Tests\Support\Logging\SpyLogger();
        $run = $this->adapterRun(null, 'jellyfin', $refusals);

        self::assertSame([], $this->service($api)->locateTitles($run, [7 => ['title' => 'Show', 'kind' => 'series', 'title_path' => '/media/Show']]));
        $warnings = $refusals->messagesAt(\App\Core\Models\LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('/media/Sh\0ow, holds a NUL byte', $warnings[0]);
    }

    /** A failed search in one library may hide a second item at the folder in that library. */
    public function testAFailedSearchInOneLibraryLocatesNothingFromAnother(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['ItemId' => 'a', 'CollectionType' => 'tvshows', 'Locations' => ['/media']],
            ['ItemId' => 'b', 'CollectionType' => 'tvshows', 'Locations' => ['/media']],
        ]));
        $api->method('findTitlesByName')->willReturnCallback(static fn(string $base, string $token, string $library): Result => $library === 'a'
            ? Result::runtimeFailure('HTTP 503')
            : Result::successWithArray([['Id' => 'show', 'Path' => '/media/Show']]));
        $run = $this->adapterRun();

        self::assertSame([], $this->service($api)->locateTitles($run, [7 => ['title' => 'Show', 'kind' => 'series', 'title_path' => '/media/Show']]));
        self::assertSame(1, $run->stats->getPagesFailed());
    }

    private function adapterRun(?\App\Core\Progress\WorkProgressListener $progress = null, string $service = 'jellyfin', ?\Tests\Support\Logging\SpyLogger $refusals = null): \App\MediaServer\Sync\MediaServerSyncRun
    {
        return \App\MediaServer\Sync\MediaServerSyncRun::start(
            $this->connection(),
            1,
            MediaServerService::from($service),
            'http://host',
            'token',
            new \App\MediaServer\Support\MediaServerSyncStats(),
            $progress ?? self::createStub(\App\Core\Progress\WorkProgressListener::class),
            null,
            true,
            false,
            MusicSectionMode::Include,
            ['/media'],
            new \App\Core\Utils\ResultHandler($refusals ?? new \Tests\Support\Logging\SpyLogger()),
        );
    }

    public function testLibraryListingRefreshesMonitoringFromTheSameResponse(): void
    {
        $libraries = [['ItemId' => 'tv', 'Locations' => ['/media'], 'LibraryOptions' => ['EnableRealtimeMonitor' => false]]];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getLibraries')->willReturn(Result::successWithArray($libraries));
        $watch = $this->createMock(\App\MediaServer\FolderWatchStatusStore::class);
        $watch->expects(self::once())->method('recordJellyfin')->with(1, self::isInstanceOf(\App\Config\Model\PathMapper::class), $libraries);
        self::assertTrue($this->service($api, folderWatch: $watch)->listLibraries($this->adapterRun())->isSuccess());
    }

    /** A full show walk maps episodes, seasons, and series through their separate passes. */
    public function testAFullShowWalkWritesEachGrainAndUsesTheLibraryContainer(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Show', '/media/Movies/Show', 'series', '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3, 3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (3, 3, 1, '{$this->old}', '{$this->old}')");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3, 3, 3, 1, '{$this->old}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES (3, 3, '/media/Movies/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1024, 1700000000, '{$this->old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at)
                   VALUES (3, 1, 'jellyfin', '" . self::LIBRARY_ID . "', 'series-1', 'series', '{$this->old}', '{$this->old}')");

        $parentIds = [];
        $pageUserIds = [];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getEpisodeSources')->willReturn(Result::successWithArray([]));
        $api->expects(self::once())->method('getLibraries')->willReturn(Result::successWithArray([[
            'ItemId' => self::LIBRARY_ID, 'Name' => 'Shows', 'CollectionType' => 'tvshows', 'Locations' => ['/media/Movies'],
        ]]));
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('admin-id'));
        $api->expects(self::never())->method('getItemsByIds');
        $api->method('getItems')->willReturnCallback(
            static function (
                string $b,
                string $t,
                string $parentId,
                array $types,
                int $start,
                int $limit,
                bool $music,
                ?string $bound,
                ?string $userId,
            ) use (&$parentIds, &$pageUserIds): Result {
                $parentIds[] = $parentId;
                $pageUserIds[] = $userId;
                $episode = [
                    'Id'           => 'ep-1',
                    'Type'         => 'Episode',
                    'Name'         => 'Pilot',
                    'IndexNumber'  => 1,
                    'Path'         => '/media/Movies/Show/S01E01.mkv',
                    'MediaSources' => [['Id' => 'ep-1', 'Path' => '/media/Movies/Show/S01E01.mkv']],
                    'SeriesId'     => 'series-1',
                    'SeasonId'     => 'season-1',
                    'PresentationUniqueKey' => 'episode-unique-key',
                    'DateModified' => '2026-08-08T10:12:13.0000000Z',
                    'Chapters'     => [['StartPositionTicks' => 0, 'Name' => 'Chapter 1']],
                    'Trickplay'    => [],
                ];
                $season = [
                    'Id' => 'season-1',
                    'Type' => 'Season',
                    'Name' => 'Season 1',
                    'PresentationUniqueKey' => 'season-unique-key',
                    'DateModified' => '2026-08-08T10:13:14.0000000Z',
                ];

                $series = [
                    'Id' => 'series-1',
                    'Type' => 'Series',
                    'Name' => 'Show',
                    'PresentationUniqueKey' => 'show-unique-key',
                    'DateModified' => '2026-08-08T10:11:12.0000000Z',
                    'Tags' => ['anime', 'psychological'],
                    'RemoteTrailers' => [['Url' => 'https://example.test/trailer']],
                    'LocalTrailerCount' => 0,
                    'ChildCount' => 1,
                    'RecursiveItemCount' => 1,
                ];

                return Result::successWithArray([
                    'items' => $start === 0 ? match ($types[0] ?? '') {
                        'Episode' => [$episode],
                        'Season'  => [$season],
                        'Series'  => [$series],
                        default   => [],
                    } : [],
                    'total' => in_array($types[0] ?? '', ['Episode', 'Season', 'Series'], true) ? 1 : 0,
                ]);
            },
        );

        $stats = $this->syncConnection($this->service($api), $this->connection());

        self::assertSame([self::LIBRARY_ID, self::LIBRARY_ID, self::LIBRARY_ID], $parentIds);
        self::assertSame(['admin-id', 'admin-id', 'admin-id'], $pageUserIds);
        self::assertSame(1, $stats->getTitles());
        self::assertSame(1, $stats->getMembers(), 'the episode became a mediaserver_entries row');
        self::assertSame(1, $stats->getGroups(), 'the season became a mediaserver_volumes row');
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(
            'series',
            $this->scalar("SELECT library_type FROM mediaserver_titles WHERE service = 'jellyfin' AND remote_id = 'series-1'"),
        );
        self::assertSame('show-unique-key', $this->scalar("SELECT guid FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame('["anime","psychological"]', $this->scalar("SELECT labels_json FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame(1, $this->intScalar("SELECT has_trailer FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame(1, $this->intScalar("SELECT leaf_count FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame(1, $this->intScalar("SELECT child_count FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame('2026-08-08 10:11:12', $this->scalar("SELECT remote_updated_at FROM mediaserver_titles WHERE remote_id = 'series-1'"));
        self::assertSame('episode-unique-key', $this->scalar("SELECT guid FROM mediaserver_entries WHERE remote_id = 'ep-1'"));
        self::assertSame('media', $this->scalar("SELECT chapter_source FROM mediaserver_entries WHERE remote_id = 'ep-1'"));
        self::assertSame('2026-08-08 10:12:13', $this->scalar("SELECT remote_updated_at FROM mediaserver_entries WHERE remote_id = 'ep-1'"));
        self::assertSame('season-unique-key', $this->scalar("SELECT guid FROM mediaserver_volumes WHERE remote_id = 'season-1'"));
        self::assertSame('2026-08-08 10:13:14', $this->scalar("SELECT remote_updated_at FROM mediaserver_volumes WHERE remote_id = 'season-1'"));
        self::assertSame(0, $this->intScalar("SELECT has_preview_thumbnails FROM mediaserver_files WHERE remote_id = 'ep-1'"));
        self::assertSame('2026-08-08 10:12:13', $this->scalar("SELECT remote_updated_at FROM mediaserver_files WHERE remote_id = 'ep-1'"));
    }

    /**
     * The scan's scoped pass over `$service`, through {@see MediaServerSync}, with the arguments
     * the adapter's own entry point took before the scan reached it through the port.
     *
     * @param list<string> $scopePaths
     * @return array<string, MediaServerSyncStats>
     */
    private function syncScopedForPaths(
        JellyfinFamilySyncService $service,
        MediaServerService        $server,
        array                     $scopePaths,
        bool                      $sweep,
        bool                      $respectWatermark = false,
        ?WorkProgressListener     $progress = null,
        bool                      $fullWalk = true,
        MusicSectionMode          $musicSections = MusicSectionMode::Include,
        ?DeferredMerge            $deferredMerge = null,
    ): array {
        $sync = new MediaServerSync(
            $this->pipelines[$service],
            new MediaServerAdapters([$server->value => $service]),
            self::createStub(LoggerInterface::class),
        );

        return $sync->syncScopedForPaths($server, $scopePaths, new MediaServerSyncRequest(
            sweep: $sweep,
            respectWatermark: $respectWatermark,
            fullWalk: $fullWalk,
            musicSections: $musicSections,
            progress: $progress,
            deferredMerge: $deferredMerge,
        ));
    }
}
