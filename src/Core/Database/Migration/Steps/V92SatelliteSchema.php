<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v91 to v92: the `mediamanager_*` and `mediaserver_*` satellites drop their `service` CHECK
 * and take the schema naming standard.
 *
 * `service` stays and is validated by the writers through `ConnectionRole`, so a new service
 * needs no rebuild. The remote section id becomes `remote_library_id`, JSON columns end in
 * `_json`, Lidarr's album type keeps Lidarr's name, the never-written
 * `mediaserver_titles.deleted_at` goes, and the label and collection lookups gain their
 * foreign key to `connections`. SQLite cannot drop a CHECK in place, so each table is
 * rebuilt: create, copy, drop, rename, index, all in one `BEGIN IMMEDIATE` transaction.
 * Each table's `sqlite_stat1` rows are carried over, so the planner keeps the statistics it
 * had.
 *
 * A row whose parent no longer exists is dropped rather than failing the copy, because
 * foreign keys are enforced on this connection. The next Scan & Update refills it.
 * See docs/DATABASE.md "Schema and migrations", session 2A.
 */
final class V92SatelliteSchema implements MigrationStep, LeavesRefreshOwed
{
    private const string CATEGORY = self::class;

    /** The columns of the index named by `s.idx`, in key order, as a JSON array. */
    private const string INDEX_COLUMNS_SQL = '(SELECT json_group_array(c.name) FROM (SELECT name FROM pragma_index_info(s.idx) ORDER BY seqno) c)';

