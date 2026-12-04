<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\Steps\V82CleanSubtitlesTaskId;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\Migration\Steps\V84StagedOutputReviewReason;
use App\Core\Database\Migration\Steps\V85MediaManagerStoredIdentifiers;
use App\Core\Database\Migration\Steps\V86MediaManagerSatellites;
use App\Core\Database\Migration\Steps\V87MediaManagerStoredLabels;
use App\Core\Database\Migration\Steps\V88RetiredRuntimeCaches;
use App\Core\Database\Migration\Steps\V89ConfigurationTables;
use App\Core\Database\Migration\Steps\V90IdentitySchemaNames;
use App\Core\Database\Migration\Steps\V91RetiredRepairMarkers;
use App\Core\Database\Migration\Steps\V92SatelliteSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationV81Fixture;

/**
 * V92 rebuilds the satellites without the `service` CHECK and with standard names.
 *
 * The v91 shape comes from the v81 fixture walked through the real steps V82 to V91, and
 * the rebuild runs against a real SQLite engine with foreign keys on.
 */
final class V92SatelliteSchemaTest extends TestCase
{
    private const string NOW = '2026-09-26 00:00:00';

    /** @var list<string> */
    private const array REBUILT_TABLES = [
        'mediamanager_titles', 'mediamanager_volumes', 'mediamanager_entries', 'mediamanager_files',
        'mediamanager_tags', 'mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries',
        'mediaserver_files', 'mediaserver_libraries', 'mediaserver_labels', 'mediaserver_collections',
    ];

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach ([
            new V82CleanSubtitlesTaskId(),
            new V83StagedOutputs(),
            new V84StagedOutputReviewReason(),
            new V85MediaManagerStoredIdentifiers(),
            new V86MediaManagerSatellites(),
            new V87MediaManagerStoredLabels(),
            new V88RetiredRuntimeCaches(),
            new V89ConfigurationTables(),
            new V90IdentitySchemaNames(),
            new V91RetiredRepairMarkers(),
        ] as $step) {
            self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
        }
        $this->exec("INSERT INTO connections (id, type, name, config_key) VALUES
            (1, 'sonarr', 'Sonarr', 'sonarr_main'), (2, 'plex', 'Plex', 'plex_main'), (3, 'jellyfin', 'Jellyfin', 'jellyfin_main')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES
            (10, 'Show', '/tv/Show', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, created_at, updated_at)
            VALUES (10, 1, 'sonarr', 'Show', 'c', 'u')");
        $this->exec('ANALYZE');
        $this->db->exec('PRAGMA user_version = 91');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V92SatelliteSchema())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'exec-1' => ['exec', 'CREATE TABLE mediaserver_titles_v92'];
        yield 'prepare-2' => ['prepare', 'INSERT INTO sqlite_stat1'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testNullMetadataAndCaseVariantTagNamesKeepTheirRows(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_id, alternate_titles, tags, created_at, updated_at)
            VALUES (1, 10, 1, 'sonarr', NULL, NULL, NULL, 'c', 'u')");
        $this->exec("INSERT INTO mediamanager_tags (id, connection_id, service, remote_tag_id, name) VALUES
            (1, 1, 'sonarr', '1', 'Anime'), (2, 1, 'sonarr', '2', 'anime'), (3, 1, 'sonarr', '3', 'Anime')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['remote_id' => null, 'alternate_titles_json' => null, 'tags_json' => null], $this->row('SELECT remote_id, alternate_titles_json, tags_json FROM mediamanager_titles WHERE id = 1'));
        self::assertSame('Anime|anime|Anime', $this->db->querySingle("SELECT group_concat(name, '|') FROM (SELECT name FROM mediamanager_tags ORDER BY id)"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return Result<mixed> */
    private function applyStep(MigrationStep $step): Result
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($mainDatabase, $logger), $logger);
    }

    /** @return Result<mixed> */
    private function apply(): Result
    {
        return $this->applyStep(new V92SatelliteSchema());
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' | ' . $this->db->lastErrorMsg());
    }

    /** @return array<string, mixed> */
    private function row(string $sql): array
    {
        $row = $this->db->querySingle($sql, true);
        self::assertIsArray($row, $sql);
        /** @var array<string, mixed> $row */

        return $row;
    }

