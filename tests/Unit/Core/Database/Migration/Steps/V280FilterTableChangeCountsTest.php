<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V279TableChangeCounts;
use App\Core\Database\Migration\Steps\V280FilterTableChangeCounts;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V280FilterTableChangeCounts.php
 *
 * On the schema a fresh install builds, every insert, update and delete of a table V280 counts moves
 * the count the probe reads, an update that changes nothing counted moves none, and V280 gives a
 * database of V279 what a fresh one has.
 */
final class V280FilterTableChangeCountsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;

    private SqliteConnection $db;

    private ConnectionChangeProbe $probe;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('filter-table-change-counts');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        self::assertTrue($this->db->exec("ATTACH DATABASE '" . $dir . "/runtime.db' AS runtime"));
        (new RuntimeSchema())->ensure($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = OFF'));
        $this->probe = new ConnectionChangeProbe($this->main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepNamesItsOwnTables(): void
    {
        $file = (new \ReflectionClass(V280FilterTableChangeCounts::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('TableChangeCounts::MAIN', $source, 'The step reads the live list of watched tables.');
        self::assertStringContainsString('private const array TABLES', $source);
    }

    /**
     * Each counted table, with an insert, an update of a counted column, and a delete, each of which
     * moves its count by one.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function writes(): iterable
    {
        yield 'mediainfo_general_tracks' => [
            'main.mediainfo_general_tracks',
            "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, created_at, updated_at) VALUES (7, 1, 1, 'now', 'now')",
            'UPDATE mediainfo_general_tracks SET video_count = 1',
            'DELETE FROM mediainfo_general_tracks',
        ];
        foreach (['video_tracks', 'audio_tracks', 'text_tracks'] as $kind) {
            yield 'mediainfo_' . $kind => [
                'main.mediainfo_' . $kind,
                'INSERT INTO mediainfo_' . $kind . ' (media_file_id) VALUES (7)',
                'UPDATE mediainfo_' . $kind . " SET format = 'HEVC'",
                'DELETE FROM mediainfo_' . $kind,
            ];
        }
        yield 'mediainfo_music_tags' => [
            'main.mediainfo_music_tags',
            "INSERT INTO mediainfo_music_tags (media_file_id, created_at, updated_at) VALUES (7, 'now', 'now')",
            "UPDATE mediainfo_music_tags SET album = 'Album'",
            'DELETE FROM mediainfo_music_tags',
        ];
        yield 'media_volumes' => [
            'main.media_volumes',
            "INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES (1, 1, 'now', 'now')",
            "UPDATE media_volumes SET name = 'Season One'",
            'DELETE FROM media_volumes',
        ];
        yield 'media_entry_items' => [
            'main.media_entry_items',
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1, 1, 1, 1, 'now')",
            'UPDATE media_entry_items SET position = 2',
            'DELETE FROM media_entry_items',
        ];
        yield 'shared_strings' => [
            'main.shared_strings',
            "INSERT INTO shared_strings (kind, hash, value) VALUES (1, 1, 'x264 open-gop')",
            "UPDATE shared_strings SET value = 'x265'",
            'DELETE FROM shared_strings',
        ];
        yield 'mediamanager_titles' => [
            'main.mediamanager_titles',
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, year, created_at, updated_at) VALUES (1, 2, 'sonarr', 2001, 'now', 'now')",
            'UPDATE mediamanager_titles SET year = 2002',
            'DELETE FROM mediamanager_titles',
        ];
        yield 'mediamanager_title_absences' => [
            'main.mediamanager_title_absences',
            "INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (1, 'now')",
            'UPDATE mediamanager_title_absences SET held_by_media_title_id = 2',
            'DELETE FROM mediamanager_title_absences',
        ];
        yield 'scan_owed_work_items' => [
            'main.scan_owed_work_items',
            "INSERT INTO scan_owed_work_items (reason, subject_path, written_at, written_seq) VALUES ('media-manager-read', '/music/Artist/Album', 'now', 0)",
            'UPDATE scan_owed_work_items SET attempts = 1',
            'DELETE FROM scan_owed_work_items',
        ];
    }

    #[DataProvider('writes')]
    public function testEveryWriteMovesTheCountOfItsTable(string $table, string $insert, string $update, string $delete): void
    {
        $start = $this->changeCountOf($table);
        foreach ([$insert, $update, $delete] as $step => $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
            self::assertSame($start + $step + 1, $this->changeCountOf($table), $sql);
        }
    }

    /**
     * The other tables a filter reads, each with the column an update sets.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function otherFilterTables(): iterable
    {
        foreach ([
            'media_entry_people' => 'credit_detail', 'media_file_releases' => 'release_group', 'media_file_server_added_dates' => 'added_at',
            'media_new_subtitles' => 'checked_at', 'media_subtitle_downloads' => 'read_at', 'media_title_names' => 'name',
            'media_title_people' => 'credit_detail', 'media_title_tags' => 'changed_at', 'mediamanager_entries' => 'title',
            'mediamanager_file_custom_formats' => 'mediamanager_custom_format_id', 'mediamanager_files' => 'quality_name', 'mediamanager_volumes' => 'updated_at',
            'mediaserver_files' => 'edition_title', 'mediaserver_libraries' => 'title', 'mediaserver_volumes' => 'updated_at',
            'metadataprovider_entry_matches' => 'state', 'nfo_entries' => 'updated_at', 'nfo_files' => 'updated_at', 'nfo_titles' => 'updated_at',
            'nfo_volumes' => 'updated_at',
        ] as $table => $column) {
            yield $table => [$table, $column];
        }
    }

    /** A row is built from the table's own columns, with a value for each one that must have one. */
    #[DataProvider('otherFilterTables')]
    public function testEveryWriteMovesTheCountOfEachOtherTableAFilterReads(string $table, string $column): void
    {
        $columns = [];
        $info = $this->db->query("SELECT name, type, \"notnull\", dflt_value, pk FROM pragma_table_xinfo('" . $table . "') WHERE hidden = 0");
        self::assertNotFalse($info);
        $keys = RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM pragma_table_info('" . $table . "') WHERE pk > 0"));
        while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
            $singleIntegerKey = RowCast::int($row['pk']) > 0 && $keys === 1 && strtoupper(RowCast::string($row['type'])) === 'INTEGER';
            if ((RowCast::int($row['notnull']) === 1 || RowCast::int($row['pk']) > 0) && $row['dflt_value'] === null && !$singleIntegerKey) {
                $columns[RowCast::string($row['name'])] = str_contains(strtoupper(RowCast::string($row['type'])), 'INT') ? '1' : "'a'";
            }
        }
        $info->finalize();
        // The values are made up, and only the count of the writes matters here.
        self::assertTrue($this->db->exec('PRAGMA ignore_check_constraints = ON'));
        $start = $this->changeCountOf('main.' . $table);

        $writes = [
            'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($columns)) . ') VALUES (' . implode(', ', $columns) . ')',
            'UPDATE ' . $table . ' SET ' . $column . " = '" . $column . " changed'",
            'DELETE FROM ' . $table,
        ];
        foreach ($writes as $step => $sql) {
            self::assertTrue($this->db->exec($sql), $sql . ': ' . $this->db->lastErrorMsg());
            self::assertSame($start + $step + 1, $this->changeCountOf('main.' . $table), $sql);
        }
    }

    /**
     * Each table a sync writes again on every pass, with a write that changes nothing a count
     * names, which moves no count.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function writesThatChangeNothingCounted(): iterable
    {
        yield 'a title the sync reads again unchanged' => [
            'main.mediamanager_titles',
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, year, created_at, updated_at) VALUES (1, 2, 'sonarr', 2001, 'now', 'now')",
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, year, created_at, updated_at, remote_updated_at) VALUES (1, 2, 'sonarr', 2001, 'now', 'later', 'later')
             ON CONFLICT(media_title_id, connection_id) DO UPDATE SET year = excluded.year, updated_at = excluded.updated_at, remote_updated_at = excluded.remote_updated_at",
        ];
        yield 'a volume a merge reads again unchanged' => [
            'main.media_volumes',
            "INSERT INTO media_volumes (media_title_id, number, name, created_at, updated_at) VALUES (1, 1, 'Season 1', 'now', 'now')",
            "UPDATE media_volumes SET name = 'Season 1', updated_at = 'later'",
        ];
        yield 'an album probed again' => [
            'main.mediamanager_title_absences',
            "INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (1, 'now')",
            "INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (1, 'later')
             ON CONFLICT(media_title_id) DO UPDATE SET probed_at = excluded.probed_at, held_by_media_title_id = NULL",
        ];
        yield 'a read owed again' => [
            'main.scan_owed_work_items',
            "INSERT INTO scan_owed_work_items (reason, subject_path, written_at, written_seq) VALUES ('media-manager-read', '/music/Artist/Album', 'now', 0)",
            "UPDATE scan_owed_work_items SET detail = json_object('read_at', 'later'), due_at = 'later', written_seq = 1",
        ];
    }

    #[DataProvider('writesThatChangeNothingCounted')]
    public function testAWriteThatChangesNothingCountedMovesNoCount(string $table, string $insert, string $again): void
    {
        self::assertTrue($this->db->exec($insert), $insert);
        $start = $this->changeCountOf($table);

        self::assertTrue($this->db->exec($again), $again);

        self::assertSame($start, $this->changeCountOf($table));
    }

    /** V280 gives a database of V279, which has none of its counts, the rows and the triggers a fresh one has, and a second run changes nothing. */
    public function testTheStepGivesADatabaseOfV279WhatAFreshOneHas(): void
    {
        $fresh = $this->countObjects();
        foreach (array_keys($fresh) as $name) {
            if ($name !== 'app_table_changes') {
                self::assertTrue($this->db->exec('DROP TRIGGER main."' . $name . '"'));
            }
        }
        self::assertTrue($this->db->exec('DROP TABLE main.app_table_changes'));
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($this->main, $logger);
        // V279 counts the moved title pairs, which a database of its day held and V331 drops.
        self::assertTrue($this->db->exec('CREATE TABLE main.media_title_move_pairs (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, new_media_title_id INTEGER NOT NULL, found_at TEXT NOT NULL, kept_apart_at TEXT)'));
        self::assertTrue((new V279TableChangeCounts())->apply($this->db, $ddl, $logger)->isSuccess());
        // V331 drops the pairs table with its triggers and its count.
        self::assertTrue($this->db->exec('DROP TABLE main.media_title_move_pairs'));
        self::assertTrue($this->db->exec("DELETE FROM main.app_table_changes WHERE name = 'media_title_move_pairs'"));
        self::assertNotSame($fresh, $this->countObjects(), 'V279 alone counts fewer tables.');

        $step = new V280FilterTableChangeCounts();
        self::assertSame(280, $step->targetVersion());
        self::assertTrue($step->apply($this->db, $ddl, $logger)->isSuccess());
        $rows = $this->db->querySingle('SELECT group_concat(name || changes) FROM main.app_table_changes');
        self::assertTrue($step->apply($this->db, $ddl, $logger)->isSuccess());

        // V284 replaces the update triggers of the three provider tables V279 counts, V286 the
        // update trigger of `media_files`, V288 adds the triggers of `libraries`, and V320 replaces
        // the update trigger of `mediaserver_libraries`, and V365 and V366 add the triggers of
        // `media_file_first_mtimes` and `scan_owed_work_items`, V370 those of `app_settings` and
        // `media_title_metadata_choices`, V373 those of `metadataprovider_episode_map_titles`, V375
        // those of the ID conflicts and the NFO echoes, and V377 those of `mediainfo_track_figures`
        // and `media_title_provider_years`, so they are left out here, and the later steps' own tests compare them with a fresh database.
        $later = ['app_table_changes_metadataprovider_titles_updated' => true, 'app_table_changes_metadataprovider_volumes_updated' => true, 'app_table_changes_metadataprovider_episode_orders_updated' => true, 'app_table_changes_media_files_updated' => true, 'app_table_changes_libraries_updated' => true, 'app_table_changes_libraries_deleted' => true, 'app_table_changes_mediaserver_libraries_updated' => true];
        foreach (['media_file_first_mtimes', 'scan_owed_work_items', 'app_settings', 'media_title_metadata_choices', 'metadataprovider_episode_map_titles', 'media_title_id_conflicts', 'mediaserver_title_nfo_echoes', 'mediaserver_volume_nfo_echoes', 'mediaserver_entry_nfo_echoes', 'mediainfo_track_figures', 'media_title_provider_years'] as $table) {
            foreach (['inserted', 'updated', 'deleted'] as $event) {
                $later['app_table_changes_' . $table . '_' . $event] = true;
            }
        }
        self::assertSame(array_diff_key($fresh, $later), array_diff_key($this->countObjects(), $later));
        self::assertSame($rows, $this->db->querySingle('SELECT group_concat(name || changes) FROM main.app_table_changes'), 'A second run kept the counts.');
    }

    private function changeCountOf(string $table): int
    {
        $counts = $this->probe->changeCounts();
        self::assertNotNull($counts);
        self::assertArrayHasKey($table, $counts, $table . ' is counted.');

        return $counts[$table]['count'];
    }

    /** @return array<string, string> The SQL of the main database's counting table and triggers, by name. */
    private function countObjects(): array
    {
        $rows = $this->db->query("SELECT name, sql FROM main.sqlite_master WHERE name = 'app_table_changes' OR name GLOB 'app_table_changes_*' ORDER BY name");
        self::assertNotFalse($rows);
        $objects = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $objects[RowCast::string($row['name'])] = RowCast::string($row['sql']);
        }
        $rows->finalize();

        return $objects;
    }
}
