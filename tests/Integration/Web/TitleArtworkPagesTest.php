<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Http\HttpClient;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Library\Statistics\LibraryStatisticsService;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every page that shows a title's image, rendered on an install whose only artwork source is TMDB,
 * with no Sonarr, no Radarr, and no media server, where every poster of the Metadata Matches lists
 * once broke. Every image address a page gives answers an image, which the fake TMDB image host
 * serves, and every page gives at least one, so a page that loses its images fails too.
 *
 * The Episode Matching, Compare Providers, Moved, Set by You and chosen order lists need state a
 * scan of these files does not make, so their presenters are held to the same in their own tests.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TitleArtworkPagesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** How many series the library holds, a full page of a Metadata Matches list. */
    private const int TITLES = 100;

    /** The pages that show a title's image, by name, with their path and query. */
    private const array PAGES = [
        'Posters view' => ['/ui/media/rows', ['view' => 'posters', 'page' => '1']],
        'Metadata Matches list' => ['/partials/metadata-matches', ['view' => 'matched-themoviedb', 'page_size' => '100']],
        'title page panel' => ['/title/1/detail', []],
        'media panel of an episode' => ['/media/1/detail', []],
        'library peek card' => ['/partials/title/2/peek', []],
        'top search' => ['/ui/media/search', ['q' => 'Show']],
        'library band' => ['/partials/library-panel', []],
        'Title Matching dialog header' => ['/partials/ctx-dialog/metadata-matches', ['title_id' => '1']],
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('title-artwork-pages');
        foreach (['log', 'db', 'media/Shows'] as $directory) {
            mkdir($this->root . '/' . $directory, 0777, true);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        putenv('MERCURE_PUBLISH_ENABLED=0');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->writeConfig();
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv('MERCURE_PUBLISH_ENABLED');
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testEveryImageAddressAPageShowsAnswersAnImageOnAProvidersOnlyInstall(): void
    {
        [, $kernel] = $this->boot();

        $problems = [];
        foreach (self::PAGES as $name => [$path, $query]) {
            $page = $this->serve($kernel, $path, $query);
            if ($page->getStatusCode() !== 200) {
                $problems[] = $name . ' answered ' . $page->getStatusCode();
                continue;
            }
            $addresses = self::imageAddresses($page->getBody());
            if ($addresses === []) {
                $problems[] = $name . ' showed no image address.';
            }
            foreach ($addresses as $address) {
                $status = $this->serve($kernel, (string) parse_url($address, PHP_URL_PATH), self::query($address))->getStatusCode();
                if ($status !== 200) {
                    $problems[] = $name . ' showed ' . $address . ', which answered ' . $status . '.';
                }
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * The statements the Posters view and a Metadata Matches list of a hundred titles run, written
     * to the file `TABULARR_ARTWORK_COUNTS` names for the record of a change. The statements that
     * read the titles' image sources run a fixed number of times, whatever the page's length.
     */
    public function testAPageOfAHundredTitlesReadsItsImageSourcesInAFixedNumberOfStatements(): void
    {
        [$app, $kernel] = $this->boot();
        $database = $app->getContainer()->get(MainDatabase::class);
        self::assertInstanceOf(MainDatabase::class, $database);

        $measured = [];
        foreach (['Posters view' => self::PAGES['Posters view'], 'Metadata Matches list' => self::PAGES['Metadata Matches list']] as $name => [$path, $query]) {
            // The page's images are asked for once, so the cache holds them, as it does on an
            // install in use, and the page is counted while the cache answers its versions.
            foreach (self::imageAddresses($this->serve($kernel, $path, $query)->getBody()) as $address) {
                $this->serve($kernel, (string) parse_url($address, PHP_URL_PATH), self::query($address));
            }
            $this->serve($kernel, $path, $query);
            [$page, $runs] = $database->getDb()->countingStatements(fn(): Response => $this->serve($kernel, $path, $query));
            self::assertSame(200, $page->getStatusCode());
            $sources = array_filter($runs, static fn(string $sql): bool => preg_match('/\bFROM (mediamanager_titles|mediaserver_titles|metadataprovider_titles)\b/', $sql) === 1, ARRAY_FILTER_USE_KEY);
            $measured[$name] = ['statements' => array_sum($runs), 'source reads' => array_sum($sources), 'addresses' => count(self::imageAddresses($page->getBody())), 'source statements' => $sources];
        }
        $file = getenv('TABULARR_ARTWORK_COUNTS');
        if (is_string($file) && $file !== '') {
            file_put_contents($file, (string) json_encode($measured, JSON_PRETTY_PRINT));
        }
        foreach ($measured as $name => $counts) {
            self::assertLessThanOrEqual(10, $counts['source reads'], $name . ' read the image sources once for each title: ' . json_encode($counts['source statements']));
        }
    }

    /** @return array{0: Bootstrap, 1: WebKernel} */
    private function boot(): array
    {
        $app = new Bootstrap();
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static fn(string $url): array => str_contains($url, 'image.tmdb.org')
            ? ['ok' => true, 'status' => 200, 'body' => (string) base64_decode(ArtworkTest::PNG), 'error' => null, 'errno' => 0, 'content_type' => 'image/png']
            : ['ok' => false, 'status' => 404, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => 'text/plain']);
        $app->getContainer()->set(HttpClient::class, $http);
        $kernel = new WebKernel($app);
        $kernel->warmRuntimeBootstrap();
        $this->seed();
        $statistics = $app->getContainer()->get(LibraryStatisticsService::class);
        self::assertInstanceOf(LibraryStatisticsService::class, $statistics);
        foreach ($statistics->statisticsLibraryIds() as $libraryId) {
            $statistics->computeAndSave($libraryId);
        }
        $statistics->computeAndSave(null);

        return [$app, $kernel];
    }

    /** @param array<string, string> $query */
    private function serve(WebKernel $kernel, string $path, array $query): Response
    {
        $headers = str_starts_with($path, '/ui/')
            ? ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']
            : (str_starts_with($path, '/partials/') ? ['HX-Request' => 'true'] : []);

        return $kernel->handle(new Request('GET', $path, $query, $headers));
    }

    /**
     * The distinct image addresses of titles in a page's HTML or JSON.
     *
     * @return list<string>
     */
    private static function imageAddresses(string $body): array
    {
        $text = html_entity_decode(str_replace(['\/', '\u0026'], ['/', '&'], $body), ENT_QUOTES | ENT_HTML5);
        preg_match_all('#/media/\d+/artwork\?[^"\'\s<>()\\\\;]+#', $text, $matches);

        return array_values(array_unique($matches[0]));
    }

    /** @return array<string, string> */
    private static function query(string $address): array
    {
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        $strings = [];
        foreach ($query as $key => $value) {
            $strings[(string) $key] = is_string($value) ? $value : '';
        }

        return $strings;
    }

    /**
     * A hundred series, each one file, matched on TMDB, which holds each one's poster and backdrop.
     * Show 1's file is its first episode in its Season 1 folder, whose season poster and episode
     * still TMDB holds too.
     */
    private function seed(): void
    {
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        $libraryId = (int) $db->querySingle('SELECT id FROM libraries ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $libraryId, 'The start made no library row.');
        $connectionId = (int) $db->querySingle("SELECT id FROM connections WHERE type = 'themoviedb' LIMIT 1");
        self::assertGreaterThan(0, $connectionId, 'The start made no row for the TMDB connection.');
        $at = '2026-12-01 00:00:00';
        $db->exec('BEGIN');
        for ($id = 1; $id <= self::TITLES; $id++) {
            $folder = $this->root . '/media/Shows/Show ' . $id;
            $file = $folder . ($id === 1 ? '/Season 1/Show 1 - S01E01.mkv' : '/Show ' . $id . '.mkv');
            $this->insert($db, 'INSERT INTO media_titles (id, title, title_path, kind, release_year, created_at, updated_at) VALUES (:id, :title, :path, :kind, 2001, :at, :at)', [':id' => $id, ':title' => 'Show ' . $id, ':path' => $folder, ':kind' => 'series', ':at' => $at]);
            $this->insert($db, 'INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (:id, :id, :at, :at)', [':id' => $id, ':at' => $at]);
            $this->insert($db, 'INSERT INTO media_files (id, library_id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :library, :item, :path, :name, :ext, 1024, 1, :at)', [
                ':id' => $id, ':library' => $libraryId, ':item' => $id, ':path' => $file, ':name' => basename($file), ':ext' => 'mkv', ':at' => $at,
            ]);
            $this->insert($db, "INSERT INTO metadataprovider_titles (connection_id, media_title_id, service, provider_id, match_kind, title, year, poster_path, backdrop_path, artwork_flags, fetched_at, episodes_fetched_at, created_at, updated_at)
                VALUES (:connection, :id, 'themoviedb', :provider, 'search', :title, 2001, :poster, :backdrop, 5, :at, :at, :at, :at)", [
                ':connection' => $connectionId, ':id' => $id, ':provider' => (string) (1000 + $id), ':title' => 'Show ' . $id, ':poster' => '/p' . $id . '.jpg', ':backdrop' => '/b' . $id . '.jpg', ':at' => $at,
            ]);
        }
        $this->insert($db, 'INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, :at, :at)', [':at' => $at]);
        $this->insert($db, 'INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 1, :at, :at)', [':at' => $at]);
        $this->insert($db, 'INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1, 1, 1, 1, :at)', [':at' => $at]);
        $this->insert($db, "INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, poster_path, joined, fetched_at, created_at, updated_at) VALUES (1, :connection, 'themoviedb', 1, '/season1.jpg', 1, :at, :at, :at)", [':connection' => $connectionId, ':at' => $at]);
        $this->insert($db, "INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, still_path, fetched_at, created_at, updated_at) VALUES (1, :connection, 'themoviedb', 1, 1, 'e1', '/still1.jpg', :at, :at, :at)", [':connection' => $connectionId, ':at' => $at]);
        $this->insert($db, "INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at) VALUES (1, 'themoviedb', 'sure', 'e1', 1, :at, :at)", [':at' => $at]);
        $db->exec('COMMIT');
        $db->close();
    }

    /** @param array<string, int|string> $values */
    private function insert(SqliteConnection $db, string $sql, array $values): void
    {
        $statement = $db->prepare($sql);
        self::assertNotFalse($statement, $db->lastErrorMsg());
        foreach ($values as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        self::assertNotFalse($statement->execute(), $db->lastErrorMsg());
    }

    private function writeConfig(): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }
        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $config['global_config'] = $global;
        $config['libraries'] = [['id' => 'shows', 'name' => 'Shows', 'paths' => [['path' => $this->root . '/media/Shows', 'media_type' => 'series']]]];
        // TMDB is the only source of artwork. Its images come from the fake image host, and its
        // address answers nothing, because no request of these asks it anything else.
        $config['connections'] = ['tmdb' => ['name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => true, 'address' => 'http://127.0.0.1:1', 'api_key' => 'a key of a test']];
        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
        // A new database imports its libraries and connections from the copy, not from config.json.
        ConfigJsonLibraries::moveIntoTheCopy($this->root . '/config.json');
    }
}
