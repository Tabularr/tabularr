<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Rebuilds configuration constraints and stages library statistics for runtime.db. */
final class V89ConfigurationTables implements MigrationStep
{
    public function targetVersion(): int
    {
        return 89;
    }

    public function describe(): string
    {
        return 'Rebuilding configuration tables with named constraints and canonical columns';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('app_settings', 'value_type')) {
            return Result::success('Configuration tables already rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $foreignKeys = (int) $db->querySingle('PRAGMA foreign_keys');
        $legacyAlter = (int) $db->querySingle('PRAGMA legacy_alter_table');
        $db->exec('PRAGMA foreign_keys = OFF');
        $db->exec('PRAGMA legacy_alter_table = ON');
        if (!$db->exec('BEGIN IMMEDIATE')) {
            $db->exec('PRAGMA foreign_keys = ' . $foreignKeys);
            $db->exec('PRAGMA legacy_alter_table = ' . $legacyAlter);
            return Result::databaseFailure('Could not begin configuration rebuild: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        foreach ($this->statements() as $sql) {
            if ($db->exec($sql)) {
                continue;
            }
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            $db->exec('PRAGMA foreign_keys = ' . $foreignKeys);
            $db->exec('PRAGMA legacy_alter_table = ' . $legacyAlter);
            return Result::databaseFailure('Could not rebuild configuration tables: ' . $message)->withCategory(LogCategory::forClass(self::class));
        }
        if (!$db->exec('COMMIT')) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            $db->exec('PRAGMA foreign_keys = ' . $foreignKeys);
            $db->exec('PRAGMA legacy_alter_table = ' . $legacyAlter);
            return Result::databaseFailure('Could not commit configuration rebuild: ' . $message)->withCategory(LogCategory::forClass(self::class));
        }
        $db->exec('PRAGMA foreign_keys = ' . $foreignKeys);
        $db->exec('PRAGMA legacy_alter_table = ' . $legacyAlter);

        return Result::success('Configuration tables rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<string> */
    private function statements(): array
    {
        return [
            'DROP INDEX IF EXISTS idx_library_path_media_servers_path',
            <<<'SQL'
CREATE TABLE library_statistics_staging (
    library_id INTEGER PRIMARY KEY,
    payload_json TEXT NOT NULL
)
SQL,
            'INSERT INTO library_statistics_staging SELECT id, statistics FROM libraries WHERE statistics IS NOT NULL',
            <<<'SQL'
CREATE TABLE app_settings_next (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    setting_key TEXT NOT NULL,
    setting_value TEXT NOT NULL,
    deleted_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)
SQL,
            <<<'SQL'
INSERT INTO app_settings_next (id, setting_key, setting_value, deleted_at, created_at, updated_at)
SELECT id, setting_key, setting_value,
       CASE WHEN is_deleted = 0 THEN NULL ELSE updated_at END, created_at, updated_at
FROM app_settings
WHERE setting_key NOT IN (
    'general.auto_sync_on_boot', 'general.items_per_page', 'path_nav.history_limit', 'path_nav_history',
    'ui.auto_scan_missing_files', 'ui.check_file_exists',
    'ui.remember_last_filter_settings', 'ui.remember_last_view_settings', 'file_icons'
)
SQL,
            'DROP TABLE app_settings',
            'ALTER TABLE app_settings_next RENAME TO app_settings',
            <<<'SQL'
CREATE TABLE libraries_next (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    config_key TEXT,
    name TEXT NOT NULL,
    description TEXT,
    deleted_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)
SQL,
            <<<'SQL'
INSERT INTO libraries_next (id, config_key, name, description, deleted_at, created_at, updated_at)
SELECT id, config_key, name, description,
       CASE WHEN is_deleted = 0 THEN NULL ELSE updated_at END, created_at, updated_at
FROM libraries
SQL,
            'DROP TABLE libraries',
            'ALTER TABLE libraries_next RENAME TO libraries',
            <<<'SQL'
CREATE TABLE connections_next (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    config_key TEXT NOT NULL,
    name TEXT NOT NULL,
    type TEXT NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    address TEXT NOT NULL DEFAULT '',
    port INTEGER NOT NULL DEFAULT 0,
    ssl INTEGER NOT NULL DEFAULT 0,
    base_url TEXT NOT NULL DEFAULT '',
    api_key TEXT NOT NULL DEFAULT '',
    web_url TEXT NOT NULL DEFAULT '',
    properties_json TEXT NOT NULL DEFAULT '{}',
    deleted_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)
SQL,
            <<<'SQL'
INSERT INTO connections_next
SELECT id, config_key, name, type, enabled, address, port, ssl, base_url, api_key,
       web_url, properties_json, CASE WHEN is_deleted = 0 THEN NULL ELSE updated_at END,
       created_at, updated_at
FROM connections
SQL,
            'DROP TABLE connections',
            'ALTER TABLE connections_next RENAME TO connections',
            <<<'SQL'
CREATE TABLE library_paths_next (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    library_id INTEGER NOT NULL,
    path TEXT NOT NULL,
    media_type TEXT NOT NULL DEFAULT 'unknown',
    title_depth INTEGER NOT NULL DEFAULT 1,
    media_manager_connection_id INTEGER,
    media_servers_disabled INTEGER NOT NULL DEFAULT 0,
    deleted_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(library_id) REFERENCES libraries(id),
    FOREIGN KEY(media_manager_connection_id) REFERENCES connections(id)
)
SQL,
            <<<'SQL'
INSERT INTO library_paths_next
    (id, library_id, path, media_type, title_depth, media_manager_connection_id,
     media_servers_disabled, deleted_at, created_at, updated_at)
SELECT id, library_id, path, media_type, title_depth, connection_id,
       media_servers_disabled, CASE WHEN is_deleted = 0 THEN NULL ELSE updated_at END,
       created_at, updated_at
FROM library_paths
SQL,
            'DROP TABLE library_paths',
            'ALTER TABLE library_paths_next RENAME TO library_paths',
            <<<'SQL'
CREATE TABLE api_tokens_next (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    label TEXT NOT NULL,
    token TEXT NOT NULL,
    scopes TEXT NOT NULL DEFAULT '',
    path_mappings_json TEXT NOT NULL DEFAULT '',
    revoked_at TEXT,
    last_used_at TEXT,
    expires_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)
SQL,
            <<<'SQL'
INSERT INTO api_tokens_next
    (id, label, token, scopes, path_mappings_json, revoked_at, last_used_at, expires_at, created_at, updated_at)
SELECT id, label, token, scopes, path_mappings, revoked_at, last_used_at, expires_at, created_at, updated_at
FROM api_tokens
SQL,
            'DROP TABLE api_tokens',
            'ALTER TABLE api_tokens_next RENAME TO api_tokens',
            <<<'SQL'
CREATE TABLE tag_mappings_next (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider TEXT NOT NULL,
    direction TEXT NOT NULL,
    connection_id INTEGER,
    remote_key TEXT NOT NULL,
    remote_label TEXT NOT NULL DEFAULT '',
    tag_id INTEGER NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (connection_id) REFERENCES connections(id),
    FOREIGN KEY (tag_id) REFERENCES tags(id)
)
SQL,
            'INSERT INTO tag_mappings_next SELECT * FROM tag_mappings',
            'DROP TABLE tag_mappings',
            'ALTER TABLE tag_mappings_next RENAME TO tag_mappings',
            'ALTER TABLE system_backups RENAME COLUMN config_ini TO config_json',
        ];
    }
}