    /**
     * Per table, its new DDL under the `_v92` name, its columns as new name to the old
     * expression, the parents a row must still have, and its indexes.
     *
     * @var array<string, array{ddl: string, columns: array<string, string>, parents: array<string, string>, indexes: list<string>}>
     */
    private const array TABLES = [
        'mediamanager_titles' => [
            'ddl' => 'CREATE TABLE mediamanager_titles_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_id TEXT,
                title TEXT,
                slug TEXT,
                title_sort TEXT,
                original_title TEXT,
                alternate_titles_json TEXT,
                status TEXT,
                year INTEGER,
                release_date TEXT,
                duration REAL,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                certification TEXT,
                genres_json TEXT,
                tags_json TEXT,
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
                album_type TEXT,
                artist_title TEXT,
                artist_remote_id TEXT,
                musicbrainz_release_group_id TEXT,
                musicbrainz_artist_id TEXT,
                artwork_flags INTEGER,
                remote_added_at TEXT,
                remote_updated_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_title_id, connection_id)
            )',
            'columns' => [
                'id' => 'id', 'media_title_id' => 'media_title_id', 'connection_id' => 'connection_id',
                'service' => 'service', 'remote_id' => 'remote_id', 'title' => 'title', 'slug' => 'slug',
                'title_sort' => 'title_sort', 'original_title' => 'original_title',
                'alternate_titles_json' => 'alternate_titles', 'status' => 'status', 'year' => 'year',
                'release_date' => 'release_date', 'duration' => 'duration', 'tvdb_id' => 'tvdb_id',
                'tmdb_id' => 'tmdb_id', 'imdb_id' => 'imdb_id', 'certification' => 'certification',
                'genres_json' => 'genres', 'tags_json' => 'tags', 'studio' => 'studio',
                'original_language' => 'original_language', 'summary' => 'summary', 'monitored' => 'monitored',
                'quality_profile' => 'quality_profile', 'rating_imdb' => 'rating_imdb',
                'rating_tmdb' => 'rating_tmdb', 'rating_metacritic' => 'rating_metacritic',
                'rating_rt_critic' => 'rating_rt_critic', 'rating_community' => 'rating_community',
                'album_type' => 'sub_type', 'artist_title' => 'artist_title',
                'artist_remote_id' => 'artist_remote_id',
                'musicbrainz_release_group_id' => 'musicbrainz_release_group_id',
                'musicbrainz_artist_id' => 'musicbrainz_artist_id', 'artwork_flags' => 'artwork_flags',
                'remote_added_at' => 'remote_added_at', 'remote_updated_at' => 'remote_updated_at',
                'created_at' => 'created_at', 'updated_at' => 'updated_at',
            ],
            'parents' => ['media_title_id' => 'media_titles', 'connection_id' => 'connections'],
            'indexes' => [
                'CREATE INDEX idx_mediamanager_titles_connection ON mediamanager_titles(connection_id)',
                'CREATE INDEX idx_mediamanager_titles_remote_id ON mediamanager_titles(remote_id)',
                'CREATE INDEX idx_mediamanager_titles_remote_updated_at ON mediamanager_titles(remote_updated_at)',
            ],
        ],
        'mediamanager_volumes' => [
            'ddl' => 'CREATE TABLE mediamanager_volumes_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                monitored INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_volume_id) REFERENCES media_volumes(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_volume_id, connection_id)
            )',
            'columns' => [
                'id' => 'id', 'media_volume_id' => 'media_volume_id', 'connection_id' => 'connection_id',
                'service' => 'service', 'monitored' => 'monitored', 'created_at' => 'created_at',
                'updated_at' => 'updated_at',
            ],
            'parents' => ['media_volume_id' => 'media_volumes', 'connection_id' => 'connections'],
            'indexes' => [
                'CREATE INDEX idx_mediamanager_volumes_connection ON mediamanager_volumes(connection_id)',
            ],
        ],
        'mediamanager_entries' => [
            'ddl' => 'CREATE TABLE mediamanager_entries_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_id TEXT,
                title TEXT,
                release_date TEXT,
                duration REAL,
                monitored INTEGER,
                absolute_number INTEGER,
                summary TEXT,
                explicit INTEGER,
                musicbrainz_track_id TEXT,
                musicbrainz_recording_id TEXT,
                remote_updated_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_entry_id, connection_id)
            )',
            'columns' => [
                'id' => 'id', 'media_entry_id' => 'media_entry_id', 'connection_id' => 'connection_id',
                'service' => 'service', 'remote_id' => 'remote_id', 'title' => 'title',
                'release_date' => 'release_date', 'duration' => 'duration', 'monitored' => 'monitored',
                'absolute_number' => 'absolute_number', 'summary' => 'summary', 'explicit' => 'explicit',
                'musicbrainz_track_id' => 'musicbrainz_track_id',
                'musicbrainz_recording_id' => 'musicbrainz_recording_id',
                'remote_updated_at' => 'remote_updated_at', 'created_at' => 'created_at',
                'updated_at' => 'updated_at',
            ],
            'parents' => ['media_entry_id' => 'media_entries', 'connection_id' => 'connections'],
            'indexes' => [
                'CREATE INDEX idx_mediamanager_entries_connection ON mediamanager_entries(connection_id)',
            ],
        ],
        'mediamanager_files' => [
            'ddl' => 'CREATE TABLE mediamanager_files_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_file_id TEXT NOT NULL,
                remote_added_at TEXT,
                release_group TEXT,
                languages_json TEXT,
                quality_name TEXT,
                quality_source TEXT,
                quality_resolution INTEGER,
                custom_formats_json TEXT,
                custom_format_score INTEGER,
                quality_cutoff_not_met INTEGER NOT NULL DEFAULT 0,
                edition TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            )',
            'columns' => [
                'id' => 'id', 'media_file_id' => 'media_file_id', 'connection_id' => 'connection_id',
                'service' => 'service', 'remote_file_id' => 'remote_file_id',
                'remote_added_at' => 'remote_added_at', 'release_group' => 'release_group',
                'languages_json' => 'languages', 'quality_name' => 'quality_name',
                'quality_source' => 'quality_source', 'quality_resolution' => 'quality_resolution',
                'custom_formats_json' => 'custom_formats', 'custom_format_score' => 'custom_format_score',
                'quality_cutoff_not_met' => 'quality_cutoff_not_met', 'edition' => 'edition',
                'created_at' => 'created_at', 'updated_at' => 'updated_at',
            ],
            'parents' => ['media_file_id' => 'media_files', 'connection_id' => 'connections'],
            'indexes' => [
                'CREATE UNIQUE INDEX idx_mediamanager_files_media_file_id ON mediamanager_files(media_file_id)',
                'CREATE INDEX idx_mediamanager_files_remote_file_id ON mediamanager_files(remote_file_id)',
            ],
        ],
        'mediamanager_tags' => [
            'ddl' => 'CREATE TABLE mediamanager_tags_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_tag_id)
            )',
            'columns' => [
                'id' => 'id', 'connection_id' => 'connection_id', 'service' => 'service',
                'remote_tag_id' => 'remote_tag_id', 'name' => 'name',
            ],
            'parents' => ['connection_id' => 'connections'],
            'indexes' => [
                'CREATE INDEX idx_mediamanager_tags_name ON mediamanager_tags(name)',
            ],
        ],
        'mediaserver_titles' => [
            'ddl' => 'CREATE TABLE mediaserver_titles_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_library_id TEXT, library_type TEXT,
                remote_id TEXT, guid TEXT, slug TEXT,
                tmdb_id INTEGER, tvdb_id INTEGER, imdb_id TEXT,
                title TEXT, title_sort TEXT, original_title TEXT, studio TEXT, content_rating TEXT,
                year INTEGER, originally_available_at TEXT, summary TEXT, tagline TEXT,
                rating_critic REAL, rating_audience REAL,
                rating_imdb REAL, rating_tmdb REAL, rating_rt_critic INTEGER, rating_rt_audience INTEGER,
                genres_json TEXT, labels_json TEXT, collections_json TEXT,
                leaf_count INTEGER, child_count INTEGER, has_trailer INTEGER,
                artist_title TEXT, artist_remote_id TEXT,
                artwork_flags INTEGER,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            )',
            'columns' => [
                'id' => 'id', 'media_title_id' => 'media_title_id', 'connection_id' => 'connection_id',
                'service' => 'service', 'remote_library_id' => 'library_id', 'library_type' => 'library_type',
                'remote_id' => 'remote_id', 'guid' => 'guid', 'slug' => 'slug', 'tmdb_id' => 'tmdb_id',
                'tvdb_id' => 'tvdb_id', 'imdb_id' => 'imdb_id', 'title' => 'title', 'title_sort' => 'title_sort',
                'original_title' => 'original_title', 'studio' => 'studio', 'content_rating' => 'content_rating',
                'year' => 'year', 'originally_available_at' => 'originally_available_at', 'summary' => 'summary',
                'tagline' => 'tagline', 'rating_critic' => 'rating_critic', 'rating_audience' => 'rating_audience',
                'rating_imdb' => 'rating_imdb', 'rating_tmdb' => 'rating_tmdb',
                'rating_rt_critic' => 'rating_rt_critic', 'rating_rt_audience' => 'rating_rt_audience',
                'genres_json' => 'genres', 'labels_json' => 'labels', 'collections_json' => 'collections',
                'leaf_count' => 'leaf_count', 'child_count' => 'child_count', 'has_trailer' => 'has_trailer',
                'artist_title' => 'artist_title', 'artist_remote_id' => 'artist_remote_id',
                'artwork_flags' => 'artwork_flags', 'remote_added_at' => 'remote_added_at',
                'remote_updated_at' => 'remote_updated_at', 'created_at' => 'created_at',
                'updated_at' => 'updated_at',
            ],
            'parents' => ['media_title_id' => 'media_titles', 'connection_id' => 'connections'],
            'indexes' => [
                'CREATE INDEX idx_mediaserver_titles_media_title ON mediaserver_titles(media_title_id)',
                'CREATE INDEX idx_mediaserver_titles_guid ON mediaserver_titles(guid)',
                'CREATE INDEX idx_mediaserver_titles_service ON mediaserver_titles(service)',
            ],
        ],
        'mediaserver_volumes' => [
            'ddl' => 'CREATE TABLE mediaserver_volumes_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_library_id TEXT,
                remote_id TEXT, guid TEXT,
                title TEXT, summary TEXT,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_volume_id) REFERENCES media_volumes(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            )',
            'columns' => [
                'id' => 'id', 'media_volume_id' => 'media_volume_id', 'connection_id' => 'connection_id',
                'service' => 'service', 'remote_library_id' => 'library_id', 'remote_id' => 'remote_id',
                'guid' => 'guid', 'title' => 'title', 'summary' => 'summary',
                'remote_added_at' => 'remote_added_at', 'remote_updated_at' => 'remote_updated_at',
                'created_at' => 'created_at', 'updated_at' => 'updated_at',
            ],
            'parents' => ['media_volume_id' => 'media_volumes', 'connection_id' => 'connections'],
            'indexes' => [
                'CREATE INDEX idx_mediaserver_volumes_media_volume ON mediaserver_volumes(media_volume_id)',
                'CREATE INDEX idx_mediaserver_volumes_service ON mediaserver_volumes(service)',
            ],
        ],
        'mediaserver_entries' => [
            'ddl' => 'CREATE TABLE mediaserver_entries_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_library_id TEXT,
                remote_id TEXT, guid TEXT,
                title TEXT, volume_number INTEGER, entry_number INTEGER,
                originally_available_at TEXT, rating_audience REAL, summary TEXT,
                has_intro_marker INTEGER, has_credits_marker INTEGER, chapter_source TEXT,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            )',
            'columns' => [
                'id' => 'id', 'media_entry_id' => 'media_entry_id', 'connection_id' => 'connection_id',
                'service' => 'service', 'remote_library_id' => 'library_id', 'remote_id' => 'remote_id',
                'guid' => 'guid', 'title' => 'title', 'volume_number' => 'volume_number',
                'entry_number' => 'entry_number', 'originally_available_at' => 'originally_available_at',
                'rating_audience' => 'rating_audience', 'summary' => 'summary',
                'has_intro_marker' => 'has_intro_marker', 'has_credits_marker' => 'has_credits_marker',
                'chapter_source' => 'chapter_source', 'remote_added_at' => 'remote_added_at',
                'remote_updated_at' => 'remote_updated_at', 'created_at' => 'created_at',
                'updated_at' => 'updated_at',
            ],
            'parents' => ['media_entry_id' => 'media_entries', 'connection_id' => 'connections'],
            'indexes' => [
                'CREATE INDEX idx_mediaserver_entries_media_entry ON mediaserver_entries(media_entry_id)',
                'CREATE INDEX idx_mediaserver_entries_service ON mediaserver_entries(service)',
            ],
        ],
        'mediaserver_files' => [
            'ddl' => 'CREATE TABLE mediaserver_files_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_library_id TEXT,
                remote_id TEXT, remote_media_id TEXT, remote_file_id TEXT, edition_title TEXT,
                file_exists INTEGER, file_accessible INTEGER, has_preview_thumbnails INTEGER,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_file_id)
            )',
            'columns' => [
                'id' => 'id', 'media_file_id' => 'media_file_id', 'connection_id' => 'connection_id',
                'service' => 'service', 'remote_library_id' => 'library_id', 'remote_id' => 'remote_id',
                'remote_media_id' => 'remote_media_id', 'remote_file_id' => 'remote_file_id',
                'edition_title' => 'edition_title', 'file_exists' => 'file_exists',
                'file_accessible' => 'file_accessible', 'has_preview_thumbnails' => 'has_preview_thumbnails',
                'remote_added_at' => 'remote_added_at', 'remote_updated_at' => 'remote_updated_at',
                'created_at' => 'created_at', 'updated_at' => 'updated_at',
            ],
            'parents' => ['media_file_id' => 'media_files', 'connection_id' => 'connections'],
            'indexes' => [
                'CREATE INDEX idx_mediaserver_files_media_file ON mediaserver_files(media_file_id)',
                'CREATE INDEX idx_mediaserver_files_conn_remote ON mediaserver_files(connection_id, remote_id)',
                'CREATE INDEX idx_mediaserver_files_service ON mediaserver_files(service)',
            ],
        ],
        'mediaserver_libraries' => [
            'ddl' => 'CREATE TABLE mediaserver_libraries_v92 (
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_library_id TEXT NOT NULL,
                uuid TEXT,
                title TEXT,
                library_type TEXT,
                remote_updated_at INTEGER,
                remote_scanned_at INTEGER,
                remote_content_changed_at INTEGER,
                last_walked_at TEXT NOT NULL,
                remote_saved_watermark INTEGER,
                walked_entry_total INTEGER,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                PRIMARY KEY (connection_id, remote_library_id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            )',
            'columns' => [
                'connection_id' => 'connection_id', 'service' => 'service', 'remote_library_id' => 'library_id',
                'uuid' => 'uuid', 'title' => 'title', 'library_type' => 'library_type',
                'remote_updated_at' => 'remote_updated_at', 'remote_scanned_at' => 'remote_scanned_at',
                'remote_content_changed_at' => 'remote_content_changed_at', 'last_walked_at' => 'last_walked_at',
                'remote_saved_watermark' => 'remote_saved_watermark', 'walked_entry_total' => 'walked_entry_total',
                'created_at' => 'created_at', 'updated_at' => 'updated_at',
            ],
            'parents' => ['connection_id' => 'connections'],
            'indexes' => [],
        ],
        'mediaserver_labels' => [
            'ddl' => 'CREATE TABLE mediaserver_labels_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_tag_id)
            )',
            'columns' => [
                'id' => 'id', 'connection_id' => 'connection_id', 'service' => 'service',
                'remote_tag_id' => 'remote_tag_id', 'name' => 'name',
            ],
            'parents' => ['connection_id' => 'connections'],
            'indexes' => [],
        ],
        'mediaserver_collections' => [
            'ddl' => 'CREATE TABLE mediaserver_collections_v92 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_tag_id)
            )',
            'columns' => [
                'id' => 'id', 'connection_id' => 'connection_id', 'service' => 'service',
                'remote_tag_id' => 'remote_tag_id', 'name' => 'name',
            ],
            'parents' => ['connection_id' => 'connections'],
            'indexes' => [],
        ],
    ];

    public function targetVersion(): int
    {
        return 92;
    }

    public function describe(): string
    {
        return 'Rebuilding the media manager and media server satellites without the service CHECK and with standard column names';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'satellite_details',
                preset    : 'scan-and-update',
                mediaKinds: [],
                title     : 'Media manager and media server details',
                benefit   : 'Restores the media manager and media server records the upgrade dropped.',
                cost      : OwedRefreshCost::Heavy,
            ),
        ];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // mediaserver_titles.labels_json exists only once this step has committed, because
        // every table is rebuilt in the one transaction below.
        if ($ddl->columnExists('mediaserver_titles', 'labels_json')) {
            return Result::success('Satellites already rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $statistics = $this->readStatistics($db);
        if ($statistics->isFailure()) {
            $db->exec('ROLLBACK');
            return $statistics;
        }

        $summary = [];
        foreach (self::TABLES as $table => $spec) {
            $rebuilt = $this->rebuild($db, $table, $spec);
            if ($rebuilt->isFailure()) {
                $db->exec('ROLLBACK');
                return $rebuilt;
            }
            $summary[] = $rebuilt->getValue();
        }

        $restored = $this->restoreStatistics($db, $statistics->getValue());
        if ($restored->isFailure()) {
            $db->exec('ROLLBACK');
            return $restored;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info('Rebuilt the satellites: ' . implode(', ', array_filter($summary)) . '.', LogCategory::forClass(self::CATEGORY));

        return Result::success('Satellites rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Rebuilds one table and returns its row counts, as `table before to after`.
     *
     * The sequence of an AUTOINCREMENT table is carried over, so an id the old table issued
     * and deleted is never issued again.
     *
     * @param array{ddl: string, columns: array<string, string>, parents: array<string, string>, indexes: list<string>} $spec
     * @return Result<string>
     */
    private function rebuild(SqliteConnection $db, string $table, array $spec): Result
    {
        $staging = $table . '_v92';
        $before = $db->querySingle('SELECT COUNT(*) FROM ' . $table);
        if (!is_int($before)) {
            return Result::databaseFailure('Could not count ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $sequence = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = '" . $table . "'");

        if ($db->exec($spec['ddl']) === false) {
            return Result::databaseFailure('Could not create ' . $staging . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $parents = [];
        foreach ($spec['parents'] as $column => $parentTable) {
            $parents[] = 'EXISTS (SELECT 1 FROM ' . $parentTable . ' p WHERE p.id = old.' . $column . ')';
        }
        $sources = array_map(static fn(string $expression): string => 'old.' . $expression, $spec['columns']);
        $copy = '/* plan-audit-allow */ INSERT INTO ' . $staging . ' (' . implode(', ', array_keys($spec['columns'])) . ')'
            . ' SELECT ' . implode(', ', $sources) . ' FROM ' . $table . ' old'
            . ' WHERE ' . implode(' AND ', $parents);
        if ($db->exec($copy) === false) {
            return Result::databaseFailure('Could not copy ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $after = $db->querySingle('SELECT COUNT(*) FROM ' . $staging);
        if (!is_int($after)) {
            return Result::databaseFailure('Could not count ' . $staging . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('DROP TABLE ' . $table) === false
            || $db->exec('ALTER TABLE ' . $staging . ' RENAME TO ' . $table) === false
        ) {
            return Result::databaseFailure('Could not replace ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if (is_int($sequence)) {
            $carried = $db->exec(
                "INSERT INTO sqlite_sequence (name, seq) SELECT '" . $table . "', 0"
                . " WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = '" . $table . "')",
            ) && $db->exec(
                'UPDATE sqlite_sequence SET seq = MAX(seq, ' . $sequence . ") WHERE name = '" . $table . "'",
            );
            if (!$carried) {
                return Result::databaseFailure('Could not carry the sequence of ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        foreach ($spec['indexes'] as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not index ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::successWithString(sprintf('%s %d to %d', $table, $before, $after), 'Rebuilt ' . $table . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The `sqlite_stat1` rows of the rebuilt tables, each with its index's columns spelled
     * with the new names. `DROP TABLE` deletes a table's rows, and an index with no
     * statistics can change a plan until the weekly optimize runs ANALYZE again.
     *
     * @return Result<list<array{tbl: string, idx: string|null, stat: string, columns: list<string>}>>
     */
    private function readStatistics(SqliteConnection $db): Result
    {
        if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_stat1'") !== 1) {
            return Result::successWithArray([], 'No statistics table.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rows = $this->jsonRows($db, 'SELECT s.tbl AS tbl, s.idx AS idx, s.stat AS stat, ' . self::INDEX_COLUMNS_SQL . ' AS columns'
            . ' FROM sqlite_stat1 s WHERE s.tbl IN (' . $this->tableList() . ')');
        if ($rows->isFailure()) {
            return $rows;
        }

        $statistics = [];
        foreach ($rows->getValue() as $row) {
            $table = is_string($row['tbl'] ?? null) ? $row['tbl'] : '';
            $renames = array_flip(self::TABLES[$table]['columns'] ?? []);
            $columns = [];
            foreach ($this->decodeColumns($row['columns'] ?? null) as $column) {
                $columns[] = $renames[$column] ?? $column;
            }
            $statistics[] = [
                'tbl'     => $table,
                'idx'     => is_string($row['idx'] ?? null) ? $row['idx'] : null,
                'stat'    => is_string($row['stat'] ?? null) ? $row['stat'] : '',
                'columns' => $columns,
            ];
        }

        return Result::successWithArray($statistics, 'Statistics read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Writes each row back when its index was rebuilt under the same name on the same
     * columns, and skips a row whose index changed shape.
     *
     * @param list<array{tbl: string, idx: string|null, stat: string, columns: list<string>}> $statistics
     * @return Result<null>
     */
    private function restoreStatistics(SqliteConnection $db, array $statistics): Result
    {
        if ($statistics === []) {
            return Result::success('No statistics to carry.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $indexes = $this->jsonRows($db, 'SELECT s.tbl_name AS tbl, s.name AS idx, NULL AS stat, ' . str_replace('s.idx', 's.name', self::INDEX_COLUMNS_SQL) . ' AS columns'
            . " FROM sqlite_master s WHERE s.type = 'index' AND s.tbl_name IN (" . $this->tableList() . ')');
        if ($indexes->isFailure()) {
            return $indexes;
        }
        $current = [];
        foreach ($indexes->getValue() as $row) {
            $current[(is_string($row['tbl'] ?? null) ? $row['tbl'] : '') . "\0" . (is_string($row['idx'] ?? null) ? $row['idx'] : '')] = $this->decodeColumns($row['columns'] ?? null);
        }

        if ($db->exec('DELETE FROM sqlite_stat1 WHERE tbl IN (' . $this->tableList() . ')') === false) {
            return Result::databaseFailure('Could not clear the satellite statistics: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $insert = $db->prepare('INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES (:tbl, :idx, :stat)');
        if ($insert === false) {
            return Result::databaseFailure('Could not prepare the statistics copy: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ($statistics as $row) {
            if ($row['idx'] !== null && ($current[$row['tbl'] . "\0" . $row['idx']] ?? null) !== $row['columns']) {
                continue;
            }
            $insert->reset();
            $insert->bindValue(':tbl', $row['tbl'], SQLITE3_TEXT);
            $insert->bindValue(':idx', $row['idx'], $row['idx'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->bindValue(':stat', $row['stat'], SQLITE3_TEXT);
            if ($insert->execute() === false) {
                $insert->close();
                return Result::databaseFailure('Could not copy the statistics of ' . $row['tbl'] . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $insert->close();

        return Result::success('Statistics carried.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** The rebuilt table names as a quoted SQL list. Each name is a constant of this step. */
    private function tableList(): string
    {
        return "'" . implode("', '", array_keys(self::TABLES)) . "'";
    }

    /** @return list<string> */
    private function decodeColumns(mixed $json): array
    {
        $columns = is_string($json) ? json_decode($json, true) : null;

        return is_array($columns) ? array_values(array_filter($columns, 'is_string')) : [];
    }

    /**
     * The `tbl`, `idx`, `stat` and `columns` of each row of $sql, read in one statement.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function jsonRows(SqliteConnection $db, string $sql): Result
    {
        $json = $db->querySingle("SELECT COALESCE(json_group_array(json_object('tbl', tbl, 'idx', idx, 'stat', stat, 'columns', columns)), '[]') FROM ({$sql})");
        if (!is_string($json) || !json_validate($json)) {
            return Result::databaseFailure('Could not read ' . $sql . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $rows = json_decode($json, true);
        if (!is_array($rows)) {
            return Result::invalidJsonFailure('Rows of ' . $sql . ' did not decode to a list.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        /** @var list<array<string, mixed>> $rows */
        return Result::successWithArray($rows, 'Rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
