<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Kernel\Bootstrap;
use App\Library\Scanner\LibraryScanner;
use App\Library\Services\LibrariesAndConnectionsImport;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaInfo\Services\MediaInfoService;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\StandInServicesHttpClient;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Scanner\StandInMediaWorld;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A Scan & Update over one season folder reads nothing outside it, from any media server, media
 * manager, or metadata provider, as docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths
 * stays inside them" states. The application runs whole, through its own container, its own
 * scanner, and a migrated database, against stand-ins of Jellyfin, Emby, Plex, Sonarr, Radarr,
 * Lidarr, TMDB, and TheTVDB that record every request.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ScopedScanStaysInsideItsPathsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private ?StandInServicesHttpClient $http = null;
    private ?StandInMediaWorld $world = null;
    private string|false $previousDataDir = false;
    private string|false $previousOutbound = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->previousOutbound = getenv('APP_DISABLE_OUTBOUND_REQUESTS');
        putenv('APP_DISABLE_OUTBOUND_REQUESTS=1');
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('scoped-scan-fence'));
        $this->openApp();
    }

    protected function tearDown(): void
    {
        $this->container = null;
        $this->db?->close();
        $this->db = null;
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        putenv($this->previousOutbound === false ? 'APP_DISABLE_OUTBOUND_REQUESTS' : 'APP_DISABLE_OUTBOUND_REQUESTS=' . $this->previousOutbound);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /**
     * The scoped Scan & Update runs after a scan of every library left owed work outside its
     * folder: a file the media servers have not listed, a first fill that never settled, a
     * library whose count differs, a media manager's owed read and first fill, a metadata
     * provider's owed fetch, and change feeds that name titles outside the folder.
     */
    public function testAScanOverOneSeasonFolderReadsNothingOutsideItAndMovesNoBookmark(): void
    {
        $world = $this->world();
        $world->unlisted[$world->titles['owed']['files'][0]['path']] = true;
        $this->scan(ScanGates::scanAndUpdate(), []);
        self::assertNotSame([], $this->rows('SELECT * FROM "runtime"."mediaserver_owed_reads"'), 'The scan of every library leaves the unlisted file owed.');

        $this->leaveOwedWorkOutsideTheFolder();
        $before = $this->bookmarks();
        $this->http()->forget();

        $this->scan(ScanGates::scanAndUpdate(), [$world->titles['inside']['folder'] . '/Season 01']);

        $this->assertReadsOnlyInsideTheFolder();

        self::assertSame($before, $this->bookmarks(), 'A scan over selected paths moves no bookmark that stands for more than its own titles.');

        // The next scan of every library reads what the scoped scan left out, once the owed
        // read's wait has passed and the media servers list the file.
        $world->unlisted = [];
        $this->write('UPDATE "runtime"."mediaserver_owed_reads" SET next_read_at = owed_at');
        $this->http()->forget();
        $this->scan(ScanGates::scanAndUpdate(), []);
        $urls = implode("\n", $this->http()->urls());
        foreach (['owed', 'outside'] as $key) {
            $reached = false;
            foreach ($world->marksOf($key) as $mark) {
                $reached = $reached || self::carries($urls, $mark);
            }
            self::assertTrue($reached, 'The next scan of every library reads the title "' . $key . '" the scoped scan left out.');
        }
        $after = $this->bookmarks();
        self::assertNotSame($before['cursors'], $after['cursors'], 'The next scan of every library saves the feed position past what the scoped scan left.');
        self::assertSame([], $this->rows('SELECT * FROM "runtime"."mediaserver_owed_reads"'), 'The next scan of every library reads the owed file.');
        self::assertSame([], $this->rows('SELECT * FROM "runtime"."mediaserver_library_fills" WHERE open_since IS NOT NULL'), 'The next scan of every library settles the open first fill.');
        self::assertSame([], $this->rows('SELECT * FROM "runtime"."mediamanager_owed_reads"'), 'The next scan of every library reads the owed title of the media manager.');
    }

    /**
     * The first scan of one season folder, with nothing read before it, reads only that folder
     * too, by name and provider id where no server id is known yet, and lists no catalog.
     */
    public function testAFirstScanOfOneSeasonFolderReadsNothingOutsideIt(): void
    {
        $this->scan(ScanGates::scanAndUpdate(), [$this->world()->titles['inside']['folder'] . '/Season 01']);

        $this->assertReadsOnlyInsideTheFolder();
    }

    /**
     * A scan of every library that cannot open one library path is still a scan of every library
     * for the paths it can open, because the person chose no paths, so it is not held to the
     * rules of a scan over selected paths. It lists Radarr's catalog, which alone finds a movie
     * whose folder names no ID and whose import Radarr's history no longer holds, and it reads
     * each library it can open on each media server in full, which records the read that later
     * scans count from.
     */
    public function testAScanOfEveryLibraryThatCannotOpenOneLibraryPathIsStillAScanOfEveryLibrary(): void
    {
        $world = $this->world();
        $folder = $world->root . '/Movies/Plain Film (2021)';
        $file = $folder . '/Plain Film (2021).mkv';
        $world->titles['plain'] = ['key' => 'plain', 'library' => 'movies', 'kind' => 'movie', 'name' => 'Plain Film', 'year' => 2021, 'folder' => $folder, 'tvdb' => 0, 'tmdb' => 3002, 'files' => [['path' => $file, 'season' => 0, 'episode' => 0]]];
        $world->savedAt['plain'] = $world->start - 86400;
        mkdir($folder, 0777, true);
        file_put_contents($file, random_bytes(512));
        self::assertTrue(rename($world->root . '/Music', $world->root . '/Music is away'));

        $this->scan(ScanGates::scanAndUpdate(), []);

        $plain = $this->idOf('SELECT id FROM media_titles WHERE title_path = :v', $folder);
        self::assertCount(
            1,
            $this->rows('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = ' . $plain),
            'The scan of every library finds in Radarr\'s catalog the movie that only the catalog names.',
        );
        self::assertSame(
            [['walked' => 9]],
            $this->rows('SELECT COUNT(*) AS walked FROM mediaserver_libraries WHERE title IN (\'TV Shows\', \'Anime\', \'Movies\') AND last_walked_at <> \'\''),
            'The scan of every library reads each library it can open in full on each of the three media servers.',
        );
    }

    /**
     * A Scan & Update of the one path of the Movies library holds that library whole, so it reads
     * it as a scan of every library does: it lists Radarr's catalog, which alone finds a movie
     * whose folder names no ID, it walks the Movies library on each media server in full and
     * removes the rows of a movie the servers no longer list, and it reads nothing of the other
     * libraries, whose rows and records stay as they were. docs/LIBRARY_SCAN_CONTRACT.md "A scan
     * of a whole library" states the rule.
     */
    public function testAScanAndUpdateOfOneWholeLibraryReadsItAsAScanOfEveryLibraryAndNothingElse(): void
    {
        $world = $this->world();
        $this->scan(ScanGates::scanAndUpdate(), []);
        $this->addPlainFilm();
        $world->unlisted[$world->titles['film']['files'][0]['path']] = true;
        $film = $this->idOf('SELECT id FROM media_titles WHERE title_path = :v', $world->titles['film']['folder']);
        self::assertNotSame([], $this->rows('SELECT id FROM mediaserver_titles WHERE media_title_id = ' . $film), 'The scan of every library reads the film from the media servers.');
        $walkedBefore = $this->rows('SELECT connection_id, last_walked_at FROM mediaserver_libraries WHERE title = \'Movies\' ORDER BY connection_id');
        $others = $this->otherLibraryRows();
        $this->http()->forget();
        sleep(1);

        $this->scan(ScanGates::scanAndUpdate(), [$world->root . '/Movies']);

        $this->assertReadsOnlyTheMoviesLibrary();
        $plain = $this->idOf('SELECT id FROM media_titles WHERE title_path = :v', $world->titles['plain']['folder']);
        self::assertCount(1, $this->rows('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = ' . $plain), 'The scan finds in Radarr\'s catalog the movie that only the catalog names.');
        self::assertSame([], $this->rows('SELECT id FROM mediaserver_titles WHERE media_title_id = ' . $film), 'The scan removes the rows of the film the media servers no longer list, as a scan of every library does.');
        $walkedAfter = $this->rows('SELECT connection_id, last_walked_at FROM mediaserver_libraries WHERE title = \'Movies\' ORDER BY connection_id');
        self::assertCount(3, $walkedAfter);
        foreach ($walkedAfter as $index => $row) {
            self::assertGreaterThan(Cast::toString($walkedBefore[$index]['last_walked_at']), Cast::toString($row['last_walked_at']), 'Each media server walks the Movies library in full.');
        }
        self::assertSame($others, $this->otherLibraryRows(), 'The rows and records of the other libraries stay as they were.');
    }

    /**
     * The first Library Scan of the Movies library, before any other scan, fills that library as
     * a scan of every library does, so it lists Radarr's catalog for the movie only the catalog
     * names, settles each media server's first fill of the library, and reads nothing of the
     * other libraries.
     */
    public function testAFirstLibraryScanOfOneWholeLibraryFillsIt(): void
    {
        $world = $this->world();
        $this->addPlainFilm();

        $this->scan(ScanGates::scan(), [$world->root . '/Movies']);

        $this->assertReadsOnlyTheMoviesLibrary();
        $plain = $this->idOf('SELECT id FROM media_titles WHERE title_path = :v', $world->titles['plain']['folder']);
        self::assertCount(1, $this->rows('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = ' . $plain), 'The scan finds in Radarr\'s catalog the movie that only the catalog names.');
        self::assertSame([], $this->rows('SELECT * FROM "runtime"."mediamanager_owed_reads"'), 'Radarr answered for every movie, so nothing is owed.');
        $movies = $this->idOf('SELECT id FROM libraries WHERE name = :v', 'Movies');
        self::assertSame([], $this->rows('SELECT * FROM "runtime"."mediaserver_library_fills" WHERE library_id = ' . $movies . ' AND open_since IS NOT NULL'), 'Each media server settles its first fill of the Movies library.');
        foreach (['film', 'plain'] as $key) {
            $id = $this->idOf('SELECT id FROM media_titles WHERE title_path = :v', $world->titles[$key]['folder']);
            self::assertCount(3, $this->rows('SELECT DISTINCT connection_id FROM mediaserver_titles WHERE media_title_id = ' . $id), 'Each media server reads the movie "' . $key . '".');
        }
    }

    /**
     * The plain scan of every library that follows a first scan of the Movies library asks each
     * service about the Movies library exactly what it asks after a first scan of every library,
     * because the scan of the whole library left owed only what a scan of every library leaves.
     */
    public function testTheScanOfEveryLibraryAfterAFirstScanOfOneWholeLibraryAsksOfItWhatItAsksAfterAScanOfEveryLibrary(): void
    {
        $afterTheLibrary = $this->requestsAboutMoviesInTheNextScan([$this->world()->root . '/Movies']);
        $this->openApp($this->createTemporaryDirectory('scoped-scan-fence-every'));
        $afterEveryLibrary = $this->requestsAboutMoviesInTheNextScan([]);

        self::assertSame($afterEveryLibrary, $afterTheLibrary);
    }

    /**
     * Runs a first plain scan of `$directories`, then a plain scan of every library, and returns
     * the second scan's requests that are about the Movies library, with the data root written
     * as `<root>` and the change feeds left out.
     *
     * @param list<string> $directories
     * @return list<string>
     */
    private function requestsAboutMoviesInTheNextScan(array $directories): array
    {
        $world = $this->world();
        $this->addPlainFilm();
        $this->scan(ScanGates::scan(), $directories);
        $this->http()->forget();
        $this->scan(ScanGates::scan(), []);

        $marks = [...$world->marksOf('film'), ...$world->marksOf('plain'), ...StandInMediaWorld::libraryMarks('movies')];
        $requests = [];
        foreach ($this->http()->requests as ['method' => $method, 'url' => $url]) {
            if (self::listsAFeed($url)) {
                continue;
            }
            $about = str_contains($url, 'radarr.test');
            foreach ($marks as $mark) {
                $about = $about || self::carries($url, $mark);
            }
            if ($about) {
                $requests[] = $method . ' ' . str_replace([$world->root, rawurlencode($world->root)], '<root>', $url);
            }
        }
        sort($requests);

        return $requests;
    }

    /**
     * A Scan & Update of the Movies library and one season folder of the Anime library reads the
     * Movies library whole and the season folder alone: it walks Movies on each media server for
     * the new movie it holds, as a scan of every library does, and reads the show of the season
     * folder by its ID, and never walks or counts Anime.
     */
    public function testAScanOfAWholeLibraryAndAFolderOfAnotherReadsTheFolderAlone(): void
    {
        $world = $this->world();
        $this->scan(ScanGates::scanAndUpdate(), []);
        $this->addPlainFilm();
        $walkedBefore = $this->rows('SELECT connection_id, last_walked_at FROM mediaserver_libraries WHERE title = \'Movies\' ORDER BY connection_id');
        $animeBefore = $this->rows('SELECT * FROM mediaserver_libraries WHERE title = \'Anime\' ORDER BY connection_id');
        $this->http()->forget();
        sleep(1);

        $this->scan(ScanGates::scanAndUpdate(), [$world->root . '/Movies', $world->titles['inside']['folder'] . '/Season 01']);

        $wrong = [];
        $readInside = [];
        foreach ($this->http()->requests as ['method' => $method, 'url' => $url]) {
            if (self::listsAFeed($url)) {
                continue;
            }
            foreach (StandInMediaWorld::libraryMarks('anime') as $mark) {
                if (self::carries($url, $mark) && preg_match('~[?&](searchTerm|AnyProviderIdEquals|NameStartsWith|title)=~', $url) !== 1) {
                    $wrong[] = $method . ' ' . $url . ' reads the whole Anime library.';
                }
            }
            foreach (['tv', 'music'] as $library) {
                foreach (StandInMediaWorld::libraryMarks($library) as $mark) {
                    if (self::carries($url, $mark)) {
                        $wrong[] = $method . ' ' . $url . ' reads the library "' . $library . '".';
                    }
                }
            }
            foreach ($world->marksOf('neighbor') as $mark) {
                if (self::carries($url, $mark)) {
                    $wrong[] = $method . ' ' . $url . ' reads the show beside the season folder.';
                }
            }
            foreach ($world->marksOf('inside') as $mark) {
                if (self::carries($url, $mark)) {
                    $readInside[(string) parse_url($url, PHP_URL_HOST)] = true;
                }
            }
        }
        self::assertSame([], array_values(array_unique($wrong)), 'The season folder is read alone.');
        foreach (['jellyfin.test', 'emby.test', 'plex.test'] as $host) {
            self::assertArrayHasKey($host, $readInside, $host . ' reads the show of the season folder.');
        }
        foreach ($this->rows('SELECT connection_id, last_walked_at FROM mediaserver_libraries WHERE title = \'Movies\' ORDER BY connection_id') as $index => $row) {
            self::assertGreaterThan(Cast::toString($walkedBefore[$index]['last_walked_at']), Cast::toString($row['last_walked_at']), 'Each media server walks the Movies library in full.');
        }
        self::assertSame($animeBefore, $this->rows('SELECT * FROM mediaserver_libraries WHERE title = \'Anime\' ORDER BY connection_id'), 'No record of the Anime library moves.');
    }

    /** A movie whose folder names no ID, which Radarr's history does not hold, so only Radarr's catalog finds it. */
    private function addPlainFilm(): void
    {
        $world = $this->world();
        $folder = $world->root . '/Movies/Plain Film (2021)';
        $file = $folder . '/Plain Film (2021).mkv';
        $world->titles['plain'] = ['key' => 'plain', 'library' => 'movies', 'kind' => 'movie', 'name' => 'Plain Film', 'year' => 2021, 'folder' => $folder, 'tvdb' => 0, 'tmdb' => 3002, 'files' => [['path' => $file, 'season' => 0, 'episode' => 0]]];
        $world->savedAt['plain'] = $world->start - 86400;
        mkdir($folder, 0777, true);
        file_put_contents($file, random_bytes(512));
    }

    /**
     * The rows of the TV Shows, Anime, and Music libraries a scan of the Movies library must leave
     * as they were: their titles' rows from each media server and media manager, and each media
     * server's record of those libraries and their first fills.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function otherLibraryRows(): array
    {
        $outside = 'SELECT id FROM media_titles WHERE title_path NOT LIKE \'' . str_replace("'", "''", $this->world()->root) . '/Movies/%\'';

        return [
            'server titles'  => $this->rows('SELECT * FROM mediaserver_titles WHERE media_title_id IN (' . $outside . ') ORDER BY id'),
            'server files'   => $this->rows('SELECT f.* FROM mediaserver_files f JOIN media_files mf ON mf.id = f.media_file_id WHERE mf.file_path NOT LIKE \'' . str_replace("'", "''", $this->world()->root) . '/Movies/%\' ORDER BY f.id'),
            'manager titles' => $this->rows('SELECT * FROM mediamanager_titles WHERE media_title_id IN (' . $outside . ') ORDER BY id'),
            'libraries'      => $this->rows('SELECT * FROM mediaserver_libraries WHERE title <> \'Movies\' ORDER BY connection_id, remote_library_id'),
            'server fills'   => $this->rows('SELECT f.* FROM "runtime"."mediaserver_library_fills" f JOIN libraries l ON l.id = f.library_id WHERE l.name <> \'Movies\' ORDER BY f.library_id, f.connection_id'),
        ];
    }

    /**
     * Holds every request since the last {@see StandInServicesHttpClient::forget()} to the
     * Movies library: none names a title or a library of the other libraries, counts one, or lists
     * Sonarr's or Lidarr's catalog, the change feeds aside, and Radarr's catalog is listed.
     */
    private function assertReadsOnlyTheMoviesLibrary(): void
    {
        $world = $this->world();
        $wrong = [];
        $catalog = false;
        foreach ($this->http()->requests as ['method' => $method, 'url' => $url]) {
            if (self::listsAFeed($url)) {
                continue;
            }
            $request = $method . ' ' . $url;
            foreach (['outside', 'owed', 'inside', 'neighbor', 'album'] as $key) {
                foreach ($world->marksOf($key) as $mark) {
                    if (self::carries($url, $mark)) {
                        $wrong[] = $request . ' reads the title "' . $key . '" outside the Movies library.';
                    }
                }
            }
            foreach (['tv', 'anime', 'music'] as $library) {
                foreach (StandInMediaWorld::libraryMarks($library) as $mark) {
                    if (self::carries($url, $mark)) {
                        $wrong[] = $request . ' reads the library "' . $library . '".';
                    }
                }
            }
            if (preg_match('~(sonarr|lidarr)\.test.*/api/v[13]/(series|artist|album)(\?|$)~', $url) === 1) {
                $wrong[] = $request . ' lists the catalog of a media manager that does not serve the Movies library.';
            }
            $catalog = $catalog || preg_match('~radarr\.test.*/api/v3/movie(\?|$)~', $url) === 1;
        }
        self::assertSame([], array_values(array_unique($wrong)), 'A scan of the Movies library reads nothing outside it but the change feeds.');
        self::assertTrue($catalog, 'A scan of the whole Movies library lists Radarr\'s catalog, as a scan of every library does.');
    }

    /**
     * Holds every request since the last {@see StandInServicesHttpClient::forget()} to the
     * season folder: none names a title or a library outside it, counts a library, or lists a
     * media manager's catalog, the change feeds and a library's order aside, and each media server, Sonarr, and
     * TheTVDB read the title inside it.
     */
    private function assertReadsOnlyInsideTheFolder(): void
    {
        $world = $this->world();
        $outside = [];
        foreach (['outside', 'owed', 'neighbor', 'film', 'album'] as $key) {
            foreach ($world->marksOf($key) as $mark) {
                $outside[$mark] = $key;
            }
        }
        $otherLibraries = [];
        foreach (['tv', 'movies', 'music'] as $library) {
            foreach (StandInMediaWorld::libraryMarks($library) as $mark) {
                $otherLibraries[$mark] = $library;
            }
        }
        $read = [];
        $wrong = [];
        foreach ($this->http()->requests as ['method' => $method, 'url' => $url]) {
            if (self::listsAFeed($url) || self::readsALibrarysOrder($url)) {
                continue;
            }
            $request = $method . ' ' . $url;
            foreach ($outside as $mark => $key) {
                if (self::carries($url, (string) $mark)) {
                    $wrong[] = $request . ' reads the title "' . $key . '" outside the folder.';
                }
            }
            foreach ($otherLibraries as $mark => $library) {
                if (self::carries($url, (string) $mark)) {
                    $wrong[] = $request . ' reads the library "' . $library . '" outside the folder.';
                }
            }
            foreach (StandInMediaWorld::libraryMarks('anime') as $mark) {
                if (self::carries($url, $mark) && preg_match('~[?&](searchTerm|AnyProviderIdEquals|NameStartsWith|title)=~', $url) !== 1) {
                    $wrong[] = $request . ' reads the whole library that holds the folder.';
                }
            }
            if (preg_match('~[?&]Limit=0(&|$)~', $url) === 1) {
                $wrong[] = $request . ' counts a library.';
            }
            if (preg_match('~/api/v[13]/(series|movie|artist|album)(\?|$)~', $url) === 1) {
                $wrong[] = $request . ' lists a media manager catalog.';
            }
            foreach ($world->marksOf('inside') as $mark) {
                if (self::carries($url, $mark)) {
                    $read[(string) parse_url($url, PHP_URL_HOST)] = true;
                }
            }
        }
        self::assertSame([], array_values(array_unique($wrong)), 'A scan over selected paths reads nothing outside them but the change feeds.');
        foreach (['jellyfin.test', 'emby.test', 'plex.test', 'sonarr.test', 'api4.thetvdb.com'] as $host) {
            self::assertArrayHasKey($host, $read, $host . ' reads the title inside the folder.');
        }
    }

    /**
     * What a run left owed outside the folder, written as an interrupted run leaves it, and the
     * change feeds and count that name titles outside the folder.
     */
    private function leaveOwedWorkOutsideTheFolder(): void
    {
        $world = $this->world();
        $tv = $this->idOf('SELECT id FROM libraries WHERE name = :v', 'TV Shows');
        $movies = $this->idOf('SELECT id FROM libraries WHERE name = :v', 'Movies');
        $jellyfin = $this->idOf('SELECT id FROM connections WHERE config_key = :v', 'jellyfin_main');
        $plex = $this->idOf('SELECT id FROM connections WHERE config_key = :v', 'plex_main');
        $sonarr = $this->idOf('SELECT id FROM connections WHERE config_key = :v', 'sonarr_main');
        $tmdb = $this->idOf('SELECT id FROM connections WHERE config_key = :v', 'tmdb');
        $outside = $this->idOf('SELECT id FROM media_titles WHERE title_path = :v', $world->titles['outside']['folder']);
        $now = gmdate('Y-m-d H:i:s');

        $this->write('DELETE FROM "runtime"."mediaserver_library_fills" WHERE library_id = ' . $movies . ' AND connection_id = ' . $jellyfin);
        $this->write('UPDATE "runtime"."mediaserver_library_fills" SET open_since = \'' . $now . '\' WHERE library_id = ' . $tv . ' AND connection_id = ' . $plex);
        $this->write('DELETE FROM "runtime"."mediamanager_library_fills" WHERE library_id = ' . $tv . ' AND connection_id = ' . $sonarr);
        $this->write("INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq) VALUES ('provider-fetch', '" . $tmdb . "', " . $outside . ", '', '" . $now . "', 0) ON CONFLICT DO NOTHING");
        $statement = $this->db()->prepare('INSERT INTO "runtime"."mediamanager_owed_reads" (title_path, owed_at, next_read_at) VALUES (:path, :now, :now)');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $world->titles['outside']['folder']);
        $statement->bindValue(':now', $now);
        self::assertNotFalse($statement->execute());

        $world->savedAt['outside'] = time();
        $world->managerHistory = ['outside', 'film'];
        $world->providerChanges = ['outside', 'film'];
        $world->extraCounted['tv'] = 1;
    }

    /**
     * Every bookmark that stands for more than one title: each connection's feed position, each
     * media-server library's watermark, count, last full read, and Plex section stamps, each first
     * fill, and the owed records of every title outside the folder.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function bookmarks(): array
    {
        $inside = $this->world()->titles['inside']['folder'];
        $insideId = $this->idOf('SELECT id FROM media_titles WHERE title_path = :v', $inside);

        return [
            'cursors'         => $this->rows('SELECT * FROM "runtime"."connection_change_cursors" ORDER BY connection_config_key'),
            'libraries'       => $this->rows('SELECT * FROM mediaserver_libraries ORDER BY connection_id, remote_library_id'),
            'server fills'    => $this->rows('SELECT * FROM "runtime"."mediaserver_library_fills" ORDER BY library_id, connection_id'),
            'manager fills'   => $this->rows('SELECT * FROM "runtime"."mediamanager_library_fills" ORDER BY library_id, connection_id'),
            'server owed'     => array_values(array_filter($this->rows('SELECT * FROM "runtime"."mediaserver_owed_reads" ORDER BY connection_id, media_file_id'), static fn(array $row): bool => !str_starts_with(Cast::toString($row['title_path']), $inside))),
            'manager owed'    => array_values(array_filter($this->rows('SELECT * FROM "runtime"."mediamanager_owed_reads" ORDER BY title_path'), static fn(array $row): bool => $row['title_path'] !== $inside)),
            'provider owed'   => array_values(array_filter($this->rows("SELECT reason, source, subject_id, subject_path, detail, attempts, due_at, written_at FROM scan_owed_work_items WHERE reason = 'provider-fetch' ORDER BY source, subject_id"), static fn(array $row): bool => $row['subject_id'] !== $insideId)),
            'server absences' => array_values(array_filter($this->rows('SELECT * FROM "runtime"."mediaserver_title_absences" ORDER BY connection_id, media_title_id'), static fn(array $row): bool => $row['media_title_id'] !== $insideId)),
        ];
    }

    /** A request that lists a change feed, the one request a scoped scan sends that is not about its own folders. */
    private static function listsAFeed(string $url): bool
    {
        return preg_match('~/library/sections/\d+/all\?type=\d+&(updatedAt|addedAt)(%3E|>)~', $url) === 1
            || (str_contains($url, '/Items?') && str_contains($url, 'MinDateLastSaved=') && !str_contains($url, 'ParentId='))
            || str_contains($url, '/history/since')
            || preg_match('~/3/(tv|movie)/changes~', $url) === 1
            || str_contains($url, '/v4/updates');
    }

    /**
     * A request for a Plex library's settings, which a scan over selected paths sends once for a
     * library of shows whose default episode order no read has stored, as
     * docs/LIBRARY_SCAN_CONTRACT.md allows, and which reads no title of the library.
     */
    private static function readsALibrarysOrder(string $url): bool
    {
        return preg_match('~/library/sections/\d+/prefs(\?|$)~', $url) === 1;
    }

    /** Whether the mark stands in the text as a whole token rather than inside a longer one. */
    private static function carries(string $text, string $mark): bool
    {
        $before = ctype_alnum($mark[0]) ? '(?<![0-9A-Za-z])' : '';
        $after = ctype_alnum($mark[strlen($mark) - 1]) ? '(?![0-9A-Za-z])' : '';

        return preg_match('~' . $before . preg_quote($mark, '~') . $after . '~', $text) === 1;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db()->query($sql);
        self::assertNotFalse($result, $sql);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function idOf(string $sql, string $value): int
    {
        $statement = $this->db()->prepare($sql);
        self::assertNotFalse($statement, $sql);
        $statement->bindValue(':v', $value);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        self::assertIsArray($row, $sql . ' finds ' . $value);

        return Cast::toInt($row[0]);
    }

    private function write(string $sql): void
    {
        self::assertNotFalse($this->db()->exec($sql), $sql);
    }

    private function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    /** @param list<string> $directories */
    private function scan(ScanGates $gates, array $directories): void
    {
        $config = $this->service(Config::class);
        $config->runOptions()->beginRun([
            'directories' => $directories,
            'files'       => [],
            'run_all'     => $directories === [],
        ]);
        $result = $this->service(LibraryScanner::class)->scan($gates, ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function openApp(?string $root = null): void
    {
        if ($root !== null) {
            $this->container = null;
            $this->db?->close();
            $this->db = null;
            gc_collect_cycles();
            $this->root = str_replace('\\', '/', $root);
        }
        $world = new StandInMediaWorld($this->root, time());
        $world->addSeries('outside', 'tv', 'Outside Show', 2001, 1001, [[1, 1], [1, 2]]);
        $world->addSeries('owed', 'tv', 'Owed Show', 2002, 1002, [[1, 1]]);
        $world->addSeries('inside', 'anime', '009-1', 2006, 80814, [[1, 1], [1, 2], [2, 1]]);
        $world->addSeries('neighbor', 'anime', 'Other Anime', 2010, 2001, [[1, 1]]);
        $world->addMovie('film', 'Outside Film', 2020, 3001);
        $world->addAlbum('album', 'Outside Artist', 'Outside Album', 2020);
        $world->writeFiles();
        $this->world = $world;
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        $servers = ['jellyfin_main', 'emby_main', 'plex_main'];
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'connections'    => [
                'jellyfin_main' => ['id' => 'jellyfin_main', 'name' => 'Jellyfin', 'type' => 'jellyfin', 'address' => 'jellyfin.test', 'port' => 8096, 'api_key' => 'jf-key'],
                'emby_main'     => ['id' => 'emby_main', 'name' => 'Emby', 'type' => 'emby', 'address' => 'emby.test', 'port' => 8097, 'api_key' => 'em-key'],
                'plex_main'     => ['id' => 'plex_main', 'name' => 'Plex', 'type' => 'plex', 'address' => 'plex.test', 'port' => 32400, 'api_key' => 'px-key'],
                'sonarr_main'   => ['id' => 'sonarr_main', 'name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'sonarr.test', 'port' => 8989, 'api_key' => 'so-key'],
                'radarr_main'   => ['id' => 'radarr_main', 'name' => 'Radarr', 'type' => 'radarr', 'address' => 'radarr.test', 'port' => 7878, 'api_key' => 'ra-key'],
                'lidarr_main'   => ['id' => 'lidarr_main', 'name' => 'Lidarr', 'type' => 'lidarr', 'address' => 'lidarr.test', 'port' => 8686, 'api_key' => 'li-key'],
                'tmdb'          => ['id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'api_key' => 'tmdb-key'],
                'thetvdb'       => ['id' => 'thetvdb', 'name' => 'TheTVDB', 'type' => 'thetvdb', 'api_key' => 'tvdb-key'],
            ],
            'libraries'      => [
                ['id' => 'tv', 'name' => 'TV Shows', 'paths' => [['path' => $this->root . '/TV', 'media_type' => 'series', 'connection_id' => 'sonarr_main', 'media_servers' => $servers]]],
                ['id' => 'anime', 'name' => 'Anime', 'paths' => [['path' => $this->root . '/Anime', 'media_type' => 'series', 'connection_id' => 'sonarr_main', 'media_servers' => $servers]]],
                ['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => $this->root . '/Movies', 'media_type' => 'movie', 'connection_id' => 'radarr_main', 'media_servers' => $servers]]],
                ['id' => 'music', 'name' => 'Music', 'paths' => [['path' => $this->root . '/Music', 'media_type' => 'music', 'connection_id' => 'lidarr_main', 'media_servers' => $servers]]],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");

        $logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $runtime = new RuntimeDatabase($logger, $this->root);
        $schema = new CacheSchema($logger);
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            $logger,
            $runtime,
            $schema,
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();

        $this->http = new StandInServicesHttpClient($this->answer(...));
        $mediaInfo = self::createStub(MediaInfoService::class);
        $mediaInfo->method('populateForMediaFileIds')->willReturn(['processed' => 0, 'skipped' => 0, 'refreshed' => 0, 'failed' => 0, 'gone' => 0]);
        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(...array_values((new Bootstrap())->definitionSources())));
        $builder->addDefinitions([
            MainDatabase::class     => $main,
            Config::class           => new Config([], $this->root . '/config.json'),
            LoggerInterface::class  => $logger,
            RuntimeDatabase::class  => $runtime,
            CacheSchema::class      => $schema,
            HttpClient::class       => $this->http,
            MediaInfoService::class => $mediaInfo,
        ]);
        $this->container = $builder->build();
        $sync = $this->service(LibrariesAndConnectionsImport::class)->replace(ConfigJsonLibraries::of($this->service(Config::class)));
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        // The passes run in this process, where every request reaches the stand-ins. A lane runs
        // in a child process with its own transport, which the outbound switch keeps from sending.
        $lanes = $this->service(AppSettingsRepository::class)->upsertRaw('scan.parallel_enrichment', '0');
        self::assertTrue($lanes->isSuccess(), $lanes->getMessage());
        $this->service(Config::class)->setDatabaseSettings(['scan.parallel_enrichment' => '0']);
    }

    /**
     * The stand-in services.
     *
     * @return HttpResponse
     */
    private function answer(string $method, string $url, string $body): array
    {
        return $this->world()->answer($method, $url, $body);
    }

    private function world(): StandInMediaWorld
    {
        self::assertNotNull($this->world);

        return $this->world;
    }


    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        self::assertNotNull($this->container);
        $service = $this->container->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function http(): StandInServicesHttpClient
    {
        self::assertNotNull($this->http);

        return $this->http;
    }
}
