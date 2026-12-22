<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\Library\Files\MediaWriteTransactionTest;

final class SchemaMigratorTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('schema-migrator');
    }

    /**
     * Upgrading v138 adds the generation triggers and replaces the unstamped folder counts
     * with an empty table in the stamped shape.
     */
    public function testVersion138UpgradeStampsFolderCountsWithGenerations(): void
    {
        $main = $this->createMainDatabase();
        $db = $main->getDb();
        $logger = self::createStub(LoggerInterface::class);
        (new \App\Core\Database\Schema\CurrentSchema($main, new \App\Core\Database\Schema\SchemaDdlOperations($main, $logger)))->create();
        \Tests\Support\NamesBeforeTableFamilies::main($db);
        // A database of v138 holds the provider row's `id_conflict`, which V174 made and the count
        // triggers of later steps name, until V374 moves it.
        \Tests\Support\Database\SourceJudgmentsOnTheSourceRows::columns($db);
        foreach (['media_files_generation_updated', 'media_files_generation_deleted', 'media_entry_items_generation_inserted', 'media_entry_items_generation_updated', 'media_entry_items_generation_deleted', 'media_items_generation_deleted'] as $trigger) {
            self::assertTrue($db->exec('DROP TRIGGER ' . $trigger));
        }
        self::assertTrue($db->exec('DROP TABLE library_file_generations'));
        self::assertTrue($db->exec("CREATE TABLE cache_folder_counts (cache_key TEXT PRIMARY KEY, total_files INTEGER NOT NULL, total_dirs INTEGER NOT NULL, library_ids TEXT NOT NULL DEFAULT '', path TEXT NOT NULL DEFAULT '', computed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"));
        self::assertTrue($db->exec("INSERT INTO cache_folder_counts (cache_key, total_files, total_dirs, path) VALUES ('show', 20, 1, '/tv/Show'), ('other', 5, 1, '/movies/Other')"));
        self::assertTrue($db->exec('PRAGMA user_version = 138'));

        $this->createSchemaMigratorFor($main)->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $db->querySingle('PRAGMA user_version'));
        // This migrator's cache schema is a stub, so the table stays dropped until a real ensure.
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'cache_folder_counts'"));
        self::assertSucceeded((new CacheSchema($logger))->ensure($db));
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM cache_folder_counts'));
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('cache_folder_counts') WHERE name = 'stamp'"));
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('cache_folder_counts') WHERE name = 'path'"));
        self::assertSame(7, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE '%_generation_%'"));
        $db->close();
    }

    public function testMigrateCreatesMediaFilesFileExtensionColumnAfterFilename(): void
    {
        $sqlite = $this->createDatabaseConnection();
        $schemaMigrator = $this->createSchemaMigrator();

        $schemaMigrator->migrate();

        $result = $sqlite->query('PRAGMA table_info(media_files)');
        self::assertNotFalse($result);

        $columns = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{name: string} $row */
            $columns[] = $row['name'];
        }

        $sqlite->close();

        self::assertContains('file_extension', $columns);
        $filenameIndex = array_search('filename', $columns, true);
        $fileExtensionIndex = array_search('file_extension', $columns, true);
        self::assertNotFalse($filenameIndex);
        self::assertNotFalse($fileExtensionIndex);
        self::assertSame($filenameIndex + 1, $fileExtensionIndex);
    }

    public function testInsertMediaFilePersistsFileExtension(): void
    {
        $sqlite = $this->createDatabaseConnection();
        $schemaMigrator = $this->createSchemaMigrator();
        $lifecycleMediaRepository = $this->createMediaFileLifecycleRepository();
        $now = gmdate('Y-m-d H:i:s');

        $schemaMigrator->migrate();

        self::assertTrue($sqlite->exec(
            "INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES ('Title', '/library/title', '{$now}', '{$now}')",
        ));
        $mediaTitleId = (int) $sqlite->lastInsertRowID();

        self::assertTrue($sqlite->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES ({$mediaTitleId}, '{$now}', '{$now}')",
        ));
        $mediaItemId = (int) $sqlite->lastInsertRowID();

        $mediaFileId = self::assertSucceeded($lifecycleMediaRepository->insertMediaFile(
            $mediaItemId,
            '/library/title/Movie Title (2024).subtitle.en.srt',
            'Movie Title (2024).subtitle.en.srt',
            'srt',
            12345,
            null,
            1714521600,
            $now,
        ));

        $tableName = 'media_files';
        $query = $sqlite->query(sprintf('SELECT id, filename, file_extension FROM %s LIMIT 1', $tableName));
        self::assertNotFalse($query);
        $row = $query->fetchArray(SQLITE3_ASSOC);

        $sqlite->close();

        self::assertIsArray($row);
        /** @var array{id: int, filename: string, file_extension: string} $row */
        self::assertSame($mediaFileId, (int) $row['id']);
        self::assertSame('Movie Title (2024).subtitle.en.srt', $row['filename']);
        self::assertSame('srt', $row['file_extension']);
    }

    public function testMigrateCreatesStreamKindOrderAfterStreamOrderForTrackTables(): void
    {
        $sqlite = $this->createDatabaseConnection();
        $schemaMigrator = $this->createSchemaMigrator();

        $schemaMigrator->migrate();

        foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks'] as $tableName) {
            $result = $sqlite->query(sprintf('PRAGMA table_info(%s)', $tableName));
            self::assertNotFalse($result);

            $columns = [];
            $types = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                /** @var array{name: string, type: string} $row */
                $columns[] = $row['name'];
                $types[$row['name']] = strtoupper((string) ($row['type'] ?? ''));
            }

            self::assertContains('stream_kind_order', $columns, sprintf('Missing stream_kind_order in %s', $tableName));
            $streamOrderIndex = array_search('stream_order', $columns, true);
            $streamKindOrderIndex = array_search('stream_kind_order', $columns, true);
            self::assertNotFalse($streamOrderIndex, sprintf('Missing stream_order in %s', $tableName));
            self::assertNotFalse($streamKindOrderIndex, sprintf('Missing stream_kind_order in %s', $tableName));
            self::assertSame($streamOrderIndex + 1, $streamKindOrderIndex, sprintf('stream_kind_order should be directly after stream_order in %s', $tableName));
            self::assertSame('INTEGER', $types['stream_order'] ?? null, sprintf('stream_order should be INTEGER in %s', $tableName));
            self::assertSame('INTEGER', $types['track_id'] ?? null, sprintf('track_id should be INTEGER in %s', $tableName));
        }

        $sqlite->close();
    }

    public function testMigrateCreatesJobsResultVocabularyColumns(): void
    {
        $sqlite = $this->createDatabaseConnection();
        $schemaMigrator = $this->createSchemaMigrator();

        $schemaMigrator->migrate();

        $columns = $this->columnNames($sqlite, 'jobs');
        self::assertContains('result_evaluated', $columns);
        self::assertContains('result_changed', $columns);
        self::assertContains('result_matched', $columns);
        self::assertContains('result_would_change', $columns);
        self::assertContains('options_json', $columns);
        self::assertNotContains('result_completed', $columns);
        self::assertNotContains('result_succeeded', $columns);
        $sqlite->close();
    }

    public function testMigrateStampsSchemaVersionInDbHeader(): void
    {
        $sqlite = $this->createDatabaseConnection();
        $this->createSchemaMigrator()->migrate();

        // A non-zero header version is what lets later boots skip the whole block.
        self::assertGreaterThan(0, (int) $sqlite->querySingle('PRAGMA user_version'));
        $sqlite->close();
    }

    public function testMigrateCreatesMediaserverLibrariesRegistry(): void
    {
        $sqlite = $this->createDatabaseConnection();

        $this->createSchemaMigrator()->migrate();

        self::assertContains('mediaserver_libraries', $this->tableNames($sqlite), 'mediaserver_libraries registry must be created.');
        // The pre-v52 name is gone for good.
        self::assertNotContains('plex_sections', $this->tableNames($sqlite), 'The legacy plex_sections registry must be dropped.');

        $columns = $this->columnNames($sqlite, 'mediaserver_libraries');
        foreach ([
            'connection_id', 'service', 'remote_library_id', 'uuid', 'title', 'library_type',
            'remote_updated_at', 'remote_scanned_at', 'remote_content_changed_at',
            'last_walked_at', 'created_at', 'updated_at',
        ] as $expected) {
            self::assertContains($expected, $columns, "mediaserver_libraries must have {$expected} column.");
        }

        // Composite (connection_id, remote_library_id) primary key. The grain the gate needs.
        $pk = [];
        $info = $sqlite->query('PRAGMA table_info(mediaserver_libraries)');
        self::assertNotFalse($info);
        while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{name: string, pk: int} $row */
            if ((int) $row['pk'] > 0) {
                $pk[(int) $row['pk']] = $row['name'];
            }
        }
        ksort($pk);
        self::assertSame(['connection_id', 'remote_library_id'], array_values($pk));

        $sqlite->close();
    }

    /**
     * Every satellite table carries the `service` discriminator with no CHECK, so a new
     * media server needs no table rebuild (docs/MEDIA_SERVERS.md "The satellite tables").
     */
    public function testEveryMediaserverSatelliteCarriesAnUncheckedServiceColumn(): void
    {
        $sqlite = $this->createDatabaseConnection();

        $this->createSchemaMigrator()->migrate();

        $tables = [
            'mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries',
            'mediaserver_files', 'mediaserver_libraries', 'mediaserver_labels',
            'mediaserver_collections',
        ];
        foreach ($tables as $table) {
            self::assertContains('service', $this->columnNames($sqlite, $table), "{$table} must carry the service discriminator.");

            $sql = $sqlite->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = '{$table}'");
            self::assertIsString($sql);
            self::assertStringNotContainsString('CHECK', $sql, "{$table}.service must not be CHECK-constrained.");
        }

        // And none of the seven pre-v52 tables survives.
        $remaining = $this->tableNames($sqlite);
        foreach ([
            'plex_titles', 'plex_volumes', 'plex_entries', 'plex_files',
            'plex_sections', 'plex_labels', 'plex_collections',
        ] as $legacy) {
            self::assertNotContains($legacy, $remaining, "{$legacy} must not exist.");
        }

        $sqlite->close();
    }

    public function testMigrateDropsSectionTitleButKeepsLibraryTypeOnMediaserverSatellites(): void
    {
        $sqlite = $this->createDatabaseConnection();

        $this->createSchemaMigrator()->migrate();

        // section_title was normalized onto mediaserver_libraries (SCHEMA_VERSION 18) and
        // never came back under the v52 vocabulary either.
        self::assertNotContains('section_title', $this->columnNames($sqlite, 'mediaserver_titles'), 'mediaserver_titles.section_title must be dropped.');
        self::assertNotContains('section_title', $this->columnNames($sqlite, 'mediaserver_files'), 'mediaserver_files.section_title must be dropped.');
        // library_type (was section_type) stays on mediaserver_titles. It is the
        // winning-row ORDER BY key.
        self::assertContains('library_type', $this->columnNames($sqlite, 'mediaserver_titles'), 'mediaserver_titles.library_type must be kept.');
        // remote_library_id (was section_id, the key into mediaserver_libraries) stays on both.
        self::assertContains('remote_library_id', $this->columnNames($sqlite, 'mediaserver_titles'));
        self::assertContains('remote_library_id', $this->columnNames($sqlite, 'mediaserver_files'));

        $sqlite->close();
    }

    public function testSecondMigrateSkipsDdlWhenVersionIsCurrent(): void
    {
        $sqlite = $this->createDatabaseConnection();
        $migrator = $this->createSchemaMigrator();

        // First run builds the schema and stamps the version.
        $migrator->migrate();
        self::assertContains('media_titles', $this->tableNames($sqlite));

        // Drop a table the DDL would normally (re)create. Because the header version
        // is now current, the second migrate() must SKIP the entire DDL block and
        // therefore NOT recreate it. Proving the gate short-circuits rather than
        // merely relying on CREATE ... IF NOT EXISTS idempotency.
        self::assertTrue($sqlite->exec('DROP TABLE media_titles'));

        $migrator->migrate();

        self::assertNotContains(
            'media_titles',
            $this->tableNames($sqlite),
            'migrate() must skip DDL when PRAGMA user_version is already current.',
        );
        $sqlite->close();
    }

    /**
     * `isPending()` is the pre-flight the web tier consults to decide whether to hand
     * the migration to a detached runner *before* committing to run it inline. So it
     * has to answer the same three questions `migrate()` does, without doing any of the
     * work. It had no test at all.
     *
     * The four cases are the four outcomes, and the two boundaries are asserted exactly:
     * `MIN_SUPPORTED_VERSION` itself is migratable, and one below it is not. Kills
     * `241:GreaterThanOrEqualTo`, with `>`, a database sitting precisely on the floor
     * reports nothing to do and then gets migrated anyway by the caller behind it.
     */
    public function testIsPendingAnswersTheThreeSchemaGateQuestions(): void
    {
        $freshDb = $this->createMainDatabase();
        $sqlite = $freshDb->getDb();
        // The floor is private by design, so reflection is the minimum tool to read it.
        $floor = (new \ReflectionClass(SchemaMigrator::class))->getConstant('MIN_SUPPORTED_VERSION');
        self::assertIsInt($floor);

        // 1. A brand-new, tableless database is not "pending": it is created outright,
        // not migrated, so nothing should be handed to a runner.
        self::assertFalse($this->createSchemaMigratorFor($freshDb)->isPending());

        // 2. A populated database below the floor is not pending either. There is no
        // path from below MIN_SUPPORTED_VERSION, so it must not be queued as work.
        $this->seedLegacyPreSplitSchema($sqlite);
        self::assertSame(0, (int) $sqlite->querySingle('PRAGMA user_version'));
        self::assertFalse($this->createSchemaMigratorFor($freshDb)->isPending(), 'a too-old database is not pending work');

        // 3. Exactly on the floor: the oldest version there IS a path from.
        self::assertTrue($sqlite->exec('PRAGMA user_version = ' . $floor));
        self::assertTrue($this->createSchemaMigratorFor($freshDb)->isPending(), 'MIN_SUPPORTED_VERSION itself is migratable');

        // …and one step below it is not.
        self::assertTrue($sqlite->exec('PRAGMA user_version = ' . ($floor - 1)));
        self::assertFalse($this->createSchemaMigratorFor($freshDb)->isPending());

        // 4. Already current: nothing to do.
        self::assertTrue($sqlite->exec('PRAGMA user_version = ' . SchemaMigrator::SCHEMA_VERSION));
        self::assertFalse($this->createSchemaMigratorFor($freshDb)->isPending());

        $sqlite->close();
    }

    public function testAZeroStampedPopulatedDatabaseHitsTheTooOldFloor(): void
    {
        $sqlite = $this->createDatabaseConnection();
        $this->seedLegacyPreSplitSchema($sqlite);

        // Exactly the archive/backups/backup_20260705_030155.db trap: a fully populated
        // database whose header still reads user_version = 0. It must hit the "too old"
        // floor rather than be treated as fresh, which would stamp it current and skip every
        // step, and it must not be migrated. It is left untouched for a manual restore.
        self::assertSame(0, (int) $sqlite->querySingle('PRAGMA user_version'), 'Fixture must be a 0-stamped populated DB.');
        self::assertContains('media_episodes', $this->tableNames($sqlite));

        $this->createSchemaMigrator()->migrate();

        // Left unchanged: not stamped (no false "success"), the legacy table still
        // present (not migrated), and no fresh-created tables. Media_group_members would
        // exist only had the fresh or migration path run.
        self::assertSame(0, (int) $sqlite->querySingle('PRAGMA user_version'), 'A too-old DB must not be stamped.');
        self::assertContains('media_episodes', $this->tableNames($sqlite), 'A too-old DB must be left unchanged (not migrated).');
        self::assertNotContains('media_group_members', $this->tableNames($sqlite), 'Neither the fresh nor the migration path may run for a too-old DB.');

        $sqlite->close();
    }

    public function testAWalkLeavesNoPopulatedTableWithoutStatistics(): void
    {
        $sqlite = $this->createDatabaseConnection();
        MigrationV81Fixture::load($sqlite);
        self::assertTrue($sqlite->exec("INSERT INTO libraries (name) VALUES ('Movies'), ('Series')"));
        self::assertTrue($sqlite->exec('ANALYZE'));
        self::assertGreaterThan(0, $sqlite->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'libraries'"));

        // V89 rebuilds libraries, which drops its sqlite_stat1 rows.
        $this->createSchemaMigrator()->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $sqlite->querySingle('PRAGMA user_version'));
        $withoutStatistics = [];
        foreach ($this->tableNames($sqlite) as $table) {
            $quoted = '"' . str_replace('"', '""', $table) . '"';
            if (!str_starts_with($table, 'sqlite_')
                && (int) $sqlite->querySingle("SELECT COUNT(*) FROM {$quoted}") > 0
                && (int) $sqlite->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = '{$table}'") === 0) {
                $withoutStatistics[] = $table;
            }
        }
        self::assertContains('libraries', $this->tableNames($sqlite));
        self::assertSame([], $withoutStatistics);
        self::assertSame(0, $sqlite->querySingle('SELECT COUNT(*) FROM sqlite_stat1 WHERE CAST(stat AS INTEGER) = 0'), 'a walk keeps no zero count');

        $sqlite->close();
    }

    /**
     * The fresh build analyzes `media_files` while it is empty, which writes a zero count for
     * every partial index. The first scan would plan as if the table stayed empty.
     */
    public function testAFreshDatabaseKeepsNoZeroCountStatistics(): void
    {
        $sqlite = $this->createDatabaseConnection();
        $this->createSchemaMigrator()->migrate();

        $present = (int) $sqlite->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'");
        $zero = $present === 0 ? 0 : $sqlite->querySingle('SELECT COUNT(*) FROM sqlite_stat1 WHERE CAST(stat AS INTEGER) = 0');
        self::assertSame(0, $zero);
        $sqlite->close();
    }

    public function testAnUpgradeFromBelowV113WithASeriesLibraryOwesTheTvMazeIdsToIt(): void
    {
        $sqlite = $this->createDatabaseConnection();
        MigrationV81Fixture::load($sqlite);
        self::assertTrue($sqlite->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies'), (2, 'TV'), (3, 'Old TV')"));
        self::assertTrue($sqlite->exec("UPDATE libraries SET is_deleted = 1 WHERE id = 3"));
        self::assertTrue($sqlite->exec(
            "INSERT INTO library_paths (library_id, path, media_type) VALUES
                (1, '/media/movies', 'movie'), (2, '/media/tv', 'series'), (3, '/media/old-tv', 'series')",
        ));

        $this->createSchemaMigrator()->migrate();

        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $sqlite->querySingle('PRAGMA user_version'));
        $owed = $this->owedRefreshRows($sqlite);
        self::assertSame('[2]', $owed['refresh.tvmaze_ids'] ?? null, 'Only the live series library owes the TVmaze IDs.');
        self::assertSame('[1,2]', $owed['refresh.media_manager_details'] ?? null);
        self::assertSame('[1,2]', $owed['refresh.satellite_details'] ?? null);
        self::assertNotNull($sqlite->querySingle("SELECT raised_at FROM notices WHERE notice_key = 'refresh.tvmaze_ids'"));

        $sqlite->close();
    }

    public function testAnUpgradeWithNoSeriesLibraryOwesNoTvMazeIds(): void
    {
        $sqlite = $this->createDatabaseConnection();
        MigrationV81Fixture::load($sqlite);
        self::assertTrue($sqlite->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies')"));
        self::assertTrue($sqlite->exec("INSERT INTO library_paths (library_id, path, media_type) VALUES (1, '/media/movies', 'movie')"));

        $this->createSchemaMigrator()->migrate();

        $owed = $this->owedRefreshRows($sqlite);
        self::assertArrayNotHasKey('refresh.tvmaze_ids', $owed);
        self::assertSame('[1]', $owed['refresh.media_manager_details'] ?? null, 'The walk recorded the other declarations.');

        $sqlite->close();
    }

    public function testAnUpgradeWithNoLibraryOwesNothing(): void
    {
        $sqlite = $this->createDatabaseConnection();
        MigrationV81Fixture::load($sqlite);

        $this->createSchemaMigrator()->migrate();

        self::assertSame([], $this->owedRefreshRows($sqlite));
        self::assertNull($this->starterPresetsMarker($sqlite), 'An upgrade never asks for the starter presets.');

        $sqlite->close();
    }

    public function testAFreshDatabaseOwesNothing(): void
    {
        $sqlite = $this->createDatabaseConnection();

        $this->createSchemaMigrator()->migrate();

        self::assertContains('notices', $this->tableNames($sqlite));
        self::assertSame([], $this->owedRefreshRows($sqlite));
        self::assertSame('1', $this->starterPresetsMarker($sqlite), 'A new install asks for the starter presets.');

        $sqlite->close();
    }

    /** The starter presets marker the fresh build leaves, or null when there is none. */
    private function starterPresetsMarker(SqliteConnection $sqlite): ?string
    {
        $value = $sqlite->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = '" . SchemaMigrator::STARTER_PRESETS_PENDING_KEY . "'");

        return $value === null ? null : Cast::toString($value);
    }

    /** @return array<string, string|null> notice key to payload, of every `refresh.` row */
    private function owedRefreshRows(SqliteConnection $sqlite): array
    {
        $result = $sqlite->query("SELECT notice_key, payload_json FROM notices WHERE notice_key LIKE 'refresh.%'");
        self::assertNotFalse($result);

        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{notice_key: string, payload_json: string|null} $row */
            $rows[$row['notice_key']] = $row['payload_json'];
        }

        return $rows;
    }

    /**
     * Builds a legacy, pre-split DB shape: a media_episodes table (using the old
     * air_date_utc column so the legacy rename runs first), a media_items table
     * with media_episode_id, and media_titles the FKs can resolve against. Seeds a
     * NULL-season episode and a movie item with a NULL episode link.
     */
    private function seedLegacyPreSplitSchema(SqliteConnection $sqlite): void
    {
        self::assertTrue($sqlite->exec(
            'CREATE TABLE media_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                servarr_title_id INTEGER, servarr_tags TEXT, title TEXT, title_normalized TEXT,
                title_path TEXT NOT NULL UNIQUE, release_date TEXT, release_year INTEGER,
                original_language TEXT, status TEXT, runtime INTEGER, tvdb_id INTEGER, tmdb_id INTEGER,
                imdb_id TEXT, title_slug TEXT, certification TEXT, genres TEXT, servarr_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            )',
        ));
        self::assertTrue($sqlite->exec(
            'CREATE TABLE media_episodes (
                id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL,
                servarr_episode_id INTEGER, season INTEGER, episode INTEGER, name TEXT, runtime INTEGER,
                air_date_utc TEXT, servarr_updated_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            )',
        ));
        self::assertTrue($sqlite->exec(
            'CREATE TABLE media_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, media_episode_id INTEGER,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL, processing_enabled INTEGER NOT NULL DEFAULT 1
            )',
        ));

        $now = '2026-07-10 00:00:00';
        foreach ([[100, '/lib/Show'], [200, '/lib/Show2'], [300, '/lib/Movie']] as [$tid, $path]) {
            self::assertTrue($sqlite->exec(
                "INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES ({$tid}, 'T{$tid}', '{$path}', '{$now}', '{$now}')",
            ));
        }

        // Episodes: two under season 1, one NULL-season, one under a second title.
        self::assertTrue($sqlite->exec("INSERT INTO media_episodes (id, media_title_id, season, episode, name, air_date_utc, created_at, updated_at) VALUES (880985, 100, 1, 1, 'E1', '2008-01-20', '{$now}', '{$now}')"));
        self::assertTrue($sqlite->exec("INSERT INTO media_episodes (id, media_title_id, season, episode, name, created_at, updated_at) VALUES (880986, 100, 1, 2, 'E2', '{$now}', '{$now}')"));
        self::assertTrue($sqlite->exec("INSERT INTO media_episodes (id, media_title_id, season, episode, name, created_at, updated_at) VALUES (880987, 100, NULL, NULL, 'Ungrouped', '{$now}', '{$now}')"));
        self::assertTrue($sqlite->exec("INSERT INTO media_episodes (id, media_title_id, season, episode, name, created_at, updated_at) VALUES (880988, 200, 2, 3, 'E3', '{$now}', '{$now}')"));

        // One item per episode, plus a movie item with a NULL episode link.
        foreach ([[100, 880985], [100, 880986], [100, 880987], [200, 880988]] as [$tid, $eid]) {
            self::assertTrue($sqlite->exec("INSERT INTO media_items (media_title_id, media_episode_id, created_at, updated_at, processing_enabled) VALUES ({$tid}, {$eid}, '{$now}', '{$now}', 1)"));
        }
        self::assertTrue($sqlite->exec("INSERT INTO media_items (media_title_id, media_episode_id, created_at, updated_at, processing_enabled) VALUES (300, NULL, '{$now}', '{$now}', 1)"));
    }

    /**
     * @return list<string>
     */
    private function tableNames(SqliteConnection $sqlite): array
    {
        $result = $sqlite->query("SELECT name FROM sqlite_master WHERE type = 'table'");
        self::assertNotFalse($result);

        $names = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{name: string} $row */
            $names[] = $row['name'];
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function columnNames(SqliteConnection $sqlite, string $table): array
    {
        $result = $sqlite->query(sprintf('PRAGMA table_info(%s)', $table));
        self::assertNotFalse($result);

        $columns = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{name: string} $row */
            $columns[] = $row['name'];
        }

        return $columns;
    }

    private function createSchemaMigrator(): SchemaMigrator
    {
        return $this->createSchemaMigratorFor($this->createMainDatabase());
    }

    private function createSchemaMigratorFor(MainDatabase $mainDatabase): SchemaMigrator
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        return new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $mainDatabase, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock());
    }

    private function createMediaFileLifecycleRepository(): MediaFileLifecycleRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileLifecycleRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $this->createWriteTransaction($mainDatabase, $logger, $runnerFactory),
            new MediaFileRepository($mainDatabase, $logger, $runnerFactory),
        );
    }

    /**
     * Every commit bumps FIELD_POPULATION; a mock whose bump() always succeeds is
     * enough here (the bump behavior is pinned by MediaWriteTransactionTest).
     */
    private function createWriteTransaction(MainDatabase $db, LoggerInterface $logger, SqliteRunnerFactory $factory): MediaWriteTransaction
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        return new MediaWriteTransaction($db, $logger, $factory);
    }

    private function createDatabaseConnection(): SqliteConnection
    {
        return $this->createMainDatabase()->getDb();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
