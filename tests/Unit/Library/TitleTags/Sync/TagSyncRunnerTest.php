<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Kernel\Definitions\LibraryDefinitions;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use App\Library\TitleTags\Remote\TitleTagRemoteRefresher;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncConnectionOutcome;
use App\Library\TitleTags\Sync\TagSyncRunner;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerTagRepository;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TagSyncFixture;

/**
 * Which connections a reconcile reads and syncs, and what it records for each.
 *
 * Sonarr Main and Sonarr Anime both use tag id 5, "anime" on one and "kids" on the other, so
 * a run that reads or links the wrong instance fails here.
 */
final class TagSyncRunnerTest extends TestCase
{
    private const int MAIN = 1;
    private const int ANIME = 2;
    private const int RADARR = 3;
    private const string NOW = '2026-09-27 00:00:00';

    private SqliteConnection $db;

    private RecordingRemoteTagGateway $gateway;

    private TagSyncFixture $sync;

    private TagSyncRunner $runner;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->seed();

        $this->gateway = new RecordingRemoteTagGateway();
        $this->gateway->snapshotsByConnection[self::MAIN] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('5', 'anime')],
            ['5' => ['101']],
            true,
        );
        $this->gateway->snapshotsByConnection[self::ANIME] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('5', 'kids')],
            ['5' => ['201']],
            true,
        );
        $this->gateway->snapshotsByConnection[self::RADARR] = new RemoteTagSnapshot([], [], true);

        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $registry = RemoteTagPushFixture::registry($this->gateway);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader): mixed => $loader(),
        );
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $this->sync = TagSyncFixture::create($mainDatabase, $logger, $factory, $transaction, $config);
        $this->runner = $this->sync->runner(new TitleTagRemoteRefresher(
            $mainDatabase,
            $logger,
            $factory,
            $registry,
            new RemoteTagConnectionResolver($mainDatabase, $logger, $factory, StubConnectionRegistry::of([
                self::connection('sonarr_main', 'Sonarr Main', 'sonarr'),
                self::connection('sonarr_anime', 'Sonarr Anime', 'sonarr'),
                self::connection('radarr_main', 'Radarr Main', 'radarr'),
                self::connection('lidarr_main', 'Lidarr Main', 'lidarr'),
                self::connection('plex_main', 'Plex Main', 'plex'),
            ])),
            new TitleTagSatelliteMirror($mainDatabase, $logger, $factory),
            new MediaManagerSatelliteRepository(
                $mainDatabase,
                $logger,
                $factory,
                $cache,
                new MediaIdentityRepository($mainDatabase, $logger, $factory),
                resultHandler: new \App\Core\Utils\ResultHandler($logger),
            ),
            new MediaServerTagRepository($mainDatabase, $factory, $logger),
            $transaction,
            new \Tests\Support\StubMediaServerPause(),
            $this->sync->stack->reads,
        ));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testInstalledGatewayProvidersOrderTheSettingsAndRunByTheCatalog(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakebeta', ConnectionRole::MediaManager, 'Beta', 1234, null, ScanRequests::All),
            new ConnectionTypeDescriptor('fakealpha', ConnectionRole::MediaManager, 'Alpha', 1235, null, ScanRequests::All),
        ];
        FakeConnectionModule::$services = [RecordingRemoteTagGateway::class];
        try {
            ConnectionTypes::install([FakeConnectionModule::class]);
            $gateway = new RecordingRemoteTagGateway(servedTypes: ['fakealpha', 'fakebeta']);
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($this->db);
            $main->method('getDatabasePath')->willReturn(':memory:');
            $logger = self::createStub(LoggerInterface::class);
            $factory = new SqliteRunnerFactory();
            $transaction = new MediaWriteTransaction($main, $logger, $factory);
            $container = new Container([
                ...LibraryDefinitions::definitions(),
                MainDatabase::class => $main,
                LoggerInterface::class => $logger,
                RecordingRemoteTagGateway::class => $gateway,
            ]);
            $registry = $container->get(RemoteTagGatewayRegistry::class);
            self::assertInstanceOf(RemoteTagGatewayRegistry::class, $registry);
            self::assertSame($gateway, $registry->forProvider(' FAKEBETA '));
            self::assertSame($gateway, $registry->forProvider('fakealpha'));
            $integrations = $container->get(TitleTagIntegrationService::class);
            self::assertInstanceOf(TitleTagIntegrationService::class, $integrations);
            self::assertSame(['fakebeta', 'fakealpha'], $integrations->providers());
            self::assertSame(['fakebeta'], $integrations->connectionTypesFor('fakebeta'));
            self::assertSame(['fakealpha'], $integrations->connectionTypesFor('fakealpha'));
            self::assertSame([], $integrations->connectionTypesFor('sonarr'));

            $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
                (50, 'fakealpha', 'Alpha', 'fakealpha'), (60, 'fakebeta', 'Beta', 'fakebeta')");
            $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
                VALUES (50, 'fake', 'Fake', 'fake', '', '2026-10-13', '2026-10-13')");
            $this->exec("INSERT INTO tag_mappings (direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
                VALUES ('inbound', 50, '1', 'Fake', 50, 1, '2026-10-13', '2026-10-13'),
                       ('inbound', 60, '1', 'Fake', 50, 1, '2026-10-13', '2026-10-13')");
            $config = self::createStub(Config::class);
            $config->method('settingInt')->willReturn(15);
            $sync = TagSyncFixture::create($main, $logger, $factory, $transaction, $config, $registry);
            $listed = $sync->settings->connections();
            self::assertTrue($listed->isSuccess(), $listed->getMessage());
            self::assertSame([60, 50], array_map(static fn(TagSyncConnection $connection): int => $connection->connectionId, $listed->getValue()));

            $cache = self::createStub(VersionedCache::class);
            $cache->method('get')->willReturnCallback(static fn(string $ns, string $key, callable $loader): mixed => $loader());
            $runner = $sync->runner(new TitleTagRemoteRefresher(
                $main,
                $logger,
                $factory,
                $registry,
                new RemoteTagConnectionResolver($main, $logger, $factory, StubConnectionRegistry::withTypes('fakealpha', 'fakebeta')),
                new TitleTagSatelliteMirror($main, $logger, $factory),
                new MediaManagerSatelliteRepository($main, $logger, $factory, $cache, new MediaIdentityRepository($main, $logger, $factory), resultHandler: new \App\Core\Utils\ResultHandler($logger), ),
                new MediaServerTagRepository($main, $factory, $logger),
                $transaction,
                new \Tests\Support\StubMediaServerPause(),
                $this->sync->stack->reads,
            ));
            $ran = $runner->run(null, true);
            self::assertTrue($ran->isSuccess(), $ran->getMessage());
            self::assertSame([60, 50], array_map(static fn(TagSyncConnectionOutcome $outcome): int => $outcome->connectionId, $ran->getValue()));
            self::assertSame([60, 50], $gateway->reads);
            self::assertFalse($ran->getValue()[0]->failed());
            self::assertFalse($ran->getValue()[1]->failed());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            FakeConnectionModule::$descriptors = [];
            FakeConnectionModule::$services = [];
        }
        self::assertSame(['radarr', 'sonarr', 'lidarr', 'plex'], $this->sync->integration->providers());
    }

    public function testOffAndUnlinkedMediaManagersAreReadWithoutImporting(): void
    {
        $outcomes = $this->sync(null);

        self::assertSame([self::RADARR, self::ANIME, self::MAIN], $this->gateway->reads);
        self::assertCount(3, $outcomes);
        self::assertSame(3, $this->db->querySingle("SELECT COUNT(*) FROM tag_sync_connections WHERE sync_kind = 'off' AND last_run_at IS NOT NULL AND last_error IS NULL"));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_tags'));
    }

    /**
     * An off Plex is read like an off Lidarr, because its label catalog is one request for the whole
     * server, so its sync settings name its labels before its sync is turned on. It plans nothing.
     */
    public function testOffLidarrAndOffUnlinkedPlexAreReadWithoutImporting(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, api_key) VALUES
            (4, 'lidarr_main', 'Lidarr Main', 'lidarr', 1, 'localhost', 1, 'test'),
            (5, 'plex_main', 'Plex Main', 'plex', 1, 'localhost', 1, 'test')");

        $outcomes = $this->sync(null);

        self::assertSame([self::RADARR, self::ANIME, self::MAIN, 4, 5], $this->gateway->reads);
        self::assertCount(5, $outcomes);
        self::assertSame(['Plex Main: read.'], array_map(static fn(TagSyncConnectionOutcome $o): string => $o->sentence(), $this->sync([5])));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM tag_sync_connections WHERE connection_id = 5 AND sync_kind = 'off' AND last_run_at IS NOT NULL"));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));
    }

    public function testDisabledAndDeletedConnectionsRemainOutOfScope(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 1');
        $this->exec("UPDATE connections SET deleted_at = '" . self::NOW . "' WHERE id = 2");

        $this->sync(null);

        self::assertSame([self::RADARR], $this->gateway->reads);
    }

    public function testAFailedOffRefreshRecordsTheErrorAndKeepsItsMode(): void
    {
        $this->gateway->failSnapshotOnConnectionIds = [self::MAIN];

        $outcomes = $this->sync([self::MAIN]);
        $read = $this->sync->settings->settingsFor(self::MAIN);

        self::assertTrue($outcomes[0]->failed());
        self::assertTrue($read->isSuccess());
        self::assertSame('off', $read->getValue()->mode->value);
        self::assertNotNull($read->getValue()->lastRunAt);
        self::assertSame($outcomes[0]->error, $read->getValue()->lastError);
    }

    public function testALinkedConnectionThatIsOffIsReadButPlansNothing(): void
    {
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
            VALUES (1, 'anime', 'Anime', 'anime', '', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
            VALUES (1, 'inbound', 1, '5', 'anime', 1, 1, '" . self::NOW . "', '" . self::NOW . "')");

        $outcomes = $this->sync([self::MAIN]);

        self::assertSame(['Sonarr Main: read.'], array_map(static fn(TagSyncConnectionOutcome $o): string => $o->sentence(), $outcomes));
        self::assertSame(0, $outcomes[0]->added);
        self::assertSame(0, $outcomes[0]->changed());
        self::assertFalse($outcomes[0]->failed());
        self::assertSame([self::MAIN], $this->gateway->reads);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));
        // The run is recorded on a row of the defaults, which reads as the connection's settings did.
        $settings = $this->sync->settings->settingsFor(self::MAIN)->getValue();
        self::assertNotNull($settings->lastRunAt);
        self::assertSame('off', $settings->mode->value);
    }

    public function testEachInstanceLinksItsOwnTagFive(): void
    {
        foreach ([self::MAIN, self::ANIME] as $id) {
            self::assertTrue($this->sync->settings->save($id, ['mode' => 'automatic', 'smart_case' => true])->isSuccess());
        }

        $outcomes = $this->sync([self::MAIN, self::ANIME]);

        self::assertSame(
            ['Sonarr Anime: 1 created, 1 assignment(s) pulled.', 'Sonarr Main: 1 created, 1 assignment(s) pulled.'],
            array_map(static fn(TagSyncConnectionOutcome $o): string => $o->sentence(), $outcomes),
        );
        self::assertSame(
            [[self::MAIN, '5', 'Anime'], [self::ANIME, '5', 'Kids']],
            $this->rows('SELECT m.connection_id, m.remote_key, t.label FROM tag_mappings m JOIN tags t ON t.id = m.tag_id ORDER BY m.connection_id'),
        );
        self::assertSame(
            [[10, 'Anime'], [20, 'Kids']],
            $this->rows('SELECT mtt.media_title_id, t.label FROM media_title_tags mtt JOIN tags t ON t.id = mtt.tag_id ORDER BY mtt.media_title_id'),
        );
    }

    public function testAScopeReadsOnlyItsConnections(): void
    {
        foreach ([self::MAIN, self::ANIME, self::RADARR] as $id) {
            self::assertTrue($this->sync->settings->save($id, ['mode' => 'review'])->isSuccess());
        }

        $outcomes = $this->sync([self::ANIME]);

        self::assertCount(1, $outcomes);
        self::assertSame([self::ANIME], $this->gateway->reads);
        self::assertSame([[self::ANIME]], $this->rows('SELECT connection_id FROM tag_sync_connections WHERE last_run_at IS NOT NULL'));
    }

    public function testAConnectionThatFailsStopsAloneWithItsReasonRecorded(): void
    {
        foreach ([self::MAIN, self::ANIME] as $id) {
            self::assertTrue($this->sync->settings->save($id, ['mode' => 'automatic'])->isSuccess());
        }
        $this->gateway->failSnapshotOnConnectionIds = [self::MAIN];

        $outcomes = $this->sync([self::MAIN, self::ANIME]);

        $byName = [];
        foreach ($outcomes as $outcome) {
            $byName[$outcome->name] = $outcome;
        }
        self::assertTrue($byName['Sonarr Main']->failed());
        self::assertSame(0, $byName['Sonarr Main']->added);
        self::assertSame(0, $byName['Sonarr Main']->changed());
        self::assertFalse($byName['Sonarr Anime']->failed());
        self::assertSame(
            [[self::MAIN, 1], [self::ANIME, 0]],
            $this->rows('SELECT connection_id, last_error IS NOT NULL FROM tag_sync_connections ORDER BY connection_id'),
        );
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));
    }

    public function testADryRunPlansAndRecordsNothing(): void
    {
        self::assertTrue($this->sync->settings->save(self::MAIN, ['mode' => 'automatic'])->isSuccess());

        $outcomes = $this->sync([self::MAIN], dryRun: true);

        self::assertSame('Sonarr Main: 1 created.', $outcomes[0]->sentence());
        self::assertSame(0, $outcomes[0]->added);
        self::assertSame(1, $outcomes[0]->changed());
        self::assertFalse($outcomes[0]->failed());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));
        self::assertNull($this->db->querySingle('SELECT last_run_at FROM tag_sync_connections WHERE connection_id = 1'));
    }

    /**
     * An off connection's run is a read alone, so its dry run is the same read and records it, and a
     * tag sync dialog's Read Tags Now on an app that holds no tags then says the app has none rather
     * than offering the read again.
     */
    public function testADryRunOfAnOffConnectionRecordsItsRead(): void
    {
        $this->exec('DELETE FROM tag_sync_connections');

        $outcomes = $this->sync([self::MAIN], dryRun: true);

        self::assertFalse($outcomes[0]->failed());
        self::assertSame([self::MAIN], $this->gateway->reads);
        self::assertNotNull($this->db->querySingle('SELECT last_run_at FROM tag_sync_connections WHERE connection_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));
    }

    public function testARunNamesAnOwnSchedulesRowAfterItsConnection(): void
    {
        self::assertTrue($this->sync->settings->save(self::MAIN, ['mode' => 'review', 'schedule' => 'own', 'interval_minutes' => 60])->isSuccess());
        $this->exec("UPDATE connections SET name = 'Sonarr HD' WHERE id = 1");

        $this->sync([self::MAIN]);

        self::assertSame(
            [['Sync Title Tags: Sonarr HD', '1 hours']],
            $this->rows("SELECT schedule_name, interval_value || ' ' || interval_unit FROM schedules WHERE system_key = 'title-tag-sync:1'"),
        );
    }

    /**
     * @param list<int>|null $scope
     * @return list<TagSyncConnectionOutcome>
     */
    private function sync(?array $scope, bool $dryRun = false): array
    {
        $ran = $this->runner->run($scope, $dryRun);
        self::assertTrue($ran->isSuccess(), $ran->getMessage());

        return $ran->getValue();
    }

    private static function connection(string $key, string $name, string $type): Connection
    {
        return new Connection(id: $key, name: $name, type: $type, enabled: true, address: 'localhost', port: 1, ssl: false, baseUrl: '', apiKey: 'test', webUrl: '');
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** Two Sonarr instances and a Radarr, one title on each Sonarr carrying that instance's tag 5. */
    private function seed(): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, api_key, created_at, updated_at) VALUES
            (1, 'sonarr_main', 'Sonarr Main', 'sonarr', 1, 'localhost', 1, 'test', '{$now}', '{$now}'),
            (2, 'sonarr_anime', 'Sonarr Anime', 'sonarr', 1, 'localhost', 1, 'test', '{$now}', '{$now}'),
            (3, 'radarr_main', 'Radarr Main', 'radarr', 1, 'localhost', 1, 'test', '{$now}', '{$now}')");
        foreach ([[10, 1, 101], [20, 2, 201]] as [$titleId, $connectionId, $remoteId]) {
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$titleId}, 'Title {$titleId}', 'title {$titleId}', '/media/title-{$titleId}', 'series', '{$now}', '{$now}')");
            $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
                VALUES ({$titleId}, {$connectionId}, {$remoteId}, '[]', '{$now}', '{$now}', 'sonarr')");
        }
    }
}
