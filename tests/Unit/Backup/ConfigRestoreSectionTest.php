<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\ConfigRestoreSection;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\LibraryMediaServersMigration;
use App\Config\Migration\LibraryProjection;
use App\Config\Model\MountMap;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryPathPresence;
use App\Library\Services\LibraryConfigSyncService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Restoring a backup has to bring back the installation, and half of the installation.
 * libraries and connections. Has never lived in the database.
 *
 * The tests are shaped around the two things this must get right in opposite directions:
 * the user's own state comes back whole, API keys included, because a backup is a
 * private local artifact; and the machine's wiring never moves, because a `db_dir` from
 * another host is how this deployment has been broken before.
 */
final class ConfigRestoreSectionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $configPath;
    private ConfigRestoreSection $section;
    private LibraryConfigSyncService&Stub $syncService;

    /** How many times the section synced the tables to config.json. */
    private int $configSyncs = 0;

    /** How often config.json was recorded as synced. */
    private int $stamps = 0;

    /** @var list<array<string, mixed>> the sync states a stamp was taken back to */
    private array $putBack = [];

    /** @var Result<mixed>|null what a library save answers instead of success */
    private ?Result $libraryFailure = null;

    /** @var array<string, array<string, mixed>>|null Whatever reached saveConnections(). */
    private ?array $savedConnections = null;

    /** @var list<array<string, mixed>>|null Whatever reached saveLibraries(). */
    private ?array $savedLibraries = null;

    private ?bool $savedLibrariesRequiredPaths = null;

    private ?bool $savedLibrariesKeptWorkFolders = null;
    private bool $savedLibrariesKeptBlankPaths = false;

    /** The restored database, which the media-server migration reads its evidence from. */
    private SqliteConnection $db;

    /** @var list<Connection> the connections the registry holds once the snapshot's are applied */
    private array $registryConnections = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();

        $this->configPath = $this->createTemporaryDirectory('config-restore-test') . '/config-restore-test.json';
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 3,
            'global_config'  => [
                // This machine's wiring. None of it may be touched by a restore.
                'db_dir'                    => 'C:/local/databases',
                'log_dir'                   => 'C:/local/logs',
                'server.port'               => 7676,
                'mercure_publisher_jwt_key' => 'this-machines-secret',
                // …and this machine's preferences, which the backup is allowed to replace.
                'skip_hidden'               => false,
                'mediainfo_workers'         => 2,
            ],
        ]));

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::success());

        $this->syncService = self::createStub(LibraryConfigSyncService::class);
        $this->syncService->method('syncFromConfigIfNeeded')->willReturnCallback(function (): Result {
            $this->configSyncs++;

            return Result::success();
        });
        $this->syncService->method('getSyncStatus')->willReturn(['config_json_hash' => 'before']);
        $this->syncService->method('putBackConfigSignature')->willReturnCallback(function (array $status): Result {
            /** @var array<string, mixed> $status */
            $this->putBack[] = $status;

            return Result::success();
        });
        $this->syncService->method('stampConfigSignature')->willReturnCallback(function (): Result {
            $this->stamps++;

            return Result::success();
        });
        $this->syncService->method('saveConnections')->willReturnCallback(
            /** @param array<int|string, mixed> $saved */
            function (array $saved, array $deletedKeys = []): Result {
                self::assertSame([], $deletedKeys, 'A restore clears no data.');
                $captured = [];
                foreach ($saved as $id => $connection) {
                    self::assertIsArray($connection);
                    /** @var array<string, mixed> $connection */
                    $captured[(string) $id] = $connection;
                }
                $this->savedConnections = $captured;

                return Result::success();
            },
        );
        $this->syncService->method('saveLibraries')->willReturnCallback(
            /** @param array<int|string, mixed> $saved */
            function (array $saved, bool $requirePathsExist = true, array $acknowledgedPaths = [], bool $keepUnsubmittedWorkFolders = true, array $previousKeys = [], bool $keepBlankPaths = false): Result {
                $this->savedLibrariesKeptBlankPaths = $keepBlankPaths;
                $captured = [];
                foreach ($saved as $library) {
                    self::assertIsArray($library);
                    /** @var array<string, mixed> $library */
                    $captured[] = $library;
                }
                $this->savedLibraries = $captured;
                $this->savedLibrariesRequiredPaths = $requirePathsExist;
                $this->savedLibrariesKeptWorkFolders = $keepUnsubmittedWorkFolders;

                return $this->libraryFailure ?? Result::success();
            },
        );
        $this->section = new ConfigRestoreSection(
            $config,
            $this->syncService,
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $versionedCache, $resultHandler),
            $resultHandler,
            $logger,
            $this->migration(),
            $this->presence(),
            new ConfigNormalizer(),
        );
    }

    #[DataProvider('schemaVersions')]
    public function testSchemaVersionValidationBeforeSettingsWrites(mixed $version, bool $refused): void
    {
        $before = file_get_contents($this->configPath);
        $notes = [];
        $result = $this->section->apply(json_encode(['schema_version' => $version], JSON_THROW_ON_ERROR), $notes);

        self::assertSame($refused, $result->isInvalidArgumentFailure());
        self::assertSame($before, file_get_contents($this->configPath));
        self::assertNull($this->savedConnections);
        self::assertNull($this->savedLibraries);
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function schemaVersions(): iterable
    {
        yield 'newer numeric string' => [(string) (ConfigSchema::VERSION + 1), true];
        yield 'current numeric string' => [(string) ConfigSchema::VERSION, false];
        yield 'non-numeric string' => [(ConfigSchema::VERSION + 1) . 'invalid', false];
        yield 'absent version' => [null, false];
    }

    #[DataProvider('emptySnapshots')]
    public function testSnapshotsWithNoUsableSettingsReportZeroWrites(string $snapshot): void
    {
        $before = file_get_contents($this->configPath);
        $notes = [];
        $result = $this->section->apply($snapshot, $notes);

        self::assertTrue($result->isSuccess());
        self::assertSame(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], $result->getValue());
        self::assertSame($before, file_get_contents($this->configPath));
        self::assertNull($this->savedConnections);
        self::assertNull($this->savedLibraries);
    }

    /** @return iterable<string, array{string}> */
    public static function emptySnapshots(): iterable
    {
        yield 'missing snapshot' => [''];
        yield 'empty collections' => ['{"libraries":[],"connections":[]}'];
        yield 'unusable connections' => ['{"connections":[false,{}]}'];
        yield 'machine keys only' => ['{"global_config":{"db_dir":"other-host"}}'];
    }

    // The user's state comes back whole

    public function testANewerConfigSnapshotIsRefusedBeforeAnythingIsWritten(): void
    {
        $snapshot = json_decode($this->snapshot(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);
        $snapshot['schema_version'] = ConfigSchema::VERSION + 1;
        $before = file_get_contents($this->configPath);
        $notes = [];

        $result = $this->section->apply(json_encode($snapshot, JSON_THROW_ON_ERROR), $notes);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('come from a newer version', $result->getMessage());
        self::assertStringContainsString('were not applied. Update Tabularr, then restore the backup again.', $result->getMessage());
        self::assertSame($before, file_get_contents($this->configPath));
        self::assertNull($this->savedConnections);
        self::assertNull($this->savedLibraries);
        self::assertSame([$result->getMessage()], $notes);
    }

    /**
     * The difference between this and a settings bundle, in one assertion.
     *
     * A bundle strips every key because it is a file people mail to each other. A backup
     * is a private artifact that must restore the installation, so the key comes back.
     * which is what Sonarr and Radarr do (config.xml inside the backup zip) and what Plex
     * does. Without this the restore hands back a library the app cannot sync.
     */
    public function testAConnectionsApiKeyIsRestoredFromTheBackup(): void
    {
        $notes = [];
        $result = $this->section->apply($this->snapshot(), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsArray($this->savedConnections);
        self::assertSame('backup-era-key', $this->savedConnections['sonarr_main']['api_key']);
        self::assertTrue($this->savedConnections['sonarr_main']['enabled']);
        self::assertSame(2, $result->getValue()['connections']);
        self::assertSame(1, $result->getValue()['keys'], 'Only one of the two connections has a usable key.');
        self::assertSame(1, $this->stamps, 'The libraries kept here are never projected onto the restored tables before the backup\'s follow.');
        self::assertSame([], $this->putBack);
    }

    /** config.json is marked as synced only when the backup's libraries follow. */
    public function testConnectionsWithoutLibrariesLeaveConfigJsonForTheSyncAtTheEnd(): void
    {
        foreach (['{"libraries":[],', '{'] as $start) {
            $this->stamps = 0;
            $this->putBack = [];
            $notes = [];

            $result = $this->section->apply($start . '"connections":{"sonarr":{"name":"Sonarr","type":"sonarr","api_key":"key"}}}', $notes);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame([0, 1], [$this->stamps, $result->getValue()['connections']]);
            self::assertSame([['config_json_hash' => 'before']], $this->putBack);
            self::assertNull($this->savedLibraries);
        }
    }

    /** Libraries that could not be saved did not follow, so the stamp is taken back. */
    public function testLibrariesThatCouldNotBeSavedLeaveConfigJsonForTheSyncAtTheEnd(): void
    {
        $this->libraryFailure = Result::databaseFailure('libraries table is unhappy');
        $notes = [];

        self::assertTrue($this->section->apply($this->snapshot(), $notes)->isSuccess());
        self::assertSame(1, $this->stamps);
        self::assertSame([['config_json_hash' => 'before']], $this->putBack);
    }

    /** A backup snapshots config.json as it is on disk, so an editor's byte order mark rides along. */
    public function testASnapshotSavedWithAByteOrderMarkIsRestored(): void
    {
        $notes = [];
        $result = $this->section->apply("\xEF\xBB\xBF" . $this->snapshot(), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsArray($this->savedConnections);
        self::assertSame('backup-era-key', $this->savedConnections['sonarr_main']['api_key']);
    }

    /** A service that needs no API key works without one, so a restore keeps its switch. */
    public function testAConnectionWhoseServiceNeedsNoKeyStaysSwitchedOn(): void
    {
        $notes = [];
        $result = $this->section->apply($this->snapshot(moreConnections: [
            'unmanic_main' => ['name' => 'Unmanic', 'type' => 'unmanic', 'enabled' => true, 'address' => 'nas.local', 'port' => 8888],
        ]), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($this->savedConnections);
        self::assertTrue($this->savedConnections['unmanic_main']['enabled']);
        self::assertStringNotContainsString('Unmanic', implode(' ', $notes));
    }

    /**
     * A key the backup did not have is not a key. An enabled Servarr with a placeholder is
     * not a working connection, it is a health check that fails on every request until
     * somebody notices. So it comes back present, configured, and off.
     */
    public function testAConnectionWithoutAUsableKeyIsRestoredDisabled(): void
    {
        $notes = [];
        self::assertTrue($this->section->apply($this->snapshot(), $notes)->isSuccess());

        self::assertIsArray($this->savedConnections);
        self::assertFalse(
            $this->savedConnections['radarr_main']['enabled'],
            'The snapshot had it enabled with the template placeholder for a key.',
        );
        self::assertNotEmpty(
            array_filter($notes, static fn(string $n): bool => str_contains($n, 'restored switched off, because Tabularr needs an API key before it can use')),
            'The user has to be told which connections need a key before they work.',
        );
    }

    /**
     * The note says what to do with each connection it names, and names the switch by the label
     * the connection dialog shows.
     *
     * @return iterable<string, array{array<string, array<string, mixed>>, string}>
     */
    public static function keylessNotes(): iterable
    {
        yield 'one connection' => [[], 'This connection was restored switched off, because Tabularr needs an API key before it can use it: Radarr Main.'
            . ' Enter the key on the ' . SettingsPath::Connections->value . ' page, then turn on the connection\'s Enabled switch.'];
        yield 'two connections' => [
            ['lidarr_main' => ['name' => 'Lidarr Main', 'type' => 'lidarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 8686, 'ssl' => false, 'api_key' => 'replace-me']],
            'These connections were restored switched off, because Tabularr needs an API key before it can use them: Radarr Main and Lidarr Main.'
            . ' Enter each key on the ' . SettingsPath::Connections->value . ' page, then turn on each connection\'s Enabled switch.',
        ];
    }

    /** @param array<string, array<string, mixed>> $moreConnections */
    #[DataProvider('keylessNotes')]
    public function testTheKeylessNoteSaysWhatToDoWithEachConnection(array $moreConnections, string $note): void
    {
        $notes = [];
        self::assertTrue($this->section->apply($this->snapshot(moreConnections: $moreConnections), $notes)->isSuccess());

        self::assertContains($note, $notes);
    }

    public function testLibrariesComeBackAndAreNotRefusedForPathsThisMachineLacks(): void
    {
        $notes = [];
        $result = $this->section->apply($this->snapshot(), $notes);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        self::assertSame(1, $result->getValue()['libraries']);
        self::assertIsArray($this->savedLibraries);
        self::assertSame('series', $this->savedLibraries[0]['id']);
        self::assertFalse(
            $this->savedLibrariesRequiredPaths,
            'A restore routinely lands on a host whose media is not mounted; refusing there '
            . 'would make the feature useless for the case it exists for.',
        );
        self::assertNotEmpty(
            array_filter($notes, static fn(string $n): bool => str_contains($n, 'not exist on this machine')),
            'Unresolvable paths are reported, not silently accepted.',
        );
    }

    /** The path is refused in the notes, and the rest of the backup's libraries come back with it. */
    public function testAPathThatNamesNoFolderIsNotedAndItsLibraryComesBack(): void
    {
        $document = json_decode($this->snapshot(), true);
        self::assertIsArray($document);
        self::assertIsArray($document['libraries']);
        $document['libraries'][] = ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => ' /', 'media_type' => 'movie']]];
        $notes = [];

        $result = $this->section->apply((string) json_encode($document), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue()['libraries']);
        self::assertTrue($this->savedLibrariesKeptBlankPaths);
        self::assertContains('Library path cannot be empty for library: films. What the backup holds of it is kept. Correct the path in config.json.', $notes);
    }

    /**
     * Replace, not merge. And this is the surprising half, so it is pinned.
     *
     * A library added since the backup was taken is GONE afterwards. That is the contract
     * ("the state it was in") and the only reading that keeps config.json coherent with
     * the database restored beside it: those `media_files` rows were written against
     * exactly this library set.
     */
    public function testTheRestoredLibrarySetReplacesTheCurrentOneRatherThanMergingIntoIt(): void
    {
        $notes = [];
        self::assertTrue($this->section->apply($this->snapshot(), $notes)->isSuccess());

        self::assertIsArray($this->savedLibraries);
        self::assertCount(1, $this->savedLibraries);
        self::assertSame(
            ['series'],
            array_map(
                static fn(array $library): string => Cast::toString($library['id'] ?? ''),
                $this->savedLibraries,
            ),
        );
    }

    /**
     * The backup's work folders come back with it, and the save is told to drop the ones this
     * install created since. The restored database holds no rows for those. The count names
     * the libraries the user sees on Settings, Libraries.
     */
    public function testTheWorkFoldersAreTheBackupsExactly(): void
    {
        $document = json_decode($this->snapshot(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['libraries']);
        $document['libraries'][] = [
            'id'    => 'downloads',
            'name'  => 'Downloads',
            'kind'  => 'work_folder',
            'paths' => [['path' => '/downloads', 'media_type' => 'unknown']],
        ];

        $notes = [];
        $result = $this->section->apply((string) json_encode($document), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue()['libraries']);
        self::assertIsArray($this->savedLibraries);
        self::assertSame(['series', 'downloads'], array_map(
            static fn(array $library): string => Cast::toString($library['id'] ?? ''),
            $this->savedLibraries,
        ));
        self::assertFalse($this->savedLibrariesKeptWorkFolders);
    }

    public function testPortablePreferencesAreRestored(): void
    {
        $notes = [];
        self::assertTrue($this->section->apply($this->snapshot(), $notes)->isSuccess());

        $global = $this->readGlobalConfig();
        self::assertTrue($global['skip_hidden'], 'was false on this machine');
        self::assertSame(6, $global['mediainfo_workers'], 'was 2 on this machine');
    }

    // The machine's wiring never moves

    /**
     * Carrying a Windows `db_dir` onto the Linux server has broken this deployment
     * before, by uploading a config.json. A restore is the worst possible moment to repeat
     * it: it is when the app has the least margin for a directory it cannot resolve.
     */
    public function testMachineWiringInTheSnapshotIsNeverApplied(): void
    {
        $notes = [];
        self::assertTrue($this->section->apply($this->snapshot(), $notes)->isSuccess());

        $global = $this->readGlobalConfig();
        self::assertSame('C:/local/databases', $global['db_dir'], 'db_dir came from the backup');
        self::assertSame('C:/local/logs', $global['log_dir']);
        self::assertSame(7676, $global['server.port']);
        self::assertSame('this-machines-secret', $global['mercure_publisher_jwt_key']);
        self::assertArrayNotHasKey('security_authentication_method', $global);
    }

    // Nothing to apply is never a failure

    /**
     * A hand-made copy of `tabularr.db` carries no snapshot, and users make those.
     * The database restore has already happened by the time this runs, so "no settings" is
     * a note, never an error. But it must be a note, or the libraries the user is still
     * looking at read as a bug.
     */
    public function testABackupWithNoSnapshotRestoresNothingAndSaysSo(): void
    {
        $notes = [];
        $result = $this->section->apply('', $notes);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue()['libraries']);
        self::assertNull($this->savedLibraries, 'Nothing may be written from a snapshot that does not exist.');
        self::assertNotEmpty($notes);
    }

    /**
     * Whatever part of a snapshot is not applied keeps this machine's config.json, so the
     * `libraries` and `connections` tables the swap brought back are synced to it at once. A
     * Settings save and the restore's own compare read what each connection serves from those
     * tables, and the backup's rows can list a connection config.json has switched off.
     */
    #[DataProvider('snapshotsThatSyncTheTables')]
    public function testARestoreSyncsTheRestoredTablesToThisMachinesConfig(string $snapshot, bool $applied): void
    {
        $notes = [];
        $result = $this->section->apply($snapshot, $notes);

        self::assertSame($applied, $result->isSuccess());
        self::assertSame(1, $this->configSyncs);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function snapshotsThatSyncTheTables(): iterable
    {
        yield 'no snapshot' => ['', true];
        yield 'only white space' => [" \n", true];
        yield 'settings with neither libraries nor connections' => ['{"libraries":[],"connections":[]}', true];
        yield 'a snapshot that is not JSON' => ['{"libraries": [', true];
        yield 'a snapshot from a newer version' => ['{"schema_version":999999}', false];
    }

    /** A snapshot that does not parse is left for a human rather than guessed at. */
    public function testASnapshotThatIsNotJsonIsLeftForManualRecovery(): void
    {
        $notes = [];
        $result = $this->section->apply('{"libraries": [', $notes);

        self::assertTrue($result->isSuccess());
        self::assertNull($this->savedConnections);
        self::assertNull($this->savedLibraries);
        self::assertNotEmpty(
            array_filter($notes, static fn(string $n): bool => str_contains($n, 'not valid JSON')),
        );
    }

    /**
     * An empty `libraries` array is indistinguishable here from a malformed one, and
     * clearing every library on a guess is not a thing to do during a restore.
     */
    public function testASnapshotWithNoLibrariesLeavesTheConfiguredOnesAlone(): void
    {
        $notes = [];
        $snapshot = (string) json_encode(['libraries' => [], 'connections' => []]);

        $result = $this->section->apply($snapshot, $notes);

        self::assertTrue($result->isSuccess());
        self::assertNull($this->savedLibraries);
        self::assertNotEmpty($notes);
    }

    /**
     * A restore creates no file in a library folder, even for a moment, and still names the
     * path this machine lacks. The folder's time is set an hour back first, so a file created
     * and deleted within the same second still moves it.
     */
    public function testARestoreLeavesALibraryFolderUntouched(): void
    {
        $folder = $this->createTemporaryDirectory('config-restore-untouched');
        file_put_contents($folder . '/Show (2020).mkv', '');
        $anHourAgo = time() - 3600;
        touch($folder, $anHourAgo);
        clearstatcache();
        $listingBefore = scandir($folder);

        $notes = [];
        $result = $this->section->apply($this->snapshot([
            ['path' => $folder, 'media_type' => 'series', 'enabled' => 1],
            ['path' => '/srv/library/Gone', 'media_type' => 'series', 'enabled' => 1],
        ]), $notes);

        clearstatcache();
        self::assertSame(
            [true, $listingBefore, $anHourAgo, 1],
            [$result->isSuccess(), scandir($folder), filemtime($folder), count(array_filter(
                $notes,
                static fn(string $note): bool => str_contains($note, 'not exist on this machine: /srv/library/Gone.'),
            ))],
        );
    }

    /**
     * A failed save is reported, never thrown, and never turns the restore into a failure:
     * the database has already been swapped by the time this runs.
     */
    public function testAFailedConnectionSaveIsANoteRatherThanADisaster(): void
    {
        $this->syncService = self::createStub(LibraryConfigSyncService::class);
        $this->syncService->method('saveConnections')->willReturn(
            Result::databaseFailure('connections table is unhappy')->withCategory('test'),
        );
        $this->syncService->method('saveLibraries')->willReturn(Result::success());
        $this->syncService->method('syncFromConfigIfNeeded')->willReturn(Result::noOp('in step')->withCategory('test'));
        $this->syncService->method('stampConfigSignature')->willReturn(Result::success());
        $this->syncService->method('putBackConfigSignature')->willReturn(Result::success());

        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        $section = new ConfigRestoreSection(
            $config,
            $this->syncService,
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $versionedCache, $resultHandler),
            $resultHandler,
            $logger,
            $this->migration(),
            $this->presence(),
            new ConfigNormalizer(),
        );

        $notes = [];
        $result = $section->apply($this->snapshot(), $notes);

        self::assertTrue($result->isSuccess(), 'The database restore already succeeded; this cannot undo it.');
        self::assertSame(0, $result->getValue()['connections']);
        self::assertSame(1, $result->getValue()['libraries'], 'The independent half still landed.');
        self::assertNotEmpty(
            array_filter($notes, static fn(string $n): bool => str_contains($n, 'connections could not be applied')),
        );
    }

    /** A later failed staging write preserves the complete config committed by the earlier section. */
    public function testARestoreThatFailsAtLibrariesKeepsACompleteConfig(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $store = new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $cache, $handler);
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $sync = self::createStub(LibraryConfigSyncService::class);
        $sync->method('syncFromConfigIfNeeded')->willReturn(Result::noOp('in step')->withCategory('test'));
        $sync->method('stampConfigSignature')->willReturn(Result::success());
        $sync->method('putBackConfigSignature')->willReturn(Result::success());
        $sync->method('saveLibraries')->willReturnCallback(function (array $rows) use ($store): Result {
            mkdir($this->configPath . '.' . getmypid() . '.tmp');
            return $store->mutate($this->configPath, static function (array $document) use ($rows): array {
                $document['libraries'] = $rows;
                return $document;
            });
        });
        $section = new ConfigRestoreSection($config, $sync, $store, $handler, $logger, $this->migration(), $this->presence(), new ConfigNormalizer());
        $before = json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($before) || !is_array($before['global_config'] ?? null)) {
            self::fail('The temporary config fixture requires a global_config object.');
        }
        $before['schema_version'] = \App\Config\ConfigSchema::VERSION;
        $before['global_config']['skip_hidden'] = true;
        $notes = [];
        $result = $section->apply(json_encode([
            'schema_version' => 1,
            'global_config' => ['skip_hidden' => true],
            'libraries' => [['id' => 'restored', 'name' => 'Restored', 'paths' => []]],
        ], JSON_THROW_ON_ERROR), $notes);

        self::assertSame([true, ['libraries' => 0, 'connections' => 0, 'global' => 1, 'keys' => 0], $before,
            ["The backup's libraries could not be applied: Failed writing the replacement config.json."]], [
                $result->isSuccess(), $result->isSuccess() ? $result->getValue() : null,
                json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR), $notes,
            ]);
    }

    /** A refused global write still reports independent connection and library outcomes. */
    public function testAFailedGlobalWriteLeavesTheOriginalBytesAndReportsTheFailure(): void
    {
        $before = file_get_contents($this->configPath);
        mkdir($this->configPath . '.' . getmypid() . '.tmp');
        $notes = [];
        $result = $this->section->apply('{"global_config":{"skip_hidden":true}}', $notes);

        self::assertSame([true, ['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], $before,
            ["The backup's preferences could not be applied: Failed writing the replacement config.json."]], [
                $result->isSuccess(), $result->isSuccess() ? $result->getValue() : null,
                file_get_contents($this->configPath), $notes,
            ]);
    }

    // Fixtures

    /**
     * A snapshot taken before `media_servers` reaches the library save with the key on every
     * path, from the restored database's evidence. The save writes the key on every path, so
     * the boot migration would never see these paths again, and every one would read as None.
     */
    public function testASnapshotFromBeforeMediaServersIsMigratedAgainstTheRestoredDatabase(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex'), (2, 'jf_main', 'Jellyfin', 'jellyfin')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, '/srv/library/Series/Show/e1.mkv', 'e1.mkv', 'mkv', 1, 1, '2026-10-01 00:00:00')");
        $this->db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
            VALUES (1, 1, 'plex', '1', '2026-10-01', '2026-10-01')");
        $this->registryConnections = [
            new Connection('plex_main', 'Plex', 'plex', true, 'localhost', 1, false, '', 'key', ''),
            new Connection('jf_main', 'Jellyfin', 'jellyfin', true, 'localhost', 1, false, '', 'key', ''),
        ];

        $notes = [];
        $result = $this->section->apply($this->snapshot([
            ['path' => '/srv/library/Series', 'media_type' => 'series'],
            ['path' => '/srv/library/Kids', 'media_type' => 'series', 'media_server_connection_ids' => ['jf_main']],
            ['path' => '/srv/library/Anime', 'media_type' => 'series', 'media_servers_disabled' => true],
        ]), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['path' => '/srv/library/Series', 'media_type' => 'series', 'media_servers' => ['plex_main']],
            ['path' => '/srv/library/Kids', 'media_type' => 'series', 'media_servers' => ['jf_main']],
            ['path' => '/srv/library/Anime', 'media_type' => 'series', 'media_servers' => []],
        ], $this->savedLibraries[0]['paths'] ?? null);
    }

    /** A path naming a server only the snapshot carries keeps it, because the restore applies the snapshot's connections first. */
    public function testASnapshotPathKeepsAServerOnlyTheSnapshotCarries(): void
    {
        $notes = [];
        $result = $this->section->apply($this->snapshot(
            [['path' => '/srv/library/Series', 'media_type' => 'series', 'media_server_connection_ids' => ['plex_old']]],
            ['plex_old' => ['name' => 'Plex Old', 'type' => 'plex', 'address' => 'nas.local', 'api_key' => 'k']],
        ), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $paths = $this->savedLibraries[0]['paths'] ?? null;
        self::assertIsArray($paths);
        self::assertSame([['path' => '/srv/library/Series', 'media_type' => 'series', 'media_servers' => ['plex_old']]], $paths);
    }

    /** @return iterable<string, array{array<string, mixed>|null, array<string, mixed>, list<string>, bool}> */
    public static function permissions(): iterable
    {
        $plex = ['name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'nas.local', 'port' => 32400, 'ssl' => false, 'api_key' => 'k'];
        $on = ['allowed_changes' => ['watch_history']];
        yield 'taken away since' => [$plex, $plex + $on, [], true];
        yield 'given since' => [$plex + $on, $plex, ['watch_history'], false];
        yield 'on then and now' => [$plex + $on, $plex + $on, ['watch_history'], false];
        yield 'another one given since' => [$plex + ['allowed_changes' => ['library_agents']], $plex + $on, ['library_agents'], true];
        yield 'the address moved back' => [['address' => 'other.local'] + $plex + $on, $plex + $on, [], true];
        yield 'the base path moved back' => [$plex + $on + ['base_url' => '/plex'], $plex + $on, [], true];
        yield 'another type under its id' => [['type' => 'emby'] + $plex + $on, $plex + $on, [], true];
        yield 'a connection that comes back' => [null, $plex + $on, [], true];
        yield 'one that comes back with nothing on' => [null, $plex, [], false];
        yield 'another spelling of the same address' => [$plex + $on, ['address' => 'NAS.local'] + $plex + $on, ['watch_history'], false];
    }

    /**
     * What the app may change in a service is today's say, and a backup grants none of it.
     *
     * @param array<string, mixed>|null $now
     * @param array<string, mixed> $then
     * @param list<string> $kept
     */
    #[DataProvider('permissions')]
    public function testABackupBringsBackNoPermission(?array $now, array $then, array $kept, bool $named): void
    {
        file_put_contents($this->configPath, (string) json_encode(['schema_version' => 3, 'global_config' => [], 'connections' => $now === null ? [] : ['plex_main' => $now]]));
        $notes = [];

        $result = $this->section->apply($this->snapshot(null, ['plex_main' => $then]), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($kept, $this->savedConnections['plex_main']['allowed_changes'] ?? null);
        self::assertSame(
            $named ? ['These permissions stay off, although the backup had them on, because a restore keeps the permissions each connection has now: Plex (Allow Writing Watch History). If Tabularr may make these changes, turn them on in the connection\'s settings on the ' . SettingsPath::Connections->value . ' page.'] : [],
            array_values(array_filter($notes, static fn(string $note): bool => str_contains($note, 'permissions stay off'))),
        );
    }

    /** @return iterable<string, array{string|null}> */
    public static function unreadableConfigs(): iterable
    {
        yield 'missing' => [null];
        yield 'damaged' => ['{"connections": {"plex_main": '];
        yield 'no object' => ['7'];
        yield 'connections that are none' => ['{"connections": "x"}'];
    }

    #[DataProvider('unreadableConfigs')]
    public function testAConfigThatDoesNotReadPermitsNothing(?string $config): void
    {
        unlink($this->configPath);
        if ($config !== null) {
            file_put_contents($this->configPath, $config);
        }
        $notes = [];

        $result = $this->section->apply($this->snapshot(null, ['plex_main' => ['name' => 'Plex', 'type' => 'plex', 'address' => 'nas.local', 'port' => 32400, 'api_key' => 'k', 'allowed_changes' => ['watch_history', 'library_agents']]]), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->savedConnections['plex_main']['allowed_changes'] ?? null);
        self::assertStringContainsString('Plex (Allow Writing Watch History, Allow Changing Library Agents)', implode("\n", $notes));
    }

    /** Without evidence every Automatic path would land as None, so the libraries are left as configured and the user is told. */
    public function testAnUnreadableRestoredDatabaseKeepsTheConfiguredLibraries(): void
    {
        $this->registryConnections = [new Connection('plex_main', 'Plex', 'plex', true, 'localhost', 1, false, '', 'key', '')];
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex')");
        $this->db->exec('DROP TABLE mediaserver_files');

        $notes = [];
        $result = $this->section->apply($this->snapshot(), $notes);

        self::assertTrue($result->isSuccess(), 'The database restore already succeeded; this cannot undo it.');
        self::assertSame(0, $result->getValue()['libraries']);
        self::assertNull($this->savedLibraries);
        self::assertNotEmpty(
            array_filter($notes, static fn(string $n): bool => str_contains($n, "libraries could not be applied")),
        );
    }

    /**
     * A config.json as it was on the machine when the backup was taken: different
     * libraries, different connections, different preferences, and directories belonging
     * to a completely different host.
     *
     * @param list<array<string, mixed>>|null $paths the Series library's paths
     * @param array<string, array<string, mixed>> $moreConnections
     */
    private function snapshot(?array $paths = null, array $moreConnections = []): string
    {
        return (string) json_encode([
            'schema_version' => 3,
            'global_config'  => [
                'db_dir'                         => '/srv/other-box/databases',
                'log_dir'                        => '/srv/other-box/logs',
                'server.port'                    => 9999,
                'mercure_publisher_jwt_key'      => 'the-other-boxes-secret',
                'security_authentication_method' => 'password',
                'tools.ffmpeg_path'              => '/usr/bin/ffmpeg',
                'skip_hidden'                    => true,
                'mediainfo_workers'              => 6,
            ],
            'path_mappings'  => [
                'client_filesystem' => 'windows',
                'client_mounts'     => ['Z:' => '/srv/library'],
            ],
            'connections'    => [
                'sonarr_main' => [
                    'name'    => 'Sonarr Main',
                    'type'    => 'sonarr',
                    'enabled' => true,
                    'address' => 'nas.local',
                    'port'    => 8989,
                    'ssl'     => false,
                    'api_key' => 'backup-era-key',
                ],
                'radarr_main' => [
                    'name'    => 'Radarr Main',
                    'type'    => 'radarr',
                    'enabled' => true,
                    'address' => 'nas.local',
                    'port'    => 7878,
                    'ssl'     => false,
                    'api_key' => 'replace-me',
                ],
                ...$moreConnections,
            ],
            'libraries'      => [
                [
                    'id'          => 'series',
                    'name'        => 'Series',
                    'description' => '',
                    'paths'       => $paths ?? [
                        ['path' => '/srv/library/Series', 'media_type' => 'series', 'enabled' => 1],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The `global_config` section as written to disk.
     *
     * @return array<string, mixed>
     */
    private function readGlobalConfig(): array
    {
        $document = json_decode((string) file_get_contents($this->configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertArrayHasKey('global_config', $document);
        self::assertIsArray($document['global_config']);
        /** @var array<string, mixed> $global */
        $global = $document['global_config'];

        return $global;
    }

    /**
     * The real existence check on the real filesystem, because what it must never do is write
     * a file. Nothing under /srv/library exists here, the ordinary case for a rebuilt host.
     */
    private function presence(): LibraryPathPresence
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new LibraryPathPresence(
            new MountMapResolver($config, self::createStub(LoggerInterface::class)),
            ProbeGuardFactory::probesEverything(),
        );
    }

    /** The media-server migration over the restored database and the registry this test sets. */
    private function migration(): LibraryMediaServersMigration
    {
        $resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturnCallback(fn(): array => $this->registryConnections);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new LibraryMediaServersMigration(
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $versionedCache, $resultHandler),
            new ConfigDocumentLoader(),
            $config,
            $registry,
            $main,
            new SqliteRunnerFactory(),
            $versionedCache,
            self::createStub(LibraryProjection::class),
            self::createStub(LoggerInterface::class),
            $resultHandler,
        );
    }

    public function testMalformedSnapshotKeepsTheConfiguredLibrariesAndConnections(): void
    {
        $notes = [];
        $result = $this->section->apply('{broken', $notes);
        self::assertTrue($result->isSuccess());
        self::assertSame(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], $result->getValue());
        self::assertStringContainsString('not valid JSON', implode(' ', $notes));
    }

}
