<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Support\MediaServerWinningRow;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ClearsConnectionData;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Verifies deleted media-server purges through production wiring and migrated SQLite tables. */
final class DeletedMediaServerConnectionPurgeTest extends TestCase
{
    use ClearsConnectionData;
    use CreatesMigratedJobDatabase;

    private const array SERVER_TABLES = [
        'mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries', 'mediaserver_files',
        'mediaserver_labels', 'mediaserver_collections', 'mediaserver_libraries',
    ];
    private const array RUNTIME_TABLES = ['owed_media_server_reads', 'runtime.mediaserver_unmatched_syncs'];
    private const array KEPT_TABLES = [
        'media_titles', 'media_volumes', 'media_entries', 'media_items', 'media_entry_items', 'media_files',
        'tags', 'tag_mappings', 'tag_sync_connections', 'tag_remote_skips', 'tag_former_links',
        'media_title_tags', 'tag_mapping_titles', 'tag_mapping_exclusions', 'library_path_media_servers', 'connection_versions',
        'media_file_unmonitored_items', 'runtime.connection_health_states',
    ];

    private SqliteStatementRunner $runner;
    private ConnectionRepository $repository;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->enableExceptions(false);
        \Tests\Support\RuntimeOwedWorkViews::create($this->db);
        $this->runner = (new SqliteRunnerFactory())->createStatementRunner($this->db, $this->logger);
        $schedules = self::createStub(TagSyncScheduleStore::class);
        $schedules->method('remove')->willReturn(Result::success());
        $container = new Container([
            ...ConnectionsDefinitions::definitions(),
            MainDatabase::class => $this->library,
            LoggerInterface::class => $this->logger,
            TagSyncScheduleStore::class => $schedules,
        ]);
        $repository = $container->get(ConnectionRepository::class);
        self::assertInstanceOf(ConnectionRepository::class, $repository);
        $this->repository = $repository;
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** @return iterable<string, array{string}> */
    public static function services(): iterable
    {
        foreach (['plex', 'jellyfin', 'emby'] as $service) {
            yield $service => [$service];
        }
    }

