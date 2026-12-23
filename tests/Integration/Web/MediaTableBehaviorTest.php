<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\MainDatabasePermit;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CsvWriter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TitleNormalizer;
use App\Kernel\Definitions\BackupDefinitions;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Kernel\Definitions\CoreDefinitions;
use App\Kernel\Definitions\LibraryDefinitions;
use App\Kernel\Definitions\MediaInfoDefinitions;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\Kernel\Definitions\MediaProcessingDefinitions;
use App\Kernel\Definitions\MediaServerDefinitions;
use App\Kernel\Definitions\MetadataProviderDefinitions;
use App\Kernel\Definitions\RealtimeDefinitions;
use App\Kernel\Definitions\TasksDefinitions;
use App\Kernel\Definitions\UpdatesDefinitions;
use App\Kernel\Definitions\WebDefinitions;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Artwork\TitleArtworkFactsReader;
use App\Library\Artwork\TitleSourceOrder;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\LibrariesAndConnectionsImport;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Web\Controllers\MediaTableController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\MediaQueryState;
use App\Web\Query\TitleSortValues;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\TitleCardRepository;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaViewCsvRows;
use App\Web\Services\SelectionTrashResolver;
use App\Web\Services\TitleArtworkUrls;
use App\Web\Services\TitleCards;
use App\Web\Services\WebRuntimeBootstrapper;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins browser responses against a migrated library and the real HTML templates. */
final class MediaTableBehaviorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private string $library;
    private string $otherLibrary;
    private Container $container;
    private SqliteConnection $db;
    private int $libraryId;
    private int $otherLibraryId;
    /** @var array<string, int> */
    private array $ids = [];
    private string|false $previousDataDir;
    private string $previousTimezone;
    /** @var array<string, string|false> */
    private array $previousIni;
    private mixed $previousSession;
    private bool $hadSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        // Nothing publishes, because the hub would be this computer's port 7676, which an installed Tabularr may hold.
        putenv('MERCURE_PUBLISH_ENABLED=0');
        $this->previousTimezone = date_default_timezone_get();
        $this->previousIni = [];
        foreach (['error_reporting', 'log_errors', 'display_errors', 'display_startup_errors', 'html_errors'] as $key) {
            $this->previousIni[$key] = ini_get($key);
        }
        $this->hadSession = isset($_SESSION);
        $this->previousSession = $_SESSION ?? null;
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('media-table-behavior'));
        $this->library = $this->root . '/Library One';
        $this->otherLibrary = $this->root . '/Library Two';
        foreach (['log', 'db', 'trash', 'temp', 'Library One', 'Library Two'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        $config = $this->value((new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template'));
        $global = $this->namedValues($config['global_config']);
        foreach (['log_dir' => 'log', 'db_dir' => 'db', 'trash_dir' => 'trash', 'temp_dir' => 'temp', 'transcode_dir' => 'temp'] as $key => $directory) {
            $global[$key] = $this->root . '/' . $directory;
        }
        $config['global_config'] = $global;
        $config['connections'] = [];
        $config['libraries'] = [
            ['id' => 'one', 'name' => 'One', 'paths' => [['path' => $this->library, 'media_type' => 'movie']]],
            ['id' => 'two', 'name' => 'Two', 'paths' => [['path' => $this->otherLibrary, 'media_type' => 'series']]],
        ];
        file_put_contents($this->root . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root . '/data');
        AppDataRoot::resetForTests();
        $appConfig = new Config(
            ['silent' => true, 'write-log-file' => false, 'formatting' => false],
            $this->root . '/config.json',
        );
        $this->container = new Container(array_merge(
            BackupDefinitions::definitions(),
            ConnectionsDefinitions::definitions(),
            CoreDefinitions::definitions(),
            MediaInfoDefinitions::definitions(),
            LibraryDefinitions::definitions(),
            MediaServerDefinitions::definitions(),
            MetadataProviderDefinitions::definitions(),
            MediaProcessingDefinitions::definitions(),
            RealtimeDefinitions::definitions(),
            TasksDefinitions::definitions(),
            UpdatesDefinitions::definitions(),
            WebDefinitions::definitions(),
            MediaManagerDefinitions::definitions(),
        ));
        $this->container->set(Config::class, $appConfig);
        // No Bootstrap runs its start check on this container.
        $this->service(MainDatabasePermit::class)->allowNew();
        $this->db = $this->service(MainDatabase::class)->getDb();
        $this->service(SchemaMigrator::class)->migrate();
        $this->value($this->service(LibrariesAndConnectionsImport::class)->replace(ConfigJsonLibraries::of($this->service(Config::class))));
        $this->libraryId = (int) $this->db->querySingle("SELECT id FROM libraries WHERE config_key = 'one'");
        $this->otherLibraryId = (int) $this->db->querySingle("SELECT id FROM libraries WHERE config_key = 'two'");
        $this->seedFile('Alpha one.mkv', $this->library, $this->libraryId, 100);
        $this->seedFile('Nested/Beta café.mkv', $this->library, $this->libraryId, 200);
        $this->seedFile('Zulu.mkv', $this->library, $this->libraryId, 300);
        $this->seedFile('Other.mkv', $this->otherLibrary, $this->otherLibraryId, 400);
        $this->seedFile('Removed.mkv', $this->library, $this->libraryId, 500, true);
        $this->service(WebRuntimeBootstrapper::class)->beginRequest($appConfig, 'fixture-nonce');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db)) {
                $this->db->close();
            }
            unset($this->container);
            gc_collect_cycles();
        } finally {
            putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
            putenv('MERCURE_PUBLISH_ENABLED');
            AppDataRoot::resetForTests();
            date_default_timezone_set($this->previousTimezone);
            foreach ($this->previousIni as $key => $value) {
                if ($value !== false) {
                    ini_set($key, $value);
                }
            }
            if ($this->hadSession) {
                $_SESSION = $this->previousSession;
            } else {
                unset($_SESSION);
            }
            parent::tearDown();
        }
    }

    /** Returns a successful result and logs its outcome.
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private function value(Result $result): mixed
    {
        $result->log(new ResultHandler(new SpyLogger()), __METHOD__);
        if ($result->isFailure()) {
            self::fail($result->getMessage());
        }
        return $result->getValue();
    }

    /** Resolves a service from the test's isolated container.
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container->get($class);
        if (!$service instanceof $class) {
            self::fail('The container returns the requested service type.');
        }
        return $service;
    }

    /**
     * Writes bound rows to the disposable library.
     * @param list<string|int|null> $values
     */
    private function insert(string $sql, array $values): void
    {
        $statement = $this->db->prepare($sql);
        if ($statement === false) {
            Result::databaseFailure($this->db->lastErrorMsg())->log(new ResultHandler(new SpyLogger()), __METHOD__);
            self::fail($this->db->lastErrorMsg());
        }
        foreach ($values as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? SQLITE3_INTEGER : ($value === null ? SQLITE3_NULL : SQLITE3_TEXT));
        }
        $statement->execute();
        $statement->close();
    }

    /** Seeds a live file or a deleted file with a distinct size. */
    private function seedFile(string $relative, string $library, int $libraryId, int $size, bool $deleted = false): void
    {
        $path = $library . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'fixture');
        $this->insert('INSERT INTO media_files (filename, file_path, library_id, file_size, file_extension, file_mtime, created_at, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            basename($path), $path, $libraryId, $size, 'mkv', 0, '2026-01-01 00:00:00', $deleted ? '2026-01-02 00:00:00' : null,
        ]);
        $this->ids[basename($path)] = $this->db->lastInsertRowID();
    }

    /** The column endpoint preserves the current library vocabulary and connection availability. */
    public function testColumnCatalogReturnsTheCompleteVocabulary(): void
    {
        $response = $this->service(MediaTableController::class)->columnCatalog(new Request('GET', '/ui/media/column-catalog'));
        $provider = $this->service(\App\Web\Services\FilterVocabularyProvider::class);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'data' => ['metadata' => $provider->columns(), 'groups' => $provider->columnGroups()]], $this->json($response));
    }

    /** Filter and style builders receive one complete condition catalog. */
    public function testConditionCatalogReturnsTheCompleteVocabulary(): void
    {
        $response = $this->service(MediaTableController::class)->conditionCatalog(new Request('GET', '/ui/media/condition-catalog'));
        $provider = $this->service(\App\Web\Services\FilterVocabularyProvider::class);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'data' => $provider->catalog()], $this->json($response));
    }

    /** Builds a flat request with an explicit library and stable sort.
     * @param array<string, mixed> $query
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $body
     */
    private function request(array $query = [], array $headers = [], array $body = []): Request
    {
        return new Request('GET', '/media', $query + [
            'view' => 'flat', 'sort' => 'file.file_size', 'dir' => 'asc',
            'library_ids' => (string) $this->libraryId, 'filter_preset_id' => '__none__', 'column_preset_id' => '__none__',
        ], $headers, $body);
    }

    /**
     * The answer of `GET /ui/media/rows/{id}`: the file id, and its grid row or null.
     *
     * @return array{id: int, row: array{id: int|string, cells: list<string>}|null}
     */
    private function gridRowAnswer(Response $response): array
    {
        /** @var array{data: array{id: int, row: array{id: int|string, cells: list<string>}|null}} $body */
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $body['data'];
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return $this->namedValues(json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function namedValues(mixed $value): array
    {
        if (!is_array($value)) {
            self::fail('The payload requires named fields.');
        }
        $fields = [];
        foreach ($value as $key => $field) {
            if (!is_string($key)) {
                self::fail('Each payload field requires a string key.');
            }
            $fields[$key] = $field;
        }
        return $fields;
    }

    /** @return array<array-key, mixed> */
    private function arrayValue(mixed $value): array
    {
        if (!is_array($value)) {
            self::fail('The payload requires an array.');
        }
        return $value;
    }

    /** @return list<string> */
    private function filenames(mixed $rows): array
    {
        $filenames = [];
        foreach ($this->arrayValue($rows) as $row) {
            $name = $this->namedValues($row)['filename'];
            if (!is_string($name)) {
                self::fail('Each row requires a filename.');
            }
            $filenames[] = $name;
        }
        return $filenames;
    }

    /** Dispatches a named JSON action without entering the application kernel. */
    private function action(string $action, Request $request): Response
    {
        $controller = $this->service(MediaTableController::class);
        return match ($action) {
            'index' => $controller->index($request),
            'api' => $controller->api($request),
            'allIds' => $controller->allIds($request),
            'idsInRange' => $controller->idsInRange($request),
            'selectionPaths' => $controller->selectionPaths($request),
            'selectionSummary' => $controller->selectionSummary($request),
            'selectionRows' => $controller->selectionRows($request),
            default => self::fail('The test requires a registered action.'),
        };
    }

    /** Persists the library scope that selection endpoints read. */
    private function rememberLibrary(): void
    {
        $descriptor = MediaControlRegistry::descriptor('library');
        if ($descriptor === null) {
            self::fail('The library control requires a descriptor.');
        }
        $this->value($this->service(AppSettingsRepository::class)->upsertRaw((string) $descriptor['settingKey'], (string) $this->libraryId));
        $this->value($this->service(ConfigSettingsHydrator::class)->hydrate($this->service(Config::class)));
    }

    /**
     * The service preserves row order and page metadata at every paging boundary. Two rows a
     * page stand in for the grid's block size, which the fixture's three files would not reach.
     *
     * @param list<string> $names
     */
    #[DataProvider('pages')]
    public function testServicePaging(int $page, array $names): void
    {
        $state = MediaQueryState::fromRequest($this->request(['page' => $page]));
        $state->perPage = 2;
        $payload = $this->namedValues($this->value($this->service(MediaTableService::class)->fetchRows($state)));
        self::assertSame([
            $names, ['page' => $page, 'per_page' => 2, 'total_rows' => 3, 'total_files' => 3, 'counted' => true,
                'returned_rows' => count($names), 'returned_files' => count($names), 'total_matches' => null, 'filter_narrows' => false, 'lists_removed_files' => false, 'total_pages' => 2, 'mode' => 'virtual',
                'shows_titles' => false, 'untitled_files' => 0, 'albums_only' => false, 'all_library_matches' => null],
        ], [$this->filenames($payload['rows']), $payload['meta']]);
    }

    /** @return array<string, array{int, list<string>}> */
    public static function pages(): array
    {
        return [
            'first' => [1, ['Alpha one.mkv', 'Beta café.mkv']],
            'last' => [2, ['Zulu.mkv']],
            'past end' => [3, []],
        ];
    }

    /** Filtering and descending sort share their scope with select all and clipboard paths. */
    public function testFilteredSortAndSelectionShareTheLibraryScope(): void
    {
        $request = $this->request(['dir' => 'desc', 'temp_filters' => '[{"source":"file","field":"file_size","operator":"gte","values":["200"]}]']);
        $browser = $this->service(MediaTableService::class);
        $rows = $this->namedValues($this->value($browser->fetchRows(MediaQueryState::fromRequest($request))));
        $ids = $this->namedValues($this->value($browser->fetchAllIds($request)));
        $ids['ids'] = $this->arrayValue($ids['ids']);
        sort($ids['ids']);
        $paths = $this->value($browser->fetchMatchingPaths($request, 1));
        self::assertSame([
            ['Zulu.mkv', 'Beta café.mkv'], ['ids' => [$this->ids['Beta café.mkv'], $this->ids['Zulu.mkv']], 'total' => 2],
            ['paths' => [], 'over_limit' => true],
        ], [$this->filenames($rows['rows']), $ids, $paths]);
    }

    /** Both path separators select the same Unicode file within its library. */
    #[DataProvider('separators')]
    public function testPathScopesWithBothSeparators(string $separator): void
    {
        $browser = $this->service(MediaTableService::class);
        $request = $this->request(['path' => str_replace('/', $separator, $this->library . '/Nested/Beta café.mkv')]);
        $payload = $this->namedValues($this->value($browser->fetchRows(MediaQueryState::fromRequest($request))));
        self::assertSame([
            ['Beta café.mkv'], $this->library . '/Nested/Beta café.mkv', 1,
        ], [$this->filenames($payload['rows']), $this->namedValues($payload['state'])['path'], $this->namedValues($payload['meta'])['total_rows']]);
    }

    /** @return array<string, array{string}> */
    public static function separators(): array
    {
        // On Linux and macOS a backslash is part of a name, so it separates none there.
        return ['slash' => ['/'], ...(DIRECTORY_SEPARATOR === '\\' ? ['backslash' => ['\\']] : [])];
    }

    /** The summary counts overlapping files and folders once within the remembered library. */
    public function testSelectionSummaryAndIdsDeduplicateOverlappingSelection(): void
    {
        $this->rememberLibrary();
        $request = $this->request([], [], ['files' => [$this->ids['Alpha one.mkv'], $this->ids['Other.mkv'], 0], 'folders' => [$this->library, $this->library . '/Nested']]);
        $response = $this->service(MediaTableController::class)->selectionSummary($request);
        $ids = $this->value($this->service(MediaTableService::class)->fetchSelectionIds($request, [$this->ids['Alpha one.mkv']], [$this->library, $this->library . '/Nested']));
        sort($ids);
        $summary = ['ok' => true, 'files' => 3, 'folders' => 2, 'size_bytes' => 600, 'size' => '600 B'];
        self::assertSame([200, $summary, array_values(array_intersect_key($this->ids, array_flip(['Alpha one.mkv', 'Beta café.mkv', 'Zulu.mkv'])))], [
            $response->getStatusCode(), $this->json($response), $ids,
        ]);
    }

    /** Clipboard lookup excludes deleted and unknown ids while retaining stored Unicode paths. */
    public function testExplicitSelectionPaths(): void
    {
        $response = $this->service(MediaTableController::class)->selectionPaths($this->request([], [], [
            'files' => [$this->ids['Beta café.mkv'], $this->ids['Removed.mkv'], 99999, -1],
        ]));
        self::assertSame([200, ['ok' => true, 'files' => [['id' => $this->ids['Beta café.mkv'], 'path' => $this->library . '/Nested/Beta café.mkv']], 'over_limit' => false]], [
            $response->getStatusCode(), $this->json($response),
        ]);
    }

    /** @return array<string, array{?string, list<string>}> */
    public static function libraryScopes(): array
    {
        return [
            'another library' => ['two', ['Other.mkv']],
            'every library' => ['', ['Alpha one.mkv', 'Beta café.mkv', 'Zulu.mkv', 'Other.mkv']],
            'no library' => [null, ['Alpha one.mkv', 'Beta café.mkv', 'Zulu.mkv']],
        ];
    }

    /**
     * Select all, a Shift range, Copy Full Paths and the selection summary act on the library
     * the request names, an empty one meaning every library, and only a request naming none
     * falls back to the remembered library.
     * @param list<string> $expected
     */
    #[DataProvider('libraryScopes')]
    public function testSelectionRoutesKeepTheLibraryTheRequestNames(?string $scope, array $expected): void
    {
        $this->rememberLibrary();
        $query = ['view' => 'flat', 'sort' => 'file.file_size', 'dir' => 'asc', 'filter_preset_id' => '__none__', 'column_preset_id' => '__none__'];
        if ($scope !== null) {
            $query['library_ids'] = $scope === 'two' ? (string) $this->otherLibraryId : $scope;
        }
        $controller = $this->service(MediaTableController::class);
        $expectedIds = array_map(fn(string $name): int => $this->ids[$name], $expected);
        $sortedIds = $expectedIds;
        sort($sortedIds);

        $ids = $this->json($controller->allIds(new Request('GET', '/ui/media/ids', $query)));
        $ids['ids'] = $this->arrayValue($ids['ids']);
        sort($ids['ids']);
        $range = $this->json($controller->idsInRange(new Request('GET', '/ui/media/ids-in-range', $query + [
            'from_id' => $expectedIds[0], 'to_id' => $expectedIds[count($expectedIds) - 1],
        ])));
        $paths = $this->json($controller->selectionPaths(new Request('POST', '/ui/media/selection/paths', $query, [], ['all_matching' => true])));
        $pathIds = array_map(fn(mixed $file): mixed => $this->namedValues($file)['id'], $this->arrayValue($paths['files']));
        sort($pathIds);
        $summary = $this->json($controller->selectionSummary(new Request('POST', '/ui/media/selection/summary', $query, [], [
            'folders' => [$this->library, $this->otherLibrary],
        ])));

        self::assertSame(
            [$sortedIds, count($expected), $expectedIds, $sortedIds, count($expected)],
            [$ids['ids'], $ids['total'], $range['ids'], $pathIds, $summary['files']],
        );
    }

    /** Shift selection returns the inclusive range in the current descending order. */
    public function testIdsInRangeUsesTheDisplayedOrder(): void
    {
        $response = $this->service(MediaTableController::class)->idsInRange($this->request([
            'dir' => 'desc', 'from_id' => $this->ids['Alpha one.mkv'], 'to_id' => $this->ids['Zulu.mkv'],
        ]));
        self::assertSame([200, ['ok' => true, 'ids' => [$this->ids['Zulu.mkv'], $this->ids['Beta café.mkv'], $this->ids['Alpha one.mkv']],
            'paths' => [$this->library . '/Zulu.mkv', $this->library . '/Nested/Beta café.mkv', $this->library . '/Alpha one.mkv']]], [
                $response->getStatusCode(), $this->json($response),
            ]);
    }

    /**
     * The filenames of a selection rows answer, read from its lines' filename cells in the
     * order it gives them.
     *
     * @return list<string>
     */
    private function selectionRowNames(Response $response): array
    {
        $data = $this->namedValues($this->json($response)['data']);
        $column = array_search('file.filename', $this->arrayValue($data['column_keys']), true);
        self::assertIsInt($column, 'The copy carries the filename column.');
        $names = [];
        foreach ($this->arrayValue($data['lines']) as $line) {
            self::assertIsString($line);
            $names[] = explode("\t", $line)[$column] ?? '';
        }
        return $names;
    }

    /** A copy of rows reads the selection's files in the table's sort, a folder's files with them, and no deleted file. */
    public function testSelectionRowsComeInTheDisplayedOrder(): void
    {
        $body = ['files' => [$this->ids['Zulu.mkv'], $this->ids['Removed.mkv'], $this->ids['Alpha one.mkv']], 'folders' => [$this->library . '/Nested']];
        $descending = $this->action('selectionRows', $this->request(['dir' => 'desc'], [], $body));
        $ascending = $this->action('selectionRows', $this->request([], [], $body));

        self::assertSame(
            [200, ['Zulu.mkv', 'Beta café.mkv', 'Alpha one.mkv'], 200, ['Alpha one.mkv', 'Beta café.mkv', 'Zulu.mkv']],
            [$descending->getStatusCode(), $this->selectionRowNames($descending), $ascending->getStatusCode(), $this->selectionRowNames($ascending)],
        );
        self::assertNotSame([], $this->arrayValue($this->namedValues($this->json($ascending)['data'])['column_keys']));
    }

    /** A copy of a select all reads every file the table matches, in its library and order. */
    public function testSelectionRowsOfASelectAllReadEveryMatchingFile(): void
    {
        $response = $this->action('selectionRows', $this->request(['dir' => 'desc'], [], ['all_matching' => true]));

        self::assertSame([200, ['Zulu.mkv', 'Beta café.mkv', 'Alpha one.mkv']], [$response->getStatusCode(), $this->selectionRowNames($response)]);
    }

    /** The folder view reads a copy of rows by folder, as it lists them, and gives no folder row. */
    public function testSelectionRowsFollowTheFolderViewsOrder(): void
    {
        $response = $this->action('selectionRows', $this->request(['view' => 'folder'], [], ['folders' => [$this->library]]));

        self::assertSame([200, ['Alpha one.mkv', 'Zulu.mkv', 'Beta café.mkv']], [$response->getStatusCode(), $this->selectionRowNames($response)]);
    }

    /** A copy of rows refuses the tree view, and a selection past what a copy takes. */
    public function testSelectionRowsRefuseTheTreeViewAndTooManyFiles(): void
    {
        $tree = $this->action('selectionRows', $this->request(['view' => 'tree'], [], ['files' => [$this->ids['Zulu.mkv']]]));
        $this->db->exec(sprintf(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < %d)
             INSERT INTO media_files (filename, file_path, library_id, file_size, file_extension, file_mtime, created_at)
             SELECT 'Bulk ' || i || '.mkv', '%s/Bulk/Bulk ' || i || '.mkv', %d, i, 'mkv', 0, '2026-01-01 00:00:00' FROM n",
            SettingsRegistry::SELECTION_PATHS_MAX,
            $this->library,
            $this->libraryId,
        ));
        $tooMany = $this->action('selectionRows', $this->request([], [], ['folders' => [$this->library]]));

        self::assertSame(
            [422, 'The tree view has no grid rows.', 422, true],
            [$tree->getStatusCode(), $this->json($tree)['error'], $tooMany->getStatusCode(), $this->json($tooMany)['over_limit']],
        );
    }

    /** Invalid range endpoints produce a validation response rather than an empty successful selection. */
    public function testInvalidRangeResponse(): void
    {
        $response = $this->service(MediaTableController::class)->idsInRange($this->request(['from_id' => 0, 'to_id' => 1]));
        self::assertSame([422, ['ok' => false, 'error' => 'A flat view and two file IDs are required.']], [$response->getStatusCode(), $this->json($response)]);
    }

    /** A live row update draws the filename and the search highlight from the migrated library. */
    public function testRowRefreshDrawsTheFilenameAndHighlight(): void
    {
        $id = $this->ids['Beta café.mkv'];
        $response = $this->service(MediaTableController::class)->gridRow(new Request('GET', '/ui/media/rows/' . $id, [
            'view' => 'flat', 'q' => 'café', 'column_preset_id' => '__none__',
        ], [], [], ['id' => $id]));
        $data = $this->gridRowAnswer($response);
        $row = $data['row'] ?? self::fail('The file must answer its row.');
        $cells = implode('', $row['cells']);

        self::assertSame([200, $id, $id, true, true], [
            $response->getStatusCode(), $data['id'], $row['id'],
            str_contains($cells, '<mark'), str_contains(strip_tags($cells), 'Beta café.mkv'),
        ]);
    }

    /** A file the library no longer holds answers no row, and the grid drops it. */
    public function testMissingRowRefresh(): void
    {
        $response = $this->service(MediaTableController::class)->gridRow(new Request('GET', '/ui/media/rows/99999', [], [], [], ['id' => 99999]));
        self::assertSame([200, ['ok' => true, 'data' => ['id' => 99999, 'row' => null]]], [$response->getStatusCode(), $this->json($response)]);
    }

    /** A nonpositive row id is rejected before a row query. */
    public function testInvalidRowRefresh(): void
    {
        $response = $this->service(MediaTableController::class)->gridRow(new Request('GET', '/ui/media/rows/-1', [], [], [], ['id' => -1]));
        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($this->json($response)['ok']);
    }

    /** File navigation retargets the table and supplies the row highlight with either separator. */
    #[DataProvider('separators')]
    public function testFileNavigationRendersTheParentTable(string $separator): void
    {
        $path = $this->library . '/Nested/Beta café.mkv';
        $response = $this->service(MediaTableController::class)->index($this->request([
            'path' => str_replace('/', $separator, $path),
        ], ['HX-Request' => 'true']));
        $highlight = json_decode($response->getHeaders()['X-Media-Table-Pending-File-Highlight'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([200, ['filename' => 'Beta café.mkv', 'fullPath' => $path, 'dirPath' => $this->library . '/Nested'], true, '1'], [
            $response->getStatusCode(), $highlight, str_contains($response->getBody(), 'Beta café.mkv'),
            $response->getHeaders()['X-Media-Table-Row-Count'] ?? null,
        ]);
    }

    /** Each response boundary preserves validation status and the service's error message. */
    #[DataProvider('jsonActions')]
    public function testValidationResponses(string $action): void
    {
        $response = $this->action($action, $this->request([
            'temp_filters' => '{',
        ], ['Accept' => 'application/json'], ['all_matching' => true, 'files' => [$this->ids['Alpha one.mkv']]]));
        $body = $this->json($response);
        self::assertSame([422, false, true], [$response->getStatusCode(), $body['ok'], is_string($body['error']) && str_starts_with($body['error'], 'Filter could not be applied.')]);
    }

    /** @return array<string, array{string}> */
    public static function jsonActions(): array
    {
        return ['index' => ['index'], 'api' => ['api'], 'all ids' => ['allIds'], 'range' => ['idsInRange'], 'matching paths' => ['selectionPaths'], 'summary' => ['selectionSummary']];
    }

    /** Context failures reach each JSON boundary as a server error. */
    #[DataProvider('jsonActions')]
    public function testContextFailureResponses(string $action): void
    {
        $context = self::createStub(MediaTableContextResolver::class);
        $context->method('resolveTableContext')->willReturn(Result::runtimeFailure('Context unavailable.'));
        $this->container->set(MediaTableContextResolver::class, $context);
        $response = $this->action($action, $this->request([], ['Accept' => 'application/json'], ['all_matching' => true]));
        self::assertSame([500, ['ok' => false, 'error' => 'Context unavailable.']], [$response->getStatusCode(), $this->json($response)]);
    }

    /** A full-page failure displays escaped error text in the application's layout. */
    public function testFullPageFailureRendersEscapedError(): void
    {
        $context = self::createStub(MediaTableContextResolver::class);
        $context->method('resolveTableContext')->willReturn(Result::runtimeFailure('Cannot load <library>.'));
        $this->container->set(MediaTableContextResolver::class, $context);
        $response = $this->service(MediaTableController::class)->index($this->request());
        self::assertSame([500, true, true, false], [
            $response->getStatusCode(), str_contains($response->getBody(), 'role="alert"'),
            str_contains($response->getBody(), 'Cannot load &lt;library&gt;.'), str_contains($response->getBody(), 'Cannot load <library>.'),
        ]);
    }

    /**
     * A page whose filter is refused is the page itself, with the reason and a way out, and no
     * rows the filter would have left out.
     *
     * @param array<string, string> $query
     */
    #[DataProvider('views')]
    public function testARefusedFiltersPageShowsTheTableFrameTheReasonAndClearFilter(array $query): void
    {
        $response = $this->service(MediaTableController::class)->index($this->request([...$query, 'temp_filters' => '{']));
        $body = $response->getBody();

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('id="media-table-wrapper"', $body);
        self::assertStringContainsString('<table class="media-table', $body);
        self::assertStringContainsString('data-column-key="file.filename"', $body, 'The header keeps its columns.');
        self::assertMatchesRegularExpression('/role="alert" data-filter-refusal>.*Filter could not be applied\./s', $body);
        self::assertStringContainsString('data-action="media-table.clear-filter"', $body);
        self::assertStringContainsString('data-view="' . $query['view'] . '"', $body);
        self::assertStringContainsString('data-total-rows="0"', $body);
        self::assertStringNotContainsString('Zulu.mkv', $body);
        self::assertStringContainsString('id="path-nav-input"', $body);

        $cleared = $this->service(MediaTableController::class)->index($this->request($query));
        self::assertSame(200, $cleared->getStatusCode());
        self::assertStringNotContainsString('data-filter-refusal', $cleared->getBody());
    }

    /**
     * An empty table the Libraries menu narrows carries the count of its filters over all
     * libraries, which its overlay names, in every view of files and of titles, and a table with
     * rows, one of all libraries, and one with no filter carry none.
     *
     * @param array<string, string> $query
     */
    #[DataProvider('viewsWithPosters')]
    public function testAnEmptyTableOfOneLibraryCountsItsFiltersOverAllLibraries(array $query): void
    {
        $count = function (array $more) use ($query): ?string {
            /** @var array<string, mixed> $more */
            // A fetch of the table, which keeps every library chosen, as a page load keeps them only while Multiple Library Selection is on.
            $body = $this->service(MediaTableController::class)->index($this->request([...$query, ...$more], ['HX-Request' => 'true']))->getBody();
            self::assertStringContainsString('class="virtual-table-shell', $body);

            return preg_match('/data-all-library-matches="(\d+)"/', $body, $match) === 1 ? $match[1] : null;
        };
        $onlyInTwo = $this->presetQuery([['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['Other']]]);
        $nowhere = $this->presetQuery([['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['Nowhere']]]);

        self::assertSame('1', $count($onlyInTwo), 'The filter matches one file, in the other library.');
        self::assertSame('1', $count(['temp_filters' => '[{"source":"file","field":"filename","operator":"contains","values":["Other"]}]']), 'A filter counts as a preset does.');
        self::assertSame('0', $count($nowhere), 'All libraries match nothing too.');
        self::assertNull($count($this->presetQuery([['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['Zulu']]])), 'A table with rows asks nothing.');
        self::assertNull($count([...$onlyInTwo, 'library_ids' => '__all__']), 'A table of all libraries asks nothing.');
        self::assertNull($count([...$onlyInTwo, 'library_ids' => $this->libraryId . ',' . $this->otherLibraryId]), 'Both libraries chosen are all of them.');
        self::assertNull($count(['q' => 'Other']), 'A search alone is no filter.');
    }

    /** @return array<string, array{array<string, string>}> */
    public static function viewsWithPosters(): array
    {
        return ['flat' => [['view' => 'flat']], 'folder' => [['view' => 'folder']], 'posters' => [['view' => 'posters']]];
    }

    /** @return array<string, array{array<string, string>}> */
    public static function views(): array
    {
        return ['flat' => [['view' => 'flat']], 'folder' => [['view' => 'folder']], 'tree' => [['view' => 'tree']]];
    }

    /**
     * The files a filter finds, wherever a task, Trash, a copy, or an export takes them from. The
     * rules are a temporary filter, or a saved preset that holds whatever is stored.
     *
     * @param list<mixed> $rules
     * @param array<string, string> $more
     * @return array<string, list<int>>
     */
    private function filesActedOn(array $rules, bool $asPreset = false, array $more = []): array
    {
        $this->rememberLibrary();
        $query = $more + ($asPreset ? $this->presetQuery($rules) : ['temp_filters' => json_encode($rules, JSON_THROW_ON_ERROR)]);
        $every = array_values($this->ids);
        $service = $this->service(MediaTableService::class);
        $state = MediaQueryState::fromRequest($this->request($query));
        $ids = static function (mixed $value): array {
            $listed = is_array($value) && array_key_exists('ids', $value) ? $value['ids'] : $value;
            $ids = array_map(Cast::toInt(...), is_array($listed) ? array_values($listed) : []);
            sort($ids);

            return $ids;
        };
        $rowIds = static fn(mixed $rows): array => $ids(array_column(is_array($rows) ? $rows : [], 'id'));
        $copied = $this->value($service->fetchSelectionRows(MediaQueryState::fromRequest($this->request($query)), $this->request($query), [], [], true, 100));
        $trash = $this->value($this->service(SelectionTrashResolver::class)->resolve($this->request($query), $every, [$this->library], false));
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $csv = new CsvWriter($stream);
        $this->value($this->service(MediaViewCsvRows::class)->write(http_build_query($query + [
            'view' => 'flat', 'library_ids' => (string) $this->libraryId, 'filter_preset_id' => '__none__', 'column_preset_id' => '__none__',
        ]), $csv, static fn(): bool => true));
        $this->value($csv->finish());
        rewind($stream);
        $lines = array_slice(array_filter(explode("\n", (string) stream_get_contents($stream)), static fn(string $line): bool => trim($line) !== ''), 1);
        fclose($stream);
        $named = array_map(
            fn(string $name): int => $this->ids[$name],
            array_filter(array_keys($this->ids), static fn(string $name): bool => array_any($lines, static fn(string $line): bool => str_contains($line, $name))),
        );
        self::assertCount(count($named), $lines);

        return [
            'table' => $rowIds($this->namedValues($this->value($service->fetchRows($state)))['rows']),
            'run task, select all' => $ids($this->value($service->fetchAllIds($this->request($query)))),
            'run task, selection' => $this->taskFiles($query, [$this->library]),
            'trash' => $ids($trash['shown']),
            'copy' => $rowIds($copied['payload']['rows'] ?? []),
            'export' => $ids(array_values($named)),
        ];
    }

    /**
     * The files a task launched on `$folders` of the table acts on: the files the endpoint names
     * while the table is narrowed, and every live file of the folders otherwise.
     *
     * @param array<string, string> $query
     * @param list<string> $folders
     * @return list<int>
     */
    private function taskFiles(array $query, array $folders): array
    {
        $answer = $this->json($this->service(MediaTableController::class)->selectionTaskFiles($this->request($query, [], ['files' => [], 'folders' => $folders])));
        self::assertTrue($answer['ok'] ?? false, json_encode($answer, JSON_THROW_ON_ERROR));
        // A folder the table shows whole stands for every file it holds, which are the library's.
        $whole = $answer['narrows'] !== true || in_array($this->library, $this->arrayValue($answer['folders']), true);
        $ids = [
            ...array_map(Cast::toInt(...), $answer['narrows'] === true ? $this->arrayValue($answer['ids']) : []),
            ...($whole ? array_values(array_intersect_key($this->ids, array_flip(['Alpha one.mkv', 'Beta café.mkv', 'Zulu.mkv']))) : []),
        ];
        sort($ids);

        return $ids;
    }

    /**
     * A task on a folder of a filtered table acts on the files of it the table shows, as the
     * selection band counts them, and the folder stands whole only where the table shows every
     * file it holds.
     */
    public function testATaskOnAFolderOfAFilteredTableActsOnTheFilesTheTableShows(): void
    {
        $this->rememberLibrary();
        $zulu = ['view' => 'folder', 'temp_filters' => json_encode([['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['a']]], JSON_THROW_ON_ERROR)];
        $every = ['view' => 'folder', 'temp_filters' => json_encode([['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['.mkv']]], JSON_THROW_ON_ERROR)];
        $request = $this->request($zulu, [], ['files' => [], 'folders' => [$this->library]]);
        $band = $this->json($this->service(MediaTableController::class)->selectionSummary($request));
        $answer = $this->json($this->service(MediaTableController::class)->selectionTaskFiles($this->request($zulu, [], ['files' => [], 'folders' => [$this->library]])));
        $whole = $this->json($this->service(MediaTableController::class)->selectionTaskFiles($this->request($every, [], ['files' => [], 'folders' => [$this->library]])));
        $plain = $this->json($this->service(MediaTableController::class)->selectionTaskFiles($this->request(['view' => 'folder'], [], ['files' => [], 'folders' => [$this->library]])));
        $answer['ids'] = $this->arrayValue($answer['ids']);
        sort($answer['ids']);
        $answer['paths'] = array_keys($this->arrayValue($answer['paths']));
        sort($answer['paths']);

        $shown = [$this->ids['Alpha one.mkv'], $this->ids['Beta café.mkv']];
        sort($shown);
        self::assertSame(
            [
                2,
                ['ok' => true, 'narrows' => true, 'ids' => $shown, 'folders' => [], 'paths' => $shown],
                ['ok' => true, 'narrows' => true, 'ids' => [], 'folders' => [$this->library], 'paths' => []],
                ['ok' => true, 'narrows' => false, 'ids' => [], 'folders' => [$this->library], 'paths' => []],
            ],
            [$band['files'], $answer, $whole, $plain],
        );
    }

    /**
     * @param list<mixed> $rules
     * @return array<string, string>
     */
    private function presetQuery(array $rules): array
    {
        $this->insert('INSERT INTO ui_presets (kind, name, config_json) VALUES (?, ?, ?)', ['filter', 'Preset ' . count($rules) . uniqid(), json_encode(['rules' => $rules, 'additional_files' => ''], JSON_THROW_ON_ERROR)]);

        return ['filter_preset_id' => (string) $this->db->lastInsertRowID()];
    }

    /** @return array<string, array{mixed, string}> a rule that cannot be read, and why */
    private static function unreadableRules(): array
    {
        $rule = static fn(string $source, string $field, string $operator, mixed $values): array => ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values];

        return [
            'no list of fields'         => ['garbage', 'it is not a list of fields'],
            'no source'                 => [['field' => 'filename', 'operator' => 'eq', 'values' => ['x']], 'it names no source'],
            'no field'                  => [['source' => 'file', 'operator' => 'eq', 'values' => ['x']], 'it names no field'],
            'no operator'               => [['source' => 'file', 'field' => 'filename', 'values' => ['x']], 'it names no operator'],
            'an unknown source'         => [$rule('secrets', 'filename', 'neq', ['x']), 'this version has no field “secrets.filename”'],
            'an unknown field'          => [$rule('file', 'nope', 'is_null', []), 'this version has no field “file.nope”'],
            'an unknown operator'       => [$rule('file', 'filename', 'sounds_like', ['x']), 'the field does not take the operator “sounds_like”'],
            'the compiler\'s operator'  => [$rule('file', 'filename', 'unavailable', ['x']), 'the field does not take the operator “unavailable”'],
            'another field\'s operator' => [$rule('file', 'file_size', 'contains', ['1']), 'the field does not take the operator “contains”'],
            'a range on no size'        => [$rule('file', 'file_size', 'gt', ['garbage']), '“garbage” is not a size'],
            'a negated size'            => [$rule('file', 'file_size', 'neq', ['garbage']), '“garbage” is not a size'],
            'one of several negated'    => [$rule('file', 'file_size', 'neq', ['9GB', 'garbage']), '“garbage” is not a size'],
            'a negated number'          => [$rule('title', 'release_year', 'neq', ['garbage']), '“garbage” is not a number'],
            'a date that is none'       => [$rule('file', 'file_mtime', 'neq', ['2025-13']), '“2025-13” is not a date'],
            'a range on no date'        => [$rule('file', 'created_at', 'lt', ['garbage', '2020']), '“garbage” is not a date'],
            'a negated resolution'      => [$rule('video', 'resolution', 'neq', ['1081p']), '“1081p” is not a resolution'],
            'a presence that is none'   => [$rule('general', 'analyzed', 'eq', ['scanned']), '“scanned” is not one of the field\'s values'],
            'a yes or no that is none'  => [$rule('audio', 'default', 'eq', ['maybe']), '“maybe” is not yes or no'],
            'a duration that is none'   => [$rule('general', 'duration', 'lt', ['garbage']), '“garbage” is not a duration'],
            'a bitrate that is none'    => [$rule('general', 'overall_bit_rate', 'neq', ['garbage']), '“garbage” is not a bitrate'],
            'a tag count that is none'  => [$rule('title', 'tag_count', 'neq', ['1.5']), '“1.5” is not a whole number'],
            'a negated extension group' => [$rule('file', 'file_extension', 'neq', ['avi', '@nope']), '“@nope” is not an extension group'],
            'an extension group'        => [$rule('file', 'file_extension', 'eq', ['@nope']), '“@nope” is not an extension group'],
            'a library that is gone'    => [$rule('file', 'library_id', 'neq', ['Gone']), '“Gone” is not a library'],
            'a track that is none'      => [['track' => 'first'] + $rule('audio', 'format', 'is_null', []), '“first” is not a track'],
            'a track past the last'     => [['track' => 120] + $rule('audio', 'format', 'neq', ['AAC']), '“120” is not a track'],
            'a value that is a list'    => [$rule('file', 'filename', 'neq', [['x']]), 'one of its values is not text'],
            'an earlier version\'s key' => [['value' => 'x'] + $rule('file', 'filename', 'eq', []), 'its value is not in its list of values'],
            'a range with no value'     => [$rule('file', 'file_size', 'gt', []), 'it has no value'],
            'a text with no value'      => [$rule('file', 'filename', 'contains', []), 'it has no value'],
            'a negated text with none'  => [$rule('file', 'filename', 'not_contains', ['']), 'it has no value'],
            'a number with spaces'      => [$rule('title', 'release_year', 'neq', [' ']), 'it has no value'],
            'a date with no value'      => [$rule('file', 'file_mtime', 'neq', []), 'it has no value'],
            'a choice with no value'    => [$rule('general', 'analyzed', 'neq', []), 'it has no value'],
            'a library with no value'   => [$rule('file', 'library_id', 'neq', []), 'it has no value'],
            'an extension with none'    => [$rule('file', 'file_extension', 'neq', [' ']), 'it has no value'],
            'a list of no tags'         => [$rule('title', 'title_tags', 'has_none', []), 'it has no value'],
            'a count with no value'     => [$rule('title', 'tag_count', 'lt', []), 'it has no value'],
            'a resolution with none'    => [$rule('video', 'resolution', 'neq', []), 'it has no value'],
            'a track with no value'     => [$rule('audio', 'format', 'neq', ['']), 'it has no value'],
            'a numbered track with none' => [['track' => 2] + $rule('audio', 'format', 'eq', []), 'it has no value'],
            'a same track with none'    => [['track' => 'same'] + $rule('audio', 'format', 'neq', []), 'it has no value'],
            'a calculated field with none' => [$rule('calc_title', 'avg_file_size', 'lt', []), 'it has no value'],
            'no list of values'         => [['source' => 'file', 'field' => 'filename', 'operator' => 'neq'], 'it has no value'],
            'a year in a time zone'     => [$rule('file', 'file_mtime', 'gt', ['1080p']), '“1080p” is not a date'],
            'a time zone'               => [$rule('file', 'file_mtime', 'neq', ['x']), '“x” is not a date'],
            'a run\'s recorded value'   => [$rule('task_result', 'match', 'neq', ['match']), 'it belongs to the results of one task run'],
        ];
    }

    /**
     * A rule that cannot be read finds no file, alone, in an AND, and on one track with a rule that
     * can, in the table and in all that acts on it. Beside it the other OR groups apply. The notice
     * says why, and has nothing to say of a disabled rule.
     */
    public function testARuleThatCannotBeReadActsOnNoFile(): void
    {
        $mkv = ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']];
        $zulu = ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['Zulu.mkv']];
        foreach (self::unreadableRules() as $name => [$rule, $reason]) {
            foreach (['alone' => [$rule], 'in an AND' => [$mkv, $rule]] as $where => $rules) {
                $found = $this->filesActedOn($rules, true);
                self::assertSame(array_fill_keys(array_keys($found), []), $found, $name . ', ' . $where);
            }
            $found = $this->filesActedOn(is_array($rule) ? [$mkv, ['connector' => 'or'] + $rule, $zulu] : [['connector' => 'or'] + $zulu, $rule], true);
            self::assertSame(array_fill_keys(array_keys($found), [$this->ids['Zulu.mkv']]), $found, $name . ', in another OR group');

            $page = self::readable($this->service(MediaTableController::class)->index($this->request($this->presetQuery([$rule]))));
            self::assertStringContainsString('matches no file, because ' . $reason . '.', $page, $name);
            self::assertStringNotContainsString('data-filter-refusal', $page, $name);
            if (is_array($rule)) {
                $page = $this->service(MediaTableController::class)->index($this->request($this->presetQuery([['enabled' => false] + $rule])))->getBody();
                self::assertStringNotContainsString('data-filter-notice', $page, $name);
                self::assertStringContainsString('Zulu.mkv', $page, $name);
            }
        }
    }

    /**
     * Each rule that cannot be read is named, beside the services that are not connected.
     *
     * @param array<string, string> $query
     */
    #[DataProvider('views')]
    public function testANoticeNamesEachRuleBesideTheMissingServices(array $query): void
    {
        $broken = ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['garbage'], 'connector' => 'or'];
        $preset = $this->presetQuery([
            $broken,
            ['source' => 'emby_title', 'field' => 'year', 'operator' => 'gt', 'values' => ['garbage'], 'connector' => 'or'],
            ['source' => 'file', 'field' => 'file_mtime', 'operator' => 'gte', 'values' => ['soon'], 'connector' => 'or'],
            $broken,
            ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['Zulu.mkv']],
        ]);
        $page = $this->service(MediaTableController::class)->index($this->request($query + $preset));

        self::assertMatchesRegularExpression('/data-filter-notice>.*' . preg_quote(
            'Not connected: Emby. The filter\'s conditions on it match no file.'
            . ' The filter\'s condition File Size > “garbage” matches no file, because “garbage” is not a size.'
            . ' The filter\'s condition File Modified newer than or on “soon” matches no file, because “soon” is not a date.',
            '/',
        ) . '\s*</s', self::readable($page));
    }

    /**
     * The page names the services the active styles on its columns need, as it names those of a
     * filter, in every view and on a refresh of the table, and names no service whose column it
     * does not show.
     *
     * @param array<string, string> $query
     */
    #[DataProvider('views')]
    public function testANoticeNamesTheServicesTheStylesOnTheShownColumnsNeed(array $query): void
    {
        $style = static fn(string $source, string $field): array => [
            'id' => $source, 'enabled' => true, 'columns' => [['source' => $source, 'field' => $field]], 'operator' => 'is_not_null', 'values' => [],
            'when' => [], 'decoration' => ['textColor' => 'style-red'],
        ];
        $this->insert('INSERT INTO ui_presets (kind, name, config_json) VALUES (?, ?, ?)', ['style', 'Styles on services', json_encode(['version' => 2, 'styles' => [
            $style('mediamanager_title', 'title'), $style('emby_title', 'title'), $style('plex_title', 'title'), $style('file', 'filename'),
        ]], JSON_THROW_ON_ERROR)]);
        $styles = (string) $this->db->lastInsertRowID();
        $columns = '__none__:file.filename,mediamanager_title.title,emby_title.title';
        $controller = $this->service(MediaTableController::class);
        foreach ([[], ['HX-Request' => 'true']] as $headers) {
            $response = $controller->index($this->request([...$query, 'style_preset_ids' => $styles, 'column_draft' => $columns], $headers));

            self::assertSame(200, $response->getStatusCode());
            self::assertMatchesRegularExpression('/data-style-notice>.*' . preg_quote('Not connected: Media Manager and Emby. The styles on their columns mark nothing.', '/') . '\s*</s', self::readable($response));
            self::assertStringNotContainsString('data-filter-notice', $response->getBody());
        }
        $one = $controller->index($this->request([...$query, 'style_preset_ids' => $styles, 'column_draft' => '__none__:file.filename,emby_title.title']));
        self::assertMatchesRegularExpression('/data-style-notice>.*Not connected: Emby\. The styles on its columns mark nothing\.\s*</s', self::readable($one));
        foreach ([[...$query, 'style_preset_ids' => $styles, 'column_draft' => '__none__:file.filename'], [...$query, 'column_draft' => $columns]] as $shown) {
            self::assertStringNotContainsString('data-style-notice', $controller->index($this->request($shown))->getBody(), (string) json_encode($shown));
        }
    }

    /** A list keeps the values that can be read where that finds no more files than all of them. */
    public function testAListKeepsTheValuesThatCanBeRead(): void
    {
        $size = static fn(string $operator, string ...$values): array => ['source' => 'file', 'field' => 'file_size', 'operator' => $operator, 'values' => $values];
        $zulu = [$this->ids['Zulu.mkv']];
        foreach ([[$size('eq', 'garbage', '300')], [$size('eq', '300', ' ')], [$size('gt', '250', 'garbage')], [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Gone', 'One']], $size('gt', '250')]] as $rules) {
            $found = $this->filesActedOn($rules, true);
            self::assertSame(array_fill_keys(array_keys($found), $zulu), $found);
        }
    }

    /** A blank row stays left out, and an OR on it still ends the group before it. */
    public function testABlankRowStaysLeftOut(): void
    {
        $zulu = ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['Zulu.mkv']];
        $blank = ['source' => '', 'field' => '', 'operator' => 'eq', 'values' => [], 'connector' => 'or'];
        foreach ([[$blank, $zulu], [$zulu, $blank], [['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['None.mkv']], $blank, $zulu]] as $rules) {
            $found = $this->filesActedOn($rules, true);
            self::assertSame(array_fill_keys(array_keys($found), [$this->ids['Zulu.mkv']]), $found);
            self::assertStringNotContainsString('data-filter-notice', $this->service(MediaTableController::class)->index($this->request($this->presetQuery($rules)))->getBody());
        }
    }

    /**
     * An operator that takes no value, a comparison of two fields, and a text that is a space are
     * whole rules, whose list of values is empty or looks so.
     */
    public function testARuleThatNeedsNoValueApplies(): void
    {
        $rule = static fn(string $source, string $field, string $operator, string ...$values): array => ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values];
        $every = $this->filesActedOn([])['table'];
        $zulu = $this->ids['Zulu.mkv'];
        $spaced = array_values(array_diff($every, [$zulu]));
        self::assertGreaterThan(1, count($spaced));
        foreach ([
            [[$rule('file', 'filename', 'is_not_null')], $every],
            [[$rule('file', 'filename', 'is_null')], []],
            [[$rule('title', 'title_tags', 'is_tagged')], []],
            [[$rule('file', 'filename', 'not_contains', ' ')], [$zulu]],
            [[$rule('file', 'filename', 'contains', ' ')], $spaced],
            [[['compare_to' => ['source' => 'file', 'field' => 'file_size']] + $rule('file', 'file_size', 'gte')], $every],
        ] as [$rules, $expected]) {
            $found = $this->filesActedOn($rules, true);
            self::assertSame(array_fill_keys(array_keys($found), $expected), $found, (string) json_encode($rules));
            self::assertStringNotContainsString('data-filter-notice', $this->service(MediaTableController::class)->index($this->request($this->presetQuery($rules)))->getBody());
        }
    }

    /**
     * A rule on a service with no connection finds no file, whatever its operator and however
     * many files lack the service's data, in the table and in all that acts on it.
     */
    public function testARuleOnAnUnconnectedServiceActsOnNoFile(): void
    {
        foreach (['eq', 'neq', 'not_contains', 'is_null', 'is_not_null'] as $operator) {
            foreach (['plex_title', 'mediamanager_title', 'themoviedb_title'] as $source) {
                $rule = ['source' => $source, 'field' => 'title', 'operator' => $operator, 'values' => ['Alien']];
                $alone = $this->filesActedOn([$rule]);
                self::assertSame(array_fill_keys(array_keys($alone), []), $alone, "$source $operator alone");
                $and = $this->filesActedOn([$rule, ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']]]);
                self::assertSame(array_fill_keys(array_keys($and), []), $and, "$source $operator in an AND");
            }
        }
        // Movies Not in Radarr, whose presence rule asks for a missing row.
        $missing = $this->filesActedOn([['source' => 'mediamanager_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['missing']]]);
        self::assertSame(array_fill_keys(array_keys($missing), []), $missing);
    }

    /** In an OR the other groups still apply. */
    public function testTheOtherGroupsApplyBesideARuleOnAnUnconnectedService(): void
    {
        $or = $this->filesActedOn([
            ['source' => 'plex_title', 'field' => 'title', 'operator' => 'is_null', 'values' => [], 'connector' => 'or'],
            ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['Zulu.mkv'], 'connector' => 'or'],
            ['source' => 'jellyfin_title', 'field' => 'linked', 'operator' => 'neq', 'values' => ['linked']],
        ]);

        self::assertSame(array_fill_keys(array_keys($or), [$this->ids['Zulu.mkv']]), $or);
    }

    /**
     * The page names the services a filter's conditions need, in every view, and shows the rows.
     *
     * @param array<string, string> $query
     */
    #[DataProvider('views')]
    public function testANoticeNamesTheServicesAFilterNeeds(array $query): void
    {
        $rules = json_encode([
            ['source' => 'plex_title', 'field' => 'title', 'operator' => 'is_null', 'values' => [], 'connector' => 'or'],
            ['source' => 'emby_title', 'field' => 'title', 'operator' => 'is_null', 'values' => [], 'connector' => 'or'],
            ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['Zulu.mkv']],
        ], JSON_THROW_ON_ERROR);
        $controller = $this->service(MediaTableController::class);
        foreach ([[], ['HX-Request' => 'true']] as $headers) {
            $response = $controller->index($this->request([...$query, 'temp_filters' => $rules], $headers));

            self::assertSame(200, $response->getStatusCode());
            self::assertMatchesRegularExpression('/data-filter-notice>.*Not connected: Plex and Emby\. The filter\'s conditions on them match no file\./s', self::readable($response));
            self::assertStringNotContainsString('data-filter-refusal', $response->getBody());
        }
        self::assertStringNotContainsString('data-filter-notice', $controller->index($this->request($query))->getBody());
    }

    /** A page as a reader reads it, whose short words are bound with no-break spaces. */
    private static function readable(Response $response): string
    {
        return str_replace("\u{a0}", ' ', html_entity_decode($response->getBody(), ENT_QUOTES | ENT_HTML5));
    }

    /** A filter with too many OR groups is refused as any other filter that cannot be applied. */
    public function testAFilterWithTooManyGroupsIsRefusedAndActsOnNothing(): void
    {
        $rules = array_map(
            static fn(int $size): array => ['source' => 'file', 'field' => 'file_size', 'operator' => 'eq', 'values' => [(string) $size], 'connector' => 'or'],
            range(1, 9),
        );
        $this->insert('INSERT INTO ui_presets (kind, name, config_json) VALUES (?, ?, ?)', ['filter', 'Nine', json_encode(['rules' => $rules, 'additional_files' => ''], JSON_THROW_ON_ERROR)]);
        $query = ['filter_preset_id' => (string) $this->db->lastInsertRowID(), 'temp_filters' => json_encode($rules, JSON_THROW_ON_ERROR)];

        $page = $this->service(MediaTableController::class)->index($this->request($query));
        self::assertSame(422, $page->getStatusCode());
        self::assertMatchesRegularExpression('/data-filter-refusal>.*Filter could not be applied\. The filter preset\'s 9 OR groups with the temporary filter\'s 9 make 81 together, and a filter holds at most 64\./s', self::readable($page));
        foreach (['index', 'api', 'allIds', 'idsInRange', 'selectionPaths', 'selectionSummary'] as $action) {
            $response = $this->action($action, $this->request($query, ['Accept' => 'application/json'], ['all_matching' => true, 'files' => [$this->ids['Alpha one.mkv']]]));
            self::assertSame([422, false], [$response->getStatusCode(), $this->json($response)['ok']], $action);
        }
        self::assertTrue($this->service(SelectionTrashResolver::class)->resolve($this->request($query), array_values($this->ids), [], false)->isFailure());
    }

    /** A fetch keeps the page's rows, so its answer is the reason alone, in the tree view too. */
    public function testARefusedFiltersFetchAnswersItsReason(): void
    {
        foreach (['flat', 'tree'] as $view) {
            $response = $this->service(MediaTableController::class)->index($this->request(['view' => $view, 'temp_filters' => '{'], ['HX-Request' => 'true']));
            $answer = $this->json($response);

            self::assertSame([422, false], [$response->getStatusCode(), $answer['ok']]);
            self::assertStringStartsWith('Filter could not be applied.', is_string($answer['error']) ? $answer['error'] : '');
        }
    }

    /** Tree failures return the tree error in the layout and in the HTMX response. */
    public function testTreeFailureResponses(): void
    {
        $context = self::createStub(MediaTableContextResolver::class);
        $context->method('resolveTableContext')->willReturn(Result::runtimeFailure('Context unavailable.'));
        $this->container->set(MediaTableContextResolver::class, $context);
        $controller = $this->service(MediaTableController::class);
        $html = $controller->index($this->request(['view' => 'tree']));
        $partial = $controller->index($this->request(['view' => 'tree'], ['HX-Request' => 'true']));
        self::assertSame([500, true, true, 500, ['ok' => false, 'error' => 'Failed to load tree view context.']], [
            $html->getStatusCode(), str_contains($html->getBody(), 'role="alert"'),
            str_contains($html->getBody(), 'Failed to load tree view context.'),
            $partial->getStatusCode(), $this->json($partial),
        ]);
    }

    /** Suggestions expose the real title in JSON and in the rendered dropdown. */
    public function testSearchSuggestionsRenderTheSeededTitle(): void
    {
        $titlePath = $this->library . '/Café Film';
        $this->insert('INSERT INTO media_titles (title, title_normalized, title_path, kind, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [
            'Café Film', TitleNormalizer::normalize('Café Film'), $titlePath, 'movie', '2026-01-01', '2026-01-01',
        ]);
        $controller = $this->service(MediaTableController::class);
        $json = $controller->searchSuggestions(new Request('GET', '/media/search', ['q' => 'Café Film', 'types' => 'movie'], ['Accept' => 'application/json']));
        $html = $controller->searchSuggestions(new Request('GET', '/media/search', ['q' => 'Café Film', 'types' => 'movie']));
        $data = $this->json($json);
        self::assertSame([200, true, 'Café Film', 200, true, true], [
            $json->getStatusCode(), $data['ok'], $this->namedValues($this->arrayValue($this->namedValues($data['data'])['items'])[0])['title'],
            $html->getStatusCode(), str_contains($html->getBody(), 'Café Film'), str_contains($html->getBody(), 'data-title-path="' . $titlePath . '"'),
        ]);
    }

    /** Existing paths offer a scan action only inside a configured library. */
    public function testPathScanSuggestionsRespectLibraryBoundaries(): void
    {
        $controller = $this->service(MediaTableController::class);
        $inside = $controller->searchSuggestions(new Request('GET', '/media/search', ['q' => str_replace('/', DIRECTORY_SEPARATOR, $this->library . '/Nested'), 'types' => '']));
        $outside = $controller->searchSuggestions(new Request('GET', '/media/search', ['q' => $this->root . '/temp', 'types' => '']));
        self::assertSame([200, true, true, 200, false], [
            $inside->getStatusCode(), str_contains($inside->getBody(), 'data-action="scan-this-path"'),
            str_contains($inside->getBody(), 'data-path="' . $this->library . '/Nested"'),
            $outside->getStatusCode(), str_contains($outside->getBody(), 'data-action="scan-this-path"'),
        ]);
    }

    /** Search failures return readable partial markup or a JSON error according to the request. */
    public function testSearchFailureResponses(): void
    {
        $search = self::createStub(GeneralSearchRepository::class);
        $search->method('search')->willReturn(Result::databaseFailure('Search unavailable.'));
        $this->container->set(GeneralSearchRepository::class, $search);
        $controller = $this->service(MediaTableController::class);
        $json = $controller->searchSuggestions(new Request('GET', '/media/search', ['q' => 'Film'], ['Accept' => 'application/json']));
        $html = $controller->searchSuggestions(new Request('GET', '/media/search', ['q' => 'Film']));
        self::assertSame([500, ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR], 500, true], [
            $json->getStatusCode(), $this->json($json), $html->getStatusCode(), str_contains($html->getBody(), 'Could not load suggestions.'),
        ]);
    }

    /** Decoration previews preserve their visible icon and accessible value. */
    #[DataProvider('decorations')]
    public function testDecorationPreview(string $icon, string $expectedIcon): void
    {
        $response = $this->service(MediaTableController::class)->styleDecoPreview(new Request('GET', '/partials/style-deco-preview', ['icon' => $icon, 'iconOnly' => '1']));
        self::assertSame([200, true, true, false], [
            $response->getStatusCode(), str_contains($response->getBody(), $expectedIcon),
            str_contains($response->getBody(), 'aria-label="Value"'), str_contains($response->getBody(), 'style-deco-text'),
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function decorations(): array
    {
        return [
            'glyph' => ['utf:<', '&lt;'],
            'flag' => ['utf:🇺🇸', '<img'],
            'self hosted' => ['sh-plex', '/ui/icons/selfhst/plex'],
            'font' => ['fa-film', 'fa-solid fa-film'],
            'iconify suffix' => ['md-film-#ff0000', '/ui/icons/iconify/mdi/film'],
            'iconify long prefix' => ['phosphor-film', '/ui/icons/iconify/phosphor/film'],
            'invalid self hosted' => ['sh-../bad', 'fa-solid fa-file'],
            'invalid iconify' => ['ti-../bad', 'fa-solid fa-file'],
        ];
    }

    /** Decoration previews use the same icon HTML as media rows. */
    #[DataProvider('iconSpecs')]
    public function testDecorationIconSpecsRenderTheExpectedHtml(string $spec, string $expected): void
    {
        $controller = $this->service(MediaTableController::class);
        $method = new \ReflectionMethod(MediaTableController::class, 'renderDecoIcon');
        self::assertSame($expected, $method->invoke($controller, $spec));
        $response = $controller->styleDecoPreview(new Request('GET', '/partials/style-deco-preview', ['icon' => $spec]));
        self::assertStringContainsString($expected, $response->getBody());
    }

    /** @return array<string, array{string, string}> */
    public static function iconSpecs(): array
    {
        return \Tests\Unit\Web\Presenters\MediaRowPresenterTest::iconSpecs();
    }

    /** A deleted file's refresh answers no row while a live file still answers its own. */
    public function testSingleRowRefreshHidesSoftDeletedFiles(): void
    {
        $controller = $this->service(MediaTableController::class);
        $removed = $controller->gridRow($this->request()->withRouteParams(['id' => (string) $this->ids['Removed.mkv']]));
        self::assertSame(200, $removed->getStatusCode());
        self::assertNull($this->gridRowAnswer($removed)['row']);

        $live = $controller->gridRow($this->request()->withRouteParams(['id' => (string) $this->ids['Alpha one.mkv']]));
        self::assertSame(200, $live->getStatusCode());
        self::assertStringContainsString('Alpha one.mkv', implode('', ($this->gridRowAnswer($live)['row'] ?? self::fail('The live file must answer its row.'))['cells']));
    }

    /** Empty decoration renders the empty marker. An unsupported icon keeps the text. */
    public function testEmptyAndUnknownDecorationPreviews(): void
    {
        $controller = $this->service(MediaTableController::class);
        $empty = $controller->styleDecoPreview(new Request('GET', '/partials/style-deco-preview'));
        $unknown = $controller->styleDecoPreview(new Request('GET', '/partials/style-deco-preview', ['icon' => 'unknown', 'iconOnly' => '1']));
        self::assertSame([200, '<span class="style-deco-empty">&mdash;</span>', 200, '<span class="style-deco" style="">Value</span>'], [
            $empty->getStatusCode(), $empty->getBody(), $unknown->getStatusCode(), $unknown->getBody(),
        ]);
    }

    /** Decoration colors and text appear together when the icon does not replace the value. */
    public function testDecorationColorsAndVisibleValue(): void
    {
        $response = $this->service(MediaTableController::class)->styleDecoPreview(new Request('GET', '/partials/style-deco-preview', [
            'icon' => ' fa-film ', 'iconColor' => ' #112233 ', 'borderColor' => ' style-blue ',
            'fillColor' => ' #ffffff ', 'textColor' => ' #000000 ',
        ]));
        self::assertSame([200,
            '<span class="style-deco" style="--style-deco-icon-color:#112233;--style-deco-border-color:var(--style-blue);--style-deco-fill-color:#ffffff;--style-deco-fill-ink:#000000;--style-deco-text-color:#000000" data-style-border="true" data-style-fill="true"><span class="style-deco-icon-wrap"><i class="fa-solid fa-film" aria-hidden="true"></i></span><span class="style-deco-text">Value</span></span>',
        ], [$response->getStatusCode(), $response->getBody()]);
    }

    /** A title's detail reads its media type from the library that holds its stored Unicode path. */
    public function testTitleDetailResolvesItsLibraryMediaType(): void
    {
        $path = $this->otherLibrary . '/Café Show';
        $this->insert('INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', [
            'Café Show', $path, 'movie', '2026-01-01', '2026-01-01',
        ]);
        $detail = $this->value($this->service(MediaTableService::class)->fetchTitleDetail($this->db->lastInsertRowID()));
        self::assertSame(['series', 'series'], [$detail['media_type'], $detail['kind']]);
    }

    /**
     * The title page opens on the folder the title holds now, with no redirect. The name segment
     * is ignored, so a link whose title was renamed still opens it.
     */
    public function testTheTitlePageOpensOnTheTitlesStoredFolder(): void
    {
        $path = $this->otherLibrary . '/Café Show';
        $this->insert('INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', [
            'Café Show', $path, 'movie', '2026-01-01', '2026-01-01',
        ]);
        $id = $this->db->lastInsertRowID();
        $request = new Request('GET', '/media/title/' . $id . '/an-old-name', [], [], [], ['id' => (string) $id, 'name' => 'an-old-name']);

        $response = $this->service(MediaTableController::class)->titlePage($request);
        $body = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('Location', $response->getHeaders());
        self::assertStringContainsString('value="' . $id . '"', $body);
        self::assertStringContainsString('data-title-name="Café Show"', $body);
        self::assertStringContainsString('data-title-path="' . htmlspecialchars($path, ENT_QUOTES) . '"', $body);
        self::assertStringContainsString('titleGone: false', $body);
        self::assertStringContainsString('<title>Café Show - ', $body, 'The tab names the title, not its folder.');
    }

    /**
     * A table fetch for a title lists its folder and names the folder it resolved to, so a tab
     * follows a title that moved while it was open. The file the link selects is highlighted.
     */
    public function testATitleFetchFollowsTheTitleAndSelectsItsFile(): void
    {
        $this->insert('INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', [
            'Beta', $this->library . '/Elsewhere', 'movie', '2026-01-01', '2026-01-01',
        ]);
        $id = $this->db->lastInsertRowID();
        $this->insert('UPDATE media_titles SET title_path = ? WHERE id = ?', [$this->library . '/Nested', $id]);
        $fileId = $this->ids['Beta café.mkv'];

        $response = $this->service(MediaTableController::class)->index($this->request([
            'title_id' => (string) $id, 'path' => $this->library . '/Elsewhere', 'select_file' => (string) $fileId,
        ], ['HX-Request' => 'true']));
        $headers = $response->getHeaders();

        self::assertSame(
            ['id' => $id, 'name' => 'Beta', 'path' => $this->library . '/Nested', 'crumb' => 'Beta'],
            json_decode($headers['X-Media-Table-Title-Place'] ?? 'null', true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            ['filename' => 'Beta café.mkv', 'fullPath' => $this->library . '/Nested/Beta café.mkv', 'dirPath' => $this->library . '/Nested', 'fileId' => $fileId],
            json_decode($headers['X-Media-Table-Pending-File-Highlight'] ?? 'null', true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame('1', $headers['X-Media-Table-Row-Count'] ?? null);
    }

    /** A file outside the title's folder selects nothing, and a gone title names id 0. */
    public function testATitleFetchIgnoresAForeignFileAndReportsAGoneTitle(): void
    {
        $this->insert('INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', [
            'Beta', $this->library . '/Nested', 'movie', '2026-01-01', '2026-01-01',
        ]);
        $controller = $this->service(MediaTableController::class);

        $foreign = $controller->index($this->request([
            'title_id' => (string) $this->db->lastInsertRowID(), 'select_file' => (string) $this->ids['Zulu.mkv'],
        ], ['HX-Request' => 'true']));
        $gone = $controller->index($this->request(['title_id' => '99999'], ['HX-Request' => 'true']));

        self::assertArrayNotHasKey('X-Media-Table-Pending-File-Highlight', $foreign->getHeaders());
        self::assertSame(['id' => 0], json_decode($gone->getHeaders()['X-Media-Table-Title-Place'] ?? 'null', true, 512, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('X-Media-Table-Title-Place', $controller->index($this->request([], ['HX-Request' => 'true']))->getHeaders());
    }

    /** A title page whose title is gone renders the browser with no place and says so. */
    public function testAGoneTitleRendersTheBrowserAndSaysSo(): void
    {
        $response = $this->service(MediaTableController::class)->index($this->request(['title_id' => 99999]));
        self::assertSame([200, true, true, false, true], [
            $response->getStatusCode(), str_contains($response->getBody(), '<!doctype html>'),
            str_contains($response->getBody(), 'Alpha one.mkv'), isset($response->getHeaders()['Location']),
            str_contains($response->getBody(), 'titleGone: true'),
        ]);
    }

    /**
     * Gives two folders titles, with an entry of the given name each.
     *
     * @return array{nested: int, root: int} the titles' ids
     */
    private function seedTitles(): array
    {
        $ids = ['nested' => 0, 'root' => 0];
        foreach (['nested' => ['Beta Title', $this->library . '/Nested', 'Beta café.mkv'], 'root' => ['Alpha Title', $this->library . '/Alpha', 'Alpha two.mkv']] as $key => [$title, $path, $file]) {
            if ($key === 'root') {
                $this->seedFile('Alpha/Alpha two.mkv', $this->library, $this->libraryId, 250);
                $this->seedFile('Alpha/Alpha small.mkv', $this->library, $this->libraryId, 50);
            }
            $this->insert('INSERT INTO media_titles (title, title_path, kind, release_year, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [$title, $path, 'movie', 2001, '2026-01-01', '2026-01-01']);
            $ids[$key] = $this->db->lastInsertRowID();
            $this->insert('INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES (?, ?, ?)', [$ids[$key], '2026-01-01', '2026-01-01']);
            $item = $this->db->lastInsertRowID();
            foreach ($key === 'root' ? [$file, 'Alpha small.mkv'] : [$file] as $name) {
                $this->insert('UPDATE media_files SET media_item_id = ? WHERE id = ?', [$item, $this->ids[$name]]);
            }
        }

        return $ids;
    }

    /**
     * One block of the grid as `GET /ui/media/rows` answers it.
     *
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function gridBlock(array $query): array
    {
        $response = $this->service(MediaTableController::class)->rows($this->request($query));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return $this->namedValues($this->json($response)['data']);
    }

    /** The Posters view shows a title once, with its matching files of all its files, in the order it sorts by. */
    public function testThePostersViewShowsEachTitleOnce(): void
    {
        $ids = $this->seedTitles();

        $all = $this->gridBlock(['view' => 'posters']);
        $filtered = $this->gridBlock(['view' => 'posters', 'posters_sort' => 'file.filename', 'posters_dir' => 'desc', 'temp_filters' => '[{"source":"file","field":"file_size","operator":"gte","values":["200"]}]']);
        $attrs = fn(array $block): array => array_map(fn(mixed $row): array => array_intersect_key($this->namedValues($this->namedValues($row)['attrs']), array_flip(['title_id', 'label', 'match_count', 'file_count', 'year'])), $this->arrayValue($block['rows']));

        self::assertSame([
            ['label' => 'Alpha Title', 'file_count' => 2, 'match_count' => 2, 'title_id' => $ids['root'], 'year' => 2001],
            ['label' => 'Beta Title', 'file_count' => 1, 'match_count' => 1, 'title_id' => $ids['nested'], 'year' => 2001],
        ], $attrs($all));
        self::assertSame([
            ['label' => 'Beta Title', 'file_count' => 1, 'match_count' => 1, 'title_id' => $ids['nested'], 'year' => 2001],
            ['label' => 'Alpha Title', 'file_count' => 2, 'match_count' => 1, 'title_id' => $ids['root'], 'year' => 2001],
        ], $attrs($filtered));
        self::assertSame([2, 3], [$all['total_rows'], $all['total_files']]);
        self::assertSame($this->library . '/Alpha', $this->namedValues($this->arrayValue($all['rows'])[0])['id'], 'A card is a folder row whose path is its title\'s folder.');
    }

    /**
     * The Posters view's headers are its five fixed columns, then its column preset's, and a name no
     * title sorts by cannot be pressed.
     */
    public function testTheStripIsTheFixedColumnsThenTheColumnPreset(): void
    {
        $this->seedTitles();
        $draft = ['column_draft' => '__none__:file.filename,audio.format,file.file_path'];
        $page = $this->service(MediaTableController::class)->index($this->request(['view' => 'posters', 'posters_column_preset_id' => '__posters__'] + $draft, ['HX-Request' => 'true']))->getBody();

        preg_match_all('/data-column-key="[^"]+"\s+data-column-label="([^"]+)"/', $page, $headers);
        self::assertSame(['Title', 'Year', 'Date Added', 'File Count', 'Total Size', 'Format', 'File Path'], $headers[1]);
        self::assertSame(5, substr_count($page, 'data-posters-fixed="1"'));

        self::assertSame(1, preg_match_all('/data-column-key="file\.filename"\s+data-column-label="Title"\s+data-posters-fixed="1"\s+aria-sort="ascending"/', $page));
        self::assertSame(1, preg_match('/aria-disabled="true"\s+data-tooltip="File Path differs from file to file"/', $page));
        self::assertSame(6, substr_count($page, 'data-action="posters-view.sort"'));
        self::assertStringContainsString('data-column-preset-id="__none__"', $page, 'The Titles preset, which is gone, reads as the default.');
        self::assertStringNotContainsString('data-sort-key', $page, 'No header of files is drawn.');

        $inside = $this->service(MediaTableController::class)->index($this->request(['view' => 'posters', 'path' => $this->library . '/Alpha'] + $draft, ['HX-Request' => 'true']))->getBody();
        self::assertStringContainsString('data-column-preset-id="__none__"', $inside);
        self::assertStringNotContainsString('posters-head', $inside);
    }

    /** A table request for a slow sort names the column, and answers once its values are read. */
    public function testASlowSortIsReadByARequestOfItsOwn(): void
    {
        $this->seedTitles();
        $controller = $this->service(MediaTableController::class);
        $query = ['view' => 'posters', 'posters_sort' => 'general.format', 'column_draft' => '__none__:file.filename,general.format'];

        foreach (['HX-Request' => 'true', 'Accept' => 'application/json'] as $header => $value) {
            $pending = $controller->index($this->request($query, [$header => $value]));
            self::assertSame(['1', ''], [$pending->getHeaders()['X-Table-Sort-Pending'] ?? '', $pending->getBody()], $header);
        }
        $page = $controller->index($this->request($query))->getBody();
        self::assertStringContainsString('deferInitialTableFetch: true', $page, 'A page is drawn without its rows.');
        self::assertStringContainsString('showsTitles: true', $page);

        $prepared = fn(array $of, string $ticket): mixed => $this->json($controller->prepareTableSort($this->request($this->stringValues($of) + $query, body: ['ticket' => $ticket])));
        self::assertSame(['ok' => true, 'state' => 'ready'], $prepared([], 'ticket'));
        self::assertStringContainsString('data-posters-sort="general.format"', $controller->index($this->request($query, ['HX-Request' => 'true']))->getBody());

        $another = ['posters_sort' => 'calc_audio.language_count', 'column_draft' => '__none__:calc_audio.language_count'];
        $controller->endTableSort($this->request(body: ['ticket' => 'other']));
        self::assertSame(['ok' => true, 'state' => 'ended'], $prepared($another, 'other'));
        self::assertSame(['ok' => true, 'state' => 'ready'], $prepared(['posters_sort' => 'file.filename'], 'quick'));
        self::assertSame(400, $controller->prepareTableSort($this->request($query))->getStatusCode());
    }

    /** Folder view opens with the folders by name, and a column it names orders them with their files. */
    public function testAColumnOrdersTheFoldersOfFolderView(): void
    {
        $this->seedTitles();
        $query = ['view' => 'folder', 'sort' => 'file.file_size', 'dir' => 'asc'];
        $folders = fn(array $more): array => array_values(array_map(
            fn(mixed $row): string => basename(Cast::toString($this->namedValues($row)['id'])),
            array_filter($this->arrayValue($this->gridBlock($this->stringValues($more) + $query)['rows']), fn(mixed $row): bool => $this->namedValues($row)['kind'] === 'folder'),
        ));
        $byName = $folders([]);
        $bySize = $folders(['folder_sort' => 'file.file_size']);
        $bySizeDown = $folders(['folder_sort' => 'file.file_size', 'folder_dir' => 'desc']);

        self::assertNotSame($byName, $bySize);
        self::assertSame(array_reverse($bySize), $bySizeDown);
        self::assertSame($byName, $folders(['folder_sort' => 'file.filename']), 'A folder has no one filename.');
        self::assertSame($byName, $folders(['folder_sort' => 'audio.format']), 'A column the headers do not show orders nothing.');
        $flat = $this->gridBlock(['view' => 'flat', 'folder_sort' => 'file.file_size', 'sort' => 'file.file_size', 'dir' => 'asc']);
        self::assertSame($this->gridBlock(['view' => 'flat', 'sort' => 'file.file_size', 'dir' => 'asc'])['rows'], $flat['rows']);

        $page = $this->service(MediaTableController::class)->index($this->request($query + ['folder_sort' => 'file.file_size'], ['HX-Request' => 'true']))->getBody();
        self::assertStringContainsString('data-folder-sort="file.file_size" data-folder-dir="asc"', $page);
        self::assertStringContainsString('data-folder-sort-label="File Size"', $page);
    }

    /** The folders' rows show what the files they list share, a filter's alone, with their own total. */
    public function testFoldersShowWhatTheirFilesShare(): void
    {
        $this->seedTitles();
        $read = function (array $query): array {
            $answer = $this->json($this->service(MediaTableController::class)->folderValues($this->request($this->stringValues($query) + ['view' => 'folder'], body: ['folders' => (string) json_encode([$this->library . '/Alpha', $this->library . '/Nowhere'])])));
            $cells = [];
            foreach ($this->arrayValue($this->namedValues($this->namedValues($answer)['data'])['folders']) as $folder) {
                $named = $this->namedValues($folder);
                $cells[basename(Cast::toString($named['path']))] = array_map(static fn(mixed $html): string => trim(strip_tags(Cast::toString($html))), $this->namedValues($named['cells']));
            }

            return $cells;
        };
        $all = $read([]);
        self::assertSame(['Alpha'], array_keys($all), 'A folder the table does not list has no row to show.');
        self::assertSame('2001', $all['Alpha']['title.release_year']);
        self::assertArrayNotHasKey('file.file_type', $all['Alpha'], 'A folder row says Folder in the File Type column, not a type its files share.');
        self::assertArrayNotHasKey('file.filename', $all['Alpha']);

        $some = $read(['temp_filters' => '[{"source":"file","field":"file_size","operator":"gte","values":["200"]}]']);
        self::assertNotSame($all['Alpha']['file.file_size'], $some['Alpha']['file.file_size'], 'The total is of the files the filter shows.');
    }

    /**
     * A folder's values take the person's styles as a file's do. A rule that reads a file beyond
     * the value marks the value only when it marks every file that holds it: each counted file of
     * a shared value, the newest file of a newest date, and the files a total adds up.
     */
    public function testAFoldersValuesTakeTheStylesEveryFileHoldingThemTakes(): void
    {
        $this->seedTitles();
        // Alpha two.mkv, the file the folder's row is drawn from, is the older and the larger.
        $this->insert('UPDATE media_files SET file_mtime = ? WHERE id = ?', [(int) strtotime('2025-01-01 12:00 UTC'), $this->ids['Alpha two.mkv']]);
        $this->insert('UPDATE media_files SET file_mtime = ? WHERE id = ?', [(int) strtotime('2026-07-01 12:00 UTC'), $this->ids['Alpha small.mkv']]);
        $style = static fn(string $field, string $operator, array $values, array $decoration, array $when = []): array => [
            'id' => $field, 'enabled' => true, 'columns' => [['source' => 'file', 'field' => $field]], 'operator' => $operator, 'values' => $values,
            'when' => $when, 'decoration' => $decoration,
        ];
        $when = static fn(string $least): array => [['source' => 'file', 'field' => 'file_size', 'operator' => 'gte', 'values' => [$least]]];
        $presets = [
            'plain' => [$style('file_extension', 'eq', ['avi'], ['textColor' => 'style-red'])],
            'looks' => [$style('file_extension', 'eq', ['mkv'], ['textColor' => 'style-red']), $style('file_size', 'gte', ['200'], ['fillColor' => 'style-blue']), $style('file_mtime', 'gte', ['2026-06-01'], ['icon' => 'fa-star'])],
            'some' => [$style('file_extension', 'eq', ['mkv'], ['icon' => 'fa-star'], $when('200'))],
            'each' => [$style('file_extension', 'eq', ['mkv'], ['icon' => 'fa-star'], $when('10'))],
            'total' => [$style('file_size', 'gte', ['1'], ['icon' => 'fa-star'], $when('200'))],
        ];
        // Every preset is saved before the first request, which reads the list once.
        $ids = [];
        foreach ($presets as $name => $styles) {
            $this->insert('INSERT INTO ui_presets (kind, name, config_json) VALUES (?, ?, ?)', ['style', 'Styles ' . $name, json_encode(['version' => 2, 'styles' => $styles], JSON_THROW_ON_ERROR)]);
            $ids[$name] = (string) $this->db->lastInsertRowID();
        }
        $cells = function (string $preset) use ($ids): array {
            $query = ['view' => 'folder', 'style_preset_ids' => $ids[$preset], 'column_draft' => '__none__:file.filename,file.file_extension,file.file_size,file.file_mtime'];
            $answer = $this->json($this->service(MediaTableController::class)->folderValues($this->request($query, body: ['folders' => (string) json_encode([$this->library . '/Alpha'])])));
            $folder = $this->namedValues($this->arrayValue($this->namedValues($this->namedValues($answer)['data'])['folders'])[0]);

            return array_map(Cast::toString(...), $this->namedValues($folder['cells']));
        };
        $styled = static fn(string $html): bool => str_contains($html, 'style-deco');

        self::assertFalse($styled($cells('plain')['file.file_extension']));
        $looks = $cells('looks');
        self::assertStringContainsString('--style-deco-text-color', $looks['file.file_extension'], 'A style that colors the text colors a shared value.');
        self::assertStringContainsString('data-style-fill="true"', $looks['file.file_size'], 'The total of 300 bytes reads as 300 bytes.');
        self::assertStringContainsString('fa-star', $looks['file.file_mtime'], 'The newest date, after June 1, is that of Alpha small.mkv.');
        self::assertFalse($styled($cells('some')['file.file_extension']), 'Alpha small.mkv is under 200 bytes, so the files differ in the look.');
        self::assertStringContainsString('fa-star', $cells('each')['file.file_extension']);
        self::assertFalse($styled($cells('total')['file.file_size']), 'The total adds up Alpha small.mkv too.');
    }

    /**
     * An Only When on Total Size reads the folder's media files, as on Total Duration, so a
     * subtitle beside them leaves the mark alone. The total still adds up the subtitle. A folder
     * that holds no media file reads every file it lists.
     */
    public function testAnOnlyWhenOnTotalSizeReadsTheMediaFiles(): void
    {
        $this->seedTitles();
        $this->seedFile('Alpha/Alpha two.en.srt', $this->library, $this->libraryId, 7);
        $this->insert('UPDATE media_files SET file_extension = ? WHERE id = ?', ['srt', $this->ids['Alpha two.en.srt']]);
        $this->seedFile('Subs/Only.en.srt', $this->library, $this->libraryId, 9);
        $this->insert('UPDATE media_files SET file_extension = ? WHERE id = ?', ['srt', $this->ids['Only.en.srt']]);
        $style = static fn(string $extension): array => [
            'id' => 'total_' . $extension, 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'file_size']], 'operator' => 'gte', 'values' => ['1'],
            'when' => [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => [$extension]]], 'decoration' => ['icon' => 'fa-star'],
        ];
        $ids = [];
        foreach (['mkv', 'srt'] as $extension) {
            $this->insert('INSERT INTO ui_presets (kind, name, config_json) VALUES (?, ?, ?)', ['style', 'Total when ' . $extension, json_encode(['version' => 2, 'styles' => [$style($extension)]], JSON_THROW_ON_ERROR)]);
            $ids[$extension] = (string) $this->db->lastInsertRowID();
        }
        $cells = function (string $extension) use ($ids): array {
            $query = ['view' => 'folder', 'style_preset_ids' => $ids[$extension], 'column_draft' => '__none__:file.filename,file.file_size'];
            $answer = $this->json($this->service(MediaTableController::class)->folderValues($this->request($query, body: ['folders' => (string) json_encode([$this->library . '/Alpha', $this->library . '/Subs'])])));
            $found = [];
            foreach ($this->arrayValue($this->namedValues($this->namedValues($answer)['data'])['folders']) as $folder) {
                $named = $this->namedValues($folder);
                $found[basename(Cast::toString($named['path']))] = Cast::toString($this->namedValues($named['cells'])['file.file_size']);
            }

            return $found;
        };
        $mkv = $cells('mkv');
        self::assertStringContainsString('fa-star', $mkv['Alpha'], 'Both media files are mkv; the subtitle has no say.');
        self::assertStringContainsString('307', strip_tags($mkv['Alpha']), 'The total adds up the subtitle.');
        self::assertStringNotContainsString('fa-star', $mkv['Subs'], 'A folder of subtitles has no mkv.');
        $srt = $cells('srt');
        self::assertStringNotContainsString('fa-star', $srt['Alpha'], 'The media files are not srt.');
        self::assertStringContainsString('fa-star', $srt['Subs'], 'A folder with no media file reads every file it lists.');
    }

    /** The footer's link lists the files no card counts, in the same folder, libraries, and filter. */
    public function testTheFootersLinkListsTheFilesInNoTitle(): void
    {
        $this->seedTitles();
        $query = ['view' => 'posters', 'temp_filters' => '[{"source":"file","field":"file_size","operator":"gte","values":["200"]}]'];
        $page = $this->service(MediaTableController::class)->index($this->request($query, ['HX-Request' => 'true']))->getBody();

        self::assertSame(1, preg_match('/data-action="posters-view\.untitled" href="\/media\?([^"]*)">1 file in no title</', $page, $found));
        parse_str(htmlspecialchars_decode($found[1] ?? ''), $linked);
        $strings = array_filter($linked, is_string(...));
        $rows = $this->namedValues($this->value($this->service(MediaTableService::class)->fetchRows(MediaQueryState::fromRequest($this->request($this->stringValues($strings))))));
        self::assertSame(['Zulu.mkv'], $this->filenames($rows['rows']), 'Alpha one.mkv is in no title too, and the filter leaves it out.');
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<string, string>
     */
    private function stringValues(array $values): array
    {
        $named = [];
        foreach ($values as $key => $value) {
            $named[(string) $key] = Cast::toString($value);
        }

        return $named;
    }

    /** Inside a title the Posters view shows the title's files as Folder view does, and stays the chosen view. */
    public function testInsideATitleThePostersViewShowsItsFilesAsFolderViewDoes(): void
    {
        $this->seedTitles();

        foreach (['/Alpha', '/Alpha/'] as $path) {
            $inside = $this->gridBlock(['view' => 'posters', 'path' => $this->library . $path]);
            $folder = $this->gridBlock(['view' => 'folder', 'path' => $this->library . $path]);
            self::assertSame($folder['rows'], $inside['rows'], $path);
        }
        $page = $this->service(MediaTableController::class)->index($this->request(['view' => 'posters', 'path' => $this->library . '/Alpha'], ['HX-Request' => 'true']))->getBody();
        self::assertStringContainsString('data-view="folder"', $page);
        self::assertMatchesRegularExpression('/value="posters"/', $this->service(MediaTableController::class)->index($this->request(['view' => 'posters', 'path' => $this->library . '/Alpha']))->getBody());
    }

    /** A title kept as one loose file opens on that file, through its own place. */
    public function testALooseFilesTitleOpensOnItsFile(): void
    {
        $this->seedTitles();
        $this->insert('INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', ['Zulu', $this->library . '/Zulu.mkv', 'movie', '2026-01-01', '2026-01-01']);
        $titleId = $this->db->lastInsertRowID();
        $this->insert('INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES (?, ?, ?)', [$titleId, '2026-01-01', '2026-01-01']);
        $this->insert('UPDATE media_files SET media_item_id = ? WHERE id = ?', [$this->db->lastInsertRowID(), $this->ids['Zulu.mkv']]);

        $page = $this->service(MediaTableController::class)->index($this->request(['view' => 'posters', 'title_id' => (string) $titleId], ['HX-Request' => 'true']))->getBody();

        self::assertStringContainsString('data-view="folder"', $page);
        self::assertStringContainsString('Zulu.mkv', $page);
        self::assertStringNotContainsString('Alpha two.mkv', $page);
        self::assertStringContainsString('"loose":true', (string) json_encode($this->gridBlock(['view' => 'posters'])));
    }

    /** A library's own folder shows titles, though a title kept loose in it has that folder as its own. */
    public function testALibrarysOwnFolderShowsTitles(): void
    {
        $this->seedTitles();
        $this->insert('INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', ['Loose', $this->library, 'movie', '2026-01-01', '2026-01-01']);

        $block = $this->gridBlock(['view' => 'posters', 'path' => $this->library]);

        self::assertSame(['Alpha Title', 'Beta Title'], array_map(fn(mixed $row): mixed => $this->namedValues($this->namedValues($row)['attrs'])['label'], $this->arrayValue($block['rows'])));
    }

    /** A task, Trash, a copy, and an export on selected titles reach the files Folder view's folders reach, the filter's alone. */
    public function testSelectedTitlesReachWhatTheirFoldersReachInFolderView(): void
    {
        $this->seedTitles();
        $rules = [['source' => 'file', 'field' => 'file_size', 'operator' => 'gte', 'values' => ['200']]];

        $titles = $this->filesActedOn($rules, more: ['view' => 'posters']);
        $folders = $this->filesActedOn($rules, more: ['view' => 'folder']);
        unset($titles['table'], $folders['table']);

        self::assertSame($folders, $titles);
        self::assertNotContains($this->ids['Alpha small.mkv'], $titles['run task, selection']);
        self::assertContains($this->ids['Alpha two.mkv'], $titles['run task, selection']);
    }

    /** A card's poster is a source's own, then a usable provider's, and none is asked for when neither can hold one. */
    public function testACardsPosterComesFromASourceThenFromAUsableProvider(): void
    {
        $ids = $this->seedTitles();
        $poster = fn(): array => array_map(fn(mixed $row): mixed => $this->namedValues($this->namedValues($row)['attrs'])['poster'], $this->arrayValue($this->gridBlock(['view' => 'posters'])['rows']));
        self::assertSame(['', ''], $poster());

        $this->insert("INSERT INTO connections (config_key, type, name, created_at, updated_at) VALUES ('tmdb-test', 'tmdb', 'TMDB', ?, ?)", ['2026-01-01', '2026-01-01']);
        $this->insert('INSERT INTO metadataprovider_titles (connection_id, media_title_id, service, provider_id, match_kind, poster_path, artwork_flags, fetched_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $this->db->lastInsertRowID(), $ids['nested'], 'tmdb', '7', 'search', '/p.jpg', 1, '2026-01-01 00:00:00', '2026-01-01', '2026-01-01',
        ]);
        self::assertSame(['', ''], $poster(), 'A provider no connection can use holds no poster to show.');

        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM metadataprovider_titles'));
        $connection = new Connection('tmdb-test', 'TMDB', 'tmdb', true, 'api.example', 443, true, '', 'a key of a test', '');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => $key === 'tmdb-test' ? $connection : null);
        $sources = $this->service(ArtworkSourceRepository::class);
        $order = $this->service(TitleSourceOrder::class);
        $providers = new ProviderArtworkSources($sources, $registry, $order);
        $titles = new TitleCards(
            $this->service(TitleCardRepository::class),
            $this->service(LibraryRepository::class),
            new TitleArtworkUrls($this->service(ArtworkProxyUrlBuilder::class), new TitleArtworkFactsReader($sources, $providers, $order), $sources, $providers, $this->service(CachedTitleArtwork::class)),
            $this->service(TitleSortValues::class),
            $this->service(ResultHandler::class),
        );
        $rows = $this->arrayValue($this->namedValues($this->value($titles->page(MediaQueryState::fromRequest($this->request(['view' => 'posters'])))))['rows']);
        $shown = array_map(fn(mixed $row): array => array_intersect_key($this->namedValues($row), ['poster' => 1, 'poster_held' => 1]), $rows);
        self::assertSame(['poster' => '', 'poster_held' => false], $shown[0]);
        self::assertStringContainsString('/media/' . $ids['nested'] . '/artwork?type=poster', Cast::toString($shown[1]['poster'] ?? ''));
    }

    /** The page is told which title each file of a task belongs to, and a file of none has no entry. */
    public function testFilesOfATaskNameTheirTitlesFolders(): void
    {
        $this->seedTitles();
        $controller = $this->service(MediaTableController::class);

        $answer = $this->json($controller->titleFolders($this->request([], [], ['files' => [$this->ids['Alpha two.mkv'], $this->ids['Zulu.mkv'], 99999]])));
        $none = $controller->titleFolders($this->request([], [], ['files' => [$this->ids['Zulu.mkv']]]));
        $tooMany = $controller->titleFolders($this->request([], [], ['files' => range(1, 50_000)]));

        self::assertSame(['folders' => [(string) $this->ids['Alpha two.mkv'] => $this->library . '/Alpha']], $answer['data']);
        self::assertStringContainsString('"folders":{}', $none->getBody());
        self::assertSame(422, $tooMany->getStatusCode());
    }

    /**
     * A media manager column is read per file, by the file's own manager. While Sonarr's key is
     * blank and Radarr's is set, a filter on the column finds Radarr's movie and none of Sonarr's
     * episodes, a style marks the movie and not the episode, and both notices name Sonarr.
     */
    public function testAMediaManagerColumnIsReadByEachFilesOwnManager(): void
    {
        $this->value($this->service(LibrariesAndConnectionsSave::class)->saveConnections([
            'radarr' => ['name' => 'Radarr', 'type' => 'radarr', 'address' => 'localhost', 'api_key' => 'a key of a test'],
            'sonarr' => ['name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'localhost', 'api_key' => ''],
        ]));
        foreach (['Alpha one.mkv' => 'radarr', 'Zulu.mkv' => 'sonarr'] as $file => $manager) {
            $this->insert('INSERT INTO media_titles (title, title_path, kind, release_year, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [$file, $this->library . '/' . $file, $manager === 'radarr' ? 'movie' : 'series', 2001, '2026-01-01', '2026-01-01']);
            $title = $this->db->lastInsertRowID();
            $this->insert('INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES (?, ?, ?)', [$title, '2026-01-01', '2026-01-01']);
            $this->insert('UPDATE media_files SET media_item_id = ? WHERE id = ?', [$this->db->lastInsertRowID(), $this->ids[$file]]);
            $connection = (int) $this->db->querySingle("SELECT id FROM connections WHERE config_key = '" . $manager . "'");
            self::assertGreaterThan(0, $connection);
            $this->insert('INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, title, year, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$title, $connection, $manager, '7', 'Stored ' . $manager, 2001, '2026-01-01', '2026-01-01']);
        }
        // Every preset is saved before the first request, which reads the list once.
        $this->insert('INSERT INTO ui_presets (kind, name, config_json) VALUES (?, ?, ?)', ['style', 'Stored manager titles', json_encode(['version' => 2, 'styles' => [[
            'id' => 'manager_title', 'enabled' => true, 'columns' => [['source' => 'mediamanager_title', 'field' => 'title']], 'operator' => 'is_not_null', 'values' => [],
            'when' => [], 'decoration' => ['icon' => 'fa-star'],
        ]]], JSON_THROW_ON_ERROR)]);
        $styled = ['style_preset_ids' => (string) $this->db->lastInsertRowID(), 'column_draft' => '__none__:file.filename,mediamanager_title.title'];
        $alpha = $this->ids['Alpha one.mkv'];
        $others = array_values(array_intersect_key($this->ids, array_flip(['Beta café.mkv'])));

        foreach ([
            [['source' => 'mediamanager_title', 'field' => 'year', 'operator' => 'eq', 'values' => ['2001']], [$alpha]],
            [['source' => 'mediamanager_title', 'field' => 'title', 'operator' => 'is_not_null', 'values' => []], [$alpha]],
            [['source' => 'mediamanager_title', 'field' => 'title', 'operator' => 'is_null', 'values' => []], $others],
            [['source' => 'mediamanager_title', 'field' => 'title', 'operator' => 'neq', 'values' => ['Nothing']], [$alpha, ...$others]],
            [['source' => 'mediamanager_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['linked']], [$alpha]],
        ] as [$rule, $expected]) {
            sort($expected);
            $found = $this->filesActedOn([$rule], true);
            self::assertSame(array_fill_keys(array_keys($found), $expected), $found, (string) json_encode($rule));
        }
        $or = $this->filesActedOn([
            ['source' => 'mediamanager_title', 'field' => 'year', 'operator' => 'eq', 'values' => ['2001'], 'connector' => 'or'],
            ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['Zulu.mkv']],
        ]);
        $both = [$alpha, $this->ids['Zulu.mkv']];
        sort($both);
        self::assertSame(array_fill_keys(array_keys($or), $both), $or, 'The other group of an OR still finds the episode.');

        $controller = $this->service(MediaTableController::class);
        $filtered = $controller->index($this->request($this->presetQuery([['source' => 'mediamanager_title', 'field' => 'year', 'operator' => 'eq', 'values' => ['2001']]])));
        self::assertMatchesRegularExpression('/data-filter-notice>.*' . preg_quote('Not connected: Sonarr. The filter\'s conditions on the media manager columns match none of its files.', '/') . '\s*</s', self::readable($filtered));

        $query = $styled;
        $marked = [];
        foreach ($this->arrayValue($this->gridBlock($query)['rows']) as $row) {
            $html = (string) json_encode($row);
            if (str_contains($html, 'Stored ')) {
                $marked[str_contains($html, 'Stored radarr') ? 'radarr' : 'sonarr'] = str_contains($html, 'fa-star');
            }
        }
        self::assertSame(['radarr' => true, 'sonarr' => false], $marked + [], 'The movie is marked and the episode shows its stored title unmarked.');
        foreach ([[], ['HX-Request' => 'true']] as $headers) {
            $page = $controller->index($this->request($query, $headers));
            self::assertMatchesRegularExpression('/data-style-notice>.*' . preg_quote('Not connected: Sonarr. The styles on the media manager columns mark none of its files.', '/') . '\s*</s', self::readable($page));
        }
        self::assertStringNotContainsString('data-style-notice', $controller->index($this->request(['style_preset_ids' => $query['style_preset_ids'], 'column_draft' => '__none__:file.filename']))->getBody());

        // With both, one notice names the manager once and says what the filter and the styles miss.
        $both = $styled + $this->presetQuery([['source' => 'mediamanager_title', 'field' => 'year', 'operator' => 'eq', 'values' => ['2001']]]);
        foreach ([[], ['HX-Request' => 'true']] as $headers) {
            $page = self::readable($controller->index($this->request($both, $headers)));
            self::assertMatchesRegularExpression('/data-filter-notice>.*' . preg_quote('Not connected: Sonarr. The filter\'s conditions on the media manager columns match none of its files, and the styles on those columns mark none of them.', '/') . '\s*</s', $page);
            self::assertStringNotContainsString('data-style-notice', $page, 'The styles\' notice showed beside the joined one.');
            self::assertSame(1, substr_count($page, 'Not connected: Sonarr.'), 'The manager was named twice.');
        }
    }
}
