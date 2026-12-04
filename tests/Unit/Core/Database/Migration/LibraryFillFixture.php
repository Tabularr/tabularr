<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Assert;

/**
 * The main tables the library fill seeds read, with two libraries and three connections.
 *
 * Movies at `/m` names Plex (1) and Jellyfin (2) and is bound to Radarr (3), and Plex and
 * Radarr each hold its one title. Empty at `/e` names Plex and holds nothing.
 */
final class LibraryFillFixture
{
    public static function create(SqliteConnection $main): void
    {
        foreach ([
            "CREATE TABLE libraries (id INTEGER PRIMARY KEY, name TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'library', deleted_at TEXT)",
            'CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, media_manager_connection_id INTEGER, deleted_at TEXT)',
            'CREATE TABLE library_path_media_servers (id INTEGER PRIMARY KEY, library_path_id INTEGER NOT NULL, connection_id INTEGER NOT NULL)',
            "CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT NOT NULL, type TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, api_key TEXT NOT NULL DEFAULT '', deleted_at TEXT)",
            'CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_path TEXT NOT NULL)',
            'CREATE TABLE mediaserver_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL)',
            'CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL)',
            'CREATE TABLE media_files (id INTEGER PRIMARY KEY, library_id INTEGER, deleted_at TEXT)',
            "INSERT INTO libraries (id, name) VALUES (1, 'Movies'), (2, 'Empty')",
            "INSERT INTO connections (id, config_key, type, api_key) VALUES (1, 'plex_main', 'plex', ''), (2, 'jf_main', 'jellyfin', ''), (3, 'radarr_main', 'radarr', 'key')",
            "INSERT INTO library_paths (id, library_id, path, media_manager_connection_id) VALUES (1, 1, '/m', 3), (2, 2, '/e', NULL)",
            'INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES (1, 1), (1, 2), (2, 1)',
            "INSERT INTO media_titles (id, title_path) VALUES (10, '/m/Ten (2020)')",
            'INSERT INTO mediaserver_titles (media_title_id, connection_id) VALUES (10, 1)',
            'INSERT INTO mediamanager_titles (media_title_id, connection_id) VALUES (10, 3)',
            'INSERT INTO media_files (id, library_id) VALUES (100, 1)',
        ] as $sql) {
            Assert::assertTrue($main->exec($sql), $sql);
        }
    }

    /**
     * Each row of the runtime fill table as library id and connection id, in order.
     *
     * @return list<array{int, int}>
     */
    public static function rows(SqliteConnection $main, string $table): array
    {
        $rows = [];
        $result = $main->query('SELECT library_id, connection_id FROM "runtime".' . $table . ' ORDER BY library_id, connection_id');
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::int($row['library_id'] ?? null), RowCast::int($row['connection_id'] ?? null)];
        }

        return $rows;
    }
}