    /** Every server type loses its regenerable rows while durable and user-authored rows survive. */
    #[DataProvider('services')]
    public function testRemovalPurgesServerRowsAndKeepsUserData(string $service): void
    {
        $this->write('UPDATE connections SET type = :service WHERE id IN (1, 2)', [':service' => [$service, SQLITE3_TEXT]]);
        foreach (self::SERVER_TABLES as $table) {
            $this->write('UPDATE ' . $table . ' SET service = :service', [':service' => [$service, SQLITE3_TEXT]]);
        }
        $kept = $this->snapshot(self::KEPT_TABLES);
        $result = $this->syncAndClear([$this->connection(2, $service), $this->connection(3, 'sonarr')]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach ([...self::SERVER_TABLES, 'owed_media_server_reads'] as $table) {
            self::assertSame([['connection_id' => 2]], $this->rows('SELECT connection_id FROM ' . $table), $table);
        }
        self::assertSame([['connection_config_key' => 'server_b']], $this->rows('SELECT connection_config_key FROM runtime.mediaserver_unmatched_syncs'));
        self::assertSame($kept, $this->snapshot(self::KEPT_TABLES));
        self::assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    /** The counts name every row the clear deletes that a person would miss, of this connection alone. */
    public function testTheCountsAreTheRowsTheClearDeletes(): void
    {
        $this->write("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (1, 'plex', 'other', 'Other')");
        $counts = $this->dataClears($this->library, $this->logger)->countData(1);
        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        $found = [];
        foreach ($counts->getValue() as $count) {
            $found[$count->kind->name] = ($found[$count->kind->name] ?? 0) + $count->count;
        }
        ksort($found);
        // The titles are the server's and the one media manager row of the same connection.
        self::assertSame([
            'AlternateTitles' => 0, 'AutoTaggingRules' => 0, 'Collections' => 1, 'Credits' => 0, 'CustomFormats' => 0,
            'Episodes' => 1, 'Files' => 1, 'Labels' => 2, 'Tags' => 0, 'Titles' => 2,
        ], $found);
    }

    /** The surviving row supplies both details and labels for a shared title. */
    public function testDeletedWinnerYieldsItsDetailsAndLabelsToLiveRow(): void
    {
        self::assertSame([['connection_id' => 1, 'title' => 'Old details', 'labels_json' => '["old"]']], $this->winner());
        self::assertTrue($this->syncAndClear([$this->connection(2), $this->connection(3, 'sonarr')])->isSuccess());
        self::assertSame([['connection_id' => 2, 'title' => 'Live details', 'labels_json' => '["live"]']], $this->winner());
    }

    /** Removing every connection purges both domains while preserving manager trash restore records. */
    public function testAllRemovedConnectionsPurgeBothDomainsAndKeepTrash(): void
    {
        $trash = $this->rows('SELECT * FROM media_file_unmonitored_items');
        self::assertTrue($this->syncAndClear([])->isSuccess());
        foreach ([...self::SERVER_TABLES, ...self::RUNTIME_TABLES, 'mediamanager_titles'] as $table) {
            self::assertSame([], $this->rows('SELECT * FROM ' . $table), $table);
        }
        self::assertSame($trash, $this->rows('SELECT * FROM media_file_unmonitored_items'));
    }

    /** Manager deletion retains server rows and the original trash restore records. */
    public function testManagerDeletionKeepsServerDataAndTrashRecords(): void
    {
        $before = $this->snapshot([...self::SERVER_TABLES, ...self::RUNTIME_TABLES, ...self::KEPT_TABLES]);
        self::assertTrue($this->syncAndClear([$this->connection(1), $this->connection(2)])->isSuccess());
        self::assertSame([['connection_id' => 1]], $this->rows('SELECT connection_id FROM mediamanager_titles'));
        self::assertSame($before, $this->snapshot([...self::SERVER_TABLES, ...self::RUNTIME_TABLES, ...self::KEPT_TABLES]));
    }

    /** An unchanged active set never prepares a purge, even with rows on an older deleted connection. */
    public function testUnchangedSyncPreparesNoDelete(): void
    {
        $this->write('UPDATE connections SET deleted_at = :now WHERE id = 1', [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]]);
        $before = $this->snapshot([...self::SERVER_TABLES, ...self::RUNTIME_TABLES]);
        $deletes = [];
        $this->db->setAuthorizer(static function (int $action, ?string $table, ?string $detail = null, ?string $database = null, ?string $trigger = null) use (&$deletes): int {
            // A trigger of the connections, such as the one that keeps the providers' years, purges nothing.
            if ($action === \SQLite3::DELETE && $trigger === null) {
                $deletes[] = $table;
                return \SQLite3::DENY;
            }
            return \SQLite3::OK;
        });
        self::assertTrue($this->syncAndClear([$this->connection(2), $this->connection(3, 'sonarr')])->isSuccess());
        self::assertSame([], $deletes);
        self::assertSame($before, $this->snapshot([...self::SERVER_TABLES, ...self::RUNTIME_TABLES]));
    }

    /** A deletion call leaves rows of a connection deleted by an earlier call untouched. */
    public function testOnlyNewlyDeletedConnectionsArePurged(): void
    {
        $this->write('UPDATE connections SET deleted_at = :now WHERE id = 1', [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]]);
        self::assertTrue($this->syncAndClear([$this->connection(3, 'sonarr')])->isSuccess());
        foreach ([...self::SERVER_TABLES, 'owed_media_server_reads'] as $table) {
            self::assertSame([['connection_id' => 1]], $this->rows('SELECT connection_id FROM ' . $table), $table);
        }
        self::assertSame([['connection_config_key' => 'server_a']], $this->rows('SELECT connection_config_key FROM runtime.mediaserver_unmatched_syncs'));
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        foreach ([...self::SERVER_TABLES, 'scan_owed_work_items', 'mediaserver_unmatched_syncs'] as $table) {
            yield $table => [$table];
        }
    }

