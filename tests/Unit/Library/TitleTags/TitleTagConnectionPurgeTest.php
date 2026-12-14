<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurges;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Library\TitleTags\TitleTagConnectionPurge;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A connection revived under another type loses its tag links, skips, former links and sync
 * settings, and another connection of the old type keeps its own, although both use tag id 208.
 */
final class TitleTagConnectionPurgeTest extends TestCase
{
    private SqliteConnection $db;

    private MainDatabase $mainDatabase;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $this->mainDatabase = self::createStub(MainDatabase::class);
        $this->mainDatabase->method('getDb')->willReturn($this->db);
        $this->mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema(
            $this->mainDatabase,
            new SchemaDdlOperations($this->mainDatabase, self::createStub(LoggerInterface::class)),
        ))->create();
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testATypeChangePurgesOnlyThatConnectionsTagRows(): void
    {
        $this->db->exec('UPDATE connections SET deleted_at = CURRENT_TIMESTAMP WHERE id = 1');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $repository = new ConnectionRepository(
            $this->mainDatabase,
            $factory,
            $logger,
            new ConnectionTypeChangePurges(
                new MediaServerSweepRepository($this->mainDatabase, $factory, $logger),
                new TitleTagConnectionPurge($this->mainDatabase, $logger, $factory, $this->schedules()),
            ),
            new \App\Connections\Registry\ConnectionDataClearRepository($this->mainDatabase, $logger, $factory),
        );

        $synced = $repository->syncFromConfig([
            new Connection('sonarr_a', 'Sonarr A', 'radarr', true, '10.0.0.1', 7878, false, '', 'key', ''),
            new Connection('sonarr_b', 'Sonarr B', 'sonarr', true, '10.0.0.2', 8989, false, '', 'key', ''),
        ]);

        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        self::assertSame([2], $this->ids('SELECT connection_id FROM tag_mappings'));
        self::assertSame([2], $this->ids('SELECT connection_id FROM tag_remote_skips'));
        self::assertSame([2], $this->ids('SELECT connection_id FROM tag_former_links'));
        self::assertSame([2], $this->ids('SELECT connection_id FROM tag_sync_connections'));
        self::assertSame(['title-tag-sync:2'], $this->column("SELECT system_key FROM schedules WHERE system_key LIKE 'title-tag-sync:%'"));
        self::assertSame(['mapping:2', 'manual'], $this->column('SELECT source_key FROM media_title_tags ORDER BY source_key DESC'));
        self::assertSame([2], $this->ids('SELECT mapping_id FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertSame([2], $this->ids('SELECT mapping_id FROM tag_mapping_split_artists'));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM tags'));
    }

    public function testASameTypeUpdateKeepsEveryTagRow(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $repository = new ConnectionRepository(
            $this->mainDatabase,
            $factory,
            $logger,
            new ConnectionTypeChangePurges(
                new MediaServerSweepRepository($this->mainDatabase, $factory, $logger),
                new TitleTagConnectionPurge($this->mainDatabase, $logger, $factory, $this->schedules()),
            ),
            new \App\Connections\Registry\ConnectionDataClearRepository($this->mainDatabase, $logger, $factory),
        );

        $synced = $repository->syncFromConfig([
            new Connection('sonarr_a', 'Renamed', 'sonarr', true, '10.0.0.9', 8989, false, '', 'key', ''),
            new Connection('sonarr_b', 'Sonarr B', 'sonarr', true, '10.0.0.2', 8989, false, '', 'key', ''),
        ]);

        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        self::assertSame([1, 2], $this->ids('SELECT connection_id FROM tag_mappings ORDER BY connection_id'));
        self::assertSame(3, $this->scalar('SELECT COUNT(*) FROM media_title_tags'));
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM schedules WHERE system_key LIKE 'title-tag-sync:%'"));
    }

    public function testThePurgeAloneReportsWhatItDeleted(): void
    {
        $purged = (new TitleTagConnectionPurge(
            $this->mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            $this->schedules(),
        ))->purgeConnection(1);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame(
            'Purged the tag sync rows of connection 1: 1 pulled assignments, 1 queued pushes, 1 remembered artists, 1 links, 1 skips, 1 former links, 1 sync settings.',
            $purged->getMessage(),
        );
    }

    private function seed(): void
    {
        $now = '2026-01-01 00:00:00';
        $statements = [
            "INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at)
             VALUES (1, 'sonarr_a', 'Sonarr A', 'sonarr', 1, '{$now}', '{$now}'),
                    (2, 'sonarr_b', 'Sonarr B', 'sonarr', 1, '{$now}', '{$now}')",
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'kids', 'Kids', 'kids', '', '{$now}', '{$now}')",
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (10, 'Title 10', 'title 10', '/media/title-10', 'series', '{$now}', '{$now}'),
                    (11, 'Title 11', 'title 11', '/media/title-11', 'series', '{$now}', '{$now}')",
            "INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
             VALUES (1, 1, '208', 'kids', 'bidirectional', 1, 1, '{$now}', '{$now}'),
                    (2, 2, '208', 'kids', 'bidirectional', 1, 1, '{$now}', '{$now}')",
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (10, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 1), ''), '{$now}'),
                    (10, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 2), ''), '{$now}'),
                    (11, 1, 'person', '', '{$now}')",
            "INSERT INTO tag_owed_pushes (mapping_id, media_title_id, send_operation, available_at, created_at, updated_at)
             VALUES (1, 11, 'add', '{$now}', '{$now}', '{$now}'),
                    (2, 11, 'add', '{$now}', '{$now}', '{$now}')",
            "INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
             VALUES (1, '33', 'unlinked', '{$now}'), (2, '33', 'unlinked', '{$now}')",
            "INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at)
             VALUES (1, 'kids-old', 1, '{$now}'), (2, 'kids-old', 1, '{$now}')",
            "INSERT INTO tag_mapping_split_artists (mapping_id, artist_remote_id, created_at)
             VALUES (1, '5', '{$now}'), (2, '5', '{$now}')",
        ];
        foreach ($statements as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }
        foreach ([1, 2] as $connectionId) {
            self::assertTrue($this->db->exec(
                "INSERT INTO tag_sync_connections
                    (connection_id, sync_kind, direction_kind, schedule_kind, scope_kind,
                     filters_json, clean_separators, smart_case, keep_short_upper, random_colors,
                     random_icons, link_same_names, remote_delete_kind, created_at, updated_at)
                 VALUES ({$connectionId}, 'automatic', 'both', 'own', 'all', '[]', 0, 0, 1, 0, 0, 1,
                         'archive', '{$now}', '{$now}')",
            ), $this->db->lastErrorMsg());
            $kept = $this->schedules()->keep($connectionId, 'Sonarr ' . $connectionId, 360);
            self::assertTrue($kept->isSuccess(), $kept->getMessage());
        }
    }

    private function schedules(): TitleTagSyncSchedules
    {
        return new TitleTagSyncSchedules(
            new ScheduleRepository($this->mainDatabase, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), ),
            new TaskRegistry(),
            \Tests\Support\Clock\ZonedScheduleClock::in(),
        );
    }

    /** @return list<int> */
    private function ids(string $sql): array
    {
        return array_map('intval', $this->column($sql));
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = Cast::toString($row[0]);
        }

        return $values;
    }

    private function scalar(string $sql): int
    {
        return (int) $this->db->querySingle($sql);
    }
}
