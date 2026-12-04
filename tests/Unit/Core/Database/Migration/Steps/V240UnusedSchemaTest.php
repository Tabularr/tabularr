<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V240UnusedSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V240 drops two columns and six indexes no reader uses and keeps every row. Of the settings rows
 * it deletes the keys no code names, and a retired key only once its migration marked it deleted.
 */
final class V240UnusedSchemaTest extends TestCase
{
    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function apply(): void
    {
        $result = (new V240UnusedSchema())->apply($this->db, $this->ddl, $this->logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testTheColumnsGoAndEveryRowStays(): void
    {
        self::assertSame(240, (new V240UnusedSchema())->targetVersion());
        self::assertTrue($this->db->exec("CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, kind TEXT NOT NULL,
                processing_enabled INTEGER NOT NULL DEFAULT 1, extra_key TEXT);
            INSERT INTO media_items VALUES (1, 7, 'title', 1, NULL), (2, 7, 'extra', 0, 'Trailer');
            CREATE TABLE ui_presets (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL, is_hidden INTEGER NOT NULL DEFAULT 0,
                is_default INTEGER NOT NULL DEFAULT 0, config_json TEXT NOT NULL DEFAULT '[]', uid TEXT);
            CREATE INDEX idx_ui_presets_kind_default ON ui_presets(kind, is_default);
            CREATE INDEX idx_ui_presets_kind_hidden ON ui_presets(kind, is_hidden);
            INSERT INTO ui_presets VALUES (4, 'filter', 'Big files', 1, 1, '{\"rules\":[]}', 'a1')"));
        self::assertTrue($this->db->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT UNIQUE, setting_value TEXT, deleted_at TEXT)'));
        self::assertTrue($this->db->exec('CREATE TABLE schedules (id INTEGER PRIMARY KEY, enabled INTEGER, next_due_at TEXT);
            CREATE INDEX idx_schedules_enabled_due ON schedules(enabled, next_due_at);
            CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, ip TEXT, kind TEXT, attempted_at TEXT);
            CREATE INDEX idx_login_attempts_ip_time ON login_attempts(ip, attempted_at);
            CREATE INDEX idx_login_attempts_kind_ip_time ON login_attempts(kind, ip, attempted_at);
            CREATE TABLE mediamanager_tags (id INTEGER PRIMARY KEY, name TEXT);
            CREATE INDEX idx_mediamanager_tags_name ON mediamanager_tags(name);
            CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, remote_updated_at TEXT);
            CREATE INDEX idx_mediamanager_titles_remote_updated_at ON mediamanager_titles(remote_updated_at);
            CREATE TABLE mediainfo_audio_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, stream_order INTEGER);
            CREATE INDEX idx_mediainfo_audio_tracks_media_file_id ON mediainfo_audio_tracks(media_file_id);
            CREATE INDEX idx_mediainfo_audio_tracks_media_file_stream_order ON mediainfo_audio_tracks(media_file_id, stream_order, id)'));

        $this->apply();
        $this->apply();

        self::assertSame([false, false], [$this->ddl->columnExists('media_items', 'processing_enabled'), $this->ddl->columnExists('ui_presets', 'is_default')]);
        self::assertSame('1:7:title:,2:7:extra:Trailer', $this->db->querySingle(
            "SELECT group_concat(id || ':' || media_title_id || ':' || kind || ':' || COALESCE(extra_key, ''), ',') FROM media_items",
        ));
        self::assertSame(['id' => 4, 'kind' => 'filter', 'name' => 'Big files', 'is_hidden' => 1, 'config_json' => '{"rules":[]}', 'uid' => 'a1'], $this->db->querySingle('SELECT * FROM ui_presets', true));
        // Each table keeps the index that serves what the dropped one was made for.
        self::assertSame(
            'idx_login_attempts_kind_ip_time,idx_mediainfo_audio_tracks_media_file_stream_order',
            $this->db->querySingle("SELECT group_concat(name) FROM (SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_%' ORDER BY name)"),
        );
    }

    public function testOnlyUnnamedAndAlreadyRetiredSettingsRowsGo(): void
    {
        self::assertTrue($this->db->exec("CREATE TABLE media_items (id INTEGER PRIMARY KEY);
            CREATE TABLE ui_presets (id INTEGER PRIMARY KEY);
            CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT UNIQUE, setting_value TEXT, deleted_at TEXT);
            INSERT INTO app_settings (setting_key, setting_value, deleted_at) VALUES
                ('task_dashboard.review_mode', 'list', NULL),
                ('ui.table_keep_rows_in_place', '1', NULL),
                ('tasks.migration.option_ownership_v1', '1', NULL),
                ('tasks.migration.pinned_metadata_task_options_v1', '1', NULL),
                ('library.scan_notify_media_servers', '1', '2026-10-01 10:00:00'),
                ('library.watch_notify_media_servers', '1', NULL),
                ('ui.media_manager_update_on_file_ops', '0', '2026-10-01 10:00:00'),
                ('ui.media_server_notify_on_file_ops', '1', '2026-10-01 10:00:00'),
                ('ui.default_filter_preset', '4', NULL),
                ('connections.migration.scan_requests_v1', '1', NULL)"));

        $this->apply();

        // A retired key its migration has not read yet stays for that migration.
        self::assertSame(
            'connections.migration.scan_requests_v1,library.watch_notify_media_servers,ui.default_filter_preset',
            $this->db->querySingle('SELECT group_concat(setting_key) FROM (SELECT setting_key FROM app_settings ORDER BY setting_key)'),
        );
    }
}
