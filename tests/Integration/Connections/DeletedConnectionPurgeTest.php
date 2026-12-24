<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurges;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerTrashUnmonitor;
use App\MediaManager\MediaManagerTrashUnmonitors;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaManager\Models\MonitorTarget;
use App\MediaManager\Repositories\MediaManagerConnectionPurge;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\TrashUnmonitorRepository;
use App\MediaManager\TrashUnmonitorCoordinator;
use App\Web\Repositories\MediaManagerLookupRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ClearsConnectionData;
use Tests\Support\OwedWorkViews;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Verifies connection deletion and revival against the migrated SQLite schema. */
final class DeletedConnectionPurgeTest extends TestCase
{
    use ClearsConnectionData;
    use CreatesMigratedJobDatabase;

    private const array REBUILDABLE_TABLES = [
        'mediamanager_titles', 'mediamanager_volumes', 'mediamanager_entries',
        'mediamanager_files', 'media_title_names', 'mediamanager_tags',
        'mediamanager_auto_tag_rules', 'mediamanager_custom_formats', 'owed_media_manager_paths',
    ];

    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->enableExceptions(false);
        $this->runner = (new SqliteRunnerFactory())->createStatementRunner($this->db, $this->logger);
        OwedWorkViews::create($this->db);
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** @return iterable<string, array{bool}> */
    public static function removalScopes(): iterable
    {
        yield 'one removed' => [false];
        yield 'all removed' => [true];
    }

