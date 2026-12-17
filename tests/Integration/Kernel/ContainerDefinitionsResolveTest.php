<?php

declare(strict_types=1);

namespace Tests\Integration\Kernel;

use App\Auth\SystemApiTokenProvider;
use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Plex\Services\PlexSyncService;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Background\BackgroundRunner;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Diagnostics\AllocatorTrimmer;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\MemoryCompositionProbe;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use App\Core\Diagnostics\SqlitePageCacheReporter;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Process\CommandDeadline;
use App\Core\Process\CommandRunner;
use App\Core\Utils\AwakeClock;
use App\Kernel\Bootstrap;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Library\FileUse\WriterHandoverRegistry;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Library\Statistics\LibraryStatisticsService;
use App\Library\TitleTags\TitleTagInboundSync;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitEpisodeResolver;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\Scheduling\IdleMemoryReleaser;
use App\Streaming\FfmpegCapabilities;
use App\Streaming\HlsFfmpegCommandBuilder;
use App\Streaming\HlsPlaylistBuilder;
use App\Streaming\HlsProcessSupervisor;
use App\Streaming\HlsSessionManager;
use App\Streaming\KeyframeProber;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\JobDeadlineDuty;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskWorkerRunner;
use App\Tasks\Execution\TaskWorkerService;
use App\Tasks\Execution\WorkerMemoryLimit;
use App\Tasks\System\MediaServerSyncSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Web\Controllers\FileStreamController;
use App\Web\Controllers\LibraryController;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Controllers\LibraryStatsController;
use App\Web\Controllers\SettingsLogsController;
use App\Web\Controllers\TrackEditorController;
use App\Web\Presenters\LogViewerToolbar;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\MediaDiskCheck;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Throwable;

/**
 * Container smoke test. Eagerly resolves every registered DI definition
 * and asserts none throw.
 *
 * Catches NotFoundException and wrong constructor wiring that PHPStan can't
 * see (static analysis can't peek inside PHP-DI factory closures).
 *
 * Uses a temporary config.json pointing to ephemeral directories and an
 * in-memory SQLite database so no persistent state is touched.
 */
final class ContainerDefinitionsResolveTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $configPath;
    private Bootstrap $bootstrap;

    /**
     * Keys that are intentionally excluded from resolution.
     *
     * Currently empty: BatchProcessor sat here because its factory
     * closure required a per-run ProcessorInterface, but it is no longer a
     * registered container definition. It is built exclusively through
     * BatchProcessorFactory. Add an entry here if a definition legitimately
     * cannot resolve in a generic smoke context.
     *
     * @return array<class-string, string> map of definition key => reason
     */
    private function knownUnresolvable(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = $this->createTemporaryDirectory('smoke') . '/smoke';
        foreach (['log', 'db', 'override', 'trash', 'temp'] as $sub) {
            mkdir($this->tempDir . '/' . $sub, 0777, true);
        }

        // Build a minimal config.json pointing everything at the temp dirs. The
        // shipped template is the source: it is the document a fresh install
        // actually boots from, and unlike a live config.json it exists in every
        // checkout and carries no credentials. Read through the loader, not
        // json_decode. The template carries a UTF-8 BOM, and stripping it is
        // precisely what the loader is for.
        $templateResult = (new ConfigDocumentLoader())
            ->load(__DIR__ . '/../../../src/Config/.config.json.template');
        if ($templateResult->isFailure()) {
            self::fail('Failed to read the bundled config template: ' . $templateResult->getMessage());
        }
        $realConfig = $templateResult->getValue();

        /** @var array<string, mixed> $globalConfig */
        $globalConfig = isset($realConfig['global_config']) && is_array($realConfig['global_config'])
            ? $realConfig['global_config']
            : [];
        $globalConfig['log_dir'] = $this->tempDir . '/log';
        $globalConfig['db_dir'] = $this->tempDir . '/db';
        $globalConfig['trash_dir'] = $this->tempDir . '/trash';
        $globalConfig['temp_dir'] = $this->tempDir . '/temp';
        $globalConfig['transcode_dir'] = $this->tempDir . '/temp';
        $realConfig['global_config'] = $globalConfig;
        // Strip library paths and connections so Config validation doesn't
        // complain about missing directories.
        $realConfig['libraries'] = [];
        $realConfig['connections'] = [];

        $this->configPath = $this->tempDir . '/config.json';
        file_put_contents($this->configPath, json_encode($realConfig, JSON_PRETTY_PRINT));

        // Point the database at a temp file.
        putenv('TABULARR_DB_PATH=' . $this->tempDir . '/override/library.db');

        // …and the data root too. Every *configured* directory above is already
        // ephemeral, but data_dir is not a config key: Config resolves it through
        // AppDataRoot, and DirectoryValidator then mkdir's the root plus logs/,
        // databases/, temp/, transcode/, backups/ and runtime/ under it. Unset, that
        // is `<checkout>/data`. The decoy root a preview server opens instead of the
        // real library. resetForTests() is what makes the putenv take: resolve()
        // memoizes for the process lifetime and an earlier test has usually resolved.
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempDir . '/data');
        AppDataRoot::resetForTests();

        $this->bootstrap = new Bootstrap();
        $this->bootstrap->initialize([], $this->configPath);
    }

    protected function tearDown(): void
    {
        // Release DB handles so the temp files can be deleted.
        unset($this->bootstrap);
        gc_collect_cycles();

        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();


        parent::tearDown();
    }

    /**
     * Eagerly resolve every registered definition and assert none throw.
     */
    public function testAllDefinitionsResolveWithoutThrowing(): void
    {
        $container = $this->bootstrap->getContainer();
        $keys = $this->bootstrap->definitionKeys();
        $known = $this->knownUnresolvable();
        $failures = [];

        foreach ($keys as $key) {
            if (isset($known[$key])) {
                continue;
            }

            try {
                $container->get($key);
                // @phpstan-ignore catch.swallowedException
            } catch (Throwable $e) {
                $failures[$key] = get_class($e) . ': ' . $e->getMessage();
            }
        }

        self::assertCount(
            0,
            $failures,
            'The following definition keys failed to resolve:' . "\n"
            . implode("\n", array_map(
                static fn(string $key, string $msg): string => "  - {$key}\n    {$msg}",
                array_keys($failures),
                $failures,
            )),
        );
    }

    /**
     * PHP-DI never fills an optional constructor parameter, so a service that takes a collaborator
     * as `?Type $name = null` gets null in production unless its definition names the parameter,
     * and the feature that collaborator powers is then absent while every test that builds the
     * service by hand passes. This resolves every registered service and fails for each such
     * parameter that came out null while the container holds its type, unless
     * {@see nullByDesign()} gives the reason it may stay null.
     */
    public function testNoOptionalCollaboratorIsLeftNullWhileTheContainerHoldsIt(): void
    {
        $container = $this->bootstrap->getContainer();
        $allowed = $this->nullByDesign();
        $left = $this->leftForTheirOwners();
        $missing = [];
        foreach ($this->bootstrap->definitionKeys() as $key) {
            try {
                $service = $container->get($key);
                // @phpstan-ignore catch.swallowedException
            } catch (Throwable) {
                continue;
            }
            if (!is_object($service)) {
                continue;
            }
            $reflection = new ReflectionClass($service);
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                if (!$parameter->isPromoted() || !$parameter->isDefaultValueAvailable() || $parameter->getDefaultValue() !== null
                    || !$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }
                $name = $reflection->getName() . '::$' . $parameter->getName();
                $property = $reflection->getProperty($parameter->getName());
                if ($property->getValue($service) === null && $container->has($type->getName()) && !isset($allowed[$name]) && !isset($left[$name])) {
                    $missing[] = $name . ' (' . $type->getName() . ')';
                }
            }
        }

        self::assertSame([], $missing, 'These optional collaborators resolved to null although the container holds them, so name each in its definition.');
    }

    /**
     * Optional collaborators that stay null in production on purpose, each with its reason.
     *
     * @return array<string, string>
     */
    private function nullByDesign(): array
    {
        return [
            'App\Library\Access\LibraryPathGuard::$rootGuard' => 'A task asks the disk itself and waits for a share to wake, and a request asks through bounded(), which passes the guard.',
            'App\Tools\Provisioning\HostPackageManager::$repository' => 'forThisHost() passes the repository, and null is a host that never has it.',
            'App\Web\Services\WebRuntimeBootstrapper::$launches' => 'Null makes the latch under the data root that production uses; a test passes its own.',
        ];
    }

    /**
     * Optional collaborators found null in production by the test above that belong to other
     * work, each with what wiring it would change. Wiring one turns on a step that has never run in
     * production, so it is measured before it is wired. An entry here is removed when its
     * definition names the parameter.
     *
     * @return array<string, string>
     */
    private function leftForTheirOwners(): array
    {
        return [];
    }

    /**
     * A scan counts the titles each metadata provider will fetch before that provider's pass, and
     * its progress bar sizes the pass by that count rather than by the titles the walk found. The
     * runner is the one the container builds, so this fails when LibraryDefinitions leaves the
     * counter out.
     */
    public function testTheContainersScanSizesItsProgressByEachMetadataProvidersFetches(): void
    {
        $this->withATheTvdbConnection();
        $db = $this->scanDatabase();
        foreach ([['/tv/One', 'series'], ['/tv/Two', 'series'], ['/movies/Three (2001)', 'movie']] as [$path, $kind]) {
            $statement = $db->prepare("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES (:t, :p, :k, '2026-12-12', '2026-12-12')");
            self::assertNotFalse($statement);
            $statement->bindValue(':t', basename($path));
            $statement->bindValue(':p', $path);
            $statement->bindValue(':k', $kind);
            self::assertNotFalse($statement->execute());
        }

        $gates = new \App\Library\ValueObjects\ScanGates(metadataProviderPasses: ['thetvdb' => \App\MetadataProvider\Models\MetadataProviderPassKind::Every]);
        $factory = $this->bootstrap->getContainer()->get(\App\Library\Scanner\ScanProgressReporterFactory::class);
        self::assertInstanceOf(\App\Library\Scanner\ScanProgressReporterFactory::class, $factory);
        $progress = $factory->create($gates, new \App\Library\Scanner\NullScanProgressListener());
        $runner = $this->scanRunner();
        (new \ReflectionProperty($runner, 'progress'))->setValue($runner, $progress);

        (new \ReflectionMethod($runner, 'expectProviderFetches'))->invoke($runner, $gates, new \App\Library\Scanner\ScanState());

        self::assertSame(
            ['thetvdb' => ['titles' => 3, 'due' => 3, 'dueSeries' => 2]],
            (new \ReflectionProperty(\App\Library\Scanner\ScanProgressReporter::class, 'providerDue'))->getValue($progress),
            'The TheTVDB pass is sized by its three fetches, two of them series.',
        );
    }

    /**
     * Opens the container again with one usable TheTVDB connection, so a scan has a metadata
     * provider pass to count. The key is a made-up test value, and nothing here sends a request.
     */
    private function withATheTvdbConnection(): void
    {
        $document = json_decode((string) file_get_contents($this->configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['connections'] = [[
            'id' => 'thetvdb_test', 'name' => 'TheTVDB', 'type' => 'thetvdb', 'enabled' => true,
            'address' => '', 'port' => 0, 'ssl' => true, 'base_url' => '', 'api_key' => 'test-key-not-real',
            'web_url' => '', 'path_mappings' => [],
        ]];
        file_put_contents($this->configPath, json_encode($document, JSON_PRETTY_PRINT));
        unset($this->bootstrap);
        gc_collect_cycles();
        $this->bootstrap = new Bootstrap();
        $this->bootstrap->initialize([], $this->configPath);

        $db = $this->scanDatabase();
        if ($db->querySingle("SELECT COUNT(*) FROM connections WHERE config_key = 'thetvdb_test'") === 0) {
            self::assertTrue($db->exec("INSERT INTO connections (config_key, name, type) VALUES ('thetvdb_test', 'TheTVDB', 'thetvdb')"));
        }
    }

    /**
     * A pass that does not fetch every title takes at most a thousand titles of the owed list
     * beyond its own scope, oldest first, see {@see \App\MetadataProvider\MetadataProviderTitleSync},
     * so the count that sizes the scan's bar holds no more of them than the pass fetches. A plain
     * scan of a library whose provider owes 8,303 titles would otherwise size the pass by all of
     * them while it fetches about a thousand.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('passesThatTakeAShareOfTheOwedList')]
    public function testACountHoldsOnlyTheOwedTitlesThePassTakes(\App\MetadataProvider\Models\MetadataProviderPassKind $kind, int $titles, int $due): void
    {
        $this->withATheTvdbConnection();
        $db = $this->scanDatabase();
        self::assertTrue($db->exec('BEGIN'));
        $statement = $db->prepare("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES (:t, :p, 'movie', '2026-12-12', '2026-12-12')");
        self::assertNotFalse($statement);
        for ($i = 0; $i <= 1_002; $i++) {
            $statement->bindValue(':t', 'Title ' . $i);
            $statement->bindValue(':p', '/movies/Title ' . $i);
            self::assertNotFalse($statement->execute());
            $statement->reset();
        }
        self::assertTrue($db->exec('COMMIT'));
        $connectionId = \App\Core\Utils\Cast::toInt($db->querySingle("SELECT id FROM connections WHERE config_key = 'thetvdb_test'"));
        $found = \App\Core\Utils\Cast::toInt($db->querySingle("SELECT id FROM media_titles WHERE title_path = '/movies/Title 0'"));
        $owed = [];
        foreach ($this->rowsOf($db, "SELECT id FROM media_titles WHERE title_path LIKE '/movies/Title %' AND id <> " . $found) as $row) {
            $owed[] = \App\Core\Utils\Cast::toInt($row['id']);
        }
        self::assertCount(1_002, $owed);
        $owedFetches = $this->bootstrap->getContainer()->get(\App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository::class);
        self::assertInstanceOf(\App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository::class, $owedFetches);
        self::assertTrue($owedFetches->owe([$connectionId], $owed)->isSuccess());
        $count = $this->bootstrap->getContainer()->get(\App\MetadataProvider\MetadataProviderDueTitles::class);
        self::assertInstanceOf(\App\MetadataProvider\MetadataProviderDueTitles::class, $count);
        $fence = \App\Library\Scanner\ScanFence::everyLibrary();

        self::assertSame(
            ['titles' => $titles, 'due' => $due, 'dueSeries' => 0],
            $count->count('thetvdb', $kind, \App\Library\Scanner\ScanPaths::inside($fence, ['/movies/Title 0']), $fence),
        );
    }

    /** @return iterable<string, array{\App\MetadataProvider\Models\MetadataProviderPassKind, int, int}> */
    public static function passesThatTakeAShareOfTheOwedList(): iterable
    {
        yield 'a plain scan, the title it found and a thousand owed' => [\App\MetadataProvider\Models\MetadataProviderPassKind::Changed, 1, 1_001];
        yield 'the owed list alone, a thousand of it' => [\App\MetadataProvider\Models\MetadataProviderPassKind::Owed, 0, 1_000];
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(\App\Core\Database\SqliteConnection $db, string $sql): array
    {
        $result = $db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * A scan that takes up the merge an interrupted scan left merges the whole library, so it
     * sizes the memory of the scanning process by the library's files, although its own walk
     * counted none. The runner is the one the container builds, so this fails when
     * LibraryDefinitions leaves the file counter out.
     */
    public function testTheContainersScanThatTakesUpAnInterruptedMergeSizesItsMemoryByTheLibrarysFiles(): void
    {
        $db = $this->scanDatabase();
        for ($i = 1; $i <= 7; $i++) {
            $statement = $db->prepare("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:p, :n, 'mkv', 1, 1, '2026-12-12')");
            self::assertNotFalse($statement);
            $statement->bindValue(':p', '/tv/Show/S01E0' . $i . '.mkv');
            $statement->bindValue(':n', 'S01E0' . $i . '.mkv');
            self::assertNotFalse($statement->execute());
        }
        $runner = $this->scanRunner();
        (new \ReflectionProperty($runner, 'abandonedOwedMerges'))->setValue($runner, [41 => '/tv/Show']);

        self::assertSame(7, (new \ReflectionMethod($runner, 'filesTheScanHolds'))->invoke($runner, new \App\Library\Scanner\ScanState()));
    }

    private function scanRunner(): \App\Library\Scanner\ScanEnrichmentRunner
    {
        $runner = $this->bootstrap->getContainer()->get(\App\Library\Scanner\ScanEnrichmentRunner::class);
        self::assertInstanceOf(\App\Library\Scanner\ScanEnrichmentRunner::class, $runner);

        return $runner;
    }

    private function scanDatabase(): \App\Core\Database\SqliteConnection
    {
        $main = $this->bootstrap->getContainer()->get(MainDatabase::class);
        self::assertInstanceOf(MainDatabase::class, $main);

        return $main->getDb();
    }

    /**
     * The reconcile stack is autowired rather than registered, so the definition sweep above
     * never touches it, and it is only ever constructed inside a scan. I.e. in a worker,
     * where a wiring break surfaces as a job that dies on pickup rather than as a failed
     * request. {@see \App\Library\Scanner\ScanSlicePlanner} is the newest link in that
     * chain and the one a scan cannot start without.
     */
    public function testReconcilePipelineResolves(): void
    {
        $container = $this->bootstrap->getContainer();

        foreach ([
            \App\Library\Scanner\ScanSlicePlanner::class,
            \App\Library\Scanner\ScannedFilePipeline::class,
            \App\Library\Scanner\LibraryScanner::class,
        ] as $className) {
            self::assertInstanceOf($className, $container->get($className));
        }
    }

    /**
     * PHP-DI skips an optional parameter, so the app's runners log a statement that was slow
     * only because LibraryDefinitions names the time for the factory that makes them.
     */
    public function testTheRunnerFactoryMakesRunnersThatLogASlowStatement(): void
    {
        $factory = $this->bootstrap->getContainer()->get(\App\Core\Database\SqliteRunnerFactory::class);
        self::assertInstanceOf(\App\Core\Database\SqliteRunnerFactory::class, $factory);

        self::assertSame(
            \App\Config\SettingsRegistry::SQLITE_SLOW_STATEMENT_MS,
            (new \ReflectionProperty($factory, 'slowStatementMs'))->getValue($factory),
        );
    }

    /**
     * PHP-DI skips an optional parameter, so TMDB's client and its connection test reach the
     * address a development install names only because ConnectionsDefinitions binds the address
     * and the live settings it reads. Left to autowiring, each would take TMDB's own address.
     */
    public function testTmdbRequestsReadTheAddressFromTheLiveSettings(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([\App\Connections\Tmdb\TmdbClient::class, \App\Connections\Tmdb\TmdbConnectionTester::class] as $class) {
            $service = $container->get($class);
            self::assertInstanceOf($class, $service);
            $address = (new \ReflectionProperty($service, 'address'))->getValue($service);
            self::assertInstanceOf(\App\Connections\Tmdb\TmdbAddress::class, $address, $class);
            self::assertInstanceOf(\App\Config\Config::class, (new \ReflectionProperty($address, 'config'))->getValue($address), $class);
        }
    }

    /**
     * PHP-DI skips an optional parameter, so the share mount points read the Mac's `mount`
     * listing only because LibraryDefinitions names their table.
     */
    public function testTheShareMountPointsReadAMacsMountListing(): void
    {
        $shares = $this->bootstrap->getContainer()->get(\App\Library\Scanner\ShareMountPoints::class);
        self::assertInstanceOf(\App\Library\Scanner\ShareMountPoints::class, $shares);
        $table = (new \ReflectionProperty($shares, 'table'))->getValue($shares);

        self::assertInstanceOf(\App\Core\Files\MountTable::class, $table);
        self::assertInstanceOf(\Closure::class, (new \ReflectionProperty($table, 'listing'))->getValue($table));
    }

    /**
     * The MediaInfo missing filter reads the enrichment rules, and PHP-DI skips the optional
     * parameter that carries them, so each holder of the filter compiler is named in
     * WebDefinitions. A holder left to autowiring builds a bare compiler, and the library
     * band's "files not analyzed" link would list the sidecars its count leaves out.
     */
    public function testEveryFilterCompilerHolderGetsTheOneThatReadsTheEnrichmentRules(): void
    {
        $container = $this->bootstrap->getContainer();
        $compiler = $container->get(\App\Web\Query\FilterConditionBuilder::class);
        self::assertInstanceOf(\App\Web\Query\FilterConditionBuilder::class, $compiler);

        $missing = $compiler->buildFilterConditions(
            [['source' => 'general', 'field' => 'analyzed', 'operator' => 'eq', 'values' => ['missing']]],
            new \App\Core\Database\SqlPlaceholderAllocator(),
        );
        self::assertCount(1, $missing);
        self::assertStringContainsString('mf.file_extension', $missing[0]->sql, 'the shipped only-list scopes the filter');

        $held = static fn(object $holder, string $property): mixed => (new \ReflectionProperty($holder, $property))->getValue($holder);
        $queryBuilder = $container->get(\App\Web\Query\MediaTableQueryBuilder::class);
        self::assertIsObject($queryBuilder);
        $whereBuilder = $held($queryBuilder, 'whereBuilder');
        self::assertIsObject($whereBuilder);
        self::assertSame($compiler, $held($whereBuilder, 'filterConditionBuilder'));

        $folderBuilder = $container->get(\App\Web\Query\FolderGroupQueryBuilder::class);
        self::assertIsObject($folderBuilder);
        self::assertSame($compiler, $held($folderBuilder, 'filterConditionBuilder'));

        $enricher = $container->get(\App\Web\Services\MediaRowEnricher::class);
        self::assertIsObject($enricher);
        $columnResolver = $held($enricher, 'columnResolver');
        self::assertIsObject($columnResolver);
        self::assertSame($compiler, $held($columnResolver, 'filterConditionBuilder'));
    }

    /**
     * The Media table reads a later block of a Flat view from the order it keeps, and PHP-DI skips
     * the optional parameter that carries the kept orders, so WebDefinitions names it. A repository
     * left to autowiring sorts the whole view again for every block.
     */
    public function testTheMediaTableRepositoryKeepsFlatViewOrders(): void
    {
        $repository = $this->bootstrap->getContainer()->get(\App\Web\Repositories\MediaTableRepository::class);
        self::assertIsObject($repository);

        self::assertInstanceOf(
            \App\Web\Query\KeptFlatOrders::class,
            (new \ReflectionProperty($repository, 'keptFlatOrders'))->getValue($repository),
        );
    }

    /** The registry's provider list is written by hand, so each catalog must reach a provider through it. */
    public function testEveryValueCatalogResolvesToItsProvider(): void
    {
        $registry = $this->bootstrap->getContainer()->get(\App\Web\ValueCatalogs\ValueCatalogRegistry::class);
        self::assertInstanceOf(\App\Web\ValueCatalogs\ValueCatalogRegistry::class, $registry);

        foreach (\App\Core\ValueCatalog::cases() as $catalog) {
            self::assertSame($catalog, $registry->provider($catalog)?->catalog(), $catalog->value . ' has no provider in WebDefinitions.');
        }
    }

    /**
     * The Servarr/Plex sync stack is autowired, not registered, so the definition sweep
     * above never touches it, and it is only constructed during a scan or a sync task,
     * i.e. in a worker, where a wiring break surfaces as a job that dies on pickup.
     *
     * {@see ServarrFetchFailureTracker} additionally has to be ONE instance across the
     * clients and the sync service: the service brackets a title's component fetches by
     * comparing the tracker's counter before and after, which silently never fires if
     * each client gets its own copy.
     */
    public function testSyncServicesResolveAndShareOneFetchFailureTracker(): void
    {
        $container = $this->bootstrap->getContainer();

        // The tracker's one collaborator is the run watch, which
        // testTheServicesThatNameAConnectionResolveWithWhatNamesIt covers, and its sharing is
        // the assertion below.
        foreach ([
            ServarrSyncService::class,
            PlexSyncService::class,
            MediaManagerSatelliteRepository::class,
            ServarrFilesClient::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            self::assertNotNull($constructor);
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }

        self::assertSame(
            $container->get(ServarrFetchFailureTracker::class),
            $container->get(ServarrFetchFailureTracker::class),
            'The fetch-failure tracker must be a shared singleton, or the sync sees no failures.',
        );
    }

    /**
     * The media server ports are collected from the modules' services. Each type reaches the
     * adapter and the notify client of its module, and the identity refresh runs the Jellyfin
     * family's.
     */
    public function testTheMediaServerPortsAreCollectedFromTheModules(): void
    {
        $container = $this->bootstrap->getContainer();

        $adapters = $container->get(\App\MediaServer\Sync\MediaServerAdapters::class);
        self::assertInstanceOf(\App\MediaServer\Sync\MediaServerAdapters::class, $adapters);
        self::assertInstanceOf(PlexSyncService::class, $adapters->forType('plex'));
        self::assertInstanceOf(JellyfinFamilySyncService::class, $adapters->forType('jellyfin'));
        self::assertSame($adapters->forType('jellyfin'), $adapters->forType('emby'));

        $clients = $container->get(\App\MediaServer\Notify\MediaServerNotifyClients::class);
        self::assertInstanceOf(\App\MediaServer\Notify\MediaServerNotifyClients::class, $clients);
        self::assertInstanceOf(\App\Connections\Plex\Notify\PlexNotifyClient::class, $clients->forType('plex'));
        self::assertInstanceOf(\App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient::class, $clients->forType('jellyfin'));
        self::assertInstanceOf(\App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient::class, $clients->forType('emby'));
        self::assertNull($clients->forType('sonarr'));

        self::assertInstanceOf(
            \App\MediaServer\MediaServerIdentityRefreshes::class,
            $container->get(\App\MediaServer\MediaServerIdentityRefresh::class),
        );
    }

    /** Edit title resolves with the Servarr editor for Sonarr and Radarr and none for Lidarr. */
    public function testTheTitleEditServiceResolvesWithTheServarrEditors(): void
    {
        $container = $this->bootstrap->getContainer();

        self::assertInstanceOf(
            \App\MediaManager\MediaManagerTitleEditService::class,
            $container->get(\App\MediaManager\MediaManagerTitleEditService::class),
        );
        $editors = $container->get(\App\MediaManager\MediaManagerTitleEditors::class);
        self::assertInstanceOf(\App\MediaManager\MediaManagerTitleEditors::class, $editors);
        self::assertInstanceOf(\App\Connections\Servarr\Services\ServarrTitleEdits::class, $editors->forType('sonarr'));
        self::assertSame($editors->forType('sonarr'), $editors->forType('radarr'));
        self::assertNull($editors->forType('lidarr'));
    }

    /**
     * The media server Sync task must receive its inbound tag-mapping collaborator.
     *
     * The parameter is nullable so the task body stays runnable without the tag system,
     * and PHP-DI never autowires an optional parameter. So a missing
     * `constructorParameter()` binding leaves the post-sync reconcile silently dead in
     * production while every unit test still passes.
     */
    public function testMetadataSyncTasksReceiveTheInboundTagMappingSync(): void
    {
        $task = $this->bootstrap->getContainer()->get(MediaServerSyncSystemTask::class);
        self::assertInstanceOf(MediaServerSyncSystemTask::class, $task);

        self::assertInstanceOf(
            TitleTagInboundSync::class,
            (new ReflectionClass($task))->getProperty('titleTagIntegrationSync')->getValue($task),
            'MediaServerSyncSystemTask resolved without its tag-mapping sync; the post-sync reconcile is dead.',
        );
    }

    /**
     * Track-edit entry points must never resolve with silently omitted optional
     * collaborators. This guards the PHP-DI nullable-default autowiring trap.
     */
    public function testTrackEditServicesResolveWithEveryConstructorDependency(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([
            TrackEditorController::class,
            TrackSnapshotService::class,
            TrackEditLaunchPlanner::class,
            EditTracks::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            self::assertNotNull($constructor);
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }
    }

    /**
     * The clients and services that name a connection that did not answer, or leave out one the
     * connection monitor holds unavailable, take what does it as an optional parameter, which
     * PHP-DI never fills. So each is resolved here with every collaborator, because a missing
     * binding would name the type again and ask a held server while every unit test passes.
     */
    public function testTheServicesThatNameAConnectionResolveWithWhatNamesIt(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([
            \App\Connections\Plex\Clients\PlexApiClient::class,
            \App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient::class,
            \App\Connections\Jellyfin\MetadataLocks\JellyfinFamilyItemEditor::class,
            \App\MediaServer\MetadataLocks\MetadataLockRunFactory::class,
            \App\Web\Services\SetEpisodeOrderPreview::class,
            \App\Connections\Servarr\Clients\ServarrFetchFailureTracker::class,
            \App\Connections\Servarr\Updates\ServarrProcessor::class,
            \App\Connections\Servarr\Services\LidarrFolderRescan::class,
            \App\MediaServer\Notify\LibraryChangeBroadcaster::class,
            \App\Tasks\User\Manage\AskConnectionsToRescan::class,
            \App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient::class,
            \App\Connections\Servarr\Cover\ServarrCoverClient::class,
            \App\Tasks\System\LibraryScanSystemTask::class,
            \App\Library\RecentChanges\RecentChangesSync::class,
            \App\MediaServer\Notify\MediaServerNotifier::class,
            \App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient::class,
            \App\Library\Scanner\Parallel\EnrichmentLaneRunner::class,
            \App\Library\Scanner\Parallel\LaneSupervisorFactory::class,
            \App\MediaServer\Sync\MediaServerSyncPipeline::class,
            \App\MetadataProvider\MetadataProviderTitleSync::class,
            \App\Connections\Servarr\Services\ServarrSyncService::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            self::assertNotNull($constructor);
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }
    }

    /**
     * Every Find task resolves through the narrow services of `App\Tasks\Facts`, which
     * autowire, so a task that reached past them would fail here rather than at its first run.
     */
    public function testEveryFindTaskResolvesThroughTheFactsServices(): void
    {
        $container = $this->bootstrap->getContainer();
        $resolved = 0;
        foreach (glob(dirname(__DIR__, 3) . '/src/Tasks/User/Find/*.php') ?: [] as $file) {
            $className = 'App\\Tasks\\User\\Find\\' . basename($file, '.php');
            self::assertTrue(class_exists($className), $className);
            $reflection = new ReflectionClass($className);
            if ($reflection->isAbstract() || $reflection->getAttributes(Task::class) === []) {
                continue;
            }
            self::assertInstanceOf($className, $container->get($className));
            $resolved++;
        }

        self::assertSame(18, $resolved);
    }

    /**
     * Check Files on Disk's service must resolve with every collaborator.
     *
     * The hydrator it replaced took an optional `?Config $config = null`, which PHP-DI never
     * filled, because it does not autowire an optional parameter, so `ui.check_file` read the
     * registry default and a user who turned the check off still paid one filesystem probe per
     * row. This fails if a parameter goes back to a default that resolves to null.
     */
    public function testTheDiskCheckResolvesWithEveryConstructorDependency(): void
    {
        $check = $this->bootstrap->getContainer()->get(MediaDiskCheck::class);
        self::assertInstanceOf(MediaDiskCheck::class, $check);

        $reflection = new ReflectionClass($check);
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);
        foreach ($constructor->getParameters() as $parameter) {
            if (!$parameter->isPromoted()) {
                continue;
            }
            self::assertNotNull(
                $reflection->getProperty($parameter->getName())->getValue($check),
                sprintf('MediaDiskCheck::$%s resolved to null.', $parameter->getName()),
            );
        }
    }

    /**
     * Every consumer of the probe bound has to hold the same instance.
     *
     * The marks live on the object. A second instance starts with none, so the page that
     * paid a timeout in the disk check would pay another one in the view, and the bound would
     * be per class rather than per request.
     */
    public function testEveryConsumerOfTheProbeBoundSharesOneGuard(): void
    {
        $container = $this->bootstrap->getContainer();
        $guard = $container->get(UnreachableRootGuard::class);

        self::assertInstanceOf(UnreachableRootGuard::class, $guard);
        self::assertSame($guard, $container->get(UnreachableRootGuard::class));

        $check = $container->get(MediaDiskCheck::class);
        self::assertInstanceOf(MediaDiskCheck::class, $check);
        $reflection = new ReflectionClass($check);
        self::assertSame($guard, $reflection->getProperty('rootGuard')->getValue($check));
    }

    /**
     * The worker entry point is autowired (TaskWorkerService has never had a DI
     * definition), and it runs only in a detached subprocess. A constructor
     * dependency that fails to resolve would surface as a job that dies on
     * pickup, in a log nobody is watching. WorkerMemoryLimit is included by
     * name because it is what applies the task's memory ceiling: silently
     * resolving to null would put the inert `memory_limit_mb` option straight
     * back.
     */
    public function testWorkerServicesResolveWithEveryConstructorDependency(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([
            TaskWorkerService::class,
            TaskWorkerRunner::class,
            WorkerMemoryLimit::class,
            // ProcessMemoryReader's only parameter is its /proc root, which carries a
            // default. PHP-DI resolving that to null instead of '/proc' would silently
            // disable every OS reading and leave the widget on its PHP-arena fallback.
            ProcessMemoryReader::class,
            AppMemoryProbe::class,
            // Also proves the two Core ports resolve to their real adapters:
            // SqlitePageCacheReporter -> MainDatabase, OpcacheStatusSource ->
            // OpcacheStatusReader. An unbound port would only fail at panel-open time.
            MemoryCompositionProbe::class,
            MemoryReclaimer::class,
            AllocatorTrimmer::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            self::assertNotNull($constructor);
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }
    }

    /**
     * The background runner's stack is autowired, and it runs detached. So a broken
     * constructor there does not fail loudly anywhere a person is looking. `cli_boot()`
     * exits 1 with no output on a container error, and {@see \App\Core\Background\BackgroundSupervisor}
     * would then relaunch the dead process from the next web request, forever. The
     * result is an app with no background tier at all: no due schedules, no queue drain,
     * no filesystem watching, no idle memory release.
     *
     * The shared-instance assertions are not incidental. Both classes keep
     * process-lifetime state that is the whole mechanism:
     * {@see \App\Core\Diagnostics\WorkerActivity} holds the worker's idle clock (a fresh
     * instance per resolve reports every worker as idle-since-boot and defeats the
     * guard), and {@see IdleMemoryReleaser} holds the drained-pool flag (a fresh
     * instance per tick fans out to every worker all night).
     */
    public function testTheBackgroundProcessStackResolvesAndKeepsItsProcessState(): void
    {
        $container = $this->bootstrap->getContainer();

        foreach ([
            BackgroundRunner::class,
            IdleMemoryReleaser::class,
            SystemApiTokenProvider::class,
            WorkerActivity::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            self::assertNotNull($constructor);
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }

        self::assertSame(
            $container->get(WorkerActivity::class),
            $container->get(WorkerActivity::class),
            'WorkerActivity must be shared per process, or the idle clock resets on every resolve.',
        );
        self::assertSame(
            $container->get(IdleMemoryReleaser::class),
            $container->get(IdleMemoryReleaser::class),
            'IdleMemoryReleaser must be shared, or the drained-pool flag never survives a tick.',
        );
    }

    /**
     * The release port must land on the SAME connection the app queries through.
     *
     * Both ports are bound with `\DI\get(MainDatabase::class)`, so this holds only
     * while that entry stays shared. If it ever became a factory, the reclaimer would
     * open a second connection, shrink ITS empty cache, and report an honest-looking
     * "freed 0 bytes" while the real cache sat untouched. A no-op that looks like a
     * measurement, which is the worst kind of broken for a diagnostic.
     */
    public function testTheMemoryReleasePortIsTheSameConnectionTheAppQueries(): void
    {
        $container = $this->bootstrap->getContainer();

        self::assertSame(
            $container->get(MainDatabase::class),
            $container->get(SqliteMemoryReleaser::class),
        );
        self::assertSame(
            $container->get(SqlitePageCacheReporter::class),
            $container->get(SqliteMemoryReleaser::class),
        );
    }

    /**
     * The writer-handover declaration is WRITTEN by the task worker (the only place
     * that holds a job's trigger source and target paths together) and READ by the
     * mtime probe. Two instances would make it a no-op that looks wired: the worker
     * would fill one object and the probe would consult an empty one, so every
     * Sonarr/Radarr import would go back to being skipped as "still being written"
     * silently, since a skipped file finalizes as `Completed`.
     */
    public function testTheWorkerAndTheMtimeProbeShareOneWriterHandoverRegistry(): void
    {
        $container = $this->bootstrap->getContainer();

        $registry = $container->get(WriterHandoverRegistry::class);

        $worker = $container->get(TaskWorkerService::class);
        self::assertInstanceOf(TaskWorkerService::class, $worker);
        self::assertSame(
            $registry,
            (new \ReflectionClass(TaskWorkerService::class))
                ->getProperty('writerHandoverRegistry')
                ->getValue($worker),
        );

        $probe = $container->get(MtimeRecencyProbe::class);
        self::assertInstanceOf(MtimeRecencyProbe::class, $probe);
        self::assertSame(
            $registry,
            (new \ReflectionClass(MtimeRecencyProbe::class))
                ->getProperty('writerHandoverRegistry')
                ->getValue($probe),
        );
    }

    /**
     * A restore must be visible to the container's own connection. The wiring, and then
     * the behavior it exists for.
     *
     * Why this test is not paranoia
     *
     * It is the test that was missing on 2026-08-12, when the restore's whole
     * notice-the-swap mechanism shipped inert. {@see MainDatabase} takes
     * {@see DatabaseEpoch} and {@see \App\Core\Database\SqliteRunnerFactory} as OPTIONAL
     * constructor parameters, PHP-DI's autowiring skips optional parameters, and the class
     * had no registered definition. So every process in production ran with
     * `$databaseEpoch = null` and {@see MainDatabase::reopenIfReplaced()} returned false
     * unconditionally, forever. The restore renamed the right file into place, said so,
     * and the entire app went on serving the database it had replaced until someone
     * restarted the service. Nothing failed; there was simply not one "reopening" line in
     * any log.
     *
     * Every unit test around that code passes the collaborators in by hand. The container
     * is the only place the omission was visible, which is why the assertion lives here.
     *
     * The second half drives the actual behavior rather than the wiring: bump the epoch
     * through the container's own {@see DatabaseEpoch}. The same instance the restore
     * uses, and require the container's own connection to notice. That is what would
     * still fail if the ports were bound to two different epoch files, or to a second
     * connection nobody queries through.
     */
    public function testARestoreIsVisibleToTheContainersOwnDatabaseConnection(): void
    {
        $container = $this->bootstrap->getContainer();

        $library = $container->get(MainDatabase::class);
        self::assertInstanceOf(MainDatabase::class, $library);

        $reflection = new ReflectionClass($library);
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);
        foreach ($constructor->getParameters() as $parameter) {
            if (!$parameter->isPromoted()) {
                continue;
            }
            self::assertNotNull(
                $reflection->getProperty($parameter->getName())->getValue($library),
                sprintf(
                    'MainDatabase::$%s resolved to null. PHP-DI skips optional constructor '
                    . 'parameters, so this collaborator needs an explicit binding in '
                    . 'LibraryDefinitions — without it a database restore is invisible to '
                    . 'every process until it is restarted.',
                    $parameter->getName(),
                ),
            );
        }

        // The epoch the restore bumps and the epoch the connection compares against have
        // to be one file. Resolved through the container rather than constructed here,
        // because "both ports point at the same runtime dir" is exactly the thing under
        // test.
        $epoch = $container->get(DatabaseEpoch::class);
        self::assertInstanceOf(DatabaseEpoch::class, $epoch);

        $replaceable = $container->get(ReplaceableDatabase::class);
        self::assertInstanceOf(ReplaceableDatabase::class, $replaceable);

        self::assertFalse(
            $replaceable->reopenIfReplaced(),
            'Nothing has replaced the database, so nothing should reopen.',
        );

        self::assertTrue($epoch->bump()->isSuccess(), 'The epoch file could not be written.');

        self::assertTrue(
            $replaceable->reopenIfReplaced(),
            'The epoch was bumped — the way a restore announces the swap — and the '
            . 'container\'s connection did not notice. This is the production failure of '
            . '2026-08-12 exactly.',
        );
        self::assertFalse(
            $replaceable->reopenIfReplaced(),
            'One bump must cost exactly one reopen, or every request reopens the database.',
        );

        // Still usable afterwards: reopenIfReplaced() closes and reopens the connection,
        // and a reopen that lost its PRAGMAs or its file would only surface on the next
        // query.
        self::assertSame(
            1,
            $library->getDb()->querySingle('SELECT 1'),
            'The connection is unusable after reopening onto the current file.',
        );
    }

    /**
     * A restore also has to invalidate what is cached in memory, and a version counter
     * cannot express that: the restored database carries its own `cache_versions` rows,
     * which can sit at the very same numbers the memoised entries were stored under. An
     * entry then compares equal to the current version and is served as fresh from a
     * database that no longer exists.
     *
     * {@see VersionedCache} therefore tracks the epoch itself, and this asserts it is
     * wired to the same file the rest of the restore path uses. The failure mode being a
     * cache that quietly answers from the pre-restore library on a process which has
     * otherwise reopened correctly.
     */
    public function testTheCacheDropsItsEntriesWhenTheDatabaseIsReplaced(): void
    {
        $container = $this->bootstrap->getContainer();

        $cache = $container->get(VersionedCache::class);
        self::assertInstanceOf(VersionedCache::class, $cache);
        $cache->beginRequest();

        $calls = 0;
        $loader = static function () use (&$calls): string {
            $calls++;

            return 'loaded';
        };

        self::assertSame('loaded', $cache->get('media_files', 'probe', $loader));
        $cache->beginRequest();
        self::assertSame('loaded', $cache->get('media_files', 'probe', $loader));
        self::assertSame(1, $calls, 'The entry should have been served from the cache.');

        $epoch = $container->get(DatabaseEpoch::class);
        self::assertInstanceOf(DatabaseEpoch::class, $epoch);
        self::assertTrue($epoch->bump()->isSuccess());
        $cache->beginRequest();

        self::assertSame('loaded', $cache->get('media_files', 'probe', $loader));
        self::assertSame(
            2,
            $calls,
            'The database was replaced, so every cached entry belongs to a file that is '
            . 'gone — the loader had to run again.',
        );
    }

    /**
     * The reader must come out of the container pointed at the real procfs.
     *
     * The assertNotNull sweep above cannot see this: an empty string is not null, and
     * a reader rooted at '' fails every read exactly the way an unsupported platform
     * does. The widget would quietly fall back to one process's PHP arena on a box
     * where the OS could have answered properly, and nothing would look broken.
     */
    public function testProcessMemoryReaderIsRootedAtTheRealProcfs(): void
    {
        $reader = $this->bootstrap->getContainer()->get(ProcessMemoryReader::class);
        self::assertInstanceOf(ProcessMemoryReader::class, $reader);

        $procRoot = (new ReflectionClass($reader))->getProperty('procRoot')->getValue($reader);

        self::assertSame('/proc', $procRoot);
    }

    /**
     * The splitting classes are autowired. MediaSplitter has never had a DI
     * definition. So nothing but a boot would otherwise catch a broken
     * constructor. Same nullable-default autowiring trap as the track-edit case
     * above.
     */
    public function testSplittingServicesResolveWithEveryConstructorDependency(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([
            SplitSegmentNamer::class,
            SplitEpisodeResolver::class,
            BlackScreenDetector::class,
            MediaSplitter::class,
            SplitMultiEpisodeFile::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            if ($constructor === null) {
                continue;
            }
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }
    }

    /**
     * SubFixer's container-built services resolve with every dependency.
     *
     * SubFixerOptions is not listed. It is per-run state, and its one constructor parameter is
     * optional, so PHP-DI would build an all-defaults instance.
     */
    public function testSubFixerServicesResolveWithEveryConstructorDependency(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([
            SubFixerPipelineFactory::class,
            SubFixerRunner::class,
            SubFixerTaskOptionsMapper::class,
            // The task itself: it takes seven constructor dependencies and is built by
            // ContainerTaskInstantiator, so a missing definition surfaces as a job that
            // dies at run time rather than as a failing unit test.
            FixSubtitleFiles::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            if ($constructor === null) {
                continue;
            }
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }
    }

    /**
     * The HLS classes: none of these is registered explicitly. They reach the
     * container only by autowiring through FileStreamController, so a broken
     * constructor surfaces as a 500 on a video preview rather than as a failing
     * unit test.
     */
    public function testHlsServicesResolveWithEveryConstructorDependency(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([
            FfmpegCapabilities::class,
            HlsPlaylistBuilder::class,
            HlsFfmpegCommandBuilder::class,
            HlsProcessSupervisor::class,
            KeyframeProber::class,
            HlsSessionManager::class,
            // The consumer: it injects all five, so a missing definition on any
            // of them fails here rather than in the browser.
            FileStreamController::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            if ($constructor === null) {
                continue;
            }
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }
    }

    /**
     * Settings → Logs must come out of the container with every collaborator present.
     *
     * The definition sweep above already proves the controller *resolves*. It is a
     * registered `autowire()` entry, but resolving is not the property that matters
     * here. {@see SettingsLogsController} is built by hand in its unit test, so a
     * constructor gaining an OPTIONAL parameter passes every test in the suite while
     * PHP-DI skips it in production and the controller runs with null: the
     * nullable-default autowiring trap that shipped the restore mechanism inert on
     * 2026-08-12 (see the MainDatabase case above).
     *
     * A required parameter is caught by the compiler; this is the half that is silent.
     * {@see LogViewerToolbar} is named because both the first paint and `GET
     * /ui/logs/state` route through it. Resolved to null, the page 500s and the open
     * viewer's dropdowns stop refreshing, which is the bug the presenter was extracted
     * to fix.
     */
    public function testSettingsLogsResolvesWithEveryConstructorDependency(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([
            LogViewerToolbar::class,
            SettingsLogsController::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            if ($constructor === null) {
                continue;
            }
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }
    }

    public function testLibraryStatisticsServicesResolveWithEveryConstructorDependency(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([
            ArtworkProxyUrlBuilder::class,
            LibraryStatisticsCalculator::class,
            LibraryStatisticsCache::class,
            LibraryStatisticsService::class,
            // The consumers: nothing registers these explicitly, so a broken
            // autowire surfaces here rather than on the statistics panel.
            LibraryController::class,
            LibraryStatsController::class,
            LibraryMaintenanceController::class,
            UpdateLibraryStatisticsSystemTask::class,
        ] as $className) {
            $service = $container->get($className);
            self::assertInstanceOf($className, $service);

            $reflection = new ReflectionClass($service);
            $constructor = $reflection->getConstructor();
            if ($constructor === null) {
                continue;
            }
            foreach ($constructor->getParameters() as $parameter) {
                if (!$parameter->isPromoted()) {
                    continue;
                }
                $value = $reflection->getProperty($parameter->getName())->getValue($service);
                self::assertNotNull(
                    $value,
                    sprintf('%s::$%s resolved to null.', $className, $parameter->getName()),
                );
            }
        }
    }

    /**
     * The statistics classes must hold no run state. They are memoized per process
     * and the app runs under FrankenPHP worker mode, so instances outlive the
     * request that used them, which is exactly how the `setTtlSeconds()` mutator
     * this split removed could let one request's TTL govern every later request in
     * the worker. The TTL is now a per-call argument; this keeps it that way.
     */
    public function testLibraryStatisticsClassesCarryNoMutableState(): void
    {
        $container = $this->bootstrap->getContainer();

        foreach ([
            LibraryStatisticsService::class,
            LibraryStatisticsCache::class,
            LibraryStatisticsCalculator::class,
            ArtworkProxyUrlBuilder::class,
        ] as $className) {
            self::assertSame(
                $container->get($className),
                $container->get($className),
                $className . ' is memoized, so it must not carry per-request state.',
            );

            foreach ((new ReflectionClass($className))->getProperties() as $property) {
                self::assertTrue(
                    $property->isReadOnly(),
                    sprintf(
                        '%s::$%s is mutable. Per-request values (the stats TTL above all) are '
                        . 'method arguments here, never instance state — a worker never dies '
                        . 'between requests.',
                        $className,
                        $property->getName(),
                    ),
                );
            }
        }
    }

    /**
     * The runner must hold no run state: it is resolved once per process and
     * $container->get() memoizes, so a second run() has to be unaffected by the
     * first. This exact shape once leaked live between task-worker jobs.
     */
    public function testSubFixerRunnerIsReusableAcrossRuns(): void
    {
        $container = $this->bootstrap->getContainer();

        self::assertSame(
            $container->get(SubFixerRunner::class),
            $container->get(SubFixerRunner::class),
            'SubFixerRunner is memoized, so it must not carry per-run state.',
        );

        $reflection = new ReflectionClass(SubFixerRunner::class);
        foreach ($reflection->getProperties() as $property) {
            self::assertTrue(
                $property->isReadOnly(),
                sprintf(
                    'SubFixerRunner::$%s is mutable; per-run state belongs in SubFixerPipeline.',
                    $property->getName(),
                ),
            );
        }
    }

    /**
     * The runtime database follows the active library override rather than the
     * fallback db_dir stored in config.json.
     */
    public function testRuntimeDatabaseFollowsMainDatabaseOverride(): void
    {
        $mainDatabase = $this->bootstrap->getContainer()->get(MainDatabase::class);
        self::assertInstanceOf(MainDatabase::class, $mainDatabase);

        $runtimePath = $mainDatabase->getDb()->querySingle(
            "SELECT file FROM pragma_database_list WHERE name = 'runtime'",
        );
        self::assertIsString($runtimePath);

        self::assertSame(
            str_replace('\\', '/', $this->tempDir . '/override/runtime.db'),
            str_replace('\\', '/', $runtimePath),
        );
    }

    /**
     * Verify the known-unresolvable list hasn't grown stale.
     *
     * If a key was added to KNOWN_UNRESOLVABLE but now resolves fine,
     * this test alerts us so we can remove it from the skip list.
     */
    public function testKnownUnresolvableKeysStillFail(): void
    {
        $known = $this->knownUnresolvable();
        if ($known === []) {
            $this->assertSame([], $known, 'No known-unresolvable keys to verify.');
            return;
        }

        $container = $this->bootstrap->getContainer();

        foreach ($known as $key => $reason) {
            $resolved = false;
            try {
                $container->get($key);
                $resolved = true;
                // @phpstan-ignore catch.swallowedException
            } catch (Throwable) {
                // Expected. Still fails.
                $this->addToAssertionCount(1);
            }

            if ($resolved) {
                self::fail(
                    "{$key} was marked as known-unresolvable but resolved successfully. "
                    . "Remove it from KNOWN_UNRESOLVABLE. (Reason was: {$reason})",
                );
            }
        }
    }

    /** A run's time limits, the commands under them, and their backstop read one clock, so a stored reading can be compared. */
    public function testTimeLimitsReadTheClockThatLeavesSleepOut(): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ([[CommandRunner::class, 'monotonicClock'], [TaskDeadline::class, 'clock'], [JobDeadlineDuty::class, 'clock']] as [$class, $property]) {
            $holder = $container->get($class);
            self::assertInstanceOf($class, $holder);
            self::assertInstanceOf(AwakeClock::class, (new ReflectionClass($class))->getProperty($property)->getValue($holder), $class);
        }
        self::assertSame($container->get(TaskDeadline::class), $container->get(CommandDeadline::class));
    }
}
