<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V86MediaManagerSatellites;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyServarrSatelliteSchema;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V86 rebuilds the Servarr satellites as the `mediamanager_*` family and keeps their rows.
 *
 * It runs against a real SQLite engine with foreign keys on, because the copy, the CHECK on
 * `service` and the orphan handling are engine behaviors a mock would only pretend to have.
 */
final class V86MediaManagerSatellitesTest extends TestCase
{
    private const string NOW = '2026-09-25 00:00:00';

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        foreach ([
            'CREATE TABLE connections (id INTEGER PRIMARY KEY, type TEXT NOT NULL, is_deleted INTEGER NOT NULL DEFAULT 0)',
            'CREATE TABLE media_titles (id INTEGER PRIMARY KEY)',
            'CREATE TABLE media_volumes (id INTEGER PRIMARY KEY)',
            'CREATE TABLE media_entries (id INTEGER PRIMARY KEY)',
            'CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)',
            'CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER)',
            "CREATE TABLE ui_presets (id INTEGER PRIMARY KEY, config_json TEXT NOT NULL DEFAULT '[]')",
            "CREATE TABLE tag_definitions (id INTEGER PRIMARY KEY, config_json TEXT NOT NULL DEFAULT '{}')",
            'CREATE TABLE libraries (id INTEGER PRIMARY KEY, statistics TEXT)',
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
        LegacyServarrSatelliteSchema::create($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->seedConnections();
        $this->exec('INSERT INTO media_titles (id) VALUES (10)');
        $this->exec("INSERT INTO servarr_titles (media_title_id, connection_id, created_at, updated_at) VALUES (10, 1, 'c', 'u')");
        $this->db->exec('PRAGMA user_version = 85');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V86MediaManagerSatellites())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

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
        yield 'exec-1' => ['exec', 'INSERT INTO mediamanager_entries'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return Result<mixed> */
    private function apply(): Result
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return (new V86MediaManagerSatellites())->apply(
            $this->db,
            new SchemaDdlOperations($mainDatabase, $logger),
            $logger,
        );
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

    private function rowCount(string $table): int
    {
        return RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM ' . $table));
    }

    private function seedConnections(): void
    {
        // Sonarr and Lidarr have one live connection each, Radarr has two, and a deleted
        // Sonarr is not live.
        $this->exec("INSERT INTO connections (id, type, is_deleted) VALUES
            (1, 'sonarr', 0), (2, 'radarr', 0), (3, 'radarr', 0), (4, 'plex', 0), (5, 'lidarr', 0), (6, 'sonarr', 1)");
    }

    public function testTargetVersionIsEightySix(): void
    {
        self::assertSame(86, (new V86MediaManagerSatellites())->targetVersion());
    }

    public function testTitlesAreCopiedWithRenamedColumnsTextIdsAndTheConnectionsService(): void
    {
        $this->seedConnections();
        $this->exec('INSERT INTO media_titles (id) VALUES (10), (11)');
        $now = self::NOW;
        $this->exec("INSERT INTO servarr_titles
            (id, media_title_id, connection_id, servarr_title_id, title, title_slug, sort_title,
             servarr_added_at, servarr_updated_at, artist_name, servarr_artist_id, foreign_album_id,
             foreign_artist_id, tags, created_at, updated_at)
            VALUES
            (7, 10, 5, 4242, 'Album', 'album', 'album sort', '{$now}', '{$now}', 'Artist', 99,
             'rg-guid', 'artist-guid', '[3]', '{$now}', '{$now}'),
            (8, 11, 2, 501, 'Movie', 'movie-501', 'movie', NULL, NULL, NULL, NULL, NULL, NULL,
             '[]', '{$now}', '{$now}')");

        self::assertTrue($this->apply()->isSuccess());

        $album = $this->row('SELECT * FROM mediamanager_titles WHERE media_title_id = 10');
        self::assertSame(7, $album['id']);
        self::assertSame('lidarr', $album['service']);
        self::assertSame('4242', $album['remote_id']);
        self::assertSame('album', $album['slug']);
        self::assertSame('album sort', $album['title_sort']);
        self::assertSame(self::NOW, $album['remote_added_at']);
        self::assertSame(self::NOW, $album['remote_updated_at']);
        self::assertSame('Artist', $album['artist_title']);
        self::assertSame('99', $album['artist_remote_id']);
        self::assertSame('rg-guid', $album['musicbrainz_release_group_id']);
        self::assertSame('artist-guid', $album['musicbrainz_artist_id']);
        self::assertSame('[3]', $album['tags']);
        self::assertSame('radarr', $this->row('SELECT service FROM mediamanager_titles WHERE media_title_id = 11')['service']);
        self::assertSame(['remote_added_at' => null, 'remote_updated_at' => null, 'artist_remote_id' => null, 'musicbrainz_artist_id' => null], $this->row('SELECT remote_added_at, remote_updated_at, artist_remote_id, musicbrainz_artist_id FROM mediamanager_titles WHERE media_title_id = 11'));
        self::assertSame(0, RowCast::int($this->db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'servarr_titles%'",
        )));
    }

    public function testASatelliteRowWithNoParentOrNoMediaManagerConnectionIsDropped(): void
    {
        $this->seedConnections();
        $this->exec('INSERT INTO media_titles (id) VALUES (10)');
        $now = self::NOW;
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO servarr_titles (media_title_id, connection_id, created_at, updated_at) VALUES
            (10, 1, '{$now}', '{$now}'), (999, 1, '{$now}', '{$now}'), (10, 4, '{$now}', '{$now}')");
        $this->exec('PRAGMA foreign_keys = ON');

        $result = $this->apply();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $this->rowCount('mediamanager_titles'), 'the orphan and the Plex-owned row are dropped');
        self::assertSame([], $this->db->querySingle('PRAGMA foreign_key_check', true) ?: []);
    }

    public function testVolumesAndEntriesKeepTheirRowsUnderTheNewNames(): void
    {
        $this->seedConnections();
        $this->exec('INSERT INTO media_volumes (id) VALUES (20)');
        $this->exec('INSERT INTO media_entries (id) VALUES (30)');
        $now = self::NOW;
        $this->exec("INSERT INTO servarr_volumes (media_volume_id, connection_id, monitored, created_at, updated_at)
            VALUES (20, 1, 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO servarr_entries
            (media_entry_id, connection_id, servarr_entry_id, title, servarr_updated_at, foreign_track_id,
             foreign_recording_id, explicit, created_at, updated_at)
            VALUES (30, 5, 777, 'Track', '{$now}', 'track-guid', 'recording-guid', 1, '{$now}', '{$now}')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('sonarr', $this->row('SELECT service FROM mediamanager_volumes WHERE media_volume_id = 20')['service']);
        $entry = $this->row('SELECT * FROM mediamanager_entries WHERE media_entry_id = 30');
        self::assertSame('lidarr', $entry['service']);
        self::assertSame('777', $entry['remote_id']);
        self::assertSame(self::NOW, $entry['remote_updated_at']);
        self::assertSame('track-guid', $entry['musicbrainz_track_id']);
        self::assertSame('recording-guid', $entry['musicbrainz_recording_id']);
        self::assertSame(1, $entry['explicit']);
    }

    public function testAFileTakesTheConnectionOfItsTitlesOnlySatelliteRow(): void
    {
        $this->seedConnections();
        $this->exec('INSERT INTO media_titles (id) VALUES (10), (11), (12)');
        $this->exec('INSERT INTO media_items (id, media_title_id) VALUES (100, 10), (110, 11), (120, 12)');
        $this->exec('INSERT INTO media_files (id, media_item_id) VALUES (1000, 100), (1100, 110), (1200, 120)');
        $now = self::NOW;
        // Title 10 has one satellite row, title 11 two, title 12 none.
        $this->exec("INSERT INTO servarr_titles (media_title_id, connection_id, created_at, updated_at) VALUES
            (10, 2, '{$now}', '{$now}'), (11, 2, '{$now}', '{$now}'), (11, 3, '{$now}', '{$now}')");
        $this->exec("INSERT INTO servarr_files (media_file_id, servarr_file_id, date_added, custom_formats, edition, created_at, updated_at)
            VALUES (1000, 55, '{$now}', '[7]', 'Cut', '{$now}', '{$now}'),
                   (1100, 56, NULL, '[]', NULL, '{$now}', '{$now}'),
                   (1200, 57, NULL, '[]', NULL, '{$now}', '{$now}')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(1, $this->rowCount('mediamanager_files'), 'an ambiguous or ownerless file is left for the next sync');
        $file = $this->row('SELECT * FROM mediamanager_files');
        self::assertSame(1000, $file['media_file_id']);
        self::assertSame(2, $file['connection_id']);
        self::assertSame('radarr', $file['service']);
        self::assertSame('55', $file['remote_file_id']);
        self::assertSame(self::NOW, $file['remote_added_at']);
        self::assertSame('[7]', $file['custom_formats']);
        self::assertSame('Cut', $file['edition']);
    }

    public function testATagTakesTheOnlyLiveConnectionOfItsTypeAndIsDroppedOtherwise(): void
    {
        $this->seedConnections();
        $this->exec("INSERT INTO servarr_tags (servarr_tag_id, servarr_type, name) VALUES
            (3, 'sonarr', 'anime'), (4, 'radarr', 'hdr'), (5, 'lidarr', 'vinyl')");

        self::assertTrue($this->apply()->isSuccess());

        $tags = [];
        $result = $this->db->query('SELECT connection_id, service, remote_tag_id, name FROM mediamanager_tags ORDER BY remote_tag_id');
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $tags[] = $row;
        }
        $result->finalize();

        // Radarr has two live connections, so its tag cannot be placed.
        self::assertSame([
            ['connection_id' => 1, 'service' => 'sonarr', 'remote_tag_id' => '3', 'name' => 'anime'],
            ['connection_id' => 5, 'service' => 'lidarr', 'remote_tag_id' => '5', 'name' => 'vinyl'],
        ], $tags);
    }

    public function testACustomFormatIsCopiedToEveryLiveConnectionOfItsType(): void
    {
        $this->seedConnections();
        $this->exec("INSERT INTO servarr_custom_formats (servarr_custom_format_id, servarr_type, name, include_when_renaming) VALUES
            (10, 'radarr', 'AMZN', 1), (11, 'sonarr', 'NF', 0), (12, 'readarr', 'Gone', 1)");

        self::assertTrue($this->apply()->isSuccess());

        $formats = [];
        $result = $this->db->query('SELECT connection_id, custom_format_id, name, include_when_renaming FROM servarr_custom_formats ORDER BY connection_id, custom_format_id');
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $formats[] = $row;
        }
        $result->finalize();

        self::assertSame([
            ['connection_id' => 1, 'custom_format_id' => 11, 'name' => 'NF', 'include_when_renaming' => 0],
            ['connection_id' => 2, 'custom_format_id' => 10, 'name' => 'AMZN', 'include_when_renaming' => 1],
            ['connection_id' => 3, 'custom_format_id' => 10, 'name' => 'AMZN', 'include_when_renaming' => 1],
        ], $formats);
        self::assertSame(0, RowCast::int($this->db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE name = 'servarr_custom_formats_v85'",
        )));
    }

    public function testTheProbesAndTheLidarrFolderCacheMoveAcross(): void
    {
        $this->seedConnections();
        $now = self::NOW;
        $this->exec("INSERT INTO servarr_title_probes (media_title_id, probed_at) VALUES (10, '{$now}')");
        $this->exec("INSERT INTO servarr_artist_folders (connection_id, folder_path, servarr_artist_id, checked_at)
            VALUES (5, '/music/Artist', 42, '{$now}'), (5, '/music/Nobody', 0, '{$now}')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(self::NOW, $this->row('SELECT probed_at FROM mediamanager_title_probes WHERE media_title_id = 10')['probed_at']);
        self::assertSame(42, $this->row("SELECT artist_id FROM lidarr_artist_folders WHERE folder_path = '/music/Artist'")['artist_id']);
        self::assertSame(0, $this->row("SELECT artist_id FROM lidarr_artist_folders WHERE folder_path = '/music/Nobody'")['artist_id']);
    }

    public function testTheServiceColumnRejectsAServiceThatIsNotAMediaManager(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $this->exec('PRAGMA foreign_keys = OFF');

        self::assertFalse(@$this->db->exec(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'plex', '1', 'x')",
        ));
        self::assertStringContainsString('CHECK', $this->db->lastErrorMsg());
    }

    public function testStoredCatalogKeysAndDefaultLabelsAreRewritten(): void
    {
        $columns = json_encode([
            ['key' => 'servarr_title.title_slug', 'label' => 'Title Slug'],
            ['key' => 'servarr_file.date_added', 'label' => 'When it landed'],
            ['key' => 'servarr_title.runtime', 'label' => 'Runtime'],
            ['key' => 'servarr_file.quality_name', 'label' => 'Quality Name'],
            ['key' => 'title.title', 'label' => 'Title Slug'],
            'servarr_entry.foreign_track_id',
        ]);
        $filters = json_encode([
            ['source' => 'servarr_title', 'field' => 'servarr_title_id', 'operator' => 'eq', 'values' => ['1'],
                'compare_to' => ['source' => 'servarr_entry', 'field' => 'title']],
            ['source' => 'plex_title', 'field' => 'title', 'operator' => 'eq', 'values' => ['servarr_title.title']],
        ]);
        $this->db->exec("INSERT INTO ui_presets (id, config_json) VALUES (1, '{$columns}'), (2, '{$filters}'), (3, '{\"columns\": [\"file.filename\"]}')");
        $this->db->exec("INSERT INTO tag_definitions (id, config_json) VALUES (1, '{\"rules\": [{\"source\": \"servarr_volume\", \"field\": \"monitored\"}]}')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame([
            ['key' => 'mediamanager_title.slug', 'label' => 'Slug'],
            ['key' => 'mediamanager_file.remote_added_at', 'label' => 'When it landed'],
            ['key' => 'mediamanager_title.duration', 'label' => 'Runtime'],
            ['key' => 'mediamanager_file.quality_name', 'label' => 'Quality Name'],
            ['key' => 'title.title', 'label' => 'Title Slug'],
            'mediamanager_entry.musicbrainz_track_id',
        ], json_decode(RowCast::string($this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 1')), true));
        /** @var list<array<string, mixed>> $rules */
        $rules = json_decode(RowCast::string($this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 2')), true);
        self::assertSame(['mediamanager_title', 'remote_id'], [$rules[0]['source'], $rules[0]['field']]);
        self::assertSame(['source' => 'mediamanager_entry', 'field' => 'title'], $rules[0]['compare_to']);
        self::assertSame(['mediamanager_title.title'], $rules[1]['values'], 'a dotted value is a catalog key in this DSL');
        self::assertSame('{"columns": ["file.filename"]}', $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 3'), 'an unchanged row is not rewritten');
        self::assertSame(
            ['rules' => [['source' => 'mediamanager_volume', 'field' => 'monitored']]],
            json_decode(RowCast::string($this->db->querySingle('SELECT config_json FROM tag_definitions WHERE id = 1')), true),
        );
    }

    public function testTheColumnNamedStatisticsKeyIsRenamed(): void
    {
        $statistics = json_encode([
            'title_count' => 2,
            'recently_added_titles' => [['id' => 1, 'title' => 'A', 'servarr_title_id' => 13941, 'poster' => '/p']],
        ]);
        $this->db->exec("INSERT INTO libraries (id, statistics) VALUES (1, '{$statistics}'), (2, NULL)");

        self::assertTrue($this->apply()->isSuccess());

        $decoded = json_decode(RowCast::string($this->db->querySingle('SELECT statistics FROM libraries WHERE id = 1')), true);
        self::assertIsArray($decoded);
        self::assertSame(
            [['id' => 1, 'title' => 'A', 'media_manager_remote_id' => 13941, 'poster' => '/p']],
            $decoded['recently_added_titles'],
        );
        self::assertNull($this->db->querySingle('SELECT statistics FROM libraries WHERE id = 2'));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->seedConnections();
        $this->exec('INSERT INTO media_titles (id) VALUES (10)');
        $now = self::NOW;
        $this->exec("INSERT INTO servarr_titles (media_title_id, connection_id, servarr_title_id, created_at, updated_at) VALUES (10, 1, 5, '{$now}', '{$now}')");
        $this->exec("INSERT INTO servarr_custom_formats (servarr_custom_format_id, servarr_type, name) VALUES (10, 'sonarr', 'NF')");

        self::assertTrue($this->apply()->isSuccess());
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $second = $this->apply();

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));
        self::assertSame(1, $this->rowCount('mediamanager_titles'));
        self::assertSame(1, $this->rowCount('servarr_custom_formats'));
    }

    /**
     * The maps are frozen in the step, so they are checked against the live catalog: every
     * key they produce exists, and every rewritten label is the label the catalog derives.
     */
    public function testEveryMappedKeyAndLabelMatchesTheLiveCatalog(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $oldKeys = [
            'servarr_title.servarr_title_id' => 'Servarr Title ID',
            'servarr_title.title_slug' => 'Title Slug',
            'servarr_title.sort_title' => 'Sort Title',
            'servarr_title.servarr_added_at' => 'Servarr Added At',
            'servarr_title.artist_name' => 'Artist Name',
            'servarr_title.servarr_artist_id' => 'Servarr Artist ID',
            'servarr_title.foreign_album_id' => 'Foreign Album ID',
            'servarr_title.foreign_artist_id' => 'Foreign Artist ID',
            'servarr_entry.servarr_entry_id' => 'Servarr Entry ID',
            'servarr_entry.foreign_track_id' => 'Foreign Track ID',
            'servarr_entry.foreign_recording_id' => 'Foreign Recording ID',
            'servarr_file.servarr_file_id' => 'Servarr File ID',
            'servarr_file.date_added' => 'Date Added',
        ];
        foreach ($oldKeys as $oldKey => $oldLabel) {
            $newKey = V86MediaManagerSatellites::mapKey($oldKey);
            self::assertNotNull($newKey, $oldKey);
            self::assertArrayHasKey($newKey, $columns, "{$oldKey} maps to a key the catalog does not have");
            self::assertSame($columns[$newKey]['label'], V86MediaManagerSatellites::mapLabel($oldKey, $oldLabel), $oldKey);
        }

        // Every media-manager column is reached from some v85 key: a renamed one above, or
        // the same field under the old group name.
        $renamedTargets = array_map(V86MediaManagerSatellites::mapKey(...), array_keys($oldKeys));
        foreach (array_keys($columns) as $key) {
            if (!str_starts_with($key, 'mediamanager_') || in_array($key, $renamedTargets, true)) {
                continue;
            }
            $oldKey = 'servarr_' . substr($key, strlen('mediamanager_'));
            self::assertSame($key, V86MediaManagerSatellites::mapKey($oldKey), "{$key} has no old key that maps onto it");
        }
    }
}
