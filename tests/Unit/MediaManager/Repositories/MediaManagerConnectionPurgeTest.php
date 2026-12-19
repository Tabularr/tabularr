<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Repositories;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurges;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\TitleTagConnectionPurge;
use App\MediaManager\Repositories\MediaManagerConnectionPurge;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\OwedWorkViews;

/**
 * A Sonarr connection revived as Radarr loses its media manager satellites, title names, tags,
 * auto tagging rules and custom formats, and a second Sonarr connection keeps its own, on the
 * production schema.
 */
final class MediaManagerConnectionPurgeTest extends TestCase
{
    /** Every table the purge deletes from, with the column that names the connection. */
    private const array CONNECTION_TABLES = [
        'mediamanager_titles', 'mediamanager_volumes', 'mediamanager_entries',
        'mediamanager_files', 'mediamanager_tags', 'mediamanager_auto_tag_rules', 'mediamanager_empty_tag_catalogs',
        'mediamanager_custom_formats', 'media_file_unmonitored_items', 'media_title_names', 'mediamanager_released_titles',
    ];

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
        OwedWorkViews::create($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testASonarrRevivedAsRadarrLosesOnlyItsOwnRows(): void
    {
        $this->db->exec('UPDATE connections SET deleted_at = CURRENT_TIMESTAMP WHERE id = 1');
        $synced = $this->repository()->syncFromConfig([
            new Connection('sonarr_a', 'Radarr A', 'radarr', true, '10.0.0.1', 7878, false, '', 'key', ''),
            new Connection('sonarr_b', 'Sonarr B', 'sonarr', true, '10.0.0.2', 8989, false, '', 'key', ''),
        ]);

        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        self::assertSame(
            ['type' => 'radarr', 'deleted_at' => null],
            $this->db->querySingle('SELECT type, deleted_at FROM connections WHERE id = 1', true),
        );
        foreach (self::CONNECTION_TABLES as $table) {
            self::assertSame([2], $this->ids('SELECT DISTINCT connection_id FROM ' . $table), $table);
        }
        self::assertSame([2], $this->ids('SELECT mediamanager_file_id FROM mediamanager_file_custom_formats'));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM mediamanager_title_absences'));
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM media_titles'));
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM media_files'));
    }

    public function testASameTypeRevivalKeepsEveryRow(): void
    {
        $synced = $this->repository()->syncFromConfig([
            new Connection('sonarr_a', 'Sonarr A', 'sonarr', true, '10.0.0.9', 8989, false, '', 'key', ''),
            new Connection('sonarr_b', 'Sonarr B', 'sonarr', true, '10.0.0.2', 8989, false, '', 'key', ''),
        ]);

        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        foreach (self::CONNECTION_TABLES as $table) {
            self::assertSame([1, 2], $this->ids('SELECT DISTINCT connection_id FROM ' . $table . ' ORDER BY 1'), $table);
        }
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM mediamanager_file_custom_formats'));
    }

    public function testThePurgeAloneReportsWhatItDeleted(): void
    {
        $purged = (new MediaManagerConnectionPurge(
            $this->mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        ))->purgeConnection(1);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame(
            'Purged the media manager rows of connection 1: 1 file custom formats, 1 files, 1 entries, '
            . '1 volumes, 1 owed folders, 1 released titles, 1 titles, 1 title names, 1 tags, 1 auto tagging rules, 1 empty tag catalog answers, 1 custom formats, 1 trash unmonitored items.',
            $purged->getMessage(),
        );
    }

    /** The repository with the composite purge in the order MediaServerDefinitions binds it. */
    private function repository(): ConnectionRepository
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        return new ConnectionRepository(
            $this->mainDatabase,
            $factory,
            $logger,
            new ConnectionTypeChangePurges(
                new MediaServerSweepRepository($this->mainDatabase, $factory, $logger),
                new MediaManagerConnectionPurge($this->mainDatabase, $logger, $factory),
                new TitleTagConnectionPurge(
                    $this->mainDatabase,
                    $logger,
                    $factory,
                    new TitleTagSyncSchedules(new ScheduleRepository($this->mainDatabase, $factory, $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), ), new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in()),
                    new \App\Library\TitleTags\State\TitleTagSends($this->mainDatabase, $logger, $factory),
                ),
            ),
            new \App\Connections\Registry\ConnectionDataClearRepository($this->mainDatabase, $logger, $factory),
        );
    }

    /**
     * Two Sonarr connections, the first soft-deleted, decorate the same title, volume, entry
     * and file layout, and each owns one tag, one rule and one custom format with the same
     * remote ids.
     */
    private function seed(): void
    {
        $now = '2026-01-01 00:00:00';
        $statements = [
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, created_at, updated_at)
             VALUES (1, 'sonarr_a', 'Sonarr A', 'sonarr', 1, '{$now}', '{$now}', '{$now}'),
                    (2, 'sonarr_b', 'Sonarr B', 'sonarr', 1, NULL, '{$now}', '{$now}')",
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (10, 'Title 10', 'title 10', '/media/title-10', 'series', '{$now}', '{$now}'),
                    (11, 'Title 11', 'title 11', '/media/title-11', 'series', '{$now}', '{$now}')",
            "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at)
             VALUES (20, 10, 1, '{$now}', '{$now}'), (21, 11, 1, '{$now}', '{$now}')",
            "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at)
             VALUES (30, 20, 10, 1, '{$now}', '{$now}'), (31, 21, 11, 1, '{$now}', '{$now}')",
            "INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (40, '/media/title-10/e1.mkv', 'e1.mkv', 'mkv', 1, 1, '{$now}'),
                    (41, '/media/title-11/e1.mkv', 'e1.mkv', 'mkv', 1, 1, '{$now}')",
            "INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_id, created_at, updated_at)
             VALUES (1, 10, 1, 'sonarr', '7', '{$now}', '{$now}'), (2, 10, 2, 'sonarr', '7', '{$now}', '{$now}')",
            "INSERT INTO mediamanager_released_titles (media_title_id, connection_id, service, quality_profile, released_at)
             VALUES (11, 1, 'sonarr', 'Any', '{$now}'), (11, 2, 'sonarr', 'Any', '{$now}')",
            "INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized)
             VALUES (10, 1, 'alternate', 'Titel 10', 'titel 10'), (10, 2, 'alternate', 'Titel 10', 'titel 10')",
            "INSERT INTO mediamanager_volumes (media_volume_id, connection_id, service, created_at, updated_at)
             VALUES (20, 1, 'sonarr', '{$now}', '{$now}'), (21, 2, 'sonarr', '{$now}', '{$now}')",
            "INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, created_at, updated_at)
             VALUES (30, 1, 'sonarr', '{$now}', '{$now}'), (31, 2, 'sonarr', '{$now}', '{$now}')",
            "INSERT INTO mediamanager_files (id, media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
             VALUES (1, 40, 1, 'sonarr', '70', '{$now}', '{$now}'), (2, 41, 2, 'sonarr', '70', '{$now}', '{$now}')",
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name)
             VALUES (1, 'sonarr', '208', 'kids'), (2, 'sonarr', '208', 'kids')",
            "INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
             VALUES (1, 3, 'Kids', 1, '[208]'), (2, 3, 'Kids', 1, '[208]')",
            "INSERT INTO mediamanager_empty_tag_catalogs (connection_id, answers, answered_at) VALUES (1, 2, '{$now}'), (2, 1, '{$now}')",
            "INSERT INTO mediamanager_custom_formats (id, connection_id, remote_id, name)
             VALUES (1, 1, 5, 'x265'), (2, 2, 5, 'x265')",
            'INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position)
             VALUES (1, 1, 0), (2, 2, 0)',
            "INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (11, '{$now}')",
            "INSERT INTO owed_media_manager_paths (media_title_id, connection_id, remote_id, from_path, owed_at)
             VALUES (10, 1, '7', '/media/old-10', '{$now}'), (10, 2, '7', '/media/old-10', '{$now}')",
            "INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at)
             VALUES (40, 1, 'episode', 58, '{$now}'), (41, 2, 'episode', 58, '{$now}')",
        ];
        foreach ($statements as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }
    }

    /** @return list<int> */
    private function ids(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            self::assertIsInt($row[0]);
            $values[] = $row[0];
        }

        return $values;
    }

    private function scalar(string $sql): int
    {
        return (int) $this->db->querySingle($sql);
    }
}