    /** Deletion clears only rebuildable rows and reports one count summary per connection. */
    #[DataProvider('removalScopes')]
    public function testRemovalPurgesRebuildableRowsAndKeepsIdentity(bool $all): void
    {
        $identity = $this->identity();
        $result = $this->syncAndClear($all ? [] : [$this->connection(2)]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach (self::REBUILDABLE_TABLES as $table) {
            self::assertSame($all ? [] : ($table === 'mediamanager_titles' ? [2, 2] : [2]), array_column($this->rows('SELECT connection_id FROM ' . $table), 'connection_id'), $table);
        }
        self::assertSame($all ? [] : [['mediamanager_file_id' => 2]], $this->rows('SELECT mediamanager_file_id FROM mediamanager_file_custom_formats'));
        self::assertSame($identity, $this->identity());
        // The answers stay while another manager of the kind is left to have given them.
        self::assertSame($all ? [] : [['media_title_id' => 11]], $this->rows('SELECT media_title_id FROM mediamanager_title_absences'));

    }

    /** The counts are of this connection alone, and name what a person would miss. */
    public function testTheCountsAreTheRowsTheDeletionDeletes(): void
    {
        $counts = $this->dataClears($this->library, $this->logger)->countData(1);
        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        $found = [];
        foreach ($counts->getValue() as $count) {
            $found[$count->kind->name] = ($found[$count->kind->name] ?? 0) + $count->count;
        }
        self::assertSame([
            'Titles' => 1, 'Episodes' => 1, 'Files' => 1, 'Labels' => 0, 'Collections' => 0, 'AlternateTitles' => 1,
            'Tags' => 1, 'CustomFormats' => 1, 'AutoTaggingRules' => 1, 'Credits' => 0,
        ], $found);
    }

    /** Trash restore records survive deletion with their original ownership and remote ids. */
    public function testRemovalPreservesTrashRecords(): void
    {
        $before = $this->rows('SELECT * FROM media_file_unmonitored_items ORDER BY media_file_id');
        self::assertTrue($this->syncAndClear([])->isSuccess());
        self::assertSame($before, $this->rows('SELECT * FROM media_file_unmonitored_items ORDER BY media_file_id'));
    }

    /** A shared title takes its status and details from the surviving connection. */
    public function testRemovedWinnerYieldsToLiveConnection(): void
    {
        $lookup = new MediaManagerLookupRepository($this->library, $this->logger, new SqliteRunnerFactory());
        self::assertSame([10 => 'sonarr'], $lookup->loadTitleConnectionTypeMap([10])->getValue());
        self::assertSame([['connection_id' => 1]], $this->winner());
        self::assertTrue($this->syncAndClear([$this->connection(2)])->isSuccess());
        self::assertSame([['connection_id' => 2]], $this->winner());
        self::assertSame([10 => 'sonarr'], $lookup->loadTitleConnectionTypeMap([10])->getValue());
    }

    /** A deleted lower-id satellite cannot hide the surviving connection from the title type map. */
    public function testRemovedTitleTypeMapResolvesLiveConnection(): void
    {
        self::assertTrue($this->syncAndClear([$this->connection(2)])->isSuccess());
        $lookup = new MediaManagerLookupRepository($this->library, $this->logger, new SqliteRunnerFactory());
        $map = $lookup->loadTitleConnectionTypeMap([10]);
        self::assertTrue($map->isSuccess(), $map->getMessage());
        self::assertSame([10 => 'sonarr'], $map->getValue());
    }

    /** Revival keeps its id, selects missing satellites for quick sync, and routes the saved restore record. */
    public function testRevivalSelectsQuickSyncAndRestoresKeptTrashRecord(): void
    {
        $repository = $this->repository();
        $satellites = new MediaManagerSatelliteRepository(
            $this->library,
            $this->logger,
            new SqliteRunnerFactory(),
            self::createStub(VersionedCache::class),
            new MediaIdentityRepository($this->library, $this->logger, new SqliteRunnerFactory()),
            new ResultHandler($this->logger),
        );
        self::assertSame([], $satellites->findTitlesNeedingSync());
        self::assertTrue($this->syncAndClear([])->isSuccess());
        $connection = $this->connection(1);
        self::assertTrue($repository->syncFromConfig([$connection])->isSuccess());
        self::assertSame(1, $repository->getIdByConfigKey($connection->id)->getValue());
        self::assertSame([10, 11], array_column($satellites->findTitlesNeedingSync(), 'id'));

        $registry = $this->createMock(ConnectionRegistry::class);
        $registry->expects(self::once())->method('getConnection')->with('sonarr_a')->willReturn($connection);
        $remote = $this->createMock(MediaManagerTrashUnmonitor::class);
        $remote->expects(self::once())->method('monitorAgain')
            ->with($connection, 1, MonitorTarget::Episode, [58])->willReturn('Episode 58 monitored again.');
        $coordinator = new TrashUnmonitorCoordinator(
            self::createStub(MediaManagerPathContexts::class),
            new MediaManagerTrashUnmonitors(['sonarr' => $remote]),
            new TrashUnmonitorRepository($this->library, $this->logger, new SqliteRunnerFactory()),
            $repository,
            $registry,
            new ResultHandler($this->logger),
            $this->logger,
        );
        $restored = $coordinator->afterRestore(40, null);
        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame('Episode 58 monitored again.', $restored->getValue());
        self::assertSame(
            [['media_file_id' => 41, 'connection_id' => 2, 'remote_id' => 58]],
            $this->rows('SELECT media_file_id, connection_id, remote_id FROM media_file_unmonitored_items'),
        );
    }

    /** An unchanged active set prepares no DELETE statement, including for previously deleted connections. */
    public function testUnchangedSyncPreparesNoPurgeStatement(): void
    {
        $this->write('UPDATE connections SET deleted_at = :now WHERE id = 1', [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]]);
        $deletes = [];
        $this->db->setAuthorizer(static function (int $action, ?string $table, ?string $detail = null, ?string $database = null, ?string $trigger = null) use (&$deletes): int {
            // A trigger of the connections, such as the one that keeps the providers' years, purges nothing.
            if ($action === \SQLite3::DELETE && $trigger === null) {
                $deletes[] = $table;
                return \SQLite3::DENY;
            }
            return \SQLite3::OK;
        });
        self::assertTrue($this->syncAndClear([$this->connection(2)])->isSuccess());
        self::assertSame([], $deletes);
        self::assertSame([['connection_id' => 1], ['connection_id' => 2], ['connection_id' => 2]], $this->rows('SELECT connection_id FROM mediamanager_titles ORDER BY connection_id'));
    }

