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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use JsonException;

/**
 * v85 to v86: the `servarr_*` satellites become the `mediamanager_*` family, discriminated
 * by a `service` column copied from `connections.type`.
 *
 * Each table is rebuilt in place, because the satellites hold 1.3 million rows on the
 * reference library and the title probes and Lidarr artist-folder cache cost a full probe
 * to rebuild. The step creates the new table, copies with `INSERT ... SELECT`, drops the old
 * table and creates the indexes, all in one `BEGIN IMMEDIATE` transaction. Remote ids become
 * TEXT. `servarr_custom_formats` keeps its name and is re-keyed by connection, and
 * `servarr_artist_folders` becomes `lidarr_artist_folders`.
 *
 * Rows the new keys cannot place are dropped, because the next Scan & Update refills them.
 * A file row takes the connection of its title's only satellite row. A tag row takes the
 * only live connection of its type. A custom format is copied to every live connection of
 * its type, which keeps `include_when_renaming`. A row whose parent no longer exists is
 * dropped too, because foreign keys are enforced on this connection.
 *
 * The saved catalog keys in `ui_presets` and `tag_definitions`, and the column-named key in
 * `libraries.statistics`, are rewritten in the same transaction, so no database holds old
 * keys over new tables. See docs/MEDIA_MANAGERS.md "The satellite tables".
 */
final class V86MediaManagerSatellites implements MigrationStep, LeavesRefreshOwed
{
    private const string CATEGORY = self::class;

    /**
     * Old catalog group key to new, from the live `BASE_GROUP_TABLES` of
     * {@see \App\MediaTable\Fields\MediaColumnReferenceCatalog} at v85.
     *
     * @var array<string, string>
     */
    private const array GROUP_MAP = [
        'servarr_title'  => 'mediamanager_title',
        'servarr_volume' => 'mediamanager_volume',
        'servarr_entry'  => 'mediamanager_entry',
        'servarr_file'   => 'mediamanager_file',
    ];

    /**
     * Per old group, the field keys whose backing column was renamed. The `runtime` entries
     * were the catalog's v35 aliases for `duration`, and a stored key is rewritten through
     * them so the aliases can go. A field absent here keeps its name under the new group.
     *
     * @var array<string, array<string, string>>
     */
    private const array FIELD_MAP = [
        'servarr_title' => [
            'servarr_title_id'  => 'remote_id',
            'title_slug'        => 'slug',
            'sort_title'        => 'title_sort',
            'servarr_added_at'  => 'remote_added_at',
            'artist_name'       => 'artist_title',
            'servarr_artist_id' => 'artist_remote_id',
            'foreign_album_id'  => 'musicbrainz_release_group_id',
            'foreign_artist_id' => 'musicbrainz_artist_id',
            'runtime'           => 'duration',
        ],
        'servarr_volume' => [],
        'servarr_entry' => [
            'servarr_entry_id'     => 'remote_id',
            'foreign_track_id'     => 'musicbrainz_track_id',
            'foreign_recording_id' => 'musicbrainz_recording_id',
            'runtime'              => 'duration',
        ],
        'servarr_file' => [
            'servarr_file_id' => 'remote_file_id',
            'date_added'      => 'remote_added_at',
        ],
    ];

    /**
     * Per old field key, the column label the builder filled in at save time and the label
     * the catalog now derives for the renamed column. A stored label is rewritten only when
     * it equals the old default, so a label the user typed survives.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array LABEL_MAP = [
        'servarr_title.servarr_title_id'  => ['Servarr Title ID', 'Remote ID'],
        'servarr_title.title_slug'        => ['Title Slug', 'Slug'],
        'servarr_title.sort_title'        => ['Sort Title', 'Title Sort'],
        'servarr_title.servarr_added_at'  => ['Servarr Added At', 'Remote Added At'],
        'servarr_title.artist_name'       => ['Artist Name', 'Artist Title'],
        'servarr_title.servarr_artist_id' => ['Servarr Artist ID', 'Artist Remote ID'],
        'servarr_title.foreign_album_id'  => ['Foreign Album ID', 'MusicBrainz Release Group ID'],
        'servarr_title.foreign_artist_id' => ['Foreign Artist ID', 'MusicBrainz Artist ID'],
        'servarr_entry.servarr_entry_id'     => ['Servarr Entry ID', 'Remote ID'],
        'servarr_entry.foreign_track_id'     => ['Foreign Track ID', 'MusicBrainz Track ID'],
        'servarr_entry.foreign_recording_id' => ['Foreign Recording ID', 'MusicBrainz Recording ID'],
        'servarr_file.servarr_file_id' => ['Servarr File ID', 'Remote File ID'],
        'servarr_file.date_added'      => ['Date Added', 'Remote Added At'],
    ];

    /** The key of `libraries.statistics` `recently_added_titles` entries that named the column. */
    private const string STATISTICS_OLD_KEY = 'servarr_title_id';