    private function tableSql(string $table): string
    {
        return RowCast::string($this->db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'"));
    }

    public function testTargetVersionIsNinetyTwo(): void
    {
        self::assertSame(92, (new V92SatelliteSchema())->targetVersion());
    }

    public function testMediaManagerRowsKeepTheirValuesUnderTheNewColumnNames(): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO mediamanager_titles
            (id, media_title_id, connection_id, service, remote_id, alternate_titles, genres, tags, sub_type, created_at, updated_at)
            VALUES (7, 10, 1, 'sonarr', '42', '[\"Alt\"]', '[\"Drama\"]', '[3,5]', 'Album', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (20, 10, 'title', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (30, 20, '/tv/Show/a.mkv', 'a.mkv', 'mkv', 1, 1, '{$now}')");
        $this->exec("INSERT INTO mediamanager_files
            (id, media_file_id, connection_id, service, remote_file_id, languages, custom_formats, created_at, updated_at)
            VALUES (8, 30, 1, 'sonarr', '900', '[\"English\"]', '[1,2]', '{$now}', '{$now}')");

        self::assertTrue($this->apply()->isSuccess());

        $title = $this->row('SELECT * FROM mediamanager_titles WHERE id = 7');
        self::assertSame('sonarr', $title['service']);
        self::assertSame('["Alt"]', $title['alternate_titles_json']);
        self::assertSame('["Drama"]', $title['genres_json']);
        self::assertSame('[3,5]', $title['tags_json']);
        self::assertSame('Album', $title['album_type']);
        self::assertArrayNotHasKey('sub_type', $title);
        $file = $this->row('SELECT * FROM mediamanager_files WHERE id = 8');
        self::assertSame('["English"]', $file['languages_json']);
        self::assertSame('[1,2]', $file['custom_formats_json']);
    }

    public function testMediaServerRowsTakeRemoteLibraryIdAndLoseDeletedAt(): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO mediaserver_titles
            (id, media_title_id, connection_id, service, library_id, remote_id, genres, labels, collections, created_at, updated_at)
            VALUES (5, 10, 2, 'plex', '12', '777', '[\"Drama\"]', '[\"Anime\"]', '[\"Box\"]', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_libraries
            (connection_id, service, library_id, remote_content_changed_at, last_walked_at, created_at, updated_at)
            VALUES (2, 'plex', '12', 1099638033526, '{$now}', '{$now}', '{$now}')");

        self::assertTrue($this->apply()->isSuccess());

        $title = $this->row('SELECT * FROM mediaserver_titles WHERE id = 5');
        self::assertSame('12', $title['remote_library_id']);
        self::assertSame('["Drama"]', $title['genres_json']);
        self::assertSame('["Anime"]', $title['labels_json']);
        self::assertSame('["Box"]', $title['collections_json']);
        self::assertArrayNotHasKey('deleted_at', $title);
        self::assertArrayNotHasKey('library_id', $title);
        $library = $this->row('SELECT * FROM mediaserver_libraries');
        self::assertSame('12', $library['remote_library_id']);
        self::assertSame(1099638033526, $library['remote_content_changed_at']);
    }

    public function testNoRebuiltTableChecksTheServiceSoANewServiceNeedsNoRebuild(): void
    {
        self::assertStringContainsString('CHECK', $this->tableSql('mediaserver_titles'));

        self::assertTrue($this->apply()->isSuccess());

        foreach (self::REBUILT_TABLES as $table) {
            self::assertStringNotContainsString('CHECK', $this->tableSql($table), $table);
        }
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (3, 'kodi', '1', 'New')");
    }

    public function testLabelsAndCollectionsGainTheirForeignKeyAndDropOrphans(): void
    {
        $this->exec("INSERT INTO mediaserver_labels (id, connection_id, service, remote_tag_id, name) VALUES (1, 2, 'plex', '1', 'Kept'), (2, 99, 'plex', '2', 'Orphan')");
        $this->exec("INSERT INTO mediaserver_collections (id, connection_id, service, remote_tag_id, name) VALUES (1, 99, 'plex', '1', 'Orphan')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(1, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM mediaserver_labels')));
        self::assertSame(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM mediaserver_collections')));
        self::assertFalse(@$this->db->exec("INSERT INTO mediaserver_collections (connection_id, service, remote_tag_id, name) VALUES (99, 'plex', '3', 'Orphan')"));
        self::assertStringContainsString('FOREIGN KEY', $this->db->lastErrorMsg());
    }

    public function testAnIdTheOldTableIssuedIsNeverIssuedAgain(): void
    {
        $this->exec("INSERT INTO mediaserver_labels (id, connection_id, service, remote_tag_id, name) VALUES (1, 2, 'plex', '1', 'A'), (9, 2, 'plex', '9', 'B')");
        $this->exec('DELETE FROM mediaserver_labels WHERE id = 9');

        self::assertTrue($this->apply()->isSuccess());

        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (2, 'plex', '10', 'C')");
        self::assertSame(10, RowCast::int($this->db->querySingle("SELECT id FROM mediaserver_labels WHERE name = 'C'")));
    }

    public function testEveryIndexIsRebuiltOnTheNewTables(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(0, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%_v92%'")));
        self::assertStringContainsString('remote_library_id', RowCast::string($this->db->querySingle(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'mediaserver_libraries'",
        )));
        foreach (['idx_mediamanager_titles_connection', 'idx_mediamanager_files_media_file_id', 'idx_mediaserver_files_conn_remote', 'idx_mediaserver_titles_media_title'] as $index) {
            self::assertSame(1, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = '" . $index . "'")), $index);
        }
    }

    public function testStatisticsFollowTheRebuiltTablesAndIndexes(): void
    {
        $this->exec('ANALYZE');
        $this->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES
            ('mediaserver_titles', NULL, '177170'),
            ('mediaserver_titles', 'idx_mediaserver_titles_service', '177170 44293'),
            ('mediaserver_libraries', 'sqlite_autoindex_mediaserver_libraries_1', '33 5 1'),
            ('mediamanager_files', 'idx_mediamanager_files_gone', '9 1'),
            ('media_titles', NULL, '69255')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('177170', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = 'mediaserver_titles' AND idx IS NULL"));
        self::assertSame('177170 44293', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_mediaserver_titles_service'"));
        self::assertSame('33 5 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'sqlite_autoindex_mediaserver_libraries_1'"));
        self::assertSame(0, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE idx = 'idx_mediamanager_files_gone'")));
        self::assertSame('69255', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = 'media_titles' AND idx IS NULL"));
    }

    public function testASecondRunChangesNothing(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $before = $this->tableSql('mediaserver_titles');

        self::assertTrue($this->apply()->isSuccess());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame($before, $this->tableSql('mediaserver_titles'));
    }
}