    /** A deletion call purges only the connection it newly marks deleted. */
    public function testDeletionDoesNotPurgeAnAlreadyDeletedConnection(): void
    {
        $this->write('UPDATE connections SET deleted_at = :now WHERE id = 1', [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]]);
        self::assertTrue($this->syncAndClear([])->isSuccess());
        foreach (self::REBUILDABLE_TABLES as $table) {
            self::assertSame([['connection_id' => 1]], $this->rows('SELECT connection_id FROM ' . $table), $table);
        }
        self::assertSame([['mediamanager_file_id' => 1]], $this->rows('SELECT mediamanager_file_id FROM mediamanager_file_custom_formats'));
    }

    /** @return iterable<string, array{string}> */
    public static function failingTables(): iterable
    {
        foreach (['mediamanager_file_custom_formats', ...self::REBUILDABLE_TABLES] as $table) {
            yield $table => [$table];
        }
    }

    /** A failing statement leaves the connection deleted and its clear owed, and the next run finishes it. */
    #[DataProvider('failingTables')]
    public function testAFailedClearStaysOwedAndTheNextRunFinishesIt(string $failingTable): void
    {
        $trash = $this->rows('SELECT * FROM media_file_unmonitored_items ORDER BY media_file_id');
        self::assertTrue($this->repository()->syncFromConfig([$this->connection(2)], ['sonarr_a'])->isSuccess());
        // The folders a media manager owes are rows of the owed work ledger, which the view reads.
        $denied = $failingTable === 'owed_media_manager_paths' ? 'scan_owed_work_items' : $failingTable;
        $this->db->setAuthorizer(static fn(int $action, ?string $table): int
            => $action === \SQLite3::DELETE && $table === $denied ? \SQLite3::DENY : \SQLite3::OK);
        $failed = $this->runOwedClears($this->library, $this->logger);
        self::assertNotNull($failed);
        self::assertTrue($failed->isDatabaseFailure(), $failed->getMessage());
        self::assertStringContainsString('not authorized', $failed->getMessage());
        self::assertCount(1, $this->owedClears($this->library, $this->logger));

        $this->db->setAuthorizer(null);
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());
        self::assertSame([], $this->owedClears($this->library, $this->logger));
        foreach (self::REBUILDABLE_TABLES as $table) {
            self::assertNotContains(1, array_column($this->rows('SELECT connection_id FROM ' . $table), 'connection_id'), $table);
        }
        self::assertSame($trash, $this->rows('SELECT * FROM media_file_unmonitored_items ORDER BY media_file_id'));
    }

    /** A new type removes records whose remote ids belong to the old app. */
    public function testTypeChangeStillDeletesTrashRecords(): void
    {
        $this->write('UPDATE connections SET deleted_at = :now WHERE id = 1', [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]]);
        self::assertTrue($this->syncAndClear([
            new Connection('sonarr_a', 'New type', 'radarr', true, 'fixture.invalid', 7878, false, '', 'key', ''),
            $this->connection(2),
        ])->isSuccess());
        self::assertSame([['connection_id' => 2]], $this->rows('SELECT connection_id FROM media_file_unmonitored_items'));
    }

    /**
     * Deletes every connection that is not listed, as someone's choice, and runs the owed clears.
     *
     * @param list<Connection> $connections
     * @return \App\Core\Models\Result<array{synced_count: int, kept: list<array{from: string, as: string}>, retyped_keys: list<string>}>
     */
    private function syncAndClear(array $connections): \App\Core\Models\Result
    {
        $synced = $this->repository()->syncFromConfig($connections, ['sonarr_a', 'sonarr_b']);
        $cleared = $this->runOwedClears($this->library, $this->logger);
        self::assertTrue($cleared === null || $cleared->isSuccess(), (string) $cleared?->getMessage());

        return $synced;
    }

    private function repository(): ConnectionRepository
    {
        return new ConnectionRepository(
            $this->library,
            new SqliteRunnerFactory(),
            $this->logger,
            new ConnectionTypeChangePurges(new MediaManagerConnectionPurge($this->library, $this->logger, new SqliteRunnerFactory())),
            new \App\Connections\Registry\ConnectionDataClearRepository($this->library, $this->logger, new SqliteRunnerFactory()),
        );
    }

    private function connection(int $id): Connection
    {
        $key = $id === 1 ? 'sonarr_a' : 'sonarr_b';
        return new Connection($key, $key, 'sonarr', true, 'fixture.invalid', 8989, false, '', 'key', '');
    }

    /** @return list<array<string, mixed>> */
    private function winner(): array
    {
        return $this->rows('SELECT connection_id FROM mediamanager_titles WHERE id = '
            . MediaManagerWinningRow::titleWinningIdSubquery(':title'), [':title' => [10, SQLITE3_INTEGER]]);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function identity(): array
    {
        $rows = [];
        foreach (['media_titles', 'media_volumes', 'media_entries', 'media_items', 'media_entry_items', 'media_files'] as $table) {
            $rows[$table] = $this->rows('SELECT * FROM ' . $table);
        }
        return $rows;
    }

    /** @param array<string, array{mixed, int}> $bindings */
    private function write(string $sql, array $bindings = []): void
    {
        $result = $this->runner->execute($sql, $bindings, 'seed');
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @param array<string, array{mixed, int}> $bindings
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $bindings = []): array
    {
        $result = $this->runner->fetchAll($sql, $bindings, 'assert rows');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $result->getValue();
    }

    /** Seeds two instances with shared title ownership and separate restore records. */
    private function seed(): void
    {
        $statements = [
            "INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr_a', 'A', 'sonarr'), (2, 'sonarr_b', 'B', 'sonarr')",
            "INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES
                (10, '/media/title-10', 'series', :now, :now), (11, '/media/title-11', 'series', :now, :now)",
            'INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (20, 10, 1, :now, :now), (21, 11, 1, :now, :now)',
            'INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (30, 20, 10, 1, :now, :now), (31, 21, 11, 1, :now, :now)',
            'INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (50, 10, :now, :now), (51, 11, :now, :now)',
            'INSERT INTO media_entry_items (media_title_id, media_entry_id, media_item_id, position, created_at) VALUES (10, 30, 50, 1, :now), (11, 31, 51, 1, :now)',
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
                (40, 50, '/media/title-10/e1.mkv', 'e1.mkv', 'mkv', 1, 1, :now), (41, 51, '/media/title-11/e1.mkv', 'e1.mkv', 'mkv', 1, 1, :now)",
            "INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_id, remote_updated_at, created_at, updated_at) VALUES
                (1, 10, 1, 'sonarr', '7', :now, :now, :now), (2, 10, 2, 'sonarr', '7', :now, :now, :now)",
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_updated_at, created_at, updated_at) VALUES (11, 2, 'sonarr', :now, :now, :now)",
            "INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized) VALUES (10, 1, 'alternate', 'Other', 'other'), (10, 2, 'alternate', 'Other', 'other')",
            "INSERT INTO mediamanager_volumes (media_volume_id, connection_id, service, created_at, updated_at) VALUES (20, 1, 'sonarr', :now, :now), (21, 2, 'sonarr', :now, :now)",
            "INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, created_at, updated_at) VALUES (30, 1, 'sonarr', :now, :now), (31, 2, 'sonarr', :now, :now)",
            "INSERT INTO mediamanager_files (id, media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (1, 40, 1, 'sonarr', '70', :now, :now), (2, 41, 2, 'sonarr', '70', :now, :now)",
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '208', 'kids'), (2, 'sonarr', '208', 'kids')",
            "INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json) VALUES (1, 3, 'Kids', 1, '[208]'), (2, 3, 'Kids', 1, '[208]')",
            "INSERT INTO mediamanager_custom_formats (id, connection_id, remote_id, name) VALUES (1, 1, 5, 'x265'), (2, 2, 5, 'x265')",
            'INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position) VALUES (1, 1, 0), (2, 2, 0)',
            'INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (11, :now)',
            "INSERT INTO owed_media_manager_paths (media_title_id, connection_id, remote_id, from_path, owed_at) VALUES (10, 1, '7', '/tv/Old', :now), (11, 2, '8', '/tv/Older', :now)",
            "INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at) VALUES (40, 1, 'episode', 58, :now), (41, 2, 'episode', 58, :now)",
        ];
        foreach ($statements as $sql) {
            $this->write($sql, str_contains($sql, ':now') ? [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]] : []);
        }
    }
}