    /** A failing server or runtime statement leaves the clear owed, and the next run finishes it. */
    #[DataProvider('failures')]
    public function testAFailedClearStaysOwedAndTheNextRunFinishesIt(string $failingTable): void
    {
        $kept = $this->snapshot(self::KEPT_TABLES);
        self::assertTrue($this->repository->syncFromConfig([$this->connection(2), $this->connection(3, 'sonarr')], ['server_a'])->isSuccess());
        $this->db->setAuthorizer(static fn(int $action, ?string $table): int
            => $action === \SQLite3::DELETE && $table === $failingTable ? \SQLite3::DENY : \SQLite3::OK);
        $failed = $this->runOwedClears($this->library, $this->logger);
        self::assertNotNull($failed);
        self::assertTrue($failed->isDatabaseFailure(), $failed->getMessage());
        self::assertCount(1, $this->owedClears($this->library, $this->logger));

        $this->db->setAuthorizer(null);
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());
        self::assertSame([], $this->owedClears($this->library, $this->logger));
        foreach ([...self::SERVER_TABLES, 'owed_media_server_reads'] as $table) {
            self::assertSame([['connection_id' => 2]], $this->rows('SELECT connection_id FROM ' . $table), $table);
        }
        self::assertSame($kept, $this->snapshot(self::KEPT_TABLES));
    }

    /** Type changes retain their existing purge scope, including tag links and manager trash records. */
    public function testTypeChangeKeepsItsExistingPurgeScope(): void
    {
        $runtime = $this->snapshot(self::RUNTIME_TABLES);
        $this->write('UPDATE connections SET deleted_at = :now WHERE id = 1', [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]]);
        $this->write("INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at) VALUES (40, 1, 'episode', 99, :now)", [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]]);
        $result = $this->repository->syncFromConfig([$this->connection(1, 'jellyfin'), $this->connection(2), $this->connection(3, 'sonarr')]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach ([...self::SERVER_TABLES, 'tag_mappings', 'tag_remote_skips', 'tag_former_links', 'tag_sync_connections', 'media_file_unmonitored_items', 'mediamanager_titles'] as $table) {
            self::assertSame([], $this->rows('SELECT * FROM ' . $table . ' WHERE connection_id = :cid', [':cid' => [1, SQLITE3_INTEGER]]), $table);
        }
        foreach (self::SERVER_TABLES as $table) {
            self::assertSame([['connection_id' => 2]], $this->rows('SELECT connection_id FROM ' . $table), $table);
        }
        self::assertSame([['connection_id' => 3]], $this->rows('SELECT connection_id FROM mediamanager_titles'));
        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_titles'));
        self::assertSame([['media_title_id' => 10, 'tag_id' => 1]], $this->rows('SELECT media_title_id, tag_id FROM media_title_tags'), 'The title keeps its tag, as unlinking leaves it.');
        self::assertSame($runtime, $this->snapshot(self::RUNTIME_TABLES));
        self::assertCount(1, $this->rows('SELECT * FROM tags'));
        self::assertCount(1, $this->rows('SELECT * FROM library_path_media_servers'));
    }

    /** Revival reuses the connection id without a watermark that could skip rebuilding its satellites. */
    public function testRevivalKeepsIdAndStartsWithoutLibraryState(): void
    {
        self::assertTrue($this->syncAndClear([$this->connection(2), $this->connection(3, 'sonarr')])->isSuccess());
        self::assertTrue($this->syncAndClear([$this->connection(1), $this->connection(2), $this->connection(3, 'sonarr')])->isSuccess());
        $id = $this->repository->getIdByConfigKey('server_a');
        self::assertTrue($id->isSuccess(), $id->getMessage());
        self::assertSame(1, $id->getValue());
        $libraries = new MediaServerLibraryRepository($this->library, new SqliteRunnerFactory(), $this->logger);
        self::assertSame([], $libraries->getLibraryStates(1));
    }

    /**
     * Deletes every connection that is not listed, as someone's choice, and runs the owed clears.
     *
     * @param list<Connection> $connections
     * @return Result<array{synced_count: int, kept: list<array{from: string, as: string}>, retyped_keys: list<string>}>
     */
    private function syncAndClear(array $connections): Result
    {
        $synced = $this->repository->syncFromConfig($connections, ['server_a', 'server_b', 'manager']);
        $cleared = $this->runOwedClears($this->library, $this->logger);
        self::assertTrue($cleared === null || $cleared->isSuccess(), (string) $cleared?->getMessage());

        return $synced;
    }

    private function connection(int $id, string $type = 'plex'): Connection
    {
        $key = match ($id) {
            1 => 'server_a', 2 => 'server_b', default => 'manager',
        };
        return new Connection($key, $key, $type, true, 'fixture.invalid', 1234, false, '', 'key', '');
    }

    /** @return list<array<string, mixed>> */
    private function winner(): array
    {
        return $this->rows('SELECT connection_id, title, labels_json FROM mediaserver_titles WHERE id = '
            . MediaServerWinningRow::titleWinningIdSubquery(':id', MediaServerService::from('plex')), [':id' => [10, SQLITE3_INTEGER]]);
    }

    /** @param list<string> $tables
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(array $tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            $out[$table] = $this->rows('SELECT * FROM ' . $table);
        }
        return $out;
    }

    /** @param array<string, array{mixed, int}> $bindings */
    private function write(string $sql, array $bindings = []): void
    {
        $result = $this->runner->execute($sql, $bindings, 'fixture write');
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @param array<string, array{mixed, int}> $bindings
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $bindings = []): array
    {
        $result = $this->runner->fetchAll($sql, $bindings, 'fixture read');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $result->getValue();
    }

    /** Seeds shared server metadata, manager restore data and every protected user table. */
    private function seed(): void
    {
        $statements = [
            "INSERT INTO connections (id, config_key, name, type) VALUES (1, 'server_a', 'A', 'plex'), (2, 'server_b', 'B', 'plex'), (3, 'manager', 'Manager', 'sonarr')",
            "INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (10, '/media/title', 'series', :now, :now)",
            'INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (20, 10, 1, :now, :now)',
            'INSERT INTO media_entries (id, media_title_id, media_volume_id, number, created_at, updated_at) VALUES (30, 10, 20, 1, :now, :now)',
            'INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (50, 10, :now, :now)',
            'INSERT INTO media_entry_items (media_title_id, media_entry_id, media_item_id, position, created_at) VALUES (10, 30, 50, 1, :now)',
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (40, 50, '/media/title/e1.mkv', 'e1.mkv', 'mkv', 1, 1, :now)",
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, created_at, updated_at) VALUES (10, 1, 'sonarr', :now, :now), (10, 3, 'sonarr', :now, :now)",
            "INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at) VALUES (40, 3, 'episode', 58, :now)",
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at, archive_connection_id, created_by_sync_connection_id) VALUES (1, 'keep', 'Keep', 'keep', :now, :now, 1, 1)",
            "INSERT INTO tag_mappings (id, connection_id, remote_key, direction, tag_id, created_at, updated_at) VALUES (1, 1, 'old', 'inbound', 1, :now, :now)",
            "INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (1, 10, 0, 'add', 'waiting', :now)",
            "INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES (1, 10, :now)",
            "INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES (1, 'skip', 'skipped', :now)",
            "INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at) VALUES (1, 'former', 1, :now)",
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (10, 1, 'connection', '1', :now)",
            "INSERT INTO tag_sync_connections (connection_id, sync_kind, direction_kind, schedule_kind, scope_kind, filters_json, clean_separators, smart_case, keep_short_upper, random_colors, random_icons, link_same_names, remote_delete_kind, created_at, updated_at) VALUES (1, 'review', 'pull', 'with_app', 'all', '[]', 0, 0, 0, 0, 0, 0, 'keep', :now, :now)",
            "INSERT INTO libraries (id, config_key, name, kind) VALUES (1, 'fixture', 'Fixture', 'library')",
            "INSERT INTO library_paths (id, library_id, path) VALUES (1, 1, '/media')",
            'INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES (1, 1)',
            "INSERT INTO connection_versions (connection_config_key, version, met_refreshes_json, seen_at) VALUES ('server_a', '1.0', '[]', :now)",
        ];
        foreach ($statements as $sql) {
            $this->write($sql, str_contains($sql, ':now') ? [':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]] : []);
        }
        foreach ([1, 2] as $id) {
            $bindings = [':cid' => [$id, SQLITE3_INTEGER], ':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]];
            $this->write("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, title, labels_json, created_at, updated_at) VALUES (10, :cid, 'plex', 'title', '1', 'series', :title, :labels, :now, :now)", [...$bindings, ':title' => [$id === 1 ? 'Old details' : 'Live details', SQLITE3_TEXT], ':labels' => [$id === 1 ? '["old"]' : '["live"]', SQLITE3_TEXT]]);
            foreach (['volumes' => ['media_volume_id', 20], 'entries' => ['media_entry_id', 30], 'files' => ['media_file_id', 40]] as $table => [$column, $identity]) {
                $this->write('INSERT INTO mediaserver_' . $table . ' (' . $column . ", connection_id, service, remote_id, created_at, updated_at) VALUES (:identity, :cid, 'plex', 'remote', :now, :now)", [...$bindings, ':identity' => [$identity, SQLITE3_INTEGER]]);
            }
            foreach (['labels', 'collections'] as $table) {
                $this->write('INSERT INTO mediaserver_' . $table . " (connection_id, service, remote_tag_id, name) VALUES (:cid, 'plex', 'old', 'Label')", [':cid' => [$id, SQLITE3_INTEGER]]);
            }
            $this->write("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, created_at, updated_at, last_walked_at, remote_saved_watermark, walked_entry_total) VALUES (:cid, 'plex', '1', 'Shows', :now, :now, :now, 123, 1)", $bindings);
            $this->write("INSERT INTO owed_media_server_reads (connection_id, media_file_id, title_path, owed_at, next_read_at) VALUES (:cid, 40, '/media/title', :now, :now)", $bindings);
            $keyBindings = [':key' => [$id === 1 ? 'server_a' : 'server_b', SQLITE3_TEXT], ':now' => ['2026-01-01 00:00:00', SQLITE3_TEXT]];
            $this->write('INSERT INTO runtime.mediaserver_unmatched_syncs (connection_config_key, first_seen_at, last_seen_at) VALUES (:key, :now, :now)', $keyBindings);
            $this->write("INSERT INTO runtime.connection_health_states (connection_config_key, fingerprint, status, last_checked_at) VALUES (:key, 'fingerprint', 'healthy', :now)", $keyBindings);
        }
    }
}
