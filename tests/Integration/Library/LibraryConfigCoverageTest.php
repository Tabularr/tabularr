<?php

declare(strict_types=1);

namespace Tests\Integration\Library;

use App\Config\AppSettingsRepository;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Cleanup\HeldConfigRemoval;
use App\Library\Cleanup\HeldLibraries;
use App\Library\Cleanup\LibraryPathDeletionCleaner;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Libraries\Location\MediaLocationMoveJournal;
use App\Library\Scanner\FileSearch;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\LibraryWriteOrigin;
use App\Library\TitleTags\TitleTagRepository;
use App\MediaServer\MediaServerIdentityRefresh;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\Web\Controllers\PathListController;
use App\Web\Controllers\PathNavController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Repositories\PathNavRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins library configuration and navigation against a migrated disposable database. */
final class LibraryConfigCoverageTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $configPath;
    private SqliteConnection $db;
    private LibraryRepository $libraries;
    private LibraryConfigSyncService $sync;
    private PathNavController $nav;
    private PathListController $pathLists;
    private PathNavRepository $pathListRepository;
    private LibraryRegistry $registry;
    private AppSettingsRepository $settings;
    private LoggerInterface $logger;

    /** @var list<string> */
    private array $events = [];
    /** @var list<array{string, string}> */
    private array $cleaned = [];

    private \App\Config\Config $webSettingsConfig;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('library-config-coverage');
        $this->configPath = $this->tempDir . '/config.json';
        $this->writeConfig([]);
        $this->logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($this->logger);
        $factory = new SqliteRunnerFactory();
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static fn(string $namespace, string $key, callable $load): mixed => $load());
        $cache->method('bump')->willReturn(Result::success());
        $this->db = new SqliteConnection($this->tempDir . '/tabularr.db');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->tempDir . '/tabularr.db');
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $main, $this->logger, new RuntimeDatabase($this->logger, $this->tempDir), new CacheSchema($this->logger), MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $config->method('settingInt')->willReturn(0);
        $loader = new ConfigDocumentLoader();
        $normalizer = new ConfigNormalizer();
        $resolver = new MountMapResolver($config, $this->logger);
        $connections = new ConnectionRegistry($config, $loader, $normalizer, $cache, $this->logger);
        $this->registry = new LibraryRegistry($config, $loader, $normalizer, $cache, $connections, $this->logger, $resolver);
        $this->settings = new AppSettingsRepository($main, $this->logger, $factory, $cache, $handler);
        $this->libraries = new LibraryRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $factory, $this->logger, $cache, $handler);
        $cleaner = self::createStub(LibraryPathDeletionCleaner::class);
        $cleaner->method('softDeleteFilesForRemovedPath')->willReturnCallback(function (string $path, string $now, string $reason, array $keptPaths = []): Result {
            $this->cleaned[] = $keptPaths === [] ? [$path, $reason] : [$path, $reason, $keptPaths];
            return Result::success();
        });
        $supervisor = self::createStub(BackgroundSupervisor::class);
        $supervisor->method('ensureRunning')->willReturn(Result::success());
        $events = self::createStub(EventRecorder::class);
        $events->method('record')->willReturnCallback(function (EventType $type, string $message): void {
            $this->events[] = $message;
        });
        $this->sync = new LibraryConfigSyncService(
            $config,
            $this->settings,
            $this->libraries,
            new ConnectionRepository($main, $factory, $this->logger, new MediaServerSweepRepository($main, $factory, $this->logger), new \App\Connections\Registry\ConnectionDataClearRepository($main, $this->logger, $factory)),
            $cleaner,
            $handler,
            $this->logger,
            $normalizer,
            new ConfigJsonStore($loader, $normalizer, $cache, $handler),
            $connections,
            $this->registry,
            $cache,
            $resolver,
            $supervisor,
            self::createStub(MediaServerIdentityRefresh::class),
            $events,
            new MediaFileScopeRepository($main, $this->logger, $factory),
            new BulkDeletionGuard($config),
            new DirectoryWriteProbe(),
            ProbeGuardFactory::probesEverything(),
            new MediaLocationMoveJournal($this->tempDir . '/media-location-move.json'),
            FixedWritePolicy::readAndWrite(),
            new \App\Connections\Registry\MissingConnections($main, $this->logger, $factory, new \App\Connections\Registry\ConnectionDataPurges()),
            new HeldLibraries(new HeldConfigRemoval($this->settings, $handler), $config, new ConfigJsonStore($loader, $normalizer, $cache, $handler), $normalizer, $this->libraries, new MediaFileScopeRepository($main, $this->logger, $factory)),
            new \App\Library\Merge\ScanOwedMergeRepository($main, $this->logger, $factory, new \App\Library\Owed\OwedWorkLedger($main, $this->logger, $factory)),
            self::createStub(\App\Library\Exclusions\AppFolderPlaces::class),
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            // No marker in the test's folders, so the hold never applies.
            new \App\Core\Database\Migration\SharedCopyHold($this->tempDir, $this->tempDir, $this->tempDir . '/tabularr.db'),
        );
        $this->webSettingsConfig = $this->settingsConfig();
        $this->pathListRepository = new PathNavRepository($this->settings, $this->webSettings($this->settings, $this->webSettingsConfig));
        $this->pathLists = new PathListController($this->pathListRepository, new CheckedViewRenderer(dirname(__DIR__, 3) . '/src/Web/Views'), $handler, $this->logger);
        $this->nav = new PathNavController(
            new PathNavRepository($this->settings, $this->webSettings($this->settings, $this->webSettingsConfig)),
            new CheckedViewRenderer(dirname(__DIR__, 3) . '/src/Web/Views'),
            $this->libraries,
            new TitleTagRepository($main, $this->logger, $factory),
            $handler,
            $this->logger,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Addition, rename, removal and restoration keep the row identity and navigation scope. */
    public function testLibraryLifecycle(): void
    {
        $root = $this->root('Movies');
        $saved = $this->sync->saveLibraries($this->entries('movies', 'Movies', $root));
        $id = (int) $this->db->querySingle("SELECT id FROM libraries WHERE config_key = 'movies'");
        $added = [$saved->isSuccess(), $this->libraries->loadNameMap(), $this->folderTargets($root)];
        $renamed = $this->sync->saveLibraries($this->entries('movies', 'Cinema', $root));
        $renameState = [$renamed->isSuccess(), $this->libraries->loadNameMap(), $this->folderTargets($root)];
        $removed = $this->sync->saveLibraries([]);
        $removeState = [$removed->isSuccess(), $this->libraries->loadNameMap(), $this->subfolders($root)->getStatusCode()];
        $restored = $this->sync->saveLibraries($this->entries('movies', 'Cinema', $root));
        self::assertSame([
            [true, [$id => 'Movies'], [$root . '/Title']],
            [true, [$id => 'Cinema'], [$root . '/Title']],
            [true, [], 403],
            true, [$id => 'Cinema'],
            ['Added the library "Movies".', 'Library settings were updated.', 'Removed the library "Cinema".', 'Added the library "Cinema".'],
            [[$root, 'library_deleted']],
        ], [$added, $renameState, $removeState, $restored->isSuccess(), $this->libraries->loadNameMap(), $this->events, $this->cleaned]);
    }

    /** @return iterable<string, array{string}> */
    public static function namesAfterTheIdChange(): iterable
    {
        yield 'same name' => ['Movies'];
        yield 'new name' => ['Films'];
    }

    /** A changed id keeps the row, its path and its files, whether or not the name changes too. */
    #[DataProvider('namesAfterTheIdChange')]
    public function testChangingTheIdKeepsTheLibraryRow(string $name): void
    {
        $root = $this->root('Movies');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('movies', 'Movies', $root)));
        $id = (int) $this->db->querySingle("SELECT id FROM libraries WHERE config_key = 'movies'");
        $saved = $this->sync->saveLibraries($this->entries('films', $name, $root), previousKeys: ['films' => 'movies']);
        self::assertSame([
            true, [$id => $name], 'films',
            (string) $id,
            [],
            ['Added the library "Movies".', 'Library settings were updated.'],
        ], [
            $saved->isSuccess(), $this->libraries->loadNameMap(), $this->db->querySingle('SELECT config_key FROM libraries WHERE id = ' . $id),
            $this->db->querySingle('SELECT group_concat(library_id) FROM library_paths WHERE deleted_at IS NULL'),
            $this->cleaned,
            $this->events,
        ]);
    }

    /** An id a removed library still holds passes to the renamed library, which keeps its row. */
    public function testChangingTheIdToARemovedLibrarysIdKeepsTheRenamedRow(): void
    {
        $old = $this->root('Old');
        $root = $this->root('Movies');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('films', 'Films', $old)));
        $retired = (int) $this->db->querySingle("SELECT id FROM libraries WHERE config_key = 'films'");
        self::assertSucceeded($this->sync->saveLibraries($this->entries('movies', 'Movies', $root)));
        $id = (int) $this->db->querySingle("SELECT id FROM libraries WHERE config_key = 'movies'");
        $saved = $this->sync->saveLibraries($this->entries('films', 'Cinema', $root), previousKeys: ['films' => 'movies']);
        self::assertSame(
            [true, [$id => 'Cinema'], 'films', null, [[$old, 'library_deleted']]],
            [
                $saved->isSuccess(), $this->libraries->loadNameMap(),
                $this->db->querySingle('SELECT config_key FROM libraries WHERE id = ' . $id),
                $this->db->querySingle('SELECT config_key FROM libraries WHERE id = ' . $retired),
                $this->cleaned,
            ],
        );
    }

    /** A config.json that changes both the id and the name gets a new row, and the still configured files stay live. */
    public function testReplacingALibraryRowSoftDeletesNothingUnderItsConfiguredPath(): void
    {
        $root = $this->root('Movies');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('movies', 'Movies', $root)));
        $saved = $this->sync->saveLibraries($this->entries('films', 'Films', $root));
        self::assertSame([true, ['Films'], []], [$saved->isSuccess(), array_values($this->libraries->loadNameMap()), $this->cleaned]);
    }

    /** Removing a library keeps the files under a path that another library configures inside it. */
    public function testRemovingALibraryKeepsAPathConfiguredInsideIt(): void
    {
        $root = $this->root('Media');
        mkdir($root . '/Movies/Title', 0777, true);
        self::assertSucceeded($this->sync->saveLibraries($this->entries('media', 'Media', $root)));
        $saved = $this->sync->saveLibraries($this->entries('movies', 'Movies', $root . '/Movies'));
        self::assertSame([true, [[$root, 'library_deleted', [$root . '/Movies']]]], [$saved->isSuccess(), $this->cleaned]);
    }

    /**
     * A backslash separates folders only on Windows. Elsewhere it is a character of a name,
     * so a backslash spelling names another folder there.
     *
     * @return iterable<string, array{string}>
     */
    public static function separators(): iterable
    {
        yield 'forward slash' => ['/'];
        if (PHP_OS_FAMILY === 'Windows') {
            yield 'backslash' => ['\\'];
        }
    }

    /** Both separator spellings preserve the canonical root and the scan leaves its contents intact. */
    #[DataProvider('separators')]
    public function testRootSpellingAndScanLeaveTheRootUntouched(string $separator): void
    {
        $root = $this->root('Films 日本語 with spaces');
        file_put_contents($root . '/Title/movie.mkv', 'media bytes');
        $spelling = str_replace('/', $separator, $root);
        $saved = $this->sync->saveLibraries($this->entries('films', 'Films', $spelling));
        $before = $this->tree($root);
        $search = $this->scan([$root]);
        $verified = $this->sync->verifyLibraryPath($spelling)->getValue();
        self::assertSame([true, [$root], [$root . '/Title'], [$root . '/Title/movie.mkv'], $before, [$root, true, true]], [
            $saved->isSuccess(), $this->libraries->listPathStrings()->getValue(), $this->folderTargets($spelling),
            $search->getFiles(), $this->tree($root), [$verified['path'], $verified['exists'], $verified['writable']],
        ]);
    }

    /** A missing root requires an import override and remains absent after discovery. */
    public function testMissingRootCanBeImportedAndRenamedButIsNotCreated(): void
    {
        $missing = $this->tempDir . '/Absent 日本語';
        $entries = $this->entries('offline', 'Offline', $missing);
        $refused = $this->sync->saveLibraries($entries);
        $initial = [$refused->isFailure(), $this->libraries->listLibraries()->getValue(), $this->readConfig()['libraries']];
        $imported = $this->sync->saveLibraries($entries, requirePathsExist: false);
        $renamed = $this->sync->saveLibraries($this->entries('offline', 'Sleeping NAS', $missing));
        $scan = $this->scan([$missing]);
        $response = $this->subfolders($missing);
        self::assertSame([[true, [], []], true, true, [$missing], [], false, true, ['path' => $missing, 'exists' => false, 'writable' => null, 'detail' => ''], [$missing => false]], [
            $initial, $imported->isSuccess(), $renamed->isSuccess(), $this->libraries->listPathStrings()->getValue(),
            $scan->getFiles(), file_exists($missing), str_contains($response->getBody(), 'No subfolders found.'),
            $this->sync->verifyLibraryPath($missing)->getValue(), $this->batchFolders([$missing]),
        ]);
    }

    /** @return iterable<string, array{string}> */
    public static function conflicts(): iterable
    {
        yield 'same root' => [''];
        yield 'nested root' => ['/Title'];
    }

    /** Duplicate and nested roots fail before either store changes. */
    #[DataProvider('conflicts')]
    public function testOverlappingRootsAreRefusedWithoutChangingEitherStore(string $suffix): void
    {
        $root = $this->root('Primary');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('primary', 'Primary', $root)));
        $before = file_get_contents($this->configPath);
        $entries = array_merge($this->entries('primary', 'Primary', $root), $this->entries('second', 'Second', $root . $suffix));
        $save = $this->sync->saveLibraries($entries);
        $projection = $this->libraries->syncFromConfig([
            new Library('primary', 'Primary', '', [new LibraryPath($root, 'movie', 1, null, false)]),
            new Library('second', 'Second', '', [new LibraryPath($root . $suffix, 'movie', 1, null, false)]),
        ]);
        self::assertSame([true, true, $before, [$root], [$root . '/Title'], []], [
            $save->isFailure(), $projection->isFailure(), file_get_contents($this->configPath),
            $this->libraries->listPathStrings()->getValue(), $this->folderTargets($root), $this->folderTargets($root . '/Title'),
        ]);
    }

    /** A sibling sharing a name prefix becomes navigable only after it is configured. */
    public function testSiblingPrefixIsOutsideTheNavigationScope(): void
    {
        $root = $this->root('Media');
        $sibling = $this->root('Media extra');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('media', 'Media', $root)));
        self::assertSame([403, '', [$root . '/Title'], 200, [$sibling . '/Title']], [
            $this->subfolders($sibling)->getStatusCode(), $this->subfolders($sibling)->getBody(), $this->folderTargets($root),
            $this->sync->saveLibraries(array_merge($this->entries('media', 'Media', $root), $this->entries('extra', 'Extra', $sibling)))->isSuccess() ? $this->subfolders($sibling)->getStatusCode() : 0,
            $this->folderTargets($sibling),
        ]);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function disagreements(): iterable
    {
        yield 'only in config' => [true, false];
        yield 'only in database' => [false, true];
        yield 'different roots and names' => [true, true];
    }

    /** Reconciliation follows the file and preserves its bytes in every disagreement direction. */
    #[DataProvider('disagreements')]
    public function testConfigOwnsTheProjectionWhenTheStoresDisagree(bool $inConfig, bool $inDb): void
    {
        $fileRoot = $this->root('Configured');
        $dbRoot = $this->root('Database');
        if ($inDb) {
            self::assertSucceeded($this->libraries->syncFromConfig([new Library('library', 'Database', '', [new LibraryPath($dbRoot, 'movie', 1, null, false)])]));
        }
        $this->writeConfig($inConfig ? $this->entries('library', 'Configured', $fileRoot) : []);
        $before = file_get_contents($this->configPath);
        $sync = $this->sync->syncFromConfigIfNeeded();
        self::assertSame([true, $before, $inConfig ? [$fileRoot] : [], $inConfig ? 200 : 403, 403, 'file_to_db'], [
            $sync->isSuccess(), file_get_contents($this->configPath), $this->libraries->listPathStrings()->getValue(),
            $this->subfolders($fileRoot)->getStatusCode(), $this->subfolders($dbRoot)->getStatusCode(), $this->sync->getSyncStatus()['last_sync_direction'],
        ]);
    }

    /** An unchanged file signature skips reconciliation until the caller forces it. */
    public function testMatchingSignatureLeavesDatabaseDriftUntilForcedSync(): void
    {
        $root = $this->root('Movies');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('movies', 'Movies', $root)));
        $this->db->exec("UPDATE libraries SET name = 'Database edit'");
        $noop = $this->sync->syncFromConfigIfNeeded();
        $drift = array_values($this->libraries->loadNameMap());
        $forced = $this->sync->syncFromConfigIfNeeded(force: true);
        self::assertSame([true, ['Database edit'], true, ['Movies'], [$root . '/Title']], [
            $noop->isNoOp(), $drift, $forced->isSuccess(), array_values($this->libraries->loadNameMap()), $this->folderTargets($root),
        ]);
    }

    /** A save of the libraries is the confirmation, so nothing reports the removal as held after it. */
    public function testARestoreOfTheLibrariesEndsAHeldRemovalAndASaveIsRefusedUntilThen(): void
    {
        $old = $this->root('Old');
        $new = $this->root('New');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('old', 'Old', $old)));
        $this->db->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('" . $this->db->escapeString($old . '/Title/movie.mkv') . "', 'movie.mkv', 'mkv', 1, 1, CURRENT_TIMESTAMP)");
        self::assertSucceeded($this->libraries->recomputeMediaFileLibraryAffinity());
        $this->writeConfig($this->entries('new', 'New', $new));
        $held = new HeldConfigRemoval($this->settings, new ResultHandler($this->logger));

        self::assertTrue($this->sync->syncFromConfigIfNeeded()->isNoOp());
        self::assertNotNull($held->record()->getValue());
        self::assertSame(['Old'], array_values($this->libraries->loadNameMap()));

        self::assertTrue($this->sync->saveLibraries($this->entries('new', 'New', $new))->isFailure());
        self::assertSame(['Old'], array_values($this->libraries->loadNameMap()));
        self::assertNotNull($held->record()->getValue());

        self::assertSucceeded($this->sync->saveLibraries($this->entries('new', 'New', $new), origin: LibraryWriteOrigin::Settled));

        self::assertSame(['New'], array_values($this->libraries->loadNameMap()));
        self::assertNull($held->record()->getValue());
    }

    /**
     * A media location move that died after writing config.json and before its commit gets
     * config.json back, so the sync retires nothing.
     */
    public function testAMoveThatStoppedBeforeItsCommitGetsConfigJsonBack(): void
    {
        $old = $this->root('Old');
        $new = $this->root('New');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('library', 'Library', $old)));
        $this->writeMoveRecord($this->readConfig());
        $this->writeConfig($this->entries('library', 'Library', $new));

        $sync = $this->sync->syncFromConfigIfNeeded();

        self::assertFalse($sync->isFailure(), $sync->getMessage());
        self::assertSame([[$old], $old, []], [
            $this->libraries->listPathStrings()->getValue(), self::at($this->readConfig(), 'libraries', 0, 'paths', 0, 'path'), $this->cleaned,
        ]);
        self::assertFileDoesNotExist($this->tempDir . '/media-location-move.json');
    }

    /** A move that died after its commit keeps the config.json it wrote. */
    public function testAMoveThatStoppedAfterItsCommitKeepsConfigJson(): void
    {
        $old = $this->root('Old');
        $new = $this->root('New');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('library', 'Library', $old)));
        $original = $this->readConfig();
        self::assertSucceeded($this->sync->saveLibraries($this->entries('library', 'Library', $new)));
        $this->writeMoveRecord($original);

        $sync = $this->sync->syncFromConfigIfNeeded();

        self::assertTrue($sync->isNoOp(), $sync->getMessage());
        self::assertSame([[$new], $new], [$this->libraries->listPathStrings()->getValue(), self::at($this->readConfig(), 'libraries', 0, 'paths', 0, 'path')]);
        self::assertFileDoesNotExist($this->tempDir . '/media-location-move.json');
    }

    /** The sync waits while a move holds its record, because config.json is ahead of the commit. */
    public function testASyncWaitsWhileAMoveIsRunning(): void
    {
        $old = $this->root('Old');
        $new = $this->root('New');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('library', 'Library', $old)));
        $running = new MediaLocationMoveJournal($this->tempDir . '/media-location-move.json');
        self::assertSucceeded($running->begin($this->readConfig()));
        $this->writeConfig($this->entries('library', 'Library', $new));

        try {
            $sync = $this->sync->syncFromConfigIfNeeded();
        } finally {
            $running->end();
        }

        self::assertSame([true, 'A media location move is running, so config.json is synced after it.', [$old], []], [
            $sync->isNoOp(), $sync->getMessage(), $this->libraries->listPathStrings()->getValue(), $this->cleaned,
        ]);
    }

    /** A refused signature write reports failure after library rows become visible. */
    public function testFailedSyncMetadataReportsFailureAfterTheProjectionChanges(): void
    {
        $root = $this->root('Configured');
        $this->writeConfig($this->entries('library', 'Configured', $root));
        $before = file_get_contents($this->configPath);
        $this->db->exec("CREATE TRIGGER refuse_signature BEFORE INSERT ON app_settings WHEN NEW.setting_key = 'config_sync.config_json_hash' BEGIN SELECT RAISE(ABORT, 'Refused signature'); END");
        $sync = $this->sync->syncFromConfigIfNeeded(force: true);
        self::assertSame([true, $before, [$root], [$root . '/Title'], ''], [
            $sync->isFailure(), file_get_contents($this->configPath), $this->libraries->listPathStrings()->getValue(),
            $this->folderTargets($root), $this->sync->getSyncStatus()['config_json_hash'],
        ]);
    }

    /** A replacement root changes navigation scope, cleanup reason and file affinity. */
    public function testReplacingARootRetiresTheOldPathAndReassignsFileAffinity(): void
    {
        $old = $this->root('Old');
        $new = $this->root('New');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('library', 'Library', $old)));
        $oldPathId = (int) $this->db->querySingle('SELECT id FROM library_paths');
        $libraryId = (int) $this->db->querySingle('SELECT id FROM libraries');
        $statement = $this->db->prepare("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:path, 'movie.mkv', 'mkv', 1, 1, CURRENT_TIMESTAMP)");
        if ($statement === false) {
            $this->logger->error($this->db->lastErrorMsg(), 'LibraryConfigCoverageTest');
            self::fail($this->db->lastErrorMsg());
        }
        foreach ([$old, $new] as $root) {
            $statement->bindValue(':path', $root . '/Title/movie.mkv', SQLITE3_TEXT);
            $statement->execute();
        }
        self::assertSucceeded($this->libraries->recomputeMediaFileLibraryAffinity());
        $before = $this->db->querySingle('SELECT library_id FROM media_files WHERE id = 1');
        $save = $this->sync->saveLibraries($this->entries('library', 'Library', $new));
        self::assertSame([true, $libraryId, null, $libraryId, [], 403, [$new . '/Title'], [[$old, 'library_path_deleted']]], [
            $save->isSuccess(), $before, $this->db->querySingle('SELECT library_id FROM media_files WHERE id = 1'),
            $this->db->querySingle('SELECT library_id FROM media_files WHERE id = 2'), $this->libraries->getPathById($oldPathId)->getValue(),
            $this->subfolders($old)->getStatusCode(), $this->folderTargets($new), $this->cleaned,
        ]);
    }

    /** @return iterable<string, array{string}> */
    public static function damagedConfigs(): iterable
    {
        yield 'malformed JSON' => ['{invalid json'];
        yield 'non-object JSON' => ['null'];
        yield 'missing file' => ['missing'];
        yield 'unreadable file' => ['unreadable'];
    }

    /** A damaged document refuses both saves before any database write. */
    #[DataProvider('damagedConfigs')]
    public function testDamagedConfigPreservesLibrariesAndConnections(string $damage): void
    {
        $root = $this->root('Movies');
        self::assertSucceeded($this->sync->saveConnections(['radarr' => ['name' => 'Radarr', 'type' => 'radarr', 'address' => 'localhost']]));
        self::assertSucceeded($this->sync->saveLibraries($this->entries('movies', 'Movies', $root)));
        $this->db->exec('CREATE TABLE save_attempts (target TEXT)');
        $this->db->exec("CREATE TRIGGER observe_libraries AFTER UPDATE ON libraries BEGIN INSERT INTO save_attempts VALUES ('libraries'); END");
        $this->db->exec("CREATE TRIGGER observe_connections AFTER UPDATE ON connections BEGIN INSERT INTO save_attempts VALUES ('connections'); END");
        if ($damage === 'missing' || $damage === 'unreadable') {
            unlink($this->configPath);
            if ($damage === 'unreadable') {
                mkdir($this->configPath);
            }
        } else {
            file_put_contents($this->configPath, $damage);
        }

        $librarySave = @$this->sync->saveLibraries($this->entries('new', 'New', $root));
        $connectionSave = @$this->sync->saveConnections([]);

        self::assertSame([true, true, ['Movies'], [$root], 'Radarr', 0, []], [
            $librarySave->isFailure(), $connectionSave->isFailure(), array_values($this->libraries->loadNameMap()),
            $this->libraries->listPathStrings()->getValue(),
            $this->db->querySingle('SELECT name FROM connections WHERE deleted_at IS NULL'),
            $this->db->querySingle('SELECT count(*) FROM save_attempts'), $this->cleaned,
        ]);
        self::assertSame(in_array($damage, ['missing', 'unreadable'], true) ? false : $damage, is_file($this->configPath) ? file_get_contents($this->configPath) : false);
    }

    /** A failed file write restores database libraries, work folders and connection fields. */
    public function testReadOnlyConfigRestoresDatabaseStateDespiteFileDrift(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Windows refuses replacement of a read-only config file.');
        }
        $root = $this->root('Movies');
        $workRoot = $this->root('Downloads');
        self::assertSucceeded($this->sync->saveConnections([
            'radarr' => ['name' => 'Radarr', 'type' => 'radarr', 'address' => 'localhost', 'api_key' => 'fixture-key'],
            'plex' => ['name' => 'Plex', 'type' => 'plex', 'address' => 'localhost'],
        ]));
        $entries = [
            ['id' => 'movies', 'name' => 'Movies', 'description' => 'Database description', 'paths' => [[
                'path' => $root, 'media_type' => 'movie', 'connection_id' => 'radarr', 'title_depth' => 2,
                'media_servers' => [],
            ]]],
            ['id' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => [[
                'path' => $workRoot, 'media_type' => 'movie', 'connection_id' => 'radarr', 'media_servers' => ['plex'],
            ]]],
            ['id' => 'empty', 'name' => 'Empty', 'paths' => []],
        ];
        self::assertSucceeded($this->sync->saveLibraries($entries));
        $before = $this->libraries->listLibrariesWithPaths()->getValue();
        $workId = $this->libraries->listHiddenLibraryIds()->getValue();
        $snapshot = $this->libraries->snapshotConfig()->getValue();
        $this->writeConfig([]);
        $fileBefore = file_get_contents($this->configPath);
        chmod($this->configPath, 0444);
        try {
            $librarySave = $this->sync->saveLibraries([], keepUnsubmittedWorkFolders: false);
            $connectionSave = $this->sync->saveConnections([]);
        } finally {
            chmod($this->configPath, 0644);
            $temporaryPath = $this->configPath . '.' . getmypid() . '.tmp';
            if (is_file($temporaryPath)) {
                chmod($temporaryPath, 0600);
                unlink($temporaryPath);
            }
        }

        self::assertTrue($librarySave->isFailure());
        self::assertTrue($connectionSave->isFailure());
        self::assertSame($before, $this->libraries->listLibrariesWithPaths()->getValue());
        self::assertSame($workId, $this->libraries->listHiddenLibraryIds()->getValue());
        self::assertEquals($snapshot, $this->libraries->snapshotConfig()->getValue());
        self::assertSame('fixture-key', $this->db->querySingle("SELECT api_key FROM connections WHERE config_key = 'radarr' AND deleted_at IS NULL"));
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM connections WHERE deleted_at IS NULL'));
        self::assertSame($fileBefore, file_get_contents($this->configPath));
        self::assertSame([], $this->cleaned);
    }

    /** A denied directory listing keeps the configured root and reports an incomplete scan. */
    public function testUnreadableRootRetainsConfigurationAndReportsAnIncompleteWalk(): void
    {
        $root = $this->root('Unreadable');
        self::assertSucceeded($this->sync->saveLibraries($this->entries('offline', 'Offline', $root)));
        $before = $this->tree($root);
        $account = (string) getenv('USERNAME');
        try {
            if (DIRECTORY_SEPARATOR === '\\') {
                (new Process(['icacls', $root, '/deny', $account . ':(RD)']))->mustRun();
            } else {
                chmod($root, 0000);
            }
            clearstatcache();
            if (@scandir($root) !== false) {
                // An account holding a bypass, such as an elevated Windows administrator or
                // root, still lists the directory, so the fixture proves nothing there.
                self::markTestSkipped('This account lists a directory its permissions refuse.');
            }
            self::assertTrue(is_dir($root), 'The fixture keeps directory metadata readable.');
            $sync = $this->sync->syncFromConfigIfNeeded(force: true);
            $scan = $this->scan([$root]);
            $response = $this->subfolders($root);
            $observed = [$sync->isSuccess(), $this->libraries->listPathStrings()->getValue(), $response->getStatusCode(), str_contains($response->getBody(), 'No subfolders'), $this->batchFolders([$root]), $scan->getFiles(), $scan->getUnreadableDirectories()];
        } finally {
            if (DIRECTORY_SEPARATOR === '\\') {
                (new Process(['icacls', $root, '/remove:d', $account]))->mustRun();
            } else {
                chmod($root, 0755);
            }
            clearstatcache();
        }
        self::assertSame([[true, [$root], 200, true, [$root => false], [], [$root]], $before], [$observed, $this->tree($root)]);
    }

    /** Favorite forms and panels round-trip edits through the owning settings store. */
    public function testFavoritePartialsRoundTripTheLibraryRootAndItsEditedFields(): void
    {
        $root = $this->root('Films 日本語');
        $newForm = $this->formValues($this->pathLists->favorites(new Request('GET', '/', ['form' => 'add', 'path' => $root])));
        self::assertSame(['edit-id' => '', 'path' => $root, 'label' => 'Films 日本語', 'group' => '', 'icon' => 'fa-folder'], $newForm);
        $created = $this->pathLists->saveFavorite($this->post(['path' => $root, 'label' => 'Films', 'group' => 'Library', 'icon' => 'fa-film']));
        self::assertStringContainsString('Films', $created->getBody());
        $favorite = $this->pathListRepository->loadFavorites()[0];
        self::assertSame(['path' => $root, 'label' => 'Films', 'icon' => 'fa-film', 'group' => 'Library'], array_diff_key($favorite, ['id' => true]));
        $id = $favorite['id'];
        $edited = $this->pathLists->saveFavorite($this->post(['id' => $id, 'path' => $root . '/Title', 'label' => 'Edited <Films>', 'group' => '日本語', 'icon' => 'invalid']));
        self::assertStringContainsString('Edited &lt;Films&gt;', $edited->getBody());
        $editForm = $this->formValues($this->pathLists->favorites(new Request('GET', '/', ['form' => 'edit', 'id' => $id])));
        self::assertSame(['edit-id' => $id, 'path' => $root . '/Title', 'label' => 'Edited <Films>', 'group' => '日本語', 'icon' => 'fa-folder'], $editForm);
        $deleted = $this->pathLists->deleteFavorite($this->post(['id' => $id]));
        self::assertStringContainsString('No favorites yet.', $deleted->getBody());
        self::assertSame([], $this->pathListRepository->loadFavorites());
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function favoriteRefusals(): iterable
    {
        yield 'empty path' => ['empty', 200, 'Path is required.'];
        yield 'unknown id' => ['unknown', 200, 'Favorite not found.'];
        yield 'full list' => ['full', 200, 'Favorites limit reached (1).'];
    }

    /** A refused favorite edit returns its status and leaves the stored list intact. */
    #[DataProvider('favoriteRefusals')]
    public function testFavoritePartialRefusalsPreserveTheList(string $case, int $status, string $message): void
    {
        $root = $this->root('Films');
        $stored = [['id' => 'kept', 'path' => $root, 'label' => 'Kept', 'icon' => 'fa-film', 'group' => '']];
        self::assertSucceeded($this->settings->upsertJson(PathNavRepository::FAVORITES_KEY, $stored));
        self::assertSucceeded($this->settings->upsertRaw('path_nav.favorites_max', '1'));
        $this->webSettings($this->settings, $this->webSettingsConfig);
        $response = $this->pathLists->saveFavorite($this->post(['path' => $case === 'empty' ? '  ' : $root . '/Title', 'id' => $case === 'unknown' ? 'missing' : '']));
        self::assertSame([$status, true, $stored], [$response->getStatusCode(), str_contains($response->getBody(), $message), $this->pathListRepository->loadFavorites()]);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function navigationWriteFailures(): iterable
    {
        yield 'save favorite' => ['saveFavorite', 'Failed to save favorite.', 200];
        yield 'delete favorite' => ['deleteFavorite', 'Failed to delete favorite.', 200];
        yield 'clear history' => ['clearRecent', 'Failed to clear history.', 200];
    }

    /** Failed navigation writes report the refusal and preserve both persisted lists. */
    #[DataProvider('navigationWriteFailures')]
    public function testNavigationWriteFailuresKeepThePersistedLists(string $method, string $message, int $status): void
    {
        $root = $this->root('Films');
        $stored = [['id' => 'kept', 'path' => $root, 'label' => 'Kept', 'icon' => 'fa-film', 'group' => '']];
        self::assertSucceeded($this->settings->upsertJson(PathNavRepository::FAVORITES_KEY, $stored));
        self::assertSucceeded($this->settings->upsertJson(PathNavRepository::RECENT_PATHS_KEY, [['path' => $root, 'at' => 1]]));
        $this->db->exec("CREATE TRIGGER refuse_settings BEFORE UPDATE ON app_settings BEGIN SELECT RAISE(ABORT, 'Refused settings write'); END");
        $request = $this->post(['id' => 'kept', 'path' => $root, 'label' => 'Changed']);
        $response = match ($method) {
            'saveFavorite' => $this->pathLists->saveFavorite($request),
            'deleteFavorite' => $this->pathLists->deleteFavorite($request),
            default => $this->pathLists->clearRecent($request),
        };
        self::assertSame([$status, true, $stored, [['path' => $root, 'at' => 1]]], [
            $response->getStatusCode(), str_contains($response->getBody(), $message),
            $this->pathListRepository->loadFavorites(),
            $this->pathListRepository->loadRecentPaths(),
        ]);
    }

    /** Clearing history removes persisted paths and returns the empty panel. */
    public function testClearingHistoryReturnsAnEmptyPanelAndPersistsTheEmptyList(): void
    {
        $root = $this->root('Films');
        self::assertSucceeded($this->settings->upsertJson(PathNavRepository::RECENT_PATHS_KEY, [['path' => $root, 'at' => 1]]));
        $response = $this->pathLists->clearRecent($this->post([]));
        self::assertSame([200, true, []], [$response->getStatusCode(), str_contains($response->getBody(), 'No recent paths'), $this->pathListRepository->loadRecentPaths()]);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/', body: $body);
    }

    /** @return array<string, string> */
    private function formValues(Response $response): array
    {
        preg_match_all('/<input[^>]*data-path-list-field="([^"]*)"[^>]*value="([^"]*)"/s', $response->getBody(), $matches, PREG_SET_ORDER);
        $fields = [];
        foreach ($matches as $match) {
            $fields[$match[1]] = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
        }
        return $fields;
    }

    /** @param list<array<string, mixed>> $entries */
    private function writeConfig(array $entries): void
    {
        file_put_contents($this->configPath, json_encode(['libraries' => $entries, 'connections' => [], 'global_config' => []], JSON_THROW_ON_ERROR));
    }

    /** Leaves the record a media location move writes before it touches config.json. */
    private function writeMoveRecord(mixed $original): void
    {
        file_put_contents($this->tempDir . '/media-location-move.json', json_encode($original, JSON_THROW_ON_ERROR));
    }

    /** The value at a key path, asserting every level on the way is an array that has the key. */
    private static function at(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function readConfig(): array
    {
        return Json::decodeObjectOrEmpty((string) file_get_contents($this->configPath));
    }

    /** @return list<array<string, mixed>> */
    private function entries(string $id, string $name, string $path): array
    {
        return [['id' => $id, 'name' => $name, 'paths' => [['path' => $path, 'media_type' => 'movie', 'inotify_enabled' => false]]]];
    }

    /** Creates a real library root with one title directory. */
    private function root(string $name): string
    {
        $path = PathNormalizer::normalize($this->tempDir . '/' . $name);
        mkdir($path . '/Title', 0777, true);
        return $path;
    }

    private function subfolders(string $path): Response
    {
        return $this->nav->subfoldersPartial(new Request('GET', '/partials/path-nav/subfolders', ['path' => $path]));
    }

    /** @return list<string> */
    private function folderTargets(string $path): array
    {
        preg_match_all('/data-path="([^"]*)"/', $this->subfolders($path)->getBody(), $matches);
        return array_map(static fn(string $value): string => PathNormalizer::normalize(html_entity_decode($value, ENT_QUOTES, 'UTF-8')), $matches[1]);
    }

    /** @param list<string> $paths
     * @return mixed
     */
    private function batchFolders(array $paths): mixed
    {
        return Json::decodeObjectOrEmpty($this->nav->checkSubfolders(new Request('GET', '/ui/path-nav/check-subfolders', ['paths' => $paths]))->getBody())['data'];
    }

    /** Runs the production discovery walk with an explicit scope.
     * @param list<string> $roots
     */
    private function scan(array $roots): FileSearch
    {
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturn(ScanExclusionPolicy::none());
        $search = new FileSearch($this->logger, self::createStub(RunOptions::class), $this->registry, $policy);
        $search->searchScope($roots, []);
        return $search;
    }

    /** @return array<string, string> */
    private function tree(string $root): array
    {
        $entries = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                self::fail('The directory iterator returns file information.');
            }
            $entries[PathNormalizer::normalize($entry->getPathname())] = $entry->isDir() ? 'directory' : (string) sha1_file($entry->getPathname());
        }
        ksort($entries);
        return $entries;
    }
}
