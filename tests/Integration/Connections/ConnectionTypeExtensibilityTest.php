<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\ConnectionProbe;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Kernel\Bootstrap;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Scanner\NullRowUpdatePublisher;
use App\Library\Scanner\NullScanProgressListener;
use App\Library\Scanner\Parallel\EnrichmentLane;
use App\Library\Scanner\Parallel\EnrichmentLaneRunner;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\Scanner\ScanEnrichmentRunner;
use App\Library\Scanner\ScanProgressReporterFactory;
use App\Library\Scanner\ScanState;
use App\Library\Services\LibrariesAndConnectionsImport;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\MediaServer\MediaServerService;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Controllers\ConnectionsController;
use App\Web\Http\Request;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Templating\ViewRenderer;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeServer\FakeServerConnectionTester;
use Tests\Support\Connections\FakeServer\FakeServerIdentityRefresh;
use Tests\Support\Connections\FakeServer\FakeServerModule;
use Tests\Support\Connections\FakeServer\FakeServerNotifyClient;
use Tests\Support\Connections\FakeServer\FakeServerSyncAdapter;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Proves the fake server's config, dialog, probes, sequential and lane sync, notifications, identity refresh, satellite rows, columns and metadata merge through production wiring.
 * MediaServerUpdateExtensibilityTest proves its Update from action, preset, tasks and routes.
 * MediaManagerWebActionsExtensibilityTest proves the media manager web actions.
 */
final class ConnectionTypeExtensibilityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The memoized folds of the catalog, which a test that changes the catalog must reset. */
    private const array MEMOIZED_CATALOGS = [
        MediaColumnReferenceCatalog::class,
        LibraryVocabulary::class,
        MediaTableMetadata::class,
        MetadataMergeService::class,
    ];

    private string $root;
    private string $movies;
    private SqliteConnection $db;
    private RuntimeDatabase $runtime;
    private Container $container;
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeServerModule::class]);
        self::resetMemoizedCatalogs();

        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('connection-type-extensibility'));
        $this->movies = $this->root . '/Movies';
        mkdir($this->root . '/trash');
        foreach (['Alpha', 'Beta'] as $title) {
            mkdir($this->movies . '/' . $title, 0777, true);
            file_put_contents($this->movies . '/' . $title . '/' . strtolower($title) . '.mkv', 'fixture');
        }
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'connections'    => [
                'fake_main' => ['id' => 'fake_main', 'name' => 'FakeServer Main', 'type' => 'fakeserver', 'address' => '127.0.0.1', 'api_key' => 'fake-key', 'scan_requests' => 'app'],
            ],
            'libraries'      => [
                ['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => $this->movies, 'media_type' => 'movie', 'media_servers' => ['fake_main']]]],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");

        $logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $this->runtime = new RuntimeDatabase($logger, $this->root);
        $schema = new CacheSchema($logger);
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            $logger,
            $this->runtime,
            $schema,
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();

        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(...array_values((new Bootstrap())->definitionSources())));
        $builder->addDefinitions([
            MainDatabase::class    => $main,
            Config::class          => new Config([], $this->root . '/config.json'),
            LoggerInterface::class => $logger,
            RuntimeDatabase::class => $this->runtime,
            CacheSchema::class     => $schema,
        ]);
        $this->container = $builder->build();

        $sync = $this->service(LibrariesAndConnectionsImport::class)->replace(ConfigJsonLibraries::of($this->service(Config::class)));
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        $this->seedTitle(1, 'Alpha');
        $this->seedTitle(2, 'Beta');
        $this->fakeAdapter()->libraries = [[
            'id'       => 'fl1',
            'name'     => 'Movies',
            'location' => $this->movies,
            'items'    => [
                $this->movies . '/Alpha/alpha.mkv' => 'fs-alpha',
                $this->movies . '/Beta/beta.mkv'   => 'fs-beta',
            ],
        ]];
    }

    protected function tearDown(): void
    {
        unset($this->container, $this->runtime);
        if (isset($this->db)) {
            $this->db->close();
        }
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        self::resetMemoizedCatalogs();
        parent::tearDown();
    }

    public function testConfigJsonAcceptsTheTypeWithTheDefaultPortOfItsDescriptor(): void
    {
        $connection = $this->service(ConnectionRegistry::class)->getConnection('fake_main');

        self::assertNotNull($connection);
        self::assertSame('fakeserver', $connection->type);
        self::assertSame(9100, $connection->port, 'config.json names no port, so the descriptor supplies it.');
        self::assertSame(\App\Connections\Registry\ScanRequests::App, $connection->scanRequests);
        self::assertTrue(ConnectionTypeCatalog::supportsScanRequests('fakeserver'));
        self::assertSame(\App\Connections\Registry\ScanRequests::Off, ConnectionTypeCatalog::scanRequestsDefault('fakeserver'));
        self::assertSame(ConnectionRole::MediaServer, ConnectionRole::forType('fakeserver'));
    }

    public function testTheConnectionDialogOffersTheTypeAndItsSaveRefreshesTheServersIdentity(): void
    {
        $page = $this->service(ViewRenderer::class)->render('pages/settings/connections.php', [
            'libraries' => [], 'connections' => [], 'connection_outages' => [],
            'metadata_precedence' => [], 'metadata_source_counts' => [],
        ]);
        self::assertStringContainsString('data-service="fakeserver"', $page, 'The media servers page offers the type.');
        self::assertStringContainsString('data-service-label="FakeServer"', $page, 'The tile names the type with its label.');
        self::assertStringContainsString('"fakeserver":9100', $page, 'The dialog fills the port from the descriptor.');

        $response = $this->service(ConnectionsController::class)->upsertConnection(new Request('POST', '/settings/connections/upsert', [], [], [
            'id' => 'fake_second', 'name' => 'FakeServer Second', 'type' => 'fakeserver',
            'address' => '10.0.0.9', 'port' => '9100', 'api_key' => 'second-key', 'enabled' => '1',
        ]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertStringContainsString('FakeServer Second', $response->getBody());
        self::assertSame('fakeserver', $this->service(ConnectionRegistry::class)->getConnection('fake_second')?->type);
        self::assertSame(1, $this->service(FakeServerIdentityRefresh::class)->refreshes, 'The save refreshes each media server identity once.');
    }

    public function testTheTestButtonAndTheMonitorReachTheFakeTester(): void
    {
        $response = $this->service(ConnectionsController::class)->testConnection(new Request('POST', '/settings/connections/test', [], [], [
            'type' => 'fakeserver', 'address' => '10.0.0.7', 'api_key' => 'key',
        ]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertStringContainsString('Connected to FakeServer 1.0.', $response->getBody());
        self::assertTrue($this->service(ConnectionProbe::class)->supports('fakeserver'));

        $tick = $this->service(ConnectionMonitoringDuty::class)->tick();
        self::assertTrue($tick->isSuccess(), $tick->getMessage());

        self::assertSame(['10.0.0.7', '127.0.0.1'], $this->service(FakeServerConnectionTester::class)->tested);
    }

    public function testScanAndUpdateForcesTheTypeAndWritesItsSatelliteRows(): void
    {
        self::assertTrue(ScanGates::scanAndUpdate()->forcesMediaServer('fakeserver'));
        self::assertTrue(ScanGates::deepScanAndUpdate()->forcesMediaServer('fakeserver'));

        $this->scan(ScanGates::scanAndUpdate(), new ScanState());

        $adapter = $this->fakeAdapter();
        self::assertSame(['fl1'], $adapter->walked);
        self::assertSame([], $adapter->targetedRemoteIds);
        self::assertSame(
            [[1, 'fakeserver', 'fs-alpha', 'fl1'], [2, 'fakeserver', 'fs-beta', 'fl1']],
            $this->rows('SELECT media_title_id, service, remote_id, remote_library_id FROM mediaserver_titles ORDER BY media_title_id'),
        );
        self::assertSame([['fakeserver'], ['fakeserver']], $this->rows('SELECT service FROM mediaserver_files ORDER BY media_file_id'));
    }

    public function testAPlainScanReachesTheTypeForTheChangedTitleOnly(): void
    {
        $this->scan(ScanGates::scanAndUpdate(), new ScanState());
        $this->fakeAdapter()->forgetCalls();

        $state = new ScanState();
        $state->noteChangedTitlePath($this->movies . '/Alpha');
        $this->scan(ScanGates::scan(), $state);

        $adapter = $this->fakeAdapter();
        self::assertSame(['fs-alpha'], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
        self::assertSame([false], array_map(static fn(MediaServerSyncRequest $request): bool => $request->sweep, $adapter->requests), 'A plain scan never sweeps.');
    }

    public function testAPlainScanThatChangedNothingNeverReachesTheType(): void
    {
        $this->scan(ScanGates::scan(), new ScanState());

        self::assertSame([], $this->fakeAdapter()->calls);
        self::assertSame([], $this->fakeAdapter()->requests);
    }

    public function testTheTypesLaneReachesItForTheChangedTitleOnly(): void
    {
        $this->scan(ScanGates::scanAndUpdate(), new ScanState());
        $this->fakeAdapter()->forgetCalls();

        $phase = ScanPhase::forType('fakeserver');
        self::assertNotNull($phase);
        $lane = EnrichmentLane::forPhase($phase);
        self::assertNotNull($lane);
        self::assertSame('fakeserver', $lane->value);

        $exitCode = $this->service(EnrichmentLaneRunner::class)->run(new LaneScope(
            $lane,
            [$this->movies . '/Alpha'],
            [$this->movies],
            0,
            (int) getmypid(),
            $this->root . '/lane-progress.ndjson',
        ));

        $adapter = $this->fakeAdapter();
        self::assertSame(0, $exitCode);
        self::assertSame(['fs-alpha'], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
    }

    public function testAFileChangeNotifiesTheType(): void
    {
        $this->service(MediaServerNotifier::class)->afterInPlaceChange([$this->movies . '/Alpha/alpha.mkv']);

        self::assertSame(
            [['connection' => 'fake_main', 'path' => $this->movies . '/Alpha', 'type' => 'Modified']],
            $this->service(FakeServerNotifyClient::class)->sent,
        );
    }

    public function testTheMediaTableOffersTheTypesColumnGroups(): void
    {
        $service = MediaServerService::from('fakeserver');

        self::assertSame('FakeServer', $service->label());
        self::assertSame('fakeserver', $service->tableAlias(), 'A media server that declares no alias uses its type.');
        self::assertSame('fakeservert', MediaServerColumnGroups::alias($service, 'title'));
        $labels = MediaColumnReferenceCatalog::groupLabels();
        foreach (MediaServerColumnGroups::grains() as $grain) {
            $key = MediaServerColumnGroups::groupKey($service, $grain);
            self::assertSame(MediaServerColumnGroups::label($service, $grain), $labels[$key] ?? null, $key);
            self::assertTrue($this->service(MediaServerGroupVisibility::class)->isGroupVisible($key), $key);
        }
        self::assertSame('FakeServer Title', $labels['fakeserver_title']);
    }

    public function testTheMetadataMergeRanksTheTypeAndTakesItsValues(): void
    {
        self::assertSame(
            ['servarr', 'nfo', 'plex', 'jellyfin', 'emby', 'fakeserver', 'thetvdb', 'themoviedb', 'mediainfo'],
            MetadataSource::toValues(MetadataSourcePrecedence::defaults($jsonProblem)),
        );
        $this->scan(ScanGates::scanAndUpdate(), new ScanState());
        self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET studio = 'FakeServer Studio' WHERE media_title_id = 1"));

        $merge = $this->service(MetadataMergeService::class)->mergeTitles([1]);

        self::assertTrue($merge->isSuccess(), $merge->getMessage());
        self::assertSame([['FakeServer Studio']], $this->rows('SELECT studio FROM media_title_details WHERE media_title_id = 1'));
    }

    /** Runs the scan's enrichment over the library with the media server phase of `$preset`. */
    private function scan(ScanGates $preset, ScanState $state): void
    {
        // Only the media server gates are kept, because the reconcile, MediaInfo and media
        // manager phases need a walked library and the tools, and none of them is this type's.
        $gates = new ScanGates(
            populatePlex: $preset->populatePlex,
            forcedMediaServers: $preset->forcedMediaServers,
            fullMediaServerWalk: $preset->fullMediaServerWalk,
        );
        $progress = $this->service(ScanProgressReporterFactory::class)->create($gates, new NullScanProgressListener());
        self::assertTrue($progress->plan()->includes(ScanPhase::forType('fakeserver') ?? ScanPhase::reconcile()), 'The plan has the type\'s phase.');

        $this->service(ScanEnrichmentRunner::class)->run($gates, [$this->movies], [$this->movies], [], $state, new NullRowUpdatePublisher(), $progress, coversEveryLibrary: true);
    }

    private function seedTitle(int $id, string $name): void
    {
        $path = $this->movies . '/' . $name;
        $file = $path . '/' . strtolower($name) . '.mkv';
        $libraryId = $this->db->querySingle('SELECT id FROM libraries LIMIT 1');
        self::assertIsInt($libraryId, 'The config sync wrote no library row.');
        $now = '2026-10-12 00:00:00';
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$name}', '{$path}', 'movie', '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, {$id}, '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$id}, {$libraryId}, '{$file}', '" . basename($file) . "', 'mkv', 7, 1, '{$now}')"));
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function fakeAdapter(): FakeServerSyncAdapter
    {
        return $this->service(FakeServerSyncAdapter::class);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private static function resetMemoizedCatalogs(): void
    {
        foreach (self::MEMOIZED_CATALOGS as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                if (str_ends_with($property->getName(), 'Memo')) {
                    $property->setValue(null, null);
                }
            }
        }
    }
}
