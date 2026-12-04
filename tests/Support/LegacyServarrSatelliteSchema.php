<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;

/**
 * The eight Servarr satellite tables as they stood at v85, before
 * `V86MediaManagerSatellites` rebuilt them as the `mediamanager_*` family.
 *
 * A test that builds a synthetic old database by creating the current schema and stamping
 * `PRAGMA user_version` back is missing these tables, because `CurrentSchema` no longer
 * creates them, and the historical steps that add columns to them stall the chain. Calling
 * {@see create()} before stamping the header back restores that half of the old shape.
 * Historical migrations are never edited to accommodate test scaffolding.
 *
 * The shape is the full v85 one, because every historical step that touches these tables adds
 * its columns with `addColumnIfMissing()`. Indexes are left to the chain, and V85 drops the
 * tables with theirs.
 */
final class LegacyServarrSatelliteSchema
{
    /** Creates the v85 Servarr satellite tables if they are absent. */
    public static function create(SqliteConnection $db): void
    {
        foreach (self::statements() as $sql) {
            $db->exec($sql);
        }
    }

    /** @return list<string> */
    private static function statements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS servarr_tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                servarr_tag_id INTEGER NOT NULL,
                servarr_type TEXT NOT NULL,
                name TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS servarr_custom_formats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                servarr_custom_format_id INTEGER NOT NULL,
                servarr_type TEXT NOT NULL,
                name TEXT NOT NULL,
                include_when_renaming INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE TABLE IF NOT EXISTS servarr_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                servarr_file_id INTEGER NOT NULL,
                date_added TEXT,
                release_group TEXT,
                languages TEXT,
                quality_name TEXT,
                quality_source TEXT,
                quality_resolution INTEGER,
                custom_formats TEXT,
                custom_format_score INTEGER,
                quality_cutoff_not_met INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                edition TEXT,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id)
            )',
            'CREATE TABLE IF NOT EXISTS servarr_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                servarr_title_id INTEGER,
                title TEXT,
                title_slug TEXT,
                sort_title TEXT,
                original_title TEXT,
                alternate_titles TEXT,
                status TEXT,
                year INTEGER,
                release_date TEXT,
                duration REAL,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                certification TEXT,
                genres TEXT,
                tags TEXT,
                studio TEXT,
                original_language TEXT,
                summary TEXT,
                monitored INTEGER,
                quality_profile TEXT,
                rating_imdb REAL,
                rating_tmdb REAL,
                rating_metacritic INTEGER,
                rating_rt_critic INTEGER,
                rating_community REAL,
                servarr_added_at TEXT,
                servarr_updated_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                sub_type TEXT,
                artist_name TEXT,
                servarr_artist_id INTEGER,
                artwork_flags INTEGER,
                foreign_album_id TEXT,
                foreign_artist_id TEXT,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_title_id, connection_id)
            )',
            'CREATE TABLE IF NOT EXISTS servarr_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                monitored INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_volume_id) REFERENCES media_volumes(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_volume_id, connection_id)
            )',
            'CREATE TABLE IF NOT EXISTS servarr_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                servarr_entry_id INTEGER,
                title TEXT,
                release_date TEXT,
                duration REAL,
                monitored INTEGER,
                absolute_number INTEGER,
                summary TEXT,
                servarr_updated_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                foreign_track_id TEXT,
                foreign_recording_id TEXT,
                explicit INTEGER,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_entry_id, connection_id)
            )',
            'CREATE TABLE IF NOT EXISTS servarr_title_probes (
                media_title_id INTEGER PRIMARY KEY,
                probed_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS servarr_artist_folders (
                connection_id INTEGER NOT NULL,
                folder_path TEXT NOT NULL,
                servarr_artist_id INTEGER NOT NULL,
                checked_at TEXT NOT NULL,
                PRIMARY KEY (connection_id, folder_path, servarr_artist_id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            ) WITHOUT ROWID',
        ];
    }
}
