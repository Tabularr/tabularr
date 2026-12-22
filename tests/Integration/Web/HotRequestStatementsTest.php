<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Http\Request;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds each request a person waits on to the statements it runs now, so a change that makes a
 * page read more, or count again what a kept count answers, fails here before it ships rather than
 * in the live server's slow request lines. A statement count does not move with the machine's load,
 * which is why the gate can hold it where it cannot hold a time.
 *
 * Two kernels on one data root stand for the two FrankenPHP workers of production. The first
 * serves each request cold and then steady, and the second serves it once, as the idle worker that
 * a person's next click reaches. Three rules hold:
 *
 * - each request runs at most the statements of {@see BUDGETS}, counted with every repeat, so a
 *   statement that runs once for each row shows too;
 * - a steady request and the second worker's request count nothing again through
 *   {@see SharedCounts}, which keeps the top bar's and Metadata Matches' counts for every worker;
 * - the Media page and a steady block of the Folder view never count the view's files live, which
 *   the kept count in `cache_folder_counts` answers, and the page shows its first rows before any
 *   count.
 *
 * A budget is the number the request runs today. A change that needs a statement more raises its
 * budget in the same diff, where a reviewer sees it, and one that reads less lowers it. The
 * speedups each rule holds, and the runs that showed it failing when the speedup was undone, are
 * listed in docs/CODING_STANDARDS.md "Speed checks".
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HotRequestStatementsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The requests a person waits on, by name, with their path and query.
     *
     * @var array<string, array{0: string, 1: array<string, string>}>
     */
    private const array REQUESTS = [
        'media page' => ['/media', []],
        'media page in folder view' => ['/media', ['view' => 'folder']],
        'folder view block' => ['/ui/media/rows', ['view' => 'folder', 'page' => '1']],
        'flat view block' => ['/ui/media/rows', ['view' => 'flat', 'page' => '1']],
        'top bar alerts' => ['/partials/topbar-alerts', []],
        'top bar health' => ['/partials/topbar-health', []],
        'metadata matches' => ['/metadata-matches', []],
        'metadata matches menu' => ['/partials/metadata-matches/menu', []],
        'title page' => ['/media/title/1', []],
        'media panel' => ['/media/1/detail', []],
        'search' => ['/ui/media/search', ['q' => 'Show']],
    ];

    /**
     * The statement runs each request makes today: steady on the worker that served it before,
     * and first on the other worker. A budget rises only for a statement the request needs, as the
     * Media page in Folder view's second worker did by one, because each worker writes once that a
     * page read its kept Folder view, so a task run builds that view as it starts. That write rose
     * by one more, a no-row UPDATE that takes runtime.db's write lock alone, because the write
     * waits a quarter second for that lock and is left out while another process holds it, and a
     * BEGIN IMMEDIATE would wait for the main database's lock too. The fixture's TMDB
     * connection makes the pages that show Title Matching read its matches and its connection, about
     * ten statements each, which the stored counts answer on every worker. The Metadata Matches
     * pages rose by one for the count of Episode: Set by You, because their list shows that view only
     * while it holds a series, and the second worker by two more, because it checks the plan of
     * that count and of the count of Set in Plex the first time it runs each, which the top bar,
     * reading only what waits, no longer does before them.
     * Every page that shows the Matches count reads one kept list more, of the series files a scan
     * placed on no episode, which Episode: No Episode Number counts, and the kept list answers it on
     * every worker, so nothing is counted again. A kept read after the first of a GET runs only its
     * find, because the request reads the change marks once and gives them to every kept read until
     * it writes, see {@see \App\Core\Database\Changes\ConnectionChangeProbe::holdingMarks()},
     * which took three statements from each kept read after the first.
     * The media panel of a series rose by five when steady and by six on the second worker, which
     * checks the plan of a statement the first time it runs it, because its menu opens the series'
     * card on Episode Matching whether or not a media server holds the series, so it reads where
     * the card stands: the stored groups with what a read adds to the owed ones, the series' group,
     * and its IDs, which {@see \App\Web\Services\EpisodeMatchingPlaces::of()} reads.
     * It rose by four more when steady and by five on the second worker, because its images come
     * from {@see \App\Web\Services\TitleArtworkUrls}, which reads the title's media managers, its
     * media servers, its metadata providers, and the source order a person chose for it, a statement
     * each, where the panel once chose its images from the columns its own row carried. It rose by
     * one more when steady and by two on the second worker, which checks the plan, for an album's
     * own cover art, which the authority reads for a title no metadata provider answered, as the
     * fixture's series is.
     *
     * The top bar's health reads the runs a stopped rename task left, which the library may still list
     * by their old file names, with one statement on the owed work ledger's index of reason and subject,
     * so Settings, Status names such a run while it waits.
     *
     * The Folder view reads the files of each folder its block lists with one statement, prepared
     * once and run again for each folder, so its first block, which lists a hundred folders of one
     * file each, runs that statement a hundred times, and both of its budgets hold those runs.
     * A page of folders that shows the Year or the Release Date reads the order of the providers once
     * before that statement, so the statement holds only that order. It is one statement more for the
     * page, in place of a read of the settings in each of its folders' runs.
     *
     * @var array<string, array{steady: int, secondWorker: int}>
     */
    private const array BUDGETS = [
        'media page' => ['steady' => 66, 'secondWorker' => 100],
        'media page in folder view' => ['steady' => 185, 'secondWorker' => 195],
        'folder view block' => ['steady' => 121, 'secondWorker' => 121],
        'flat view block' => ['steady' => 18, 'secondWorker' => 19],
        'top bar alerts' => ['steady' => 22, 'secondWorker' => 22],
        'top bar health' => ['steady' => 34, 'secondWorker' => 34],
        'metadata matches' => ['steady' => 52, 'secondWorker' => 54],
        'metadata matches menu' => ['steady' => 23, 'secondWorker' => 23],
        'title page' => ['steady' => 86, 'secondWorker' => 91],
        'media panel' => ['steady' => 31, 'secondWorker' => 41],
        'search' => ['steady' => 14, 'secondWorker' => 17],
    ];

    /** A statement that counts a Folder view's files and folders, which only the live count runs. */
    private const string LIVE_FOLDER_COUNT = '/\bAS total_files\b.*\bFROM media_files\b/s';

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('hot-requests');
        foreach (['log', 'db', 'media/Shows/Show One', 'media/Shows/Show Two'] as $directory) {
            mkdir($this->root . '/' . $directory, 0777, true);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        // A served request launches the background runner, which would inherit the pipe this
        // separate process reports through and hold the run open.
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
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
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testEachRequestAPersonWaitsOnRunsNoMoreStatementsThanItDoesNowAndCountsNothingAKeptCountAnswers(): void
    {
        $first = new Bootstrap();
        $firstKernel = new WebKernel($first);
        $firstKernel->warmRuntimeBootstrap();
        $this->seed();
        $second = new Bootstrap();
        $secondKernel = new WebKernel($second);

        $measured = [];
        $problems = [];
        foreach (self::REQUESTS as $name => [$path, $query]) {
            $cold = $this->serve($first, $firstKernel, $path, $query);
            $this->serve($first, $firstKernel, $path, $query);
            $steady = $this->serve($first, $firstKernel, $path, $query);
            $other = $this->serve($second, $secondKernel, $path, $query);
            $measured[$name] = ['steady' => array_sum($steady['runs']), 'secondWorker' => array_sum($other['runs'])];

            foreach (['steady' => $steady, 'secondWorker' => $other] as $when => $served) {
                $budget = self::BUDGETS[$name][$when];
                $runs = array_sum($served['runs']);
                if ($runs > $budget) {
                    $problems[] = sprintf('The %s ran %d statements %s, over its budget of %d:%s', $name, $runs, $when === 'steady' ? 'when steady' : 'on the second worker', $budget, self::listed($served['runs']));
                }
                if ($served['recounts'] > 0) {
                    $problems[] = sprintf('The %s counted %d shared count(s) again %s, which the stored count answers.', $name, $served['recounts'], $when === 'steady' ? 'when steady' : 'on the second worker');
                }
            }
            $liveCounts = $path === '/media' ? [$cold, $steady, $other] : ($name === 'folder view block' ? [$steady, $other] : []);
            foreach ($liveCounts as $served) {
                foreach (array_keys($served['runs']) as $sql) {
                    if (preg_match(self::LIVE_FOLDER_COUNT, $sql) === 1) {
                        $problems[] = sprintf('The %s counted the Folder view live, which the kept count answers: %s', $name, self::short($sql));
                    }
                }
            }
        }

        self::assertSame([], $problems, implode("\n", $problems) . "\nMeasured now: " . (string) json_encode($measured));
    }

    /**
     * Serves one request and returns the statements it ran on the main connection, with each one's
     * runs, and the shared counts it counted again.
     *
     * @param array<string, string> $query
     * @return array{runs: array<string, int>, recounts: int}
     */
    private function serve(Bootstrap $app, WebKernel $kernel, string $path, array $query): array
    {
        $headers = str_starts_with($path, '/ui/')
            ? ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']
            : (str_starts_with($path, '/partials/') ? ['HX-Request' => 'true'] : []);
        $database = $app->getContainer()->get(MainDatabase::class);
        self::assertInstanceOf(MainDatabase::class, $database);
        [$response, $runs] = $database->getDb()->countingStatements(
            static fn() => $kernel->handle(new Request('GET', $path, $query, $headers)),
        );
        self::assertSame(200, $response->getStatusCode(), $path . ' answered ' . $response->getStatusCode());
        $shared = $app->getContainer()->get(SharedCounts::class);
        self::assertInstanceOf(SharedCounts::class, $shared);

        return ['runs' => $runs, 'recounts' => $shared->recounts()];
    }

    /**
     * Two series, of three files and two, and a third whose files each sit in a season folder of
     * their own, in the one library the configuration names, whose path holds series, so the Series
     * Files at Title Depth check reads the library's titles. Show One is matched on TMDB, so the Title
     * Matching figures read the provider's matches. The third series has as many folders as a block
     * holds rows, so the Folder view's first page lists only some of its folders, and the page cannot
     * learn the view's totals from the folders it lists, as it can when a page holds them all. The
     * page then reaches the count a person's first load after an update met.
     */
    private function seed(): void
    {
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        $libraryId = (int) $db->querySingle('SELECT id FROM libraries ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $libraryId, 'The start made no library row.');
        $connectionId = (int) $db->querySingle("SELECT id FROM connections WHERE type = 'themoviedb' LIMIT 1");
        self::assertGreaterThan(0, $connectionId, 'The start made no row for the TMDB connection.');
        $shows = $this->root . '/media/Shows/';
        $seasons = array_map(static fn(int $season): string => sprintf('Season %03d/e1.mkv', $season), range(1, MediaTableMetadata::GRID_BLOCK_ROWS));
        // The files of each title, by title, beside its id.
        $titles = ['Show One' => [1, ['e1.mkv', 'e2.mkv', 'e3.mkv']], 'Show Two' => [2, ['e1.mkv', 'e2.mkv']], 'Many Seasons' => [3, $seasons]];
        $db->exec('BEGIN');
        $fileId = 0;
        foreach ($titles as $title => [$titleId, $files]) {
            $folder = $shows . $title;
            $this->insert($db, 'INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (:id, :title, :path, :kind, :at, :at)', [':id' => $titleId, ':title' => $title, ':path' => $folder, ':kind' => 'series', ':at' => '2026-08-31 00:00:00']);
            $this->insert($db, 'INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (:id, :id, :at, :at)', [':id' => $titleId, ':at' => '2026-08-31 00:00:00']);
            foreach ($files as $file) {
                $fileId++;
                $this->insert($db, 'INSERT INTO media_files (id, library_id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :library, :item, :path, :name, :ext, 1024, 1, :at)', [
                    ':id' => $fileId, ':library' => $libraryId, ':item' => $titleId, ':path' => $folder . '/' . $file,
                    ':name' => basename($file), ':ext' => 'mkv', ':at' => '2026-08-31 00:00:00',
                ]);
            }
        }
        // Show One is matched on TMDB by a search, and Show Two is not matched yet.
        $this->insert($db, "INSERT INTO metadataprovider_titles (connection_id, media_title_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (:connection, 1, 'tmdb', '7', 'search', :at, :at, :at)", [
            ':connection' => $connectionId, ':at' => '2026-08-31 00:00:00',
        ]);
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

    /** @param array<string, int> $runs */
    private static function listed(array $runs): string
    {
        $lines = '';
        foreach ($runs as $sql => $count) {
            $lines .= "\n  " . $count . ' x ' . self::short($sql);
        }

        return $lines;
    }

    private static function short(string $sql): string
    {
        return substr((string) preg_replace('/\s+/', ' ', $sql), 0, 200);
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
        // A metadata provider, so the Title Matching figures count its matches, which every worker
        // reads from one stored count. Its address answers nothing, and no request of these sends to it.
        $config['connections'] = ['tmdb' => ['name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => true, 'address' => 'http://127.0.0.1:1', 'api_key' => 'a key of a test']];

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
        // A new database imports its libraries and connections from the copy, not from config.json.
        ConfigJsonLibraries::moveIntoTheCopy($this->root . '/config.json');
    }
}
