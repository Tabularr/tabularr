<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SettingsBundle;

use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\ClientFilesystem;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ScanRequests;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathPresence;
use App\Library\Libraries\LibraryEditLock;
use App\Library\Services\LibrariesAndConnectionsSave;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Backup\RecordingConnectionServingSave;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The config.json group is the one part of a bundle that rewrites the file deciding which
 * services the installation talks to. Its tests are therefore about what must NOT happen:
 * a key must never leave the machine, a directory must never arrive on it, and a connection
 * must never come up enabled without credentials.
 */
#[AllowMockObjectsWithoutExpectations]
final class ConfigBundleSectionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $configPath;
    private ConfigBundleSection $section;
    private LibrariesAndConnectionsSave&\PHPUnit\Framework\MockObject\MockObject $syncService;
    /** @var array<string, mixed>|null */
    private ?array $savedConnections = null;

    /** @var list<string> the saves and the first-fill bracket around them, in order */
    private array $events = [];

    private RecordingConnectionServingSave $serving;

    /** The runtime folder of the edit lock of the libraries. */
    private string $lockDir = '';

    /** @var list<bool> whether the edit lock was held at each save of the libraries */
    private array $lockHeldAtSave = [];

    protected function setUp(): void
    {
        $this->configPath = $this->createTemporaryDirectory('config-bundle-test') . '/config-bundle-test.json';
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 3,
            'global_config'  => [
                'db_dir'                    => 'C:/local/databases',
                'log_dir'                   => 'C:/local/logs',
                'mercure_publisher_jwt_key' => 'super-secret',
                'server.port'               => 7676,
                'skip_hidden'               => true,
                'mediainfo_workers'         => 6,
                'minimum_log_level'         => 'debug',
            ],
        ]));

        $this->section = $this->sectionWithConnections([
            new Connection('sonarr_main', 'Sonarr Main', 'sonarr', true, 'nas.local', 8989, false, '', 'live-key-abc', ''),
        ]);
    }

    /**
     * A section whose installation already has the given connections. Built per test rather
     * than once, because "what is already configured here" is the variable every import test
     * turns on.
     *
     * @param list<Connection> $connections
     * @param Result<mixed>|null $connectionFailure
     * @param Result<mixed>|null $libraryFailure
     */
    private function sectionWithConnections(array $connections, ?Result $connectionFailure = null, ?Result $libraryFailure = null): ConfigBundleSection
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('getMountMap')->willReturn(
            new MountMap(['Z:' => '/srv/library'], ClientFilesystem::Windows),
        );

        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::success());

        $connectionRegistry = self::createStub(ConnectionRegistry::class);
        $connectionRegistry->method('getConnections')->willReturn($connections);

        // The work folder is here so an export or an import that reads it shows up.
        $libraryRegistry = FixedLibraryRegistry::of([
            new Library('series', 'Series', '', [new LibraryPath('/srv/library/Series', 'series', 1, null, false)]),
            new Library('downloads', 'Downloads', '', [new LibraryPath('/downloads', 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ]);

        $this->syncService = $this->createMock(LibrariesAndConnectionsSave::class);
        $this->syncService->method('saveConnections')->willReturnCallback(
            /** @param array<int|string, mixed> $saved */
            function (array $saved, array $deletedKeys = []) use ($connectionFailure): Result {
                self::assertSame([], $deletedKeys, 'An import clears no data.');
                $captured = [];
                foreach ($saved as $id => $connection) {
                    $captured[(string) $id] = $connection;
                }
                $this->savedConnections = $captured;
                $this->events[] = 'connections';

                return $connectionFailure ?? Result::success();
            },
        );
        $this->syncService->method('saveLibraries')->willReturnCallback(function () use ($libraryFailure): Result {
            $this->events[] = 'libraries';
            $this->lockHeldAtSave[] = $this->editLockIsHeld();

            return $libraryFailure ?? Result::success();
        });
        $this->events = [];
        $this->serving = new RecordingConnectionServingSave($this->events);

        return new ConfigBundleSection(
            $config,
            $libraryRegistry,
            $connectionRegistry,
            new SettingsStoreReader(
                self::createStub(AppSettingsRepository::class),
                new ConfigDocumentLoader(),
                $config,
                $resultHandler,
            ),
            $this->syncService,
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $versionedCache, $resultHandler),
            $resultHandler,
            $logger,
            // Real, on the real filesystem, because what it must never do is write a file.
            // Nothing under /srv/library exists here, which is the case a bundle is for.
            new LibraryPathPresence(new MountMapResolver($config, $logger), ProbeGuardFactory::probesEverything()),
            $this->serving,
            LibraryEditLock::in($this->lockDir = $this->createTemporaryDirectory('config-bundle-lock')),
        );
    }

    /** Whether a holder has the edit lock of the libraries, which a second handle on its file shows. */
    private function editLockIsHeld(): bool
    {
        $file = $this->lockDir . '/' . LibraryEditLock::FILE_NAME;
        if (!is_file($file)) {
            return false;
        }
        $handle = fopen($file, 'c');
        self::assertNotFalse($handle);
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return true;
            }
            flock($handle, LOCK_UN);

            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * An import holds the edit lock of the libraries from their read to their save, as an edit on
     * the Settings, Libraries page does, so a library another page adds in that moment is not saved
     * over, and it lets the lock go when it ends.
     */
    public function testAnImportSavesTheLibrariesHoldingTheEditLock(): void
    {
        $skipped = [];
        $this->ok($this->section->import(['libraries' => [['id' => 'films', 'name' => 'Films', 'paths' => []]]], $skipped));

        self::assertSame([true], $this->lockHeldAtSave);
        self::assertFalse($this->editLockIsHeld());
    }

    /**
     * An import saves its connections and libraries inside the bracket a settings page save
     * uses, so a connection it turns on starts each library it now serves unfilled. A failed
     * library save still closes it, because the connections are saved by then, and an import
     * of preferences alone takes no snapshot.
     */
    public function testAnImportBracketsItsConnectionAndLibrarySavesForTheFirstFill(): void
    {
        $skipped = [];
        $this->ok($this->section->import([
            'connections' => [['id' => 'sonarr_main', 'name' => 'Sonarr Main', 'type' => 'sonarr', 'enabled' => true]],
            'libraries' => [['id' => 'films', 'name' => 'Films', 'paths' => []]],
        ], $skipped));
        self::assertSame(['before', 'connections', 'libraries', 'after'], $this->events);
        self::assertEquals([RecordingConnectionServingSave::snapshot()], $this->serving->handedAfter);

        $failing = $this->sectionWithConnections([], null, Result::databaseFailure('injected save failure'));
        self::assertTrue($failing->import([
            'connections' => [['id' => 'new', 'type' => 'sonarr']],
            'libraries' => [['id' => 'new', 'name' => 'New', 'paths' => []]],
        ], $skipped)->isFailure());
        self::assertSame(['before', 'connections', 'libraries', 'after'], $this->events);

        $global = $this->sectionWithConnections([]);
        $this->ok($global->import(['global' => ['skip_hidden' => false]], $skipped));
        self::assertSame([], $this->events);
    }

    /** A failed staging write leaves the current document intact and stops later groups. */
    public function testAFailedReplacementWritePreservesTheWholeConfig(): void
    {
        $before = file_get_contents($this->configPath);
        mkdir($this->configPath . '.' . getmypid() . '.tmp');
        $this->syncService->expects(self::never())->method('saveConnections');
        $this->syncService->expects(self::never())->method('saveLibraries');
        $skipped = [];
        $result = $this->section->import([
            'global' => ['skip_hidden' => false],
            'connections' => [['id' => 'new', 'type' => 'sonarr']],
            'libraries' => [['id' => 'new', 'name' => 'New']],
        ], $skipped);

        self::assertSame([true, 'config.json could not be written: Failed writing the replacement config.json.', $before], [
            $result->isFailure(), $result->getMessage(), file_get_contents($this->configPath),
        ]);
    }

    /** A tampered bundle cannot replace deployment keys or plant preference keys in config.json. */
    public function testAMixedGlobalPayloadKeepsEveryKeyInItsStore(): void
    {
        $before = json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($before) || !is_array($before['global_config'] ?? null)) {
            self::fail('The temporary config fixture requires a global_config object.');
        }
        $before['schema_version'] = \App\Config\ConfigSchema::VERSION;
        $before['global_config']['skip_hidden'] = false;
        $skipped = [];
        $result = $this->section->import(['global' => [
            'skip_hidden' => 'off',
            'db_dir' => '/attacker/databases',
            'ui.show_advanced_settings' => '1',
            'unknown.setting' => 'injected',
        ]], $skipped);

        self::assertSame([true, 1, $before, ["3 Tabularr preferences keep this installation's value, because each installation sets its own."]], [
            $result->isSuccess(), $result->isSuccess() ? $result->getValue()['global'] : null,
            json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR), $skipped,
        ]);
    }

    /** Valid mount entries travel while empty roots and targets are discarded. */
    public function testAMountMapFiltersBlankEntriesAndPreservesOtherConfig(): void
    {
        $before = json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($before) || !is_array($before['global_config'] ?? null)) {
            self::fail('The temporary config fixture requires a global_config object.');
        }
        $before['schema_version'] = \App\Config\ConfigSchema::VERSION;
        $before['path_mappings'] = ['client_mounts' => ['Z:' => '/media'], 'client_filesystem' => 'windows'];
        $skipped = [];
        $result = $this->section->import(['path_mappings' => [
            'client_mounts' => [' Z: ' => ' /media ', '' => '/ignored', 'Q:' => ' '],
            'client_filesystem' => ' windows ',
        ]], $skipped);

        self::assertSame([true, 2, $before], [
            $result->isSuccess(), $result->isSuccess() ? $result->getValue()['global'] : null,
            json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR),
        ]);
    }

    /** A later section failure leaves earlier portable changes as a complete document. */
    #[\PHPUnit\Framework\Attributes\DataProvider('failedConfigSections')]
    public function testALaterConfigSectionFailureKeepsTheEarlierDocument(string $failedSection, string $message): void
    {
        $section = $this->sectionWithConnections(
            [],
            $failedSection === 'connections' ? Result::databaseFailure('injected save failure') : null,
            $failedSection === 'libraries' ? Result::databaseFailure('injected save failure') : null,
        );
        $before = json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($before) || !is_array($before['global_config'] ?? null)) {
            self::fail('The temporary config fixture requires a global_config object.');
        }
        $before['schema_version'] = \App\Config\ConfigSchema::VERSION;
        $before['global_config']['skip_hidden'] = false;
        $skipped = [];
        $result = $section->import([
            'global' => ['skip_hidden' => false],
            'connections' => [['id' => 'new', 'type' => 'sonarr']],
            'libraries' => [['id' => 'new', 'name' => 'New', 'paths' => []]],
        ], $skipped);

        self::assertSame([true, $message, $before], [
            $result->isFailure(), $result->getMessage(),
            json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function failedConfigSections(): array
    {
        return [
            'connections' => ['connections', 'Connections could not be saved: ' . ReaderMessage::DATABASE_ERROR],
            'libraries' => ['libraries', 'Libraries could not be saved: ' . ReaderMessage::DATABASE_ERROR],
        ];
    }

    // Export

    public function testAnApiKeyIsAbsentFromTheBundleRatherThanBlanked(): void
    {
        $section = $this->export();

        /** @var list<array<string, mixed>> $connections */
        $connections = $section['connections'];
        $connection = $connections[0];
        self::assertArrayNotHasKey(
            'api_key',
            $connection,
            'Absent, not empty: an importer must be able to tell "redacted" from "the source had none".',
        );
        self::assertSame('nas.local', $connection['address'], 'Everything that is not the secret still travels.');
        self::assertStringNotContainsString('live-key-abc', json_encode($section, JSON_THROW_ON_ERROR));
    }

    /**
     * A Windows `db_dir` uploaded to the Linux server is the failure that made the settings
     * group filter config.json keys in the first place. Adding a config group must not
     * reopen that door on the other side of the house.
     */
    public function testDirectoriesSecretsAndServerIdentityNeverLeave(): void
    {
        /** @var array<string, mixed> $global */
        $global = $this->export()['global'];

        foreach (['db_dir', 'log_dir', 'mercure_publisher_jwt_key', 'server.port'] as $forbidden) {
            self::assertArrayNotHasKey($forbidden, $global);
        }
        // Sorted rather than order-asserted: the allowlist's order is presentation, its
        // membership is the contract.
        ksort($global);
        self::assertSame(
            ['mediainfo_workers' => 6, 'minimum_log_level' => 'debug', 'skip_hidden' => true],
            $global,
            'The whole allowlist, and nothing but it.',
        );
    }

    /** A settings bundle carries libraries, and a work folder is not one. */
    public function testAWorkFolderIsLeftOutOfTheExport(): void
    {
        /** @var list<array<string, mixed>> $libraries */
        $libraries = $this->export()['libraries'];

        self::assertSame(['series'], array_column($libraries, 'id'));
    }

    public function testTheClientMountMapTravels(): void
    {
        $section = $this->export();

        /** @var array<string, mixed> $pathMappings */
        $pathMappings = $section['path_mappings'];
        self::assertSame(['Z:' => '/srv/library'], $pathMappings['client_mounts']);
        self::assertSame('windows', $pathMappings['client_filesystem']);
    }

    // Import

    /**
     * The bundle carries no key, so an id this installation already knows must keep the one
     * it has. Otherwise importing a colleague's bundle silently breaks a working Sonarr.
     */
    public function testAKnownConnectionKeepsItsExistingApiKeyAndStaysEnabled(): void
    {
        $skipped = [];
        $this->ok($this->section->import(['connections' => [
            ['id' => 'sonarr_main', 'name' => 'Sonarr Renamed', 'type' => 'sonarr', 'enabled' => true, 'address' => 'NAS.local', 'port' => '8989', 'base_url' => '/'],
        ]], $skipped));

        $saved = $this->savedConnection('sonarr_main');
        self::assertSame('live-key-abc', $saved['api_key']);
        self::assertSame('Sonarr Renamed', $saved['name'], 'The rest still updates.');
        self::assertTrue($saved['enabled']);
        self::assertSame([], $skipped);
    }

    /** A connection that keeps its address stays on or off, whatever the file's switch says. */
    public function testAKnownConnectionStaysOnOrOffAsItIsHere(): void
    {
        $section = $this->sectionWithConnections([
            new Connection('on', 'On', 'sonarr', true, 'nas.local', 8989, false, '', 'live-key-abc', ''),
            new Connection('off', 'Off', 'radarr', false, 'nas.local', 7878, false, '', 'live-key-def', ''),
            new Connection('keyless', 'Keyless', 'unmanic', false, 'nas.local', 8888, false, '', '', ''),
            new Connection('blank', 'Blank', 'sonarr', true, 'nas.local', 8990, false, '', '', ''),
        ]);
        $skipped = [];
        $summary = $this->ok($section->import(['connections' => [
            ['id' => 'on', 'name' => 'On', 'type' => 'sonarr', 'address' => 'nas.local', 'port' => 8989, 'enabled' => false],
            ['id' => 'off', 'name' => 'Off', 'type' => 'radarr', 'address' => 'nas.local', 'port' => 7878, 'enabled' => true],
            ['id' => 'keyless', 'name' => 'Keyless', 'type' => 'unmanic', 'address' => 'nas.local', 'port' => 8888, 'enabled' => true],
            ['id' => 'blank', 'name' => 'Blank', 'type' => 'sonarr', 'address' => 'nas.local', 'port' => 8990, 'enabled' => true],
        ]], $skipped));

        self::assertTrue($this->savedConnection('on')['enabled']);
        self::assertFalse($this->savedConnection('off')['enabled']);
        self::assertFalse($this->savedConnection('keyless')['enabled']);
        self::assertTrue($this->savedConnection('blank')['enabled'], 'Health names a connection with no key.');
        self::assertSame([], $summary['keys_needed']);
    }

    /**
     * The switch stays with the address, as the key does. A connection that is on here and that
     * the file moves arrives off, and one that had no key to lose is named as switched off.
     */
    public function testAKnownConnectionThatIsOnArrivesOffWhereTheFileMovesIt(): void
    {
        $section = $this->sectionWithConnections([
            new Connection('keyed', 'Keyed', 'sonarr', true, 'nas.local', 8989, false, '', 'live-key-abc', ''),
            new Connection('stays', 'Stays', 'radarr', true, 'nas.local', 7878, false, '', 'live-key-def', ''),
            new Connection('open', 'Open', 'unmanic', true, 'nas.local', 8888, false, '', '', ''),
        ]);
        $skipped = [];
        $summary = $this->ok($section->import(['connections' => [
            ['id' => 'keyed', 'name' => 'Keyed', 'type' => 'sonarr', 'enabled' => true, 'address' => 'other.host', 'port' => 8989],
            ['id' => 'stays', 'name' => 'Stays', 'type' => 'radarr', 'enabled' => false, 'address' => 'nas.local', 'port' => 7878],
            ['id' => 'open', 'name' => 'Open', 'type' => 'unmanic', 'enabled' => true, 'address' => 'other.host', 'port' => 8888],
        ]], $skipped));

        $keyed = $this->savedConnection('keyed');
        self::assertSame(['', false, 'other.host'], [$keyed['api_key'], $keyed['enabled'], $keyed['address']]);
        $stays = $this->savedConnection('stays');
        self::assertSame(['live-key-def', true], [$stays['api_key'], $stays['enabled']]);
        self::assertFalse($this->savedConnection('open')['enabled']);
        self::assertSame(['Keyed'], $summary['keys_needed']);
        self::assertSame(['Connection "Open" arrived switched off, because the file gives it another address.'], $skipped);
    }

    /** What landed before a failure is answered beside the failure, so the import can say it. */
    public function testWhatLandedBeforeAFailureIsKept(): void
    {
        $section = $this->sectionWithConnections([], libraryFailure: Result::invalidArgumentFailure('A library is missing its name.'));
        $skipped = [];
        $result = $section->import([
            'global'      => ['skip_hidden' => false],
            'connections' => [['id' => 'sonarr_main', 'name' => 'Sonarr Main', 'type' => 'sonarr']],
            'libraries'   => [['id' => 'films', 'name' => 'Films', 'paths' => []]],
        ], $skipped, $summary);

        self::assertTrue($result->isFailure());
        self::assertSame([1, 1, 0], [$summary['global'], $summary['connections'], $summary['libraries']]);
    }

    /**
     * A key belongs to the address it was stored for, so a file that moves the connection
     * brings it keyless and off, as the connections page does, and the report names it.
     *
     * @param array<string, mixed> $moved
     */
    #[DataProvider('movedConnections')]
    public function testAConnectionTheFileMovesLosesItsKeyAndIsReported(array $moved): void
    {
        $skipped = [];
        $summary = $this->ok($this->section->import(['connections' => [
            ['id' => 'sonarr_main', 'name' => 'Sonarr Main', 'type' => 'sonarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 8989, ...$moved],
        ]], $skipped));

        $saved = $this->savedConnection('sonarr_main');
        self::assertSame('', $saved['api_key']);
        self::assertFalse($saved['enabled']);
        self::assertSame(['Sonarr Main'], $summary['keys_needed']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function movedConnections(): array
    {
        return [
            'another address'    => [['address' => 'other.host']],
            'another port'       => [['port' => 9999]],
            'another scheme'     => [['ssl' => true]],
            'a scheme in words'  => [['ssl' => 'false']],
            'another base path'  => [['base_url' => '/elsewhere']],
        ];
    }

    public function testAConnectionTheFileGivesAnotherTypeIsLeftAsItIs(): void
    {
        $skipped = [];
        $summary = $this->ok($this->section->import(['connections' => [
            ['id' => 'sonarr_main', 'name' => 'Sonarr Main', 'type' => 'radarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 8989],
            ['id' => 'radarr_main', 'name' => 'Radarr Main', 'type' => 'radarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 7878],
        ]], $skipped));

        self::assertSame(1, $summary['connections']);
        self::assertSame('sonarr', $this->savedConnection('sonarr_main')['type']);
        self::assertSame('live-key-abc', $this->savedConnection('sonarr_main')['api_key']);
        self::assertSame(['Connection "Sonarr Main" was skipped. The file gives it another type, and a connection keeps its type.'], $skipped);
    }

    /**
     * The save rewrites the whole connection, so path mappings and scan requests the bundle
     * does not carry stay this installation's, and the ones it carries land.
     */
    public function testPathMappingsAndScanRequestsSurviveAnImport(): void
    {
        $local = [['remote' => '/tv', 'local' => '/mnt/tv']];
        $carried = [['remote' => '/films', 'local' => '/mnt/films']];
        $section = $this->sectionWithConnections([
            new Connection('plex_main', 'Plex', 'plex', true, 'localhost', 32400, false, '', 'live-key-abc', '', $local, ScanRequests::All),
        ]);
        $skipped = [];
        $row = ['id' => 'plex_main', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'nas.local', 'port' => 32400];

        $this->ok($section->import(['connections' => [$row]], $skipped));
        self::assertSame($local, $this->savedConnection('plex_main')['path_mappings']);
        self::assertSame(ScanRequests::All->value, $this->savedConnection('plex_main')['scan_requests']);

        $this->ok($section->import(['connections' => [$row + ['path_mappings' => $carried, 'scan_requests' => ScanRequests::Off->value]]], $skipped));
        self::assertSame($carried, $this->savedConnection('plex_main')['path_mappings']);
        self::assertSame(ScanRequests::Off->value, $this->savedConnection('plex_main')['scan_requests']);
    }

    /**
     * The Sonarr and the Radarr a subtitle manager follows arrive from the file, and a row that
     * carries none keeps what this installation holds.
     */
    public function testTheMediaManagersASubtitleManagerFollowsSurviveAnImport(): void
    {
        $section = $this->sectionWithConnections([
            new Connection('bazarr', 'Bazarr', 'bazarr', true, 'localhost', 6767, false, '', 'live-key-abc', '', follows: ['series' => 'sonarr']),
        ]);
        $skipped = [];
        $row = ['id' => 'bazarr', 'name' => 'Bazarr', 'type' => 'bazarr', 'enabled' => true, 'address' => 'localhost', 'port' => 6767];

        $this->ok($section->import(['connections' => [$row]], $skipped));
        self::assertSame(['series' => 'sonarr'], $this->savedConnection('bazarr')['follows']);

        $this->ok($section->import(['connections' => [$row + ['follows' => ['series' => 'sonarr-4k', 'movie' => '', 'music' => 'lidarr']]]], $skipped));
        self::assertSame(['series' => 'sonarr-4k', 'movie' => ''], $this->savedConnection('bazarr')['follows']);
    }

    /** A file grants no write to a service, and takes none away. */
    public function testWhatTheAppMayChangeInAServiceIsNeverTakenFromAFile(): void
    {
        $skipped = [];
        $row = ['id' => 'plex_main', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'nas.local', 'port' => 32400];
        $plex = static fn(ConnectionChange ...$changes): Connection => new Connection('plex_main', 'Plex', 'plex', true, 'localhost', 32400, false, '', 'live-key-abc', '', allowedChanges: array_values($changes));

        $this->ok($this->sectionWithConnections([$plex()])->import(['connections' => [$row + ['allowed_changes' => ['watch_history']]]], $skipped));
        self::assertSame([], $this->savedConnection('plex_main')['allowed_changes'] ?? []);

        $this->ok($this->sectionWithConnections([$plex(ConnectionChange::WatchHistory)])->import(['connections' => [['address' => 'localhost', 'allowed_changes' => []] + $row]], $skipped));
        self::assertSame(['watch_history'], $this->savedConnection('plex_main')['allowed_changes']);

        $this->ok($this->sectionWithConnections([$plex(ConnectionChange::WatchHistory)])->import(['connections' => [$row + ['allowed_changes' => ['watch_history']]]], $skipped));
        self::assertSame([], $this->savedConnection('plex_main')['allowed_changes'] ?? [], 'A file that moves the connection takes the permission away.');
    }

    /** A service that needs no API key works without one, so it arrives as the file has it. */
    public function testAConnectionWhoseServiceNeedsNoKeyArrivesSwitchedOn(): void
    {
        $skipped = [];
        $summary = $this->ok($this->section->import(['connections' => [
            ['id' => 'unmanic_main', 'name' => 'Unmanic', 'type' => 'unmanic', 'enabled' => true, 'address' => 'nas.local', 'port' => 8888],
        ]], $skipped));

        self::assertTrue($this->savedConnection('unmanic_main')['enabled']);
        self::assertSame([], $summary['keys_needed']);
    }

    /**
     * Older `.config.json.template` revisions prefilled five connections, each with
     * `api_key: "replace-me"`. So on a config seeded from one of them (or in a settings
     * bundle exported from one) "already has a key" is true of all of them. Treating that
     * as a credential would enable every Servarr against a placeholder. The exact case
     * this feature exists for. The current template ships no connections at all, which
     * removes the fresh-install exposure but not the imported/seeded one.
     */
    public function testTheTemplatePlaceholderDoesNotCountAsAnExistingKey(): void
    {
        $skipped = [];
        $summary = $this->ok($this->sectionWithConnections([
            new Connection('radarr_main', 'Radarr Main', 'radarr', false, 'localhost', 7878, false, '', Connection::PLACEHOLDER_API_KEY, ''),
        ])->import(['connections' => [
            ['id' => 'radarr_main', 'name' => 'Radarr Main', 'type' => 'radarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 7878],
        ]], $skipped));

        $saved = $this->savedConnection('radarr_main');
        self::assertSame('', $saved['api_key'], 'The prompt is cleared, not carried forward as a credential.');
        self::assertFalse($saved['enabled']);
        self::assertSame(['Radarr Main'], $summary['keys_needed']);
    }

    public function testANewConnectionArrivesDisabledAndIsReported(): void
    {
        $skipped = [];
        $summary = $this->ok($this->section->import(['connections' => [
            ['id' => 'radarr_main', 'name' => 'Radarr Main', 'type' => 'radarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 7878],
        ]], $skipped));

        $saved = $this->savedConnection('radarr_main');
        self::assertSame('', $saved['api_key']);
        self::assertFalse(
            $saved['enabled'],
            'An enabled connection with no key is not a connection, it is a health check that fails forever.',
        );
        // Named in the summary rather than folded into a sentence: the post-import report
        // lists each one, and the list is as long as the bundle's connection list.
        self::assertSame(['Radarr Main'], $summary['keys_needed']);
    }

    /**
     * Every field of an imported connection comes from its OWN key in the bundle row.
     *
     * The whole endpoint. Host, port, TLS, base path, web URL. Is what decides which
     * service this installation talks to, and a swapped or defaulted field is not a visible
     * error: the connection simply never answers, and the settings page shows a red dot
     * beside a row that looks correctly filled in. A mutation baseline found every one of
     * these individually mutable, so the values below are deliberately all different.
     */
    public function testEveryConnectionFieldIsTakenFromItsOwnKey(): void
    {
        $skipped = [];
        $this->ok($this->section->import(['connections' => [[
            'id'       => 'sonarr_main',
            'name'     => 'The Named One',
            'type'     => 'sonarr',
            'enabled'  => true,
            'address'  => 'nas.example',
            'port'     => 8_990,
            'ssl'      => true,
            'base_url' => '/sonarr',
            'web_url'  => 'https://sonarr.example',
        ]]], $skipped));

        $saved = $this->savedConnection('sonarr_main');

        self::assertSame('sonarr_main', $saved['id']);
        self::assertSame('The Named One', $saved['name']);
        self::assertSame('sonarr', $saved['type']);
        self::assertSame('nas.example', $saved['address']);
        self::assertSame(8_990, $saved['port']);
        self::assertTrue($saved['ssl']);
        self::assertSame('/sonarr', $saved['base_url']);
        self::assertSame('https://sonarr.example', $saved['web_url']);
        self::assertSame('', $saved['api_key'], 'the key stays with the address it was stored for');
    }

    /**
     * A row that omits a field lands on that field's own documented default, not on
     * another field's value. `name` is the exception and it is deliberate: a nameless
     * connection is shown by its id rather than as a blank row in the picker.
     */
    public function testAConnectionRowWithOnlyAnIdLandsOnTheDocumentedDefaults(): void
    {
        $skipped = [];
        $this->ok($this->section->import(['connections' => [['id' => 'sonarr_main']]], $skipped));

        $saved = $this->savedConnection('sonarr_main');

        self::assertSame('sonarr_main', $saved['name'], 'a nameless connection is named by its id');
        self::assertSame('', $saved['type']);
        self::assertSame('', $saved['address']);
        self::assertSame(0, $saved['port'], 'no port is 0, never a borrowed one');
        self::assertFalse($saved['ssl'], 'TLS is off unless the bundle says on');
        self::assertSame('', $saved['base_url']);
        self::assertSame('', $saved['web_url']);
        self::assertFalse($saved['enabled'], 'a row that does not say enabled is not');
    }

    /**
     * A connection row with no id has nowhere to land. The id is the key the payload is
     * written under. So it is passed over. Skipping it must not stop the rows behind it:
     * the loop `continue`s, and a `break` there would silently drop every connection after
     * the first malformed one.
     */
    public function testAnUnusableConnectionRowIsSkippedWithoutStoppingTheOnesBehindIt(): void
    {
        $skipped = [];
        $summary = $this->ok($this->section->import(['connections' => [
            'not an array',
            ['name' => 'No id at all', 'type' => 'radarr'],
            ['id' => '   ', 'name' => 'Blank id', 'type' => 'radarr'],
            ['id' => 'radarr_main', 'name' => 'Radarr Main', 'type' => 'radarr', 'address' => 'nas.local', 'port' => 7_878],
        ]], $skipped));

        self::assertSame(1, $summary['connections'], 'only the usable row counts');
        self::assertSame('Radarr Main', $this->savedConnection('radarr_main')['name']);
    }

    /**
     * A keyless connection is reported by NAME where it has one and by id otherwise.
     * "sonarr_main needs a key" is unhelpful next to "Sonarr Main", and a blank entry in
     * that list names nothing at all.
     */
    public function testAKeylessConnectionIsReportedByNameOrElseByItsId(): void
    {
        $skipped = [];
        $summary = $this->ok($this->section->import(['connections' => [
            ['id' => 'radarr_main', 'name' => 'Radarr Main', 'type' => 'radarr'],
            ['id' => 'lidarr_main', 'name' => '   ', 'type' => 'lidarr'],
            ['id' => 'readarr_main', 'type' => 'readarr'],
        ]], $skipped));

        self::assertSame(['Radarr Main', 'lidarr_main', 'readarr_main'], $summary['keys_needed']);
    }

    /** A bundle with no usable connection saves nothing rather than rewriting the file. */
    public function testABundleWithNoUsableConnectionWritesNothing(): void
    {
        $this->syncService->expects(self::never())->method('saveConnections');

        $skipped = [];
        $summary = $this->ok($this->section->import(['connections' => [['name' => 'no id']]], $skipped));

        self::assertSame(0, $summary['connections']);
    }

    /**
     * The saved library payload keyed by name. The installation's OWN libraries are in it
     * too. An import adds to what is configured here rather than replacing it. So a test
     * about imported rows has to name them rather than index into the list.
     *
     * @param  mixed $saved
     * @return array<string, array<string, mixed>>
     */
    private static function librariesByName(mixed $saved): array
    {
        self::assertIsArray($saved);

        $byName = [];
        foreach ($saved as $library) {
            self::assertIsArray($library);
            /** @var array<string, mixed> $library */
            $byName[Cast::toString($library['name'] ?? '')] = $library;
        }

        return $byName;
    }

    // Libraries

    /**
     * A library is keyed by its id, and falls back to its name only when it has no id.
     * the key decides which existing library the import overwrites, so keying by name when
     * an id is present would create a second row for a library that already exists.
     */
    public function testALibraryIsKeyedByItsIdAndByItsNameOnlyWhenItHasNone(): void
    {
        $saved = null;
        $this->syncService->method('saveLibraries')
            ->willReturnCallback(static function (array $payload) use (&$saved): Result {
                $saved = $payload;

                return Result::success();
            });

        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [
            ['id' => 'films', 'name' => 'Films', 'description' => 'The movie library', 'paths' => []],
            ['name' => 'Nameless id', 'paths' => []],
        ]], $skipped));

        self::assertSame(2, $summary['libraries'], 'two rows imported, beside the one already here');
        $byName = self::librariesByName($saved);

        self::assertArrayHasKey('Series', $byName, 'the library already configured here survives');
        self::assertSame('films', $byName['Films']['id']);
        self::assertSame('The movie library', $byName['Films']['description']);
        self::assertSame('', $byName['Nameless id']['id'], 'a library with no id keeps none');
    }

    /** A library's Default View travels with it, and a file from before it existed leaves it on Last Used. */
    public function testALibraryKeepsTheDefaultViewTheFileNames(): void
    {
        $saved = null;
        $this->syncService->method('saveLibraries')
            ->willReturnCallback(static function (array $payload) use (&$saved): Result {
                $saved = $payload;

                return Result::success();
            });

        $skipped = [];
        $this->ok($this->section->import(['libraries' => [
            ['id' => 'films', 'name' => 'Films', 'default_view' => 'flat', 'paths' => []],
            ['id' => 'shows', 'name' => 'Shows', 'paths' => []],
        ]], $skipped));

        $byName = self::librariesByName($saved);
        self::assertSame('flat', $byName['Films']['default_view'] ?? null);
        self::assertSame('last_used', $byName['Shows']['default_view'] ?? null);
    }

    /**
     * A library the file names by another id is the library of that name here. A settings file
     * from another machine holds that machine's ids, and a library renamed since it was added
     * keeps its first id, so the same library can have two ids on two machines. Added as a
     * second library of one name, it would take over the database row of the library here,
     * and with the row every file indexed under it.
     */
    public function testALibraryWithAnUnknownIdIsTheLibraryOfItsNameHere(): void
    {
        $saved = null;
        $this->syncService->method('saveLibraries')
            ->willReturnCallback(static function (array $payload) use (&$saved): Result {
                $saved = $payload;

                return Result::success();
            });

        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [
            ['id' => 'tv-on-the-old-machine', 'name' => 'series', 'description' => 'From the file', 'paths' => []],
        ]], $skipped));

        self::assertSame(1, $summary['libraries']);
        self::assertIsArray($saved);
        self::assertCount(1, $saved, 'no second library of the same name');
        $library = $saved[0];
        self::assertIsArray($library);
        self::assertSame('series', $library['id'], 'it keeps the id it has here');
        self::assertSame('From the file', $library['description']);
    }

    /**
     * A bundle's work folder is not imported. Its files are rows in the database it came
     * from, so here it would name a folder with nothing tracked in it.
     */
    public function testAWorkFolderInTheBundleIsNotImported(): void
    {
        $saved = null;
        $this->syncService->method('saveLibraries')
            ->willReturnCallback(static function (array $payload) use (&$saved): Result {
                $saved = $payload;

                return Result::success();
            });

        $skipped = [];
        $this->ok($this->section->import(['libraries' => [
            ['id' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => []],
            ['id' => 'films', 'name' => 'Films', 'paths' => []],
        ]], $skipped));

        $byName = self::librariesByName($saved);
        self::assertArrayNotHasKey('Downloads', $byName);
        self::assertSame('', $byName['Films']['kind'], 'a row with no kind stays a library');
    }

    /**
     * A library with neither an id nor a name is passed over. There is nothing to key it
     * by. And the rows behind it still import.
     */
    public function testALibraryWithNeitherIdNorNameIsSkippedWithoutStoppingTheRest(): void
    {
        $this->syncService->method('saveLibraries')->willReturn(Result::success());

        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [
            'not an array',
            ['description' => 'anonymous', 'paths' => []],
            ['id' => '  ', 'name' => '  ', 'paths' => []],
            ['id' => 'films', 'name' => 'Films', 'paths' => []],
        ]], $skipped));

        self::assertSame(1, $summary['libraries']);
    }

    /**
     * A library that names its id but not its name shows the id. A blank name in the
     * library picker is a row nobody can identify.
     */
    public function testALibraryWithNoNameIsShownByItsId(): void
    {
        $saved = null;
        $this->syncService->method('saveLibraries')
            ->willReturnCallback(static function (array $payload) use (&$saved): Result {
                $saved = $payload;

                return Result::success();
            });

        $skipped = [];
        $this->ok($this->section->import(['libraries' => [['id' => 'films', 'paths' => []]]], $skipped));

        $byName = self::librariesByName($saved);
        self::assertArrayHasKey('films', $byName, 'a nameless library is shown by its id');
        self::assertSame('films', $byName['films']['id']);
    }

    /**
     * A path entry with no path is dropped from the library rather than carried through as
     * a blank one, and a non-array entry cannot fatal the import. Both leave the library
     * itself importable.
     */
    public function testMalformedPathEntriesAreDroppedRatherThanCarried(): void
    {
        $saved = null;
        $this->syncService->method('saveLibraries')
            ->willReturnCallback(static function (array $payload) use (&$saved): Result {
                $saved = $payload;

                return Result::success();
            });

        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [[
            'id'    => 'films',
            'name'  => 'Films',
            'paths' => [
                'not an array',
                ['path' => '/srv/library/Films', 'media_type' => 'movies'],
            ],
        ]]], $skipped));

        self::assertSame(1, $summary['libraries']);
        $byName = self::librariesByName($saved);
        self::assertSame(
            [['path' => '/srv/library/Films', 'media_type' => 'movies']],
            $byName['Films']['paths'],
            'the unusable entry is gone and the usable one is carried verbatim',
        );
        self::assertSame(['/srv/library/Films'], $summary['missing_paths'], 'only a real path can be reported missing');
    }

    /** Left out, a blank path would read as removed from a library this install has, so the save gets it and refuses it. */
    public function testAPathThatNamesNoFolderRefusesTheLibraries(): void
    {
        $section = $this->sectionWithConnections([], null, Result::invalidArgumentFailure('Library path cannot be empty for library: films'));
        $saved = null;
        $this->syncService->method('saveLibraries')->willReturnCallback(static function (array $payload) use (&$saved): Result {
            $saved = $payload;

            return Result::success();
        });

        $skipped = [];
        $result = $section->import(['libraries' => [[
            'id' => 'films', 'name' => 'Films', 'paths' => [['path' => ' /'], ['path' => '']],
        ]]], $skipped);

        self::assertTrue($result->isFailure());
        self::assertSame('Libraries could not be saved: Library path cannot be empty for library: films', $result->getMessage());
        $paths = self::librariesByName($saved)['Films']['paths'];
        self::assertIsArray($paths);
        self::assertSame([' /', ''], array_column($paths, 'path'));
    }

    /** A bundle with no usable library saves nothing rather than rewriting the file. */
    public function testABundleWithNoUsableLibraryWritesNothing(): void
    {
        $this->syncService->expects(self::never())->method('saveLibraries');

        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [['description' => 'no id, no name']]], $skipped));

        self::assertSame(0, $summary['libraries']);
    }

    public function testALibraryWhosePathIsNotMountedStillImportsAndIsReported(): void
    {
        $this->syncService->expects(self::once())->method('saveLibraries')
            ->with(self::anything(), false)
            ->willReturn(Result::success());

        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [
            ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => '/srv/library/Films', 'media_type' => 'movies']]],
        ]], $skipped));

        self::assertSame(1, $summary['libraries']);
        self::assertSame(['/srv/library/Films'], $summary['missing_paths']);
    }

    public function testAMountedPathIsImportedWithoutAMissingPathWarning(): void
    {
        $mounted = $this->createTemporaryDirectory('config-bundle-mounted');
        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [[
            'id' => 'mounted', 'name' => 'Mounted', 'paths' => [['path' => $mounted]],
        ]]], $skipped));

        self::assertSame(1, $summary['libraries']);
        self::assertSame([], $summary['missing_paths']);
    }

    /**
     * An import creates no file in a library folder, even for a moment, because a test file
     * there wakes every watcher on the folder. The folder's time is set an hour back first, so
     * a file created and deleted within the same second still moves it.
     */
    public function testAnImportLeavesALibraryFolderUntouched(): void
    {
        $folder = $this->createTemporaryDirectory('config-bundle-untouched');
        file_put_contents($folder . '/Show (2020).mkv', '');
        $anHourAgo = time() - 3600;
        touch($folder, $anHourAgo);
        clearstatcache();
        $listingBefore = scandir($folder);
        $this->syncService->expects(self::never())->method('verifyLibraryPath');

        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [
            ['id' => 'series', 'name' => 'Series', 'paths' => [['path' => $folder, 'media_type' => 'series']]],
            ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => '/srv/library/Films', 'media_type' => 'movies']]],
        ]], $skipped));

        clearstatcache();
        self::assertSame(
            [$listingBefore, $anHourAgo, ['/srv/library/Films']],
            [scandir($folder), filemtime($folder), $summary['missing_paths']],
        );
    }

    /**
     * Every missing path, never a truncated sample. A bundle from another machine names one
     * path per library root, and one real import carried twenty-one of them.
     * reported as five and an ellipsis, then re-discovered one at a time as
     * `[Config] Library path does not exist` in the task-worker log.
     */
    public function testEveryUnmountedPathIsNamed(): void
    {
        $paths = [];
        $expected = [];
        for ($index = 1; $index <= 12; $index++) {
            $expected[] = '/srv/library/Series/SHOW-' . $index;
            $paths[] = ['path' => '/srv/library/Series/SHOW-' . $index, 'media_type' => 'series'];
        }

        $skipped = [];
        $summary = $this->ok($this->section->import(['libraries' => [
            ['id' => 'shows', 'name' => 'Shows', 'paths' => $paths],
        ]], $skipped));

        self::assertSame($expected, $summary['missing_paths']);
    }

    /**
     * The allowlist has to hold against a hand-edited file too: planting a `db_dir` inside
     * the config section must not be a way around the same key being rejected in `settings`.
     */
    public function testAHandEditedSectionCannotPlantADirectory(): void
    {
        $skipped = [];
        $this->ok($this->section->import(['global' => [
            'db_dir'            => '/etc/somewhere-else',
            'mediainfo_workers' => 8,
        ]], $skipped));

        $written = $this->writtenGlobalConfig();

        self::assertSame('C:/local/databases', $written['db_dir'], 'db_dir stays with this machine.');
        self::assertSame(8, $written['mediainfo_workers']);
        self::assertNotSame([], $skipped);
    }

    public function testAnIntArrivesCoercedAndClampedToItsDeclaredBounds(): void
    {
        $skipped = [];
        $this->ok($this->section->import(['global' => ['mediainfo_workers' => '9999']], $skipped));

        self::assertSame(
            32,
            $this->writtenGlobalConfig()['mediainfo_workers'],
            'Clamped to the registry maximum, and an int not a string.',
        );
    }

    // Helpers

    /**
     * The payload {@see LibrariesAndConnectionsSave::saveConnections()} was handed, for the
     * given connection id. Captured through the double rather than read back off disk:
     * this section's contract is what it asks the config writer to persist.
     *
     * @return array<string, mixed>
     */
    private function savedConnection(string $id): array
    {
        self::assertNotNull($this->savedConnections, 'saveConnections() was never called.');
        self::assertArrayHasKey($id, $this->savedConnections);

        /** @var array<string, mixed> $connection */
        $connection = $this->savedConnections[$id];

        return $connection;
    }

    /** @return array<string, mixed> */
    private function writtenGlobalConfig(): array
    {
        /** @var array<string, mixed> $document */
        $document = json_decode((string) file_get_contents($this->configPath), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $globalConfig */
        $globalConfig = $document['global_config'];

        return $globalConfig;
    }

    /** @return array<string, mixed> */
    private function export(): array
    {
        $result = $this->section->export();
        self::assertTrue($result->isSuccess(), 'Export failed: ' . $result->getMessage());

        /** @var array<string, mixed> $section */
        $section = json_decode(json_encode($result->getValue(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return $section;
    }

    /**
     * @param Result<mixed> $result
     * @return array<string, mixed>
     */
    private function ok(Result $result): array
    {
        self::assertTrue($result->isSuccess(), 'Import failed: ' . $result->getMessage());

        /** @var array<string, mixed> $value */
        $value = $result->getValue();

        return $value;
    }

    /**
     * The record of a key a sign-in created leaves with no bundle, and a connection that keeps
     * its key on import keeps the record of it.
     */
    public function testTheRecordOfASignedInKeyStaysWithTheKey(): void
    {
        $record = Connection::signedInKeyRecord('live-key-abc');
        $section = $this->sectionWithConnections([
            new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, 'nas.local', 8096, false, '', 'live-key-abc', '', signedInKeySha256: $record),
        ]);

        $exported = $section->export();
        self::assertTrue($exported->isSuccess());
        self::assertStringNotContainsString($record, json_encode($exported->getValue(), JSON_THROW_ON_ERROR));

        $skipped = [];
        $this->ok($section->import(['connections' => [
            ['id' => 'jellyfin', 'name' => 'Jellyfin', 'type' => 'jellyfin', 'enabled' => true, 'address' => 'nas.local', 'port' => '8096'],
        ]], $skipped));
        self::assertSame(['live-key-abc', $record], [$this->savedConnection('jellyfin')['api_key'], $this->savedConnection('jellyfin')['signed_in_key_sha256'] ?? null]);
    }

    /** The device a sign-in registered leaves with no bundle, and stays with a connection that keeps its key on import. */
    public function testTheDeviceOfASignInStaysWithTheKey(): void
    {
        $device = str_repeat('0a', 16);
        $section = $this->sectionWithConnections([
            new Connection('plex', 'Plex', 'plex', true, 'nas.local', 32400, false, '', 'live-key-abc', '', signedInKeySha256: Connection::signedInKeyRecord('live-key-abc'), signedInDevice: $device),
        ]);

        $exported = $section->export();
        self::assertTrue($exported->isSuccess());
        self::assertStringNotContainsString($device, json_encode($exported->getValue(), JSON_THROW_ON_ERROR));

        $skipped = [];
        $this->ok($section->import(['connections' => [
            ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'nas.local', 'port' => '32400'],
        ]], $skipped));
        self::assertSame(['live-key-abc', $device], [$this->savedConnection('plex')['api_key'], $this->savedConnection('plex')['signed_in_device'] ?? null]);
    }
}