    private const string STATISTICS_NEW_KEY = 'media_manager_remote_id';

    public function targetVersion(): int
    {
        return 86;
    }

    public function describe(): string
    {
        return 'Rebuilding the servarr_* satellites as the mediamanager_* family and migrating saved catalog keys';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'media_manager_details',
                preset    : 'scan-and-update',
                mediaKinds: [],
                title     : 'Media manager details',
                benefit   : 'Restores the Sonarr, Radarr, and Lidarr files and tags the upgrade could not carry over.',
                cost      : OwedRefreshCost::Heavy,
            ),
        ];
    }

    /**
     * The v86 shape of the family, the Servarr custom formats and the Lidarr folder
     * cache: tables first, then indexes.
     * {@see \App\Core\Database\Schema\CurrentSchema::mediaManagerStatements()} holds the
     * current shape.
     *
     * @return list<string>
     */
    public static function statements(): array
    {
        return [...self::tableStatements(), ...self::indexStatements()];
    }

    /** @return list<string> */
    public static function tableStatements(): array
    {
        $service = "service TEXT NOT NULL CHECK (service IN ('sonarr','radarr','lidarr'))";

        return [
            'CREATE TABLE IF NOT EXISTS mediamanager_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                ' . $service . ',
                remote_id TEXT,
                title TEXT,
                slug TEXT,
                title_sort TEXT,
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
                sub_type TEXT,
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
            'CREATE TABLE IF NOT EXISTS mediamanager_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                ' . $service . ',
                monitored INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_volume_id) REFERENCES media_volumes(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_volume_id, connection_id)
            )',
            'CREATE TABLE IF NOT EXISTS mediamanager_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                ' . $service . ',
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
            'CREATE TABLE IF NOT EXISTS mediamanager_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                ' . $service . ',
                remote_file_id TEXT NOT NULL,
                remote_added_at TEXT,
                release_group TEXT,
                languages TEXT,
                quality_name TEXT,
                quality_source TEXT,
                quality_resolution INTEGER,
                custom_formats TEXT,
                custom_format_score INTEGER,
                quality_cutoff_not_met INTEGER NOT NULL DEFAULT 0,
                edition TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            )',
            'CREATE TABLE IF NOT EXISTS mediamanager_tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                ' . $service . ',
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_tag_id)
            )',
            // A row says the title was offered to its media manager and came back unmatched.
            // The freshness stamp says when a title was synced, and this says whether it was
            // asked about at all, which a scan interrupted before its media-manager phase
            // cannot otherwise tell apart. Only an unmatched title gets a row, and never on a
            // transport failure. See V58ServarrTitleProbes.
            'CREATE TABLE IF NOT EXISTS mediamanager_title_probes (
                media_title_id INTEGER PRIMARY KEY,
                probed_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS servarr_custom_formats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                custom_format_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                include_when_renaming INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, custom_format_id)
            )',
            // The Lidarr artist-folder resolution cache. A negative row carries the sentinel
            // artist_id = 0, because every column of a WITHOUT ROWID primary key is NOT NULL.
            // See V39ServarrArtistFolders for why the artist id is part of the key.
            'CREATE TABLE IF NOT EXISTS lidarr_artist_folders (
                connection_id INTEGER NOT NULL,
                folder_path TEXT NOT NULL,
                artist_id INTEGER NOT NULL,
                checked_at TEXT NOT NULL,
                PRIMARY KEY (connection_id, folder_path, artist_id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            ) WITHOUT ROWID',
        ];
    }

    /**
     * No index repeats a pair an inline UNIQUE already builds as a `sqlite_autoindex_*`
     * B-tree. See V56RedundantIndexRemoval.
     *
     * @return list<string>
     */
    public static function indexStatements(): array
    {
        return [
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_titles_connection ON mediamanager_titles(connection_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_titles_remote_id ON mediamanager_titles(remote_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_titles_remote_updated_at ON mediamanager_titles(remote_updated_at)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_volumes_connection ON mediamanager_volumes(connection_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_entries_connection ON mediamanager_entries(connection_id)',
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_mediamanager_files_media_file_id ON mediamanager_files(media_file_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_files_remote_file_id ON mediamanager_files(remote_file_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_tags_name ON mediamanager_tags(name)',
            // Serves the probe-progress read, the distinct fresh artist ids of one
            // connection, which the folder-path-led primary key cannot answer.
            'CREATE INDEX IF NOT EXISTS idx_lidarr_artist_folders_artist ON lidarr_artist_folders(connection_id, artist_id, checked_at)',
        ];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $applied = $this->applyInTransaction($db, $ddl, $logger);
        if ($applied->isFailure()) {
            $db->exec('ROLLBACK');
            return $applied;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('applied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function applyInTransaction(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // The old custom-format table is moved aside first, because the new one keeps its
        // name. A database that already carries the new shape has no servarr_type column
        // and is left alone.
        $legacyCustomFormats = $ddl->columnExists('servarr_custom_formats', 'servarr_type');
        if ($legacyCustomFormats
            && $db->exec('ALTER TABLE servarr_custom_formats RENAME TO servarr_custom_formats_v85') === false
        ) {
            return Result::databaseFailure('Could not move servarr_custom_formats aside: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach (self::tableStatements() as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create the mediamanager schema: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        $summary = [];
        foreach ($this->copySteps($legacyCustomFormats) as $legacyTable => $step) {
            if (!$this->tableExists($db, $legacyTable)) {
                continue;
            }
            $before = $db->querySingle('SELECT COUNT(*) FROM ' . $legacyTable);
            if (!is_int($before)) {
                return Result::databaseFailure('Could not count ' . $legacyTable . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            if ($db->exec($step['copy']) === false) {
                return Result::databaseFailure('Could not copy ' . $legacyTable . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $after = $db->querySingle('SELECT COUNT(*) FROM ' . $step['target']);
            if (!is_int($after)) {
                return Result::databaseFailure('Could not count ' . $step['target'] . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            if ($db->exec('DROP TABLE ' . $legacyTable) === false) {
                return Result::databaseFailure('Could not drop ' . $legacyTable . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $summary[] = sprintf('%s %d to %s %d', $legacyTable, $before, $step['target'], $after);
        }

        foreach (self::indexStatements() as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not index the mediamanager schema: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        foreach (['ui_presets', 'tag_definitions'] as $table) {
            $rewrite = $this->migrateStoredKeys($db, $table);
            if ($rewrite->isFailure()) {
                return $rewrite;
            }
        }

        $statistics = $this->migrateStatisticsKey($db);
        if ($statistics->isFailure()) {
            return $statistics;
        }

        if ($summary !== []) {
            $logger->info('Rebuilt the media-manager satellites: ' . implode(', ', $summary) . '.', LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Satellites rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The copy for each legacy table, keyed by the table it reads. Titles are copied before
     * files, because a file takes its connection from its title's new row.
     *
     * @return array<string, array{target: string, copy: string}>
     */
    private function copySteps(bool $legacyCustomFormats): array
    {
        $steps = [
            'servarr_titles' => [
                'target' => 'mediamanager_titles',
                'copy'   => "INSERT INTO mediamanager_titles
                    (id, media_title_id, connection_id, service, remote_id, title, slug, title_sort,
                     original_title, alternate_titles, status, year, release_date, duration,
                     tvdb_id, tmdb_id, imdb_id, certification, genres, tags, studio,
                     original_language, summary, monitored, quality_profile, rating_imdb,
                     rating_tmdb, rating_metacritic, rating_rt_critic, rating_community, sub_type,
                     artist_title, artist_remote_id, musicbrainz_release_group_id,
                     musicbrainz_artist_id, artwork_flags, remote_added_at, remote_updated_at,
                     created_at, updated_at)
                    SELECT s.id, s.media_title_id, s.connection_id, c.type,
                           CAST(s.servarr_title_id AS TEXT), s.title, s.title_slug, s.sort_title,
                           s.original_title, s.alternate_titles, s.status, s.year, s.release_date,
                           s.duration, s.tvdb_id, s.tmdb_id, s.imdb_id, s.certification, s.genres,
                           s.tags, s.studio, s.original_language, s.summary, s.monitored,
                           s.quality_profile, s.rating_imdb, s.rating_tmdb, s.rating_metacritic,
                           s.rating_rt_critic, s.rating_community, s.sub_type, s.artist_name,
                           CAST(s.servarr_artist_id AS TEXT), s.foreign_album_id,
                           s.foreign_artist_id, s.artwork_flags, s.servarr_added_at,
                           s.servarr_updated_at, s.created_at, s.updated_at
                      FROM servarr_titles s
                      JOIN connections c ON c.id = s.connection_id
                     WHERE c.type IN ('sonarr', 'radarr', 'lidarr')
                       AND EXISTS (SELECT 1 FROM media_titles mt WHERE mt.id = s.media_title_id)
                     ORDER BY s.id",
            ],
            'servarr_volumes' => [
                'target' => 'mediamanager_volumes',
                'copy'   => "INSERT INTO mediamanager_volumes
                    (id, media_volume_id, connection_id, service, monitored, created_at, updated_at)
                    SELECT s.id, s.media_volume_id, s.connection_id, c.type, s.monitored,
                           s.created_at, s.updated_at
                      FROM servarr_volumes s
                      JOIN connections c ON c.id = s.connection_id
                     WHERE c.type IN ('sonarr', 'radarr', 'lidarr')
                       AND EXISTS (SELECT 1 FROM media_volumes mv WHERE mv.id = s.media_volume_id)
                     ORDER BY s.id",
            ],
            'servarr_entries' => [
                'target' => 'mediamanager_entries',
                'copy'   => "INSERT INTO mediamanager_entries
                    (id, media_entry_id, connection_id, service, remote_id, title, release_date,
                     duration, monitored, absolute_number, summary, explicit,
                     musicbrainz_track_id, musicbrainz_recording_id, remote_updated_at,
                     created_at, updated_at)
                    SELECT s.id, s.media_entry_id, s.connection_id, c.type,
                           CAST(s.servarr_entry_id AS TEXT), s.title, s.release_date, s.duration,
                           s.monitored, s.absolute_number, s.summary, s.explicit,
                           s.foreign_track_id, s.foreign_recording_id, s.servarr_updated_at,
                           s.created_at, s.updated_at
                      FROM servarr_entries s
                      JOIN connections c ON c.id = s.connection_id
                     WHERE c.type IN ('sonarr', 'radarr', 'lidarr')
                       AND EXISTS (SELECT 1 FROM media_entries me WHERE me.id = s.media_entry_id)
                     ORDER BY s.id",
            ],
            // A file takes the connection of its title's satellite row. A title held by two
            // connections cannot say which one owns the file, so its files are dropped with
            // the files whose title has no row, and the next sync writes them per connection.
            'servarr_files' => [
                'target' => 'mediamanager_files',
                'copy'   => 'INSERT INTO mediamanager_files
                    (id, media_file_id, connection_id, service, remote_file_id, remote_added_at,
                     release_group, languages, quality_name, quality_source, quality_resolution,
                     custom_formats, custom_format_score, quality_cutoff_not_met, edition,
                     created_at, updated_at)
                    SELECT f.id, f.media_file_id, owner.connection_id, owner.service,
                           CAST(f.servarr_file_id AS TEXT), f.date_added, f.release_group,
                           f.languages, f.quality_name, f.quality_source, f.quality_resolution,
                           f.custom_formats, f.custom_format_score, f.quality_cutoff_not_met,
                           f.edition, f.created_at, f.updated_at
                      FROM servarr_files f
                      JOIN media_files mf ON mf.id = f.media_file_id
                      JOIN media_items mi ON mi.id = mf.media_item_id
                      JOIN (SELECT media_title_id, MIN(connection_id) AS connection_id,
                                   MIN(service) AS service
                              FROM mediamanager_titles
                             GROUP BY media_title_id
                            HAVING COUNT(*) = 1) owner ON owner.media_title_id = mi.media_title_id
                     ORDER BY f.id',
            ],
            // A tag row takes the only live connection of its type. A type with none or with
            // several cannot say which instance the id belongs to, and the next tag sync
            // writes those rows per connection.
            'servarr_tags' => [
                'target' => 'mediamanager_tags',
                'copy'   => 'INSERT INTO mediamanager_tags (id, connection_id, service, remote_tag_id, name)
                    SELECT t.id, c.id, c.type, CAST(t.servarr_tag_id AS TEXT), t.name
                      FROM servarr_tags t
                      JOIN connections c ON c.type = t.servarr_type AND c.is_deleted = 0
                     WHERE (SELECT COUNT(*) FROM connections c2
                             WHERE c2.type = t.servarr_type AND c2.is_deleted = 0) = 1
                     ORDER BY t.id',
            ],
            'servarr_title_probes' => [
                'target' => 'mediamanager_title_probes',
                'copy'   => 'INSERT INTO mediamanager_title_probes (media_title_id, probed_at)
                    SELECT media_title_id, probed_at FROM servarr_title_probes ORDER BY media_title_id',
            ],
            'servarr_artist_folders' => [
                'target' => 'lidarr_artist_folders',
                'copy'   => 'INSERT INTO lidarr_artist_folders (connection_id, folder_path, artist_id, checked_at)
                    SELECT a.connection_id, a.folder_path, a.servarr_artist_id, a.checked_at
                      FROM servarr_artist_folders a
                     WHERE EXISTS (SELECT 1 FROM connections c WHERE c.id = a.connection_id)',
            ],
        ];

        if ($legacyCustomFormats) {
            // A custom format is copied to every live connection of its type. Its id means
            // the same format on each of them only until their definitions diverge, and the
            // next catalog sync prunes the ids a connection does not have.
            $steps['servarr_custom_formats_v85'] = [
                'target' => 'servarr_custom_formats',
                'copy'   => 'INSERT INTO servarr_custom_formats
                    (connection_id, custom_format_id, name, include_when_renaming)
                    SELECT c.id, f.servarr_custom_format_id, f.name, f.include_when_renaming
                      FROM servarr_custom_formats_v85 f
                      JOIN connections c ON c.type = f.servarr_type AND c.is_deleted = 0
                     ORDER BY f.id, c.id',
            ];
        }

        return $steps;
    }

    private function tableExists(SqliteConnection $db, string $table): bool
    {
        $count = $db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'",
        );

        return is_int($count) && $count > 0;
    }

    /**
     * Rewrites the catalog keys inside one JSON-config store. Only rows whose payload
     * changed are written back.
     *
     * @return Result<null>
     */
    private function migrateStoredKeys(SqliteConnection $db, string $table): Result
    {
        if (!$this->tableExists($db, $table)) {
            return Result::success($table . ' absent, nothing to rewrite.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rows = $this->readJsonColumn($db, $table, 'config_json');
        if ($rows->isFailure()) {
            return $rows;
        }

        $update = $db->prepare('UPDATE ' . $table . ' SET config_json = :json WHERE id = :id');
        if ($update === false) {
            return Result::databaseFailure('Could not prepare the ' . $table . ' update: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach ($rows->getValue() as $rowId => $decoded) {
            $rewritten = $this->rewriteValue($decoded);
            // The decoded values are compared rather than the encoded strings, because
            // re-encoding normalizes whitespace and would rewrite every pretty-printed row.
            if (!is_array($rewritten) || $rewritten === $decoded) {
                continue;
            }

            $update->reset();
            $rewrittenJson = Json::encodeValue($rewritten);
            if ($rewrittenJson === null) {
                return Result::invalidJsonFailure('Could not encode ' . $table . '.config_json as JSON: ' . json_last_error_msg());
            }

            $update->bindValue(':json', $rewrittenJson, SQLITE3_TEXT);
            $update->bindValue(':id', $rowId, SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $update->close();
                return Result::databaseFailure('Could not update ' . $table . ' row ' . $rowId . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $update->close();

        return Result::success($table . ' catalog keys migrated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Renames the column-named key of each `recently_added_titles` entry in
     * `libraries.statistics`, the one statistics key that names a satellite column.
     *
     * @return Result<null>
     */
    private function migrateStatisticsKey(SqliteConnection $db): Result
    {
        if (!$this->tableExists($db, 'libraries')) {
            return Result::success('libraries absent, nothing to rewrite.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rows = $this->readJsonColumn($db, 'libraries', 'statistics');
        if ($rows->isFailure()) {
            return $rows;
        }

        $update = $db->prepare('UPDATE libraries SET statistics = :json WHERE id = :id');
        if ($update === false) {
            return Result::databaseFailure('Could not prepare the libraries update: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach ($rows->getValue() as $rowId => $statistics) {
            $recent = $statistics['recently_added_titles'] ?? null;
            if (!is_array($recent)) {
                continue;
            }

            $changed = false;
            foreach ($recent as $index => $entry) {
                if (!is_array($entry) || !array_key_exists(self::STATISTICS_OLD_KEY, $entry)) {
                    continue;
                }
                $renamed = [];
                foreach ($entry as $key => $value) {
                    $renamed[$key === self::STATISTICS_OLD_KEY ? self::STATISTICS_NEW_KEY : $key] = $value;
                }
                $recent[$index] = $renamed;
                $changed = true;
            }
            if (!$changed) {
                continue;
            }
            $statistics['recently_added_titles'] = $recent;

            $encoded = json_encode($statistics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                $update->close();
                return Result::invalidJsonFailure('Could not encode the statistics of library ' . $rowId . '.')->withCategory(LogCategory::forClass(self::CATEGORY));
            }

            $update->reset();
            $update->bindValue(':json', $encoded, SQLITE3_TEXT);
            $update->bindValue(':id', $rowId, SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $update->close();
                return Result::databaseFailure('Could not update library ' . $rowId . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $update->close();

        return Result::success('Statistics key migrated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Reads one JSON column of every row, keyed by row id. A blank or malformed value is
     * skipped rather than failing the step, because it carries no key to rewrite.
     *
     * @return Result<array<int, array<mixed>>>
     */
    private function readJsonColumn(SqliteConnection $db, string $table, string $column): Result
    {
        $rowsJson = $db->querySingle(
            "SELECT COALESCE(json_group_array(json_object('id', id, 'value', " . $column . ')), \'[]\') FROM ' . $table,
        );
        if (!is_string($rowsJson) || !json_validate($rowsJson)) {
            return Result::databaseFailure('Could not read ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        try {
            $rows = json_decode($rowsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return Result::invalidJsonFailure('Could not decode ' . $table . ' rows: ' . $exception->getMessage())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!is_array($rows)) {
            return Result::invalidJsonFailure($table . ' rows did not decode to an array.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $decodedById = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $json = RowCast::string($row['value'] ?? null);
            if ($json === '' || !json_validate($json)) {
                continue;
            }
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $decodedById[RowCast::int($row['id'] ?? null)] = $decoded;
            }
        }

        /** @var Result<array<int, array<mixed>>> */
        return Result::successWithArray($decodedById, 'Rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Maps one old `group.field` key to its new spelling, or null when the key names no
     * old media-manager group.
     */
    public static function mapKey(string $key): ?string
    {
        $parts = explode('.', $key, 2);
        if (count($parts) !== 2 || !isset(self::GROUP_MAP[$parts[0]])) {
            return null;
        }

        return self::GROUP_MAP[$parts[0]] . '.' . (self::FIELD_MAP[$parts[0]][$parts[1]] ?? $parts[1]);
    }

    /**
     * The label the catalog now derives for a renamed key, when the stored label equals the
     * default it replaced, and null otherwise.
     */
    public static function mapLabel(string $oldKey, string $label): ?string
    {
        $pair = self::LABEL_MAP[$oldKey] ?? null;

        return $pair !== null && $pair[0] === $label ? $pair[1] : null;
    }

    /**
     * Recursively rewrites every key spelling the config payloads use: the flat
     * `"group.field"` string of a column list, the `{source, field}` object of a filter,
     * style or comparison rule, and a bare group key under `source` or `group`. A bare
     * group or field string passes through {@see mapKey()} unchanged, because it has no dot.
     */
    private function rewriteValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::mapKey($value) ?? $value;
        }
        if (!is_array($value)) {
            return $value;
        }

        // Read before the child pass rewrites the key string in place, because the label
        // rewrite below applies only to the entry whose key was renamed.
        $oldKey = isset($value['key']) && is_string($value['key']) ? $value['key'] : null;

        foreach ($value as $key => $child) {
            $value[$key] = $this->rewriteValue($child);
        }

        if ($oldKey !== null && isset($value['label']) && is_string($value['label'])) {
            $value['label'] = self::mapLabel($oldKey, $value['label']) ?? $value['label'];
        }

        if (isset($value['group']) && is_string($value['group'])) {
            $value['group'] = self::GROUP_MAP[$value['group']] ?? $value['group'];
        }

        if (!isset($value['source']) || !is_string($value['source']) || !isset(self::GROUP_MAP[$value['source']])) {
            return $value;
        }

        $oldSource = $value['source'];
        $value['source'] = self::GROUP_MAP[$oldSource];
        if (isset($value['field']) && is_string($value['field'])) {
            $value['field'] = self::FIELD_MAP[$oldSource][$value['field']] ?? $value['field'];
        }

        return $value;
    }
}
