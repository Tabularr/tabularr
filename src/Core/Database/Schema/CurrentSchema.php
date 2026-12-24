<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainConnection;
use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\ProviderYears;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteConnection;
use App\Core\Files\FileTypeService;

/**
 * The current shape of the main library database: every table, column, index and idempotent
 * seed a database must have, expressed as idempotent DDL with no historical data fixups.
 *
 * Every `*_at` column representing an instant holds a canonical naive-UTC `Y-m-d H:i:s`
 * value. Source metadata and date-only columns keep their domain-specific representations.
 *
 * The runner in {@see \App\Core\Database\Migration\SchemaMigrator} calls {@see create()} on
 * an empty database, so a fresh database is built directly to the current shape and runs no
 * historical fixup, and {@see ensure()} as the final self-heal after a legacy database has
 * been walked forward by the versioned migration steps. Both are the same idempotent
 * `CREATE ... IF NOT EXISTS` and `addColumnIfMissing` sweep, and the two names state intent
 * at the call site. This class stamps no user_version and attaches no sibling database,
 * because the runner owns both.
 *
 * A schema change is mirrored in two places, here so fresh databases get it and in a new
 * versioned `V{n}` migration step so migrated databases get it.
 * {@see \Tests\Integration\Core\Database\Migration\SchemaConvergenceTest} fails if the two
 * drift.
 */
final class CurrentSchema
{
    /**
     * What each run was given to work on: its list of files or folders, the files a folder watcher's
     * events named, and its plan. They are apart from the run's row, because SQLite writes a row whole
     * for each change of one column, and the progress of a run changes its row several times a second.
     * A run that was given none of them has no row, and the row goes with its run.
     */
    public const string JOB_INPUTS = 'CREATE TABLE IF NOT EXISTS job_inputs (
        job_id             INTEGER PRIMARY KEY,
        target_paths_json  TEXT,
        watched_files_json TEXT,
        plan_json          TEXT,
        FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
    )';

    /**
     * The entries of each run's plan, one row each, while `job_inputs.plan_json` holds the rest of the
     * plan. A run reads its entries a page at a time in the order of their path, and looks one up by its
     * path, so neither the request that launches a move of 200,000 files nor its run holds the plan
     * whole. `seq` is the entry's place in the plan, `path_key` the entry's path and `to_folder_key` the
     * folder a move or a copy puts its file into, each in the spelling the run compares paths by on its
     * computer, or null for a plan whose entries go to no folder. The rows go with their run.
     */
    public const array JOB_PLAN_ENTRIES = [
        'CREATE TABLE IF NOT EXISTS job_plan_entries (
        job_id        INTEGER NOT NULL,
        seq           INTEGER NOT NULL,
        path_key      TEXT    NOT NULL,
        to_folder_key TEXT,
        entry_json    TEXT    NOT NULL,
        PRIMARY KEY (job_id, seq),
        FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
    ) WITHOUT ROWID',
        'CREATE INDEX IF NOT EXISTS idx_job_plan_entries_path ON job_plan_entries(job_id, path_key)',
        'CREATE INDEX IF NOT EXISTS idx_job_plan_entries_to_folder ON job_plan_entries(job_id, to_folder_key) WHERE to_folder_key IS NOT NULL',
    ];

    /**
     * The folders each running run takes files from or puts files into, which a library scan leaves until
     * the run is done with them. `folder_key` is the folder in the spelling every reader compares by,
     * `asked` says a library scan left the folder, and `released` that the run is done with it and the
     * scan it is owed is being queued. See docs/LIBRARY_SCAN_CONTRACT.md "A scan leaves a running move alone".
     */
    public const array JOB_HELD_FOLDERS = [
        'CREATE TABLE IF NOT EXISTS job_held_folders (
        folder_key TEXT    NOT NULL,
        job_id     INTEGER NOT NULL,
        folder     TEXT    NOT NULL,
        asked      INTEGER NOT NULL DEFAULT 0 CHECK (asked IN (0, 1)),
        released   INTEGER NOT NULL DEFAULT 0 CHECK (released IN (0, 1)),
        PRIMARY KEY (folder_key, job_id),
        FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
    ) WITHOUT ROWID',
        'CREATE INDEX IF NOT EXISTS idx_job_held_folders_job ON job_held_folders(job_id)',
    ];

    /** The columns of `jobs` that say what a run has in {@see JOB_INPUTS}, so the question reads no list and no plan. */
    public const array JOB_INPUT_MARKS = [
        'target_count' => 'INTEGER NOT NULL DEFAULT 0',
        'has_plan'     => 'INTEGER NOT NULL DEFAULT 0',
    ];

    /**
     * Orders finished runs by when they ended, for the summary endpoint's newest finished run.
     * Every finished run carries `finished_at`, a canceled one included.
     */
    public const string JOBS_FINISHED_INDEX = 'CREATE INDEX IF NOT EXISTS idx_jobs_finished ON jobs(finished_at) WHERE finished_at IS NOT NULL';

    private readonly SqliteConnection $db;

    public function __construct(
        MainConnection                $mainDatabase,
        private readonly SchemaDdlOperations $ddl,
    ) {
        $this->db = $mainDatabase->getDb();
    }

    /**
     * Builds the full current schema on a fresh (empty) database.
     *
     * The tables that {@see apply()} adds columns to are made whole first, because adding them one
     * at a time makes SQLite read the whole schema again for each, as {@see SchemaDraft} describes.
     */
    public function create(): void
    {
        foreach (SchemaDraft::wholeTables($this->ddl) as $sql) {
            /* sql-identifier: SchemaDraft::wholeTables() returns the literal DDL of apply(), as SQLite keeps it */
            $this->db->exec($sql);
        }
        $this->apply();
    }

    /**
     * Brings any database up to the current shape without touching rows. It is the same
     * work as {@see create()}, under a name that reads clearly on the runner's legacy path.
     */
    public function ensure(): void
    {
        $this->apply();
    }

    private function apply(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT,
                title_normalized TEXT,
                title_path TEXT NOT NULL,
                release_year INTEGER,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                tvmaze_id INTEGER,
                kind TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                artist TEXT,
                musicbrainz_artist_id TEXT,
                musicbrainz_release_group_id TEXT,
                musicbrainz_release_id TEXT,
                added_at INTEGER
            )',
        );

        // media_title_details holds the descriptive values the metadata merge resolves for a
        // title, and media_titles keeps its identity. See docs/MEDIA_IDENTITY.md "Identity
        // and resolved metadata". It cascades from the title, so no purge path names it.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_title_details (
                media_title_id INTEGER PRIMARY KEY,
                release_date TEXT,
                original_language TEXT,
                status TEXT,
                duration REAL,
                certification TEXT,
                genres_json TEXT,
                studio TEXT,
                rating_imdb REAL,
                rating_tmdb REAL,
                rating_rt_critic INTEGER,
                rating_rt_audience INTEGER,
                rating_metacritic INTEGER,
                release_kind TEXT,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE
            )',
        );

        $this->createTitleTagTables();

        // media_volumes holds one row per season or disc, which is the grouping level.
        // Source-neutral canonical core. See docs/MEDIA_IDENTITY.md "Identity and resolved
        // metadata". `number` is the ordinal, a season for a series and a disc for an album,
        // and NULL when a member's grouping is unknown. It is part of the durable identity
        // chain from media_titles through media_volumes and media_entries to media_items.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                number INTEGER,
                name TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id)
            )',
        );

        // media_entries holds one row per episode or track, which is the leaf.
        // Carries the descriptive data. `media_title_id` is denormalized so file-centric
        // queries keep a flat join to titles, under the invariant
        // member.media_title_id == group.media_title_id, which the repository enforces.
        // `number` is the season-relative episode or track ordinal. `absolute_number` is the
        // optional anime episode ordinal and never substitutes for it.
        //
        // The transient servarr_episode_id and servarr_updated_at staging columns are absent
        // here. The legacy baseline creates them so a pre-split database's split INSERT has
        // its target columns, then drops them, so the final shape has them gone. A fresh
        // database never runs the split and so never declares them.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                number INTEGER NOT NULL,
                absolute_number INTEGER,
                name TEXT,
                duration REAL,
                release_date TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY (media_volume_id, media_title_id)
                    REFERENCES media_volumes(id, media_title_id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id),
                UNIQUE (media_volume_id, number)
            )',
        );

        $this->db->exec(self::MEDIA_ITEMS_DDL);

        foreach (self::MEDIA_TITLE_EXTRAS_DDL as $statement) {
            $this->db->exec($statement);
        }

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_entry_items (
                media_entry_id INTEGER NOT NULL,
                media_item_id INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                position INTEGER NOT NULL DEFAULT 1 CHECK (position > 0),
                created_at TEXT NOT NULL,
                PRIMARY KEY (media_entry_id, media_item_id),
                UNIQUE (media_item_id, position),
                FOREIGN KEY (media_entry_id, media_title_id)
                    REFERENCES media_entries(id, media_title_id),
                FOREIGN KEY (media_item_id, media_title_id)
                    REFERENCES media_items(id, media_title_id)
            )',
        );

        foreach (self::MEDIA_ENTRY_ITEM_HISTORY_DDL as $statement) {
            $this->db->exec($statement);
        }

        /* sql-identifier: mediaFilesColumnSql() is this class's own literal column list */
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_files (' . $this->mediaFilesColumnSql() . ')',
        );

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS connections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT NOT NULL,
                name TEXT NOT NULL,
                type TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1,
                address TEXT NOT NULL DEFAULT \'\',
                port INTEGER NOT NULL DEFAULT 0,
                ssl INTEGER NOT NULL DEFAULT 0,
                base_url TEXT NOT NULL DEFAULT \'\',
                api_key TEXT NOT NULL DEFAULT \'\',
                web_url TEXT NOT NULL DEFAULT \'\',
                properties_json TEXT NOT NULL DEFAULT \'{}\',
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );

        foreach (self::mediaFileReleaseStatements() as $releaseSql) {
            /* sql-identifier: mediaFileReleaseStatements() returns only literal DDL */
            $this->db->exec($releaseSql);
        }

        foreach (self::libraryFileGenerationStatements() as $generationSql) {
            /* sql-identifier: libraryFileGenerationStatements() returns only literal DDL */
            $this->db->exec($generationSql);
        }

        // The media-manager satellites and Servarr custom formats. One family serves
        // Sonarr, Radarr and Lidarr, discriminated by the `service` column copied from
        // `connections.type`, with one row per canonical row per connection.
        foreach (self::mediaManagerStatements() as $mediaManagerSql) {
            /* sql-identifier: mediaManagerStatements() returns only application-owned literal DDL */
            $this->db->exec($mediaManagerSql);
        }

        // The metadata provider satellite and the matches a person confirmed. See
        // docs/METADATA_SOURCES.md "The sources".
        foreach ([...self::metadataProviderStatements(true), ...self::metadataProviderEpisodeStatements()] as $metadataProviderSql) {
            /* sql-identifier: both lists hold only application-owned literal DDL */
            $this->db->exec($metadataProviderSql);
        }
        // What the episode map works out for each provider row. See V373EpisodeMapTitles.
        $this->db->exec(self::EPISODE_MAP_TITLES);

        // The Detailed rows of a TMDB or TheTVDB title. See docs/METADATA_PROVIDERS.md "Detailed rows".
        foreach (ProviderDetailSchema::ddl() as $providerDetailSql) {
            /* sql-identifier: ProviderDetailSchema::ddl() returns only application-owned literal DDL */
            $this->db->exec($providerDetailSql);
        }

        /* sql-identifier: connectionDataClearsDdl() returns a literal */
        $this->db->exec(self::connectionDataClearsDdl());

        // Every name a source gives a title besides its main title, one row per name and per
        // source connection. See docs/MEDIA_MANAGERS.md "API versions".
        foreach (self::titleNameStatements() as $titleNameSql) {
            /* sql-identifier: titleNameStatements() returns only application-owned literal DDL */
            $this->db->exec($titleNameSql);
        }

        // What NFO files say. See docs/NFO_FILES.md "The tables".
        foreach (NfoSchema::ddl() as $nfoSql) {
            /* sql-identifier: NfoSchema::ddl() returns only application-owned literal DDL */
            $this->db->exec($nfoSql);
        }

        // The media-server satellites. See docs/MEDIA_SERVERS.md "The satellite tables". One
        // family shared by Plex, Jellyfin and Emby, discriminated by the denormalized
        // `service` column so a filter or winning-row subquery can say `service = 'plex'`
        // with no join. The column carries no CHECK, because the writers validate it and a
        // new service must not rebuild the family. The metadata is per connection and one to
        // many, because one file can belong to several libraries and so to several satellite
        // rows. Rows are keyed by (connection_id, remote_id). A satellite row exists only for
        // content the app tracks, so the canonical foreign key is NOT NULL.
        //
        // A `remote_*` name means the remote server's own value rather than the app's. A
        // remote id is TEXT because Plex issues integers and Jellyfin and Emby issue GUIDs,
        // and the two places that order or compare them CAST to INTEGER first so Plex's
        // ordering matches what the INTEGER columns gave. Those are MediaServerWinningRow and
        // MediaServerFileRepository::upsertFile.
        //
        // Columns are named semantically with no service prefix even where one service fills
        // them, as Plex alone fills guid, slug and the rating_rt_* pair.
        // docs/APP_COMPONENTS.md "Media-server satellite columns" carries the per-column
        // unit, format and populating-service contract.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediaserver_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_library_id TEXT, library_type TEXT,
                remote_id TEXT, guid TEXT, slug TEXT,
                tmdb_id INTEGER, tvdb_id INTEGER, imdb_id TEXT,
                title TEXT, title_sort TEXT, original_title TEXT, studio TEXT, content_rating TEXT,
                year INTEGER, originally_available_at TEXT, tagline TEXT,
                rating_critic REAL, rating_audience REAL,
                rating_imdb REAL, rating_tmdb REAL, rating_rt_critic INTEGER, rating_rt_audience INTEGER,
                genres_json TEXT, labels_json TEXT, collections_json TEXT,
                leaf_count INTEGER, child_count INTEGER, has_trailer INTEGER,
                artist_title TEXT, artist_remote_id TEXT,
                artwork_flags INTEGER,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                tvmaze_id INTEGER, episode_order TEXT,
                summary_id INTEGER,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            )',
        );

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediaserver_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_library_id TEXT,
                remote_id TEXT, guid TEXT,
                title TEXT,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                summary_id INTEGER,
                FOREIGN KEY(media_volume_id) REFERENCES media_volumes(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            )',
        );

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediaserver_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_library_id TEXT,
                remote_id TEXT, guid TEXT,
                title TEXT, volume_number INTEGER, entry_number INTEGER,
                originally_available_at TEXT, rating_audience REAL,
                has_intro_marker INTEGER, has_credits_marker INTEGER, chapter_source TEXT,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                summary_id INTEGER,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            )',
        );

        // One physical file, one remote_file_id holding a Plex Part id, can belong to two
        // Plex episode rows under two remote ids, as a combined S01E01-E02 file does. The row
        // is keyed UNIQUE(connection_id, remote_file_id) with a single remote_id, so the
        // lowest remote_id wins and the winner is deterministic. On a shared-file conflict
        // the upsert keeps the identity columns remote_id, remote_media_id, edition_title,
        // remote_added_at and remote_updated_at of the lower remote_id, and refreshes only
        // the file-status columns remote_library_id, media_file_id, file_exists, file_accessible and
        // has_preview_thumbnails. The conflict is Plex-only in practice, because Jellyfin
        // models a combined episode as one item with IndexNumberEnd. See
        // MediaServerFileRepository::upsertFile.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediaserver_files (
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
        );

        foreach (self::movedLineStatements() as $movedLineSql) {
            /* sql-identifier: movedLineStatements() returns only literal DDL */
            $this->db->exec($movedLineSql);
        }
        foreach (self::currentAddedDateStatements() as $addedDateSql) {
            /* sql-identifier: currentAddedDateStatements() returns only literal DDL */
            $this->db->exec($addedDateSql);
        }
        // The oldest modified time of the versions of each file's line, which File Added reads. See
        // V365FileFirstModifiedTimes.
        foreach (self::fileFirstModifiedStatements() as $sql) {
            /* sql-identifier: fileFirstModifiedStatements() returns only literal DDL */
            $this->db->exec($sql);
        }

        // The library registry, one row per (connection_id, remote_library_id). It holds the
        // plain-scan freshness gate and is the single source of a library's `title`. See
        // docs/MEDIA_SERVERS.md "How the app reads a server".
        //
        // The remote_* watermark trio is INTEGER, holding raw version stamps compared only for
        // equality, which is asymmetric with mediaserver_titles.remote_updated_at, a TEXT
        // datetime. Plex's contentChangedAt is a counter rather than a time. Jellyfin and Emby
        // fill only remote_content_changed_at, from the newest item's DateCreated.
        //
        // Three timestamps here answer three different questions, and none replaces another:
        //   - the remote_* trio says whether the server has reported a change. They are
        //     opaque stamps compared for equality, and NULL after a force pass.
        //   - last_walked_at says when the library was last seen in full. The app-scope
        //     staleness check reads it, so an incremental walk never touches it.
        //   - remote_saved_watermark says which instant an incremental walk may resume from.
        //     It is in the server's clock domain. See
        //     JellyfinFamilyApiClient::probeLibraryTotal().
        // `walked_entry_total` is the watermark's other half, and the pair is the incremental
        // baseline, because neither alone can validate a filtered walk. Both NULL means no
        // baseline, which is a walk in full.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediaserver_libraries (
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
        );

        // Tag-id to name lookups, populated by Plex. Jellyfin free-text Tags or BoxSets may
        // fill them later, which is why they carry no plex_* prefix. A label's title_count is
        // the number of titles here whose labels_json carries it (V100).
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediaserver_labels (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                title_count INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_tag_id)
            )',
        );

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediaserver_collections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_tag_id)
            )',
        );

        // The people tables. See docs/METADATA_SOURCES.md "The merge rule".
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                musicbrainz_artist_id TEXT,
                mediaserver_person_key TEXT,
                photo_url TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            )',
        );

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_title_people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                person_id INTEGER NOT NULL,
                role_kind TEXT NOT NULL,
                character_name TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(person_id) REFERENCES people(id)
            )',
        );

        // media_entry_people holds per-track credits, because the composer varies per track, and
        // the people of an episode's NFO file, whose provider_connection_id is 0.
        // Album-level credits ride on media_title_people. This is the entry grain. It
        // mirrors media_title_people plus credit_detail, the annotation parsed off a
        // "Name (instrument)" value.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_entry_people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                person_id INTEGER NOT NULL,
                role_kind TEXT NOT NULL,
                credit_detail TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                provider_connection_id INTEGER,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(person_id) REFERENCES people(id),
                UNIQUE(media_entry_id, person_id, role_kind)
            )',
        );

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediainfo_general_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                source_mtime INTEGER NOT NULL,
                source_size INTEGER NOT NULL,
                mediainfo_version TEXT,
                unique_id TEXT,
                video_count INTEGER,
                audio_count INTEGER,
                text_count INTEGER,
                image_count INTEGER,
                menu_count INTEGER,
                other_count INTEGER,
                file_extension TEXT,
                format TEXT,
                format_version TEXT,
                format_profile TEXT,
                codec_id TEXT,
                codec_id_compatible TEXT,
                file_size INTEGER,
                duration REAL,
                overall_bit_rate_mode TEXT,
                overall_bit_rate INTEGER,
                frame_rate REAL,
                frame_count INTEGER,
                stream_size INTEGER,
                header_size INTEGER,
                data_size INTEGER,
                footer_size INTEGER,
                is_streamable INTEGER,
                title TEXT,
                encoded_date TEXT,
                tagged_date TEXT,
                encoded_application TEXT,
                encoded_application_name TEXT,
                encoded_application_version TEXT,
                encoded_library TEXT,
                encoded_library_name TEXT,
                extra_json TEXT,
                misc_json TEXT,
                mediainfo_hash BLOB,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            )',
        );

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediainfo_video_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                stream_kind_order INTEGER,
                track_id INTEGER,
                unique_id TEXT,
                format TEXT,
                format_profile TEXT,
                format_level TEXT,
                format_tier TEXT,
                hdr_format TEXT,
                hdr_format_compatibility TEXT,
                hdr_format_profile TEXT,
                hdr_format_version TEXT,
                hdr_format_level TEXT,
                hdr_format_settings TEXT,
                format_settings_cabac TEXT,
                format_settings_ref_frames INTEGER,
                format_settings_slice_count INTEGER,
                codec_id TEXT,
                duration REAL,
                bit_rate INTEGER,
                width INTEGER,
                height INTEGER,
                sampled_width INTEGER,
                sampled_height INTEGER,
                pixel_aspect_ratio REAL,
                display_aspect_ratio REAL,
                rotation REAL,
                frame_rate_mode TEXT,
                frame_rate REAL,
                frame_rate_num INTEGER,
                frame_rate_den INTEGER,
                frame_count INTEGER,
                color_space TEXT,
                chroma_subsampling TEXT,
                chroma_subsampling_position TEXT,
                bit_depth INTEGER,
                compression_mode TEXT,
                scan_type TEXT,
                delay REAL,
                delay_source TEXT,
                stream_size INTEGER,
                title TEXT,
                encoded_library TEXT,
                encoded_library_name TEXT,
                encoded_library_version TEXT,
                language TEXT,
                language_normalized TEXT,
                encoded_date TEXT,
                tagged_date TEXT,
                "default" INTEGER,
                "forced" INTEGER,
                colour_range TEXT,
                colour_range_source TEXT,
                colour_description_present TEXT,
                colour_description_present_source TEXT,
                colour_primaries TEXT,
                colour_primaries_source TEXT,
                transfer_characteristics TEXT,
                transfer_characteristics_source TEXT,
                matrix_coefficients TEXT,
                matrix_coefficients_source TEXT,
                extra_json TEXT,
                misc_json TEXT,
                encoded_library_settings_id INTEGER,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            )',
        );

        // A repeated long string, such as a video track's encoder settings or an overview,
        // is stored here once and referenced by id. See {@see SharedStrings}.
        foreach (SharedStrings::DDL as $sharedStringsDdl) {
            $this->db->exec($sharedStringsDdl);
        }

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediainfo_audio_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                stream_kind_order INTEGER,
                track_id INTEGER,
                unique_id TEXT,
                format TEXT,
                format_commercial_if_any TEXT,
                format_version TEXT,
                format_profile TEXT,
                format_settings_mode TEXT,
                format_settings_sbr TEXT,
                format_settings_endianness TEXT,
                format_additional_features TEXT,
                codec_id TEXT,
                duration REAL,
                bit_rate_mode TEXT,
                bit_rate INTEGER,
                bit_rate_nominal INTEGER,
                bit_rate_maximum INTEGER,
                channels INTEGER,
                channel_positions TEXT,
                channel_layout TEXT,
                samples_per_frame INTEGER,
                sampling_rate INTEGER,
                sampling_count INTEGER,
                frame_rate REAL,
                frame_count INTEGER,
                bit_depth INTEGER,
                compression_mode TEXT,
                delay REAL,
                delay_source TEXT,
                video_delay REAL,
                stream_size INTEGER,
                title TEXT,
                encoded_library TEXT,
                language TEXT,
                language_normalized TEXT,
                service_kind TEXT,
                encoded_date TEXT,
                tagged_date TEXT,
                "default" INTEGER,
                "forced" INTEGER,
                extra_json TEXT,
                has_replay_gain INTEGER,
                misc_json TEXT,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            )',
        );

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediainfo_text_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                stream_kind_order INTEGER,
                track_id INTEGER,
                unique_id TEXT,
                format TEXT,
                codec_id TEXT,
                duration REAL,
                bit_rate INTEGER,
                frame_rate REAL,
                frame_count INTEGER,
                element_count INTEGER,
                compression_mode TEXT,
                stream_size INTEGER,
                title TEXT,
                language TEXT,
                language_normalized TEXT,
                service_kind TEXT,
                "default" INTEGER,
                "forced" INTEGER,
                extra_json TEXT,
                misc_json TEXT,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            )',
        );

        // mediainfo_music_tags holds one row per tagged file, and a row exists only when music tags do.
        // mediainfo General supports several hundred fields and music tags apply to a subset
        // of files, so a dedicated satellite keeps mediainfo_general_tracks lean and the
        // misc-popularity contract intact. A multi-value column such as performer, composer,
        // genre or isrc stores the raw joined string for display fidelity, and the split
        // values feed people and genre routing rather than this table.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS mediainfo_music_tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                album TEXT,
                album_performer TEXT,
                album_performer_sort TEXT,
                track_title TEXT,
                track_position INTEGER,
                track_position_total INTEGER,
                part_position INTEGER,
                part_position_total INTEGER,
                performer TEXT,
                performer_sort TEXT,
                composer TEXT,
                composer_sort TEXT,
                conductor TEXT,
                lyricist TEXT,
                arranger TEXT,
                producer TEXT,
                mixer TEXT,
                remixer TEXT,
                label TEXT,
                genre TEXT,
                recorded_date TEXT,
                original_released_date TEXT,
                original_year INTEGER,
                work TEXT,
                isrc TEXT,
                barcode TEXT,
                catalog_number TEXT,
                media TEXT,
                script TEXT,
                release_status TEXT,
                release_country TEXT,
                release_type TEXT,
                cover INTEGER,
                cover_type TEXT,
                cover_mime TEXT,
                musicbrainz_artist_id TEXT,
                musicbrainz_album_artist_id TEXT,
                musicbrainz_release_id TEXT,
                musicbrainz_release_group_id TEXT,
                musicbrainz_recording_id TEXT,
                musicbrainz_track_id TEXT,
                musicbrainz_work_id TEXT,
                musicbrainz_disc_id TEXT,
                musicbrainz_original_artist_id TEXT,
                musicbrainz_original_album_id TEXT,
                disc_subtitle TEXT,
                acoustid_id TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            )',
        );

        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL,
                setting_value TEXT NOT NULL,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );

        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS libraries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT,
                name TEXT NOT NULL,
                description TEXT,
                -- library or work_folder, the entry's kind.
                kind TEXT NOT NULL DEFAULT 'library' CHECK (kind IN ('library', 'work_folder')),
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );

        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS library_paths (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_id INTEGER NOT NULL,
                path TEXT NOT NULL,
                media_type TEXT NOT NULL DEFAULT 'unknown',
                title_depth INTEGER NOT NULL DEFAULT 1,
                media_manager_connection_id INTEGER,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(library_id) REFERENCES libraries(id),
                FOREIGN KEY(media_manager_connection_id) REFERENCES connections(id)
            )",
        );

        // The media servers each path names, a library path's `media_servers`. No
        // rows for a path is None. It is a join table rather than a column because `library_paths.media_manager_connection_id` is single-valued and owned by
        // Servarr, while a path can be served by Plex and Emby at the same time.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS library_path_media_servers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_path_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(library_path_id) REFERENCES library_paths(id) ON DELETE CASCADE,
                FOREIGN KEY(connection_id) REFERENCES connections(id) ON DELETE CASCADE,
                UNIQUE(library_path_id, connection_id)
            )",
        );


        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS task_presets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                preset_name TEXT NOT NULL,
                task_key TEXT NOT NULL,
                description TEXT,
                options_json TEXT NOT NULL DEFAULT '{}',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                builtin_key TEXT,
                uid TEXT
            )",
        );

        // A preset name is unique within its task. Two tasks may each hold one name.
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_task_presets_task_name ON task_presets(task_key, preset_name COLLATE NOCASE)');
        // A built-in preset's task declaration. See TaskPresetBuiltInSync.
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_task_presets_builtin_key ON task_presets(builtin_key)');
        // A preset's portable id, which a settings bundle matches on. See TaskPresetUid.
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_task_presets_uid ON task_presets(uid)');

        // jobs holds the task job metadata, which is durable and lives in the main database.
        //
        // `writer_handover` says whether the caller that launched the job had finished writing
        // the paths it named. The endpoints whose contract says so stamp it, which are a
        // media manager or script trigger and POST /api/v1/jobs with explicit target paths, and
        // WriterHandoverRegistry reads it to veto the mtime probe's recency inference for
        // exactly those paths. 0 means nobody vouched for the files, which every internal
        // launch records.
        //
        // `not_before` is the earliest a queued job may be claimed, as canonical naive-UTC
        // text. NULL means now, which every ordinary launch records. A directory webhook sets
        // it, because the file its notification was about is too fresh for the mtime probe.
        //
        // `progress_stages_json` is the run's stage checklist. NULL means the job has no
        // checklist, which is the correct answer for any task that declares no stages, and
        // the monitor's mode gate reads exactly this.
        //
        // `reviewed_at` and `review_source` say when and how a failed run was marked reviewed,
        // and both are NULL on an unreviewed run. `retry_of_job_id` names the run a retry
        // retries, and deleting that run leaves the retry with no origin.
        // `real_run_of_job_id` names the dry run a Run for Real carries out, in the same way.
        //
        // `report_unit` is what one row of the run's report stands for, `file`, `season` or
        // `title`, stamped when the run starts, and `unit_counts_json` how many of a season or
        // title run's units ended in each task monitor tab, beside the file counts in the
        // `result_*` columns. A file run keeps it NULL. See V323JobReportUnits.
        //
        // A deleted schedule leaves its jobs in the history with no schedule.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS jobs (
                id                   INTEGER PRIMARY KEY AUTOINCREMENT,
                task_key             TEXT    NOT NULL,
                status               TEXT    NOT NULL DEFAULT 'queued',
                percent              INTEGER NOT NULL DEFAULT 0,
                trigger_source       TEXT    NOT NULL DEFAULT 'manual',
                schedule_id          INTEGER,
                writer_handover      INTEGER NOT NULL DEFAULT 0,
                not_before           TEXT,
                latest_log_line      TEXT,
                progress_stages_json TEXT,
                error_message        TEXT,
                scope_file_count     INTEGER NOT NULL DEFAULT 0,
                result_total         INTEGER NOT NULL DEFAULT 0,
                result_evaluated     INTEGER NOT NULL DEFAULT 0,
                result_failed        INTEGER NOT NULL DEFAULT 0,
                result_skipped       INTEGER NOT NULL DEFAULT 0,
                result_changed       INTEGER NOT NULL DEFAULT 0,
                result_matched       INTEGER NOT NULL DEFAULT 0,
                result_would_change  INTEGER NOT NULL DEFAULT 0,
                options_json         TEXT    NOT NULL DEFAULT '{}',
                result_columns_json  TEXT,
                worker_pid           INTEGER,
                cancel_requested_at  TEXT,
                canceled_at          TEXT,
                queued_at            TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                started_at           TEXT,
                finished_at          TEXT,
                created_at           TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at           TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                deadline_reason      TEXT,
                failure_cause        TEXT,
                target_summary       TEXT,
                reviewed_at          TEXT,
                review_source        TEXT,
                retry_of_job_id      INTEGER REFERENCES jobs(id) ON DELETE SET NULL,
                current_media_file_id INTEGER,
                result_deferred      INTEGER NOT NULL DEFAULT 0,
                result_snapshot_json TEXT,
                origin               TEXT    NOT NULL DEFAULT '',
                real_run_of_job_id   INTEGER REFERENCES jobs(id) ON DELETE SET NULL,
                deadline_clock       INTEGER,
                worker_start_mark    TEXT    NOT NULL DEFAULT '',
                launcher_pid         INTEGER NOT NULL DEFAULT 0,
                launcher_start_mark  TEXT    NOT NULL DEFAULT '',
                launch_retries       INTEGER NOT NULL DEFAULT 0,
                report_unit          TEXT    NOT NULL DEFAULT 'file',
                unit_counts_json     TEXT,
                FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE SET NULL
            )",
        );

        $this->db->exec(self::JOB_INPUTS);
        foreach (self::JOB_PLAN_ENTRIES as $sql) {
            /* sql-identifier: JOB_PLAN_ENTRIES holds only literal DDL */
            $this->db->exec($sql);
        }
        foreach (self::JOB_HELD_FOLDERS as $sql) {
            /* sql-identifier: JOB_HELD_FOLDERS holds only literal DDL */
            $this->db->exec($sql);
        }

        // job_settings holds the option values a run took from a default, and which default
        // gave each one, as one JSON object per job. The task monitor and a staged output's
        // Accept read what the run used from here, because the defaults can change after the
        // run. It goes with its job.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS job_settings (
                job_id        INTEGER PRIMARY KEY,
                settings_json TEXT    NOT NULL,
                created_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
            )',
        );

        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS job_preset_snapshots (
                job_id           INTEGER NOT NULL,
                position         INTEGER NOT NULL,
                source_preset_id INTEGER,
                preset_name      TEXT NOT NULL,
                task_key         TEXT NOT NULL,
                options_json     TEXT NOT NULL,
                created_at       TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (job_id, position),
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
                FOREIGN KEY (source_preset_id) REFERENCES task_presets(id) ON DELETE SET NULL
            )",
        );
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_job_preset_snapshots_source ON job_preset_snapshots(source_preset_id, job_id)');

        // job_path_locks is the atomic per-file mutex for a task that mutates files. A lock
        // goes with its job, as the claim already treats a lock whose job is missing as free.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS job_path_locks (
                path        TEXT    NOT NULL PRIMARY KEY,
                job_id      INTEGER NOT NULL,
                worker_pid  INTEGER NOT NULL DEFAULT 0,
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
            )",
        );

        // notices records the messages a user can dismiss and the refreshes an upgrade owes.
        /* sql-identifier: noticesDdl() returns a literal */
        $this->db->exec(self::noticesDdl());

        /* sql-identifier: connectionVersionsDdl() returns a literal */
        $this->db->exec(self::connectionVersionsDdl());

        // media_file_events is the durable per-file change log. An event outlives its job,
        // which is why it carries the task key. Its file references take no delete action,
        // because the library purge removes a file's events before the file.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS media_file_events (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id     INTEGER NOT NULL,
                new_media_file_id INTEGER,
                job_id            INTEGER,
                task_key          TEXT,
                kind              TEXT    NOT NULL,
                details_json      TEXT,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id),
                FOREIGN KEY (new_media_file_id) REFERENCES media_files(id)
            )",
        );

        // media_file_trash_entries records where a superseded version's bytes were parked.
        // Sparse, holding only soft-deleted rows that have a trash copy, which is why it is
        // a side table rather than a `media_files` column. See the rule on
        // mediaFilesColumnSql(). Restoring reads this to find the original without depending
        // on the currently configured trash directory.
        //
        // The row outlives the copy. A trash copy that expires, is restored, or is found
        // already gone marks the row removed rather than deleting it, so the app knows a file
        // was once placed in the trash directory and the Trash settings page can say when it
        // was trashed and that the copy was later removed.
        //
        // The row outlives its `media_files` row too, so it has no foreign key. A purge leaves
        // it, and the copy stays listed until Empty or retention removes it. The columns after
        // `deleted_reason` carry what the page reads from the file and its events once a purge
        // removed them. See {@see self::mediaFileTrashEntriesDdl()}.
        //
        // `deleted_at IS NULL`, `deleted_reason IS NULL` and "the ledger believes the copy is
        // still in the trash" are the same condition. Every restore and preview read path
        // joins `AND mft.deleted_at IS NULL`, so a reason written without a timestamp would
        // be invisible to all of them.
        // {@see \App\Library\Files\TrashRemovalReason} holds the vocabulary.
        /* sql-identifier: mediaFileTrashEntriesDdl() returns a literal */
        $this->db->exec(self::mediaFileTrashEntriesDdl());

        // media_subtitle_checks holds the subtitles a person checked for sync, each with the
        // video it was checked on, and media_new_subtitles the rows of the New Subtitles page.
        // See docs/SUBTITLE_MANAGER.md "Subtitle checks".
        /* sql-identifier: mediaSubtitleChecksDdl() returns a literal */
        $this->db->exec(self::mediaSubtitleChecksDdl());
        /* sql-identifier: currentNewSubtitlesFollowFileTrigger() returns a literal */
        $this->db->exec(self::currentNewSubtitlesFollowFileTrigger());
        // A side file's line holds the links, the part, and the extra of its video's line, and these
        // triggers keep them so, whatever writer changes the video's line.
        foreach (self::sideFileLineTriggers() as $trigger) {
            /* sql-identifier: sideFileLineTriggers() returns literals */
            $this->db->exec($trigger);
        }

        // media_subtitle_downloads holds what a subtitle manager recorded about each subtitle it
        // downloaded, by the subtitle's content hash. See docs/SUBTITLE_MANAGER_CONNECTIONS.md.
        /* sql-identifier: mediaSubtitleDownloadsDdl() returns a literal */
        $this->db->exec(self::mediaSubtitleDownloadsDdl());

        // media_file_checksums holds the checksum Record File Checksums read from each file, with
        // the size and modified time the file had then. See self::mediaFileChecksumsDdl().
        /* sql-identifier: mediaFileChecksumsDdl() returns a literal */
        $this->db->exec(self::mediaFileChecksumsDdl());

        // media_file_unmonitored_items names the Sonarr episodes, Radarr movies and Lidarr
        // albums a trash unmonitored, and only those that were monitored before it. A restore
        // monitors them again when the setting asks, and an album only once no other trashed
        // file still names it. See V119TrashUnmonitoredItems.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS media_file_unmonitored_items (
                media_file_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                target TEXT NOT NULL CHECK (target IN ('episode', 'movie', 'album')),
                remote_id INTEGER NOT NULL,
                unmonitored_at TEXT NOT NULL,
                PRIMARY KEY (media_file_id, connection_id, target, remote_id),
                FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
                FOREIGN KEY (connection_id) REFERENCES connections(id) ON DELETE CASCADE
            )",
        );
        $this->db->exec(
            'CREATE INDEX IF NOT EXISTS idx_media_file_unmonitored_items_item'
            . ' ON media_file_unmonitored_items(connection_id, target, remote_id)',
        );

        // task_trash_copies and task_track_reverts are the two records a task run leaves for a
        // later undo: the backup copies it kept in the trash, and the old track properties an
        // in-place edit changed. They live here rather than in runtime.db, because the app
        // cannot rebuild either.
        /* sql-identifier: taskTrashCopiesDdl() returns a literal */
        $this->db->exec(self::taskTrashCopiesDdl());
        /* sql-identifier: taskTrackRevertsDdl() returns a literal */
        $this->db->exec(self::taskTrackRevertsDdl());
        /* sql-identifier: stagedOutputRejectionsDdl() returns a literal */
        $this->db->exec(self::stagedOutputRejectionsDdl());
        // media_file_snapshots keeps a replaced version's curated MediaInfo for
        // `history.mediainfo_retention_days`, after Tier 1 deletes its mediainfo_* rows.
        /* sql-identifier: mediaFileSnapshotsDdl() returns a literal */
        $this->db->exec(self::mediaFileSnapshotsDdl());

        // task_processed_files is the compact memory of the files each task has handled, with
        // the last status it recorded: evaluated, failed or rejected. Skip processed counts
        // only an evaluated file. A marker outlives its job and goes before its file.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS task_processed_files (
                task_key      TEXT    NOT NULL,
                media_file_id INTEGER NOT NULL,
                status        TEXT    NOT NULL,
                job_id        INTEGER,
                updated_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (task_key, media_file_id),
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id)
            )",
        );

        $this->db->exec(
            // The config snapshot lives on the backup row. It was always one to one, and a
            // separate table meant retention pruning left orphans behind.
            "CREATE TABLE IF NOT EXISTS system_backups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                backup_name TEXT NOT NULL,
                backup_path TEXT NOT NULL,
                backup_size_bytes INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'created',
                metadata_json TEXT,
                config_source_path TEXT,
                config_json TEXT,
                config_settings_json TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );

        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS ui_presets (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                kind        TEXT    NOT NULL,
                name        TEXT    NOT NULL,
                is_system   INTEGER NOT NULL DEFAULT 0,
                is_hidden   INTEGER NOT NULL DEFAULT 0,
                config_json TEXT    NOT NULL DEFAULT '[]',
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                source_json " . self::PRESET_SOURCE_COLUMN . ",
                uid         TEXT,
                description " . self::PRESET_DESCRIPTION_COLUMN . "
            )",
        );
        foreach (self::uiPresetUidStatements() as $uidSql) {
            /* sql-identifier: uiPresetUidStatements() returns only literal DDL */
            $this->db->exec($uidSql);
        }

        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_ui_presets_kind_system  ON ui_presets(kind, is_system)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_ui_presets_kind_hidden ON ui_presets(kind, is_hidden)');

        // api_tokens holds the bearer tokens for the external HTTP API under /api/v1.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS api_tokens (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                label        TEXT    NOT NULL,
                token        TEXT    NOT NULL,
                scopes       TEXT    NOT NULL DEFAULT '',
                path_mappings_json TEXT NOT NULL DEFAULT '',
                revoked_at   TEXT,
                last_used_at TEXT,
                -- NULL is never. See ApiTokenExpiry.
                expires_at   TEXT,
                created_at   TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at   TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_api_tokens_token ON api_tokens(token)');

        // users holds the local accounts for the browser login, shown on Settings Security.
        // Single-row in practice, and a table because a password hash is not a setting and
        // because config.json is handed out by the settings export.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS users (
                id                 INTEGER PRIMARY KEY AUTOINCREMENT,
                username           TEXT    NOT NULL,
                password_hash      TEXT    NOT NULL,
                session_generation INTEGER NOT NULL DEFAULT 1,
                last_login_at      TEXT,
                created_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_users_username ON users(username)');

        // login_attempts is the brute-force backstop for POST /login.
        // Backed by the database rather than the process, because FrankenPHP runs several
        // workers and an in-memory counter would multiply every rate limit by their count.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS login_attempts (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                ip           TEXT    NOT NULL,
                username     TEXT    NOT NULL DEFAULT '',
                succeeded    INTEGER NOT NULL DEFAULT 0,
                -- Which door the attempt was made at. See AuthAttemptKind.
                kind         TEXT    NOT NULL DEFAULT 'login',
                attempted_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_login_attempts_kind_ip_time
                    ON login_attempts(kind, ip, attempted_at)');

        // schedules holds the recurring, self-running task triggers.
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS schedules (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                schedule_name     TEXT    NOT NULL,
                kind              TEXT    NOT NULL DEFAULT 'user',
                system_key        TEXT    UNIQUE,
                task_key          TEXT    NOT NULL,
                options_json      TEXT    NOT NULL DEFAULT '{}',
                target_paths_json TEXT    NOT NULL DEFAULT '[]',
                interval_value    INTEGER NOT NULL DEFAULT 1,
                interval_unit     TEXT    NOT NULL DEFAULT 'days',
                anchor_time       TEXT,
                enabled           INTEGER NOT NULL DEFAULT 1,
                next_due_at       TEXT    NOT NULL,
                last_run_at       TEXT,
                last_job_id       INTEGER,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                interval_mode     TEXT NOT NULL DEFAULT 'fixed' CHECK (interval_mode IN ('fixed', 'automatic')),
                run_days          TEXT,
                start_date        TEXT,
                FOREIGN KEY (last_job_id) REFERENCES jobs(id) ON DELETE SET NULL
            )",
        );
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS schedule_task_presets (
                schedule_id INTEGER NOT NULL,
                position    INTEGER NOT NULL,
                preset_id   INTEGER NOT NULL,
                PRIMARY KEY (schedule_id, position),
                UNIQUE (schedule_id, preset_id),
                FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE,
                FOREIGN KEY (preset_id) REFERENCES task_presets(id) ON DELETE RESTRICT
            )",
        );

        foreach (self::triggerStatements() as $triggerSql) {
            /* sql-identifier: triggerStatements() returns only literal DDL */
            $this->db->exec($triggerSql);
        }

        foreach (self::notificationStatements() as $notificationSql) {
            /* sql-identifier: notificationStatements() returns only literal DDL */
            $this->db->exec($notificationSql);
        }

        foreach (self::scriptTaskStatements() as $scriptTaskSql) {
            /* sql-identifier: scriptTaskStatements() returns only literal DDL */
            $this->db->exec($scriptTaskSql);
        }

        // process_leases holds one leader lease per singleton background process.
        /* sql-identifier: processLeasesDdl() returns a literal */
        $this->db->exec(self::processLeasesDdl());
        /* sql-identifier: processLeasesSeedSql() returns a literal */
        $this->db->exec(self::processLeasesSeedSql());

        $this->createMediaFilesIndexes();
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_titles_tvdb_id ON media_titles(tvdb_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_titles_tmdb_id ON media_titles(tmdb_id)');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_media_titles_title_path ON media_titles(title_path)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_volumes_title ON media_volumes(media_title_id)');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_media_volumes_title_unknown ON media_volumes(media_title_id) WHERE number IS NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_entries_title ON media_entries(media_title_id)');
        // No index on (media_title_id, connection_id), because the table's inline UNIQUE
        // builds that B-tree as a sqlite_autoindex_* index. The same holds for the
        // mediaserver pairs below.
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_titles_media_title ON mediaserver_titles(media_title_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_titles_guid ON mediaserver_titles(guid)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_volumes_media_volume ON mediaserver_volumes(media_volume_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_files_media_file ON mediaserver_files(media_file_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_files_conn_remote ON mediaserver_files(connection_id, remote_id)');
        // Serves the per-service filter subqueries on the four satellites large enough to need
        // it. Without them a narrow filter took 1.5 to 3 times as long on a large
        // library.
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_titles_service ON mediaserver_titles(service)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_volumes_service ON mediaserver_volumes(service)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_entries_service ON mediaserver_entries(service)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediaserver_files_service ON mediaserver_files(service)');
        // The date a server added a row, which a style such as Recently Added reads one server's rows by.
        foreach (self::SERVER_ADDED_INDEXES as $index) {
            $this->db->exec($index);
        }
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_title_people_person ON media_title_people(person_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_title_tags_tag_title ON media_title_tags(tag_id, media_title_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_title_tags_source ON media_title_tags(source_kind, source_key)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_people_musicbrainz_artist ON people(musicbrainz_artist_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_people_mediaserver_person_key ON people(mediaserver_person_key)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_entry_people_person ON media_entry_people(person_id)');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_mediainfo_music_tags_media_file_id ON mediainfo_music_tags(media_file_id)');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_mediainfo_general_tracks_media_file_id ON mediainfo_general_tracks(media_file_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_general_tracks_format ON mediainfo_general_tracks(format)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_video_tracks_media_file_id ON mediainfo_video_tracks(media_file_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_video_tracks_media_file_stream_order ON mediainfo_video_tracks(media_file_id, stream_order, id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_video_tracks_format ON mediainfo_video_tracks(format)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_video_tracks_codec_id ON mediainfo_video_tracks(codec_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_video_tracks_language_norm ON mediainfo_video_tracks(language_normalized)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_audio_tracks_media_file_stream_order ON mediainfo_audio_tracks(media_file_id, stream_order, id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_audio_tracks_media_file_id ON mediainfo_audio_tracks(media_file_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_audio_tracks_format ON mediainfo_audio_tracks(format)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_audio_tracks_language_norm ON mediainfo_audio_tracks(language_normalized)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_text_tracks_media_file_id ON mediainfo_text_tracks(media_file_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_text_tracks_media_file_stream_order ON mediainfo_text_tracks(media_file_id, stream_order, id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_text_tracks_format ON mediainfo_text_tracks(format)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_mediainfo_text_tracks_language_norm ON mediainfo_text_tracks(language_normalized)');
        // Covering indexes for the "format" multi-track filter rules. The
        // SchemaDdlOperations::createCoveringIndexIfMissing() docblock says why they pair
        // with an ANALYZE.
        $this->ddl->createCoveringIndexIfMissing('idx_mediainfo_video_tracks_media_file_format', 'mediainfo_video_tracks', 'media_file_id, format');
        $this->ddl->createCoveringIndexIfMissing('idx_mediainfo_audio_tracks_media_file_format', 'mediainfo_audio_tracks', 'media_file_id, format');
        $this->ddl->createCoveringIndexIfMissing('idx_mediainfo_text_tracks_media_file_format', 'mediainfo_text_tracks', 'media_file_id, format');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_app_settings_key ON app_settings(setting_key)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_app_settings_active ON app_settings(deleted_at, setting_key)');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_libraries_name ON libraries(name) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_libraries_config_key ON libraries(config_key) WHERE config_key IS NOT NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_libraries_active ON libraries(deleted_at, name)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_library_paths_library ON library_paths(library_id, deleted_at)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_library_paths_path ON library_paths(path)');
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_library_paths_unique_active ON library_paths(library_id, path) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_status  ON jobs(status, queued_at)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_trigger ON jobs(trigger_source, queued_at)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_schedule ON jobs(schedule_id, id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_retry_of ON jobs(retry_of_job_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_real_run_of ON jobs(real_run_of_job_id)');
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_jobs_unreviewed_errors ON jobs(id) WHERE status IN ('failed', 'completed_with_errors') AND reviewed_at IS NULL");
        $this->db->exec(self::JOBS_FINISHED_INDEX);
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_job_path_locks_job ON job_path_locks(job_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_file_events_file     ON media_file_events(media_file_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_file_events_new_file ON media_file_events(new_media_file_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_file_events_job      ON media_file_events(job_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_task_processed_files_file ON task_processed_files(media_file_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_task_processed_files_job  ON task_processed_files(job_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_system_backups_created_at ON system_backups(created_at)');

        // The current-shape columns a bare CREATE does not produce on every path.
        // An already-present column does nothing.
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'compression_mode', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'hdr_format_compatibility', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'hdr_format_profile', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'hdr_format_version', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'hdr_format_level', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'hdr_format_settings', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_audio_tracks', 'format_version', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_audio_tracks', 'format_profile', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_audio_tracks', 'format_settings_mode', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_audio_tracks', 'has_replay_gain', 'INTEGER');
        $this->ddl->addColumnIfMissing('mediainfo_text_tracks', 'service_kind', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_general_tracks', 'mediainfo_hash', 'BLOB');
        $this->ddl->addColumnIfMissing('mediainfo_general_tracks', 'created_at', 'TEXT');
        $this->ddl->addColumnIfMissing('mediainfo_general_tracks', 'updated_at', 'TEXT');
        $this->ddl->addColumnIfMissing('connections', 'web_url', "TEXT NOT NULL DEFAULT ''");
        $this->ddl->addColumnIfMissing('connections', 'properties_json', "TEXT NOT NULL DEFAULT '{}'");
        $this->ddl->addColumnIfMissing('connections', 'episodes_unread_since', self::CONNECTION_EPISODES_UNREAD_SINCE);

        // The music metadata columns. See docs/METADATA_SOURCES.md "Music tags". The title-level
        // winners live in the media_titles CREATE above. The MusicBrainz ids are TEXT GUIDs
        // rather than the INTEGER tvdb and tmdb pattern.
        $this->ddl->addColumnIfMissing('media_entries', 'musicbrainz_recording_id', 'TEXT');
        $this->ddl->addColumnIfMissing('media_entries', 'musicbrainz_track_id', 'TEXT');
        $this->ddl->addColumnIfMissing('media_entries', 'musicbrainz_work_id', 'TEXT');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_titles_musicbrainz_artist ON media_titles(musicbrainz_artist_id COLLATE NOCASE)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_titles_musicbrainz_release_group ON media_titles(musicbrainz_release_group_id COLLATE NOCASE)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_titles_musicbrainz_release ON media_titles(musicbrainz_release_id COLLATE NOCASE)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_entries_musicbrainz_recording ON media_entries(musicbrainz_recording_id COLLATE NOCASE)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_entries_musicbrainz_track ON media_entries(musicbrainz_track_id COLLATE NOCASE)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_entries_musicbrainz_work ON media_entries(musicbrainz_work_id COLLATE NOCASE)');
        // mediaserver_titles.artist_title, artist_remote_id and artwork_flags are inline in
        // the CREATE above. people.musicbrainz_artist_id is inline there too, and its index
        // is built in the index block, which runs before this one.
        $this->ddl->addColumnIfMissing('media_title_people', 'credit_detail', 'TEXT');
        $this->ddl->addColumnIfMissing('media_title_people', 'server_connection_id', self::TITLE_CREDIT_SERVER_CONNECTION);
        // The metadata provider's artwork and the credits it wrote. See docs/METADATA_PROVIDERS.md
        // "Provider artwork and credits".
        foreach (self::METADATA_PROVIDER_ARTWORK_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $this->ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        $this->db->exec(self::PROVIDER_CREDITS_INDEX);
        $this->db->exec(self::TITLE_SERVER_CREDIT_INDEX);
        foreach (self::METADATA_PROVIDER_IMAGE_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $this->ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        foreach ([self::METADATA_PROVIDER_EPISODE_MAP_COLUMNS, self::METADATA_PROVIDER_PLOT_COLUMNS, self::METADATA_PROVIDER_FACT_COLUMNS] as $tables) {
            foreach (self::withoutMovedColumns($tables) as $table => $columns) {
                foreach ($columns as $column => $definition) {
                    $this->ddl->addColumnIfMissing($table, $column, $definition);
                }
            }
        }
        $this->ddl->addColumnIfMissing('metadataprovider_titles', 'collection', self::METADATA_PROVIDER_COLLECTION);
        $this->db->exec(self::METADATA_PROVIDER_REFETCH_DUE_INDEX);
        foreach (self::MERGED_CHOICE_COLUMNS as $column => $definition) {
            $this->ddl->addColumnIfMissing('media_title_details', $column, $definition);
        }
        // When a library path finished its first scan. See LibraryFirstScans.
        $this->ddl->addColumnIfMissing('library_paths', 'first_scanned_at', self::LIBRARY_PATH_FIRST_SCANNED_AT);
        // When a library scan first indexed a file of a library path. See LibraryFirstScans.
        $this->ddl->addColumnIfMissing('library_paths', 'first_scan_started_at', self::LIBRARY_PATH_FIRST_SCAN_STARTED_AT);
        // When a person ignored a New Subtitles row, and the row's language. See V255NewSubtitleStates.
        $this->ddl->addColumnIfMissing('media_new_subtitles', 'ignored_at', self::NEW_SUBTITLE_IGNORED_AT);
        $this->ddl->addColumnIfMissing('media_new_subtitles', 'language', self::NEW_SUBTITLE_LANGUAGE);
        // The countries and the type a Detailed connection gives an other name. See ProviderDetailSchema.
        foreach (ProviderDetailSchema::TITLE_NAME_COLUMNS as $column => $definition) {
            $this->ddl->addColumnIfMissing('media_title_names', $column, $definition);
        }
        // Why Tabularr turned a schedule or trigger off, until a person turns it on. See V262TagRowsThatAddNoGroups.
        $this->ddl->addColumnIfMissing('schedules', 'off_reason', self::OFF_REASON);
        $this->ddl->addColumnIfMissing('triggers', 'off_reason', self::OFF_REASON);
        // The level mediainfo read each file at. See MediaInfoParseSpeed.
        $this->ddl->addColumnIfMissing('mediainfo_general_tracks', 'parse_speed', self::MEDIAINFO_PARSE_SPEED);
        // The summary and the rest the merge picks. See MERGED_TEXT_COLUMNS.
        foreach (self::MERGED_TEXT_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $this->ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        // Whether a media server item matched another work. See MediaServerAnotherWork.
        $this->ddl->addColumnIfMissing('mediaserver_titles', 'matched_another_work', self::MEDIASERVER_MATCHED_ANOTHER_WORK);
        foreach ([self::MEDIA_SERVER_EPISODE_COLUMNS, self::EPISODE_ORDER_COLUMNS, self::EPISODE_REVIEW_COLUMNS, self::NEXT_EPISODE_COLUMNS] as $tables) {
            foreach (self::withoutMovedColumns($tables) as $table => $columns) {
                foreach ($columns as $column => $definition) {
                    $this->ddl->addColumnIfMissing($table, $column, $definition);
                }
            }
        }
        // Which media server rows repeat an NFO file Tabularr wrote, and which source of a title names
        // other IDs than the others. See V375SourceJudgmentTables.
        foreach (self::sourceJudgmentStatements() as $sql) {
            /* sql-identifier: sourceJudgmentStatements() returns only literal DDL */
            $this->db->exec($sql);
        }
        $this->ddl->addColumnIfMissing('mediaserver_libraries', 'reads_nfo', self::MEDIASERVER_READS_NFO);
        $this->db->exec(self::SHOWN_EPISODE_INDEX);
        $this->db->exec(self::NEXT_EPISODE_INDEX);
        // The MediaInfo fields that left misc_json. See MEDIAINFO_PROMOTED_COLUMNS.
        foreach (self::MEDIAINFO_PROMOTED_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $this->ddl->addColumnIfMissing($table, $column, $definition);
            }
        }

        // The indexes created after the rename, on the connections table and the connection_id column.
        $this->db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_connections_config_key ON connections(config_key)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_connections_active ON connections(deleted_at, type, name)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_library_paths_connection_id ON library_paths(media_manager_connection_id)');

        // The default seed for the extension groups.
        $this->db->exec(
            "INSERT OR IGNORE INTO app_settings
                (setting_key, setting_value, created_at, updated_at)
             VALUES
                ('extensions.groups', '{}', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
        );

        // The default seed for metadata.source_precedence.
        // The one declared default lives in SettingsRegistry, and seeding the same string
        // keeps a fresh database and the read-site fallbacks from disagreeing.
        $this->ddl->seedRow(
            'INSERT OR IGNORE INTO app_settings
                (setting_key, setting_value, created_at, updated_at)
             VALUES (:setting_key, :setting_value, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            [
                ':setting_key'   => 'metadata.source_precedence',
                ':setting_value' => SettingsRegistry::defaultFor('metadata.source_precedence'),
            ],
            'metadata.source_precedence',
        );

        // media_items and junction indexes.
        $this->createMediaItemsIndexes();

        // General search uses synchronized external-content FTS indexes. This runs after
        // every indexed source column exists. A fresh database is empty, so it needs no
        // rebuild.
        foreach (GeneralSearchIndexSchema::ddl() as $sql) {
            /* sql-identifier: GeneralSearchIndexSchema::ddl() returns its own literal statements */
            $this->db->exec($sql);
        }

        // The newest step's columns come last, so a fresh table holds its columns in the order a
        // migrated one does. See V273SourceNumbers.
        foreach (self::SOURCE_NUMBER_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $this->ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        // The files a fast MediaInfo read wrote. See V278DetailedMediaInfo.
        $this->db->exec(self::FAST_READ_INDEX);
        // Whether a provider title and its episodes were fetched, which the counts below compare.
        // See V284FetchTimesCountedWhenSet.
        foreach (self::PROVIDER_FETCHED_COLUMNS as $column => $definition) {
            $this->ddl->addGeneratedColumnIfMissing('metadataprovider_titles', $column, $definition);
        }
        // The owed work ledger is one of the tables a kept count reads, so it is made before its count.
        foreach (self::owedWorkStatements() as $sql) {
            /* sql-identifier: owedWorkStatements() returns only literal DDL */
            $this->db->exec($sql);
        }
        // The figures of each file's tracks and the year the metadata providers give each title, which
        // the counts below count. See V377StoredFigures.
        foreach ([MediaInfoTrackFigures::DDL, ProviderYears::DDL] as $sql) {
            /* sql-identifier: both are literal DDL */
            $this->db->exec($sql);
        }
        // The writes to each table a kept count reads. See V279TableChangeCounts, V280FilterTableChangeCounts, V284FetchTimesCountedWhenSet, V286FileSignaturesCounted, V288LibrariesCounted, V366OwedWorkFromRuntimeIndexes, and V377StoredFigures.
        foreach (TableChangeCounts::statements(TableChangeCounts::MAIN) as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from its own constants */
            $this->db->exec($sql);
        }
        // Each series' group of Metadata Matches' Episode Matching area. See V282EpisodeOrderGroups and V310EpisodeOrderGroupRules.
        foreach ([...self::episodeOrderGroupStatements(), ...self::episodeMapGroupStatements()] as $sql) {
            /* sql-identifier: both lists hold only literal DDL */
            $this->db->exec($sql);
        }
        // What each media server shows of an episode, after the columns it holds. See V285ShownEpisodeIndexes.
        $this->db->exec(self::MEDIASERVER_ENTRY_INDEX);
        // The key a title's credit is unique on, once per provider connection. See V289ProviderCastPerConnection.
        $this->db->exec(self::TITLE_CREDIT_UNIQUE_INDEX);
        // The indexes the counts of Metadata Matches read. See V291MatchesCountIndexes.
        foreach (self::MATCHES_COUNT_INDEXES as $sql) {
            /* sql-identifier: MATCHES_COUNT_INDEXES holds only literal DDL */
            $this->db->exec($sql);
        }
        // The journal of the files, media items, and titles that change. See V292MediaChangeJournal.
        foreach (MediaChangeJournal::statements() as $sql) {
            /* sql-identifier: MediaChangeJournal::statements() builds its DDL from its own constants */
            $this->db->exec($sql);
        }
        // The index of the fetched provider records the counts of Metadata Matches read. See V293MatchesFetchedIndex.
        $this->db->exec(self::MATCHES_FETCHED_INDEX);
        // The live files by media item, which the Posters view's set reads. See V294PostersMatchIndex.
        $this->db->exec(self::POSTERS_MATCH_INDEX);
        // The episode order each media server library follows. See V296LibraryEpisodeOrder.
        $this->ddl->addColumnIfMissing('mediaserver_libraries', 'episode_order', self::MEDIASERVER_LIBRARY_EPISODE_ORDER);
        // The trigram index of the file names the Media table's search reads. See V299FileNameSearchIndex.
        // A library scan that adds many files drops the index's triggers and builds the index when
        // its walk ends, and the missing insert trigger is the record that the index needs that
        // build. An update can stop such a scan, so an index set aside keeps its triggers missing
        // here, because triggers made without the build would leave out every file the scan wrote,
        // and the runner's start or the next library scan builds it. See FileNameIndexPause.
        if (!$this->fileNameIndexIsSetAside()) {
            foreach (GeneralSearchIndexSchema::fileNameDdl() as $sql) {
                /* sql-identifier: fileNameDdl() returns only literal DDL */
                $this->db->exec($sql);
            }
        }
        // How many of a title's details each source gave. See V300MetadataSourceCounts.
        $this->ddl->addColumnIfMissing('media_title_details', 'metadata_sources_json', self::METADATA_SOURCES_COLUMN);
        // Why a folder name is kept, and the files Shorten Long Paths for Windows shortened. See V302ShortenLongPaths.
        $this->ddl->addColumnIfMissing('media_title_folder_choices', 'reason', self::FOLDER_CHOICE_REASON);
        /* sql-identifier: mediaFileShortenedNamesDdl() returns only literal DDL */
        $this->db->exec(self::mediaFileShortenedNamesDdl());
        // The provider records by the IDs they name, which a search of Metadata Matches by an ID reads. See V308ProviderIdSearchIndexes.
        foreach (self::PROVIDER_ID_SEARCH_INDEXES as $sql) {
            /* sql-identifier: PROVIDER_ID_SEARCH_INDEXES holds only literal DDL */
            $this->db->exec($sql);
        }
        // When Tabularr last read the episode order each show is in. See V309EpisodeOrderReadAt.
        $this->ddl->addColumnIfMissing('mediaserver_titles', 'episode_order_read_at', self::MEDIASERVER_TITLE_EPISODE_ORDER_READ_AT);
        // How many of the files at another number are specials in each order. See V311EpisodeTitleMatches.
        foreach (self::EPISODE_ORDER_SPECIALS_COLUMNS as $table => $column) {
            if (!self::moved($table, $column)) {
                $this->ddl->addColumnIfMissing($table, $column, 'INTEGER');
            }
        }
        // The answer a person gave for a file Sonarr manages, set aside. See V322SetAsideEpisodeAnswers.
        $this->ddl->addColumnIfMissing('metadataprovider_entry_matches', 'set_aside_answer_json', self::SET_ASIDE_ANSWER);
        // The albums of one Lidarr artist. See V325ArtistsTaggedAlbumByAlbum.
        $this->db->exec(self::MEDIAMANAGER_TITLES_ARTIST_INDEX);
        // Each tag's off state, what each link confirmed and owes, and the items each connection
        // answered for. See docs/TITLE_TAG_SYNC.md "A tag's state".
        foreach (self::titleTagStateStatements() as $sql) {
            /* sql-identifier: titleTagStateStatements() returns only literal DDL */
            $this->db->exec($sql);
        }
        // The title each title is merged into, the Title History with its triggers, and the
        // titles a person kept apart. See V331TitleMergeAndHistory.
        $this->ddl->addColumnIfMissing('media_titles', 'merged_into_id', self::TITLE_MERGED_INTO);
        foreach (self::titleHistoryStatements() as $sql) {
            /* sql-identifier: titleHistoryStatements() returns only literal DDL */
            $this->db->exec($sql);
        }
        // The record of the file Sonarr has on each episode. See V335SonarrEpisodeFileRecords.
        $this->ddl->addColumnIfMissing('mediamanager_entries', 'remote_file_id', self::MANAGER_EPISODE_FILE_RECORD);
        // The type Sonarr gives each series. See V336SeriesTypes.
        $this->ddl->addColumnIfMissing('mediamanager_titles', 'series_type', 'TEXT');
        // What each title a media manager let go was last held with. See V338ReleasedTitles.
        /* sql-identifier: mediaManagerReleasedTitlesDdl() returns only literal DDL */
        $this->db->exec(self::mediaManagerReleasedTitlesDdl());
        // Which VobSub files New Subtitles still reads the languages of. See V339VobSubLanguagesOwed.
        $this->ddl->addColumnIfMissing('media_new_subtitles', 'owes_languages', self::NEW_SUBTITLE_OWES_LANGUAGES);
        $this->db->exec(self::NEW_SUBTITLE_OWES_LANGUAGES_INDEX);
        // The bitrate Tabularr reads for each video track and where it comes from. See V351MediaInfoDerivationVersions.
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'bit_rate_figure', 'INTEGER');
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'bit_rate_figure_source', 'TEXT');
        // The program that wrote the statistics tags of each video's file. See V347StatisticsWriters.
        $this->ddl->addColumnIfMissing('mediainfo_video_tracks', 'statistics_writer', 'TEXT');
        // A name Tabularr made from a task's label, as what made it and the text around the
        // label, and the version of the options each saved launch and run was written in. See
        // V348GeneratedNamesAndOptionVersions.
        foreach (['task_presets', 'schedules', 'triggers'] as $table) {
            $this->ddl->addColumnIfMissing($table, 'name_kind', 'TEXT');
            $this->ddl->addColumnIfMissing($table, 'name_prefix', "TEXT NOT NULL DEFAULT ''");
            $this->ddl->addColumnIfMissing($table, 'name_suffix', "TEXT NOT NULL DEFAULT ''");
        }
        foreach (['task_presets', 'schedules', 'triggers', 'jobs', 'job_preset_snapshots'] as $table) {
            $this->ddl->addColumnIfMissing($table, 'options_version', 'INTEGER NOT NULL DEFAULT 0');
        }
        // The folders waiting scans owe and the ledger of the scan's other owed work. See V350OwedWork.
        foreach (self::owedWorkStatements() as $sql) {
            /* sql-identifier: owedWorkStatements() returns only literal DDL */
            $this->db->exec($sql);
        }
        // The version of the rules that worked out each file's MediaInfo values, whether one of them
        // waits for a read MediaInfo does not make, and MediaInfo's own value of each field a rule
        // changed. See V351MediaInfoDerivationVersions.
        $this->ddl->addColumnIfMissing('mediainfo_general_tracks', 'derivation_version', 'INTEGER NOT NULL DEFAULT 0');
        $this->ddl->addColumnIfMissing('mediainfo_general_tracks', 'waits_for_read', 'INTEGER NOT NULL DEFAULT 0');
        foreach (['mediainfo_general_tracks', 'mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks'] as $table) {
            $this->ddl->addColumnIfMissing($table, 'given_json', 'TEXT');
        }
        $this->db->exec(self::DERIVATION_INDEX);
        $this->db->exec(self::WAITS_FOR_READ_INDEX);
        // The record of the track template or the starter rule a saved copy follows. See
        // V352TrackAndStarterCopiesFollowTheirTemplate.
        foreach (['task_presets', 'tag_definitions'] as $table) {
            $this->ddl->addColumnIfMissing($table, 'template_json', "TEXT NOT NULL DEFAULT ''");
        }
        // Every setting of the libraries, their paths, and the connections, and their order. See
        // V353LibrariesAndConnectionsKeepTheirSettings.
        foreach (['libraries', 'library_paths', 'connections'] as $table) {
            $this->ddl->addColumnIfMissing($table, 'settings_json', "TEXT NOT NULL DEFAULT '{}'");
            $this->ddl->addColumnIfMissing($table, 'position', 'INTEGER NOT NULL DEFAULT 0');
        }
        // When the Title History began, which a new database leaves empty, because it keeps the
        // history of every title from the start. See V354TitleHistoryStart.
        $this->db->exec(self::TITLE_HISTORY_START);
        // Whether a run's message is the sentence that counts its failures, and nothing else. See
        // V357JobMessageIsFailureCount.
        $this->ddl->addColumnIfMissing('jobs', 'message_is_failure_count', 'INTEGER NOT NULL DEFAULT 0');
        // How many files or folders a run was launched on and whether it has a plan, which are in
        // job_inputs. See V367RunInputs.
        foreach (self::JOB_INPUT_MARKS as $column => $definition) {
            $this->ddl->addColumnIfMissing('jobs', $column, $definition);
        }
        // The edition of each disc, which tells apart two releases of an album that hold a song at
        // the same disc and number, and the unique key of a disc that names it. See V360MusicEditions.
        $this->ddl->addColumnIfMissing('media_volumes', 'edition', self::MEDIA_VOLUME_EDITION);
        $this->db->exec(self::MEDIA_VOLUMES_TITLE_NUMBER_INDEX);
        // The music tags MediaInfo gave, which the rules work a song's music values out of. See
        // V361MusicTagsKeepWhatMediaInfoGave.
        $this->ddl->addColumnIfMissing('mediainfo_music_tags', 'given_json', 'TEXT');
        // The indexes and triggers of the owed work the ledger took from tables of its own. See
        // V363OwedTablesIntoTheLedger.
        foreach (self::movedOwedWorkStatements() as $sql) {
            /* sql-identifier: movedOwedWorkStatements() returns only literal DDL */
            $this->db->exec($sql);
        }
        // The indexes of the owed work the ledger took from runtime.db. See V366OwedWorkFromRuntimeIndexes.
        foreach (self::runtimeOwedWorkStatements() as $sql) {
            /* sql-identifier: runtimeOwedWorkStatements() returns only literal DDL */
            $this->db->exec($sql);
        }
        // The number of live video and audio files of each line, which triggers keep. See V372LiveFileCountsPerLine.
        foreach (self::liveFileCountStatements() as $sql) {
            /* sql-identifier: liveFileCountStatements() builds its SQL from constants */
            $this->db->exec($sql);
        }
        // The number a checked subtitle track has in the video of its check. See V377StoredFigures.
        $this->ddl->addColumnIfMissing('media_subtitle_checks', 'track_number', 'INTEGER');
        // The triggers that keep the year the metadata providers give each title come after every added
        // column, because SQLite reads each trigger of the database again for each column it adds, and
        // the text of these is long.
        foreach (ProviderYears::triggers() as $sql) {
            /* sql-identifier: ProviderYears::triggers() builds its SQL from constants */
            $this->db->exec($sql);
        }
    }

    /**
     * The stored group of each series in Metadata Matches' Episode Matching area, and the triggers that
     * mark a series as owed a new grouping in the same transaction as any write that can move it.
     *
     * `cache_episode_order_groups` holds one row per series: its group, which is null while the
     * series has no file and so belongs to no group, its title for sorting a group by title, and
     * `owed`, which is 1 when a write changed something the group is worked out from since the
     * group was last worked out. `EpisodeOrderGroupStore` works the owed series out again in
     * batches, and a page counts and lists a group through the index on group, owed, and title.
     * `cache_episode_order_group_marks` keeps the last `media_files` ID a regrouping looked at.
     *
     * A trigger fires on each input of the grouping: the series' title and kind, its status,
     * its provider rows and their episodes and episode orders, a person's choices, its media
     * server rows and episodes, its entries, items and files, and a change to a connection,
     * which can move every series and so marks them all. Each update trigger compares only what
     * the grouping reads, and a time the grouping reads only as set or not set is compared by
     * whether it is set, so a fetch that writes a new time on a row marks nothing. A new file
     * fires no trigger, for the reason {@see self::libraryFileGenerationStatements()} gives, so
     * a regrouping marks the series of every file with a higher ID than its mark whose series has
     * no group yet, because a file can move a series only from no group into one.
     *
     * A mark writes nothing when the series is already owed, and nothing for a title that is not
     * a series.
     *
     * @return list<string>
     */
    public static function episodeOrderGroupStatements(): array
    {
        $mark = static fn(string $titleId): string => "INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
        SELECT id, NULL, COALESCE(title, ''), 1 FROM media_titles WHERE id = {$titleId} AND kind = 'series'
        ON CONFLICT(media_title_id) DO UPDATE SET owed = 1 WHERE owed = 0;";
        $markAll = "INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
        SELECT id, NULL, COALESCE(title, ''), 1 FROM media_titles WHERE kind = 'series'
        ON CONFLICT(media_title_id) DO UPDATE SET owed = 1 WHERE owed = 0;";
        $ofEntry = static fn(string $entryId): string => '(SELECT media_title_id FROM media_entries WHERE id = ' . $entryId . ')';
        $ofItem = static fn(string $itemId): string => '(SELECT media_title_id FROM media_items WHERE id = ' . $itemId . ')';
        $set = static fn(string $column): string => "(OLD.{$column} IS NULL) IS NOT (NEW.{$column} IS NULL)";
        $differs = static fn(string ...$columns): string => implode(' OR ', array_map(static fn(string $column): string => "OLD.{$column} IS NOT NEW.{$column}", $columns));
        $trigger = static fn(string $name, string $event, string $table, string $when, string $body): string => 'CREATE TRIGGER IF NOT EXISTS cache_episode_order_groups_' . $name . "\n    AFTER " . $event . ' ON ' . $table
            . ($when === '' ? '' : "\n    WHEN " . $when) . "\n    BEGIN\n        " . $body . "\n    END";
        // A row that moves from one title to another marks both, and one that only changed marks its own.
        $both = static fn(string $old, string $new): string => $mark($old) . "\n        " . $mark($new);

        return [
            'CREATE TABLE IF NOT EXISTS cache_episode_order_groups (
                media_title_id INTEGER PRIMARY KEY,
                review_group TEXT,
                sort_title TEXT NOT NULL COLLATE NOCASE,
                owed INTEGER NOT NULL DEFAULT 1
            )',
            'CREATE INDEX IF NOT EXISTS idx_cache_episode_order_groups_group ON cache_episode_order_groups (review_group, owed, sort_title, media_title_id)',
            'CREATE INDEX IF NOT EXISTS idx_cache_episode_order_groups_owed ON cache_episode_order_groups (media_title_id) WHERE owed = 1',
            'CREATE TABLE IF NOT EXISTS cache_episode_order_group_marks (
                source TEXT PRIMARY KEY,
                last_id INTEGER NOT NULL
            )',
            $trigger('title_inserted', 'INSERT', 'media_titles', "NEW.kind = 'series'", $mark('NEW.id')),
            $trigger('title_changed', 'UPDATE OF kind, title', 'media_titles', $differs('kind', 'title'), $mark('NEW.id')
                . "\n        DELETE FROM cache_episode_order_groups WHERE media_title_id = NEW.id AND NEW.kind IS NOT 'series';"),
            $trigger('title_deleted', 'DELETE', 'media_titles', '', 'DELETE FROM cache_episode_order_groups WHERE media_title_id = OLD.id;'),
            $trigger('details_inserted', 'INSERT', 'media_title_details', '', $mark('NEW.media_title_id')),
            $trigger('details_changed', 'UPDATE OF media_title_id, status', 'media_title_details', $differs('media_title_id', 'status'), $both('OLD.media_title_id', 'NEW.media_title_id')),
            $trigger('details_deleted', 'DELETE', 'media_title_details', '', $mark('OLD.media_title_id')),
            $trigger('provider_inserted', 'INSERT', 'metadataprovider_titles', '', $mark('NEW.media_title_id')),
            $trigger(
                'provider_changed',
                'UPDATE OF media_title_id, connection_id, service, episodes_fetched_at, episode_order, episode_order_source',
                'metadataprovider_titles',
                $differs('media_title_id', 'connection_id', 'service', 'episode_order', 'episode_order_source') . ' OR ' . $set('episodes_fetched_at'),
                $both('OLD.media_title_id', 'NEW.media_title_id'),
            ),
            $trigger('provider_deleted', 'DELETE', 'metadataprovider_titles', '', $mark('OLD.media_title_id')),
            $trigger('episode_inserted', 'INSERT', 'metadataprovider_entries', '', $mark('NEW.media_title_id')),
            $trigger('episode_moved', 'UPDATE OF media_title_id, connection_id', 'metadataprovider_entries', $differs('media_title_id', 'connection_id'), $both('OLD.media_title_id', 'NEW.media_title_id')),
            $trigger('episode_deleted', 'DELETE', 'metadataprovider_entries', '', $mark('OLD.media_title_id')),
            $trigger('order_inserted', 'INSERT', 'metadataprovider_episode_orders', '', $mark('NEW.media_title_id')),
            $trigger(
                'order_changed',
                'UPDATE OF media_title_id, service, episode_order, order_id, at_number, at_another, needs_review, without_match',
                'metadataprovider_episode_orders',
                $differs('media_title_id', 'service', 'episode_order', 'order_id', 'at_number', 'at_another', 'needs_review', 'without_match'),
                $both('OLD.media_title_id', 'NEW.media_title_id'),
            ),
            $trigger('order_deleted', 'DELETE', 'metadataprovider_episode_orders', '', $mark('OLD.media_title_id')),
            $trigger('choice_inserted', 'INSERT', 'metadataprovider_title_choices', '', $mark('NEW.media_title_id')),
            $trigger(
                'choice_changed',
                'UPDATE OF media_title_id, service, episode_orders_hidden_at, not_on_provider_at',
                'metadataprovider_title_choices',
                $differs('media_title_id', 'service') . ' OR ' . $set('episode_orders_hidden_at') . ' OR ' . $set('not_on_provider_at'),
                $both('OLD.media_title_id', 'NEW.media_title_id'),
            ),
            $trigger('choice_deleted', 'DELETE', 'metadataprovider_title_choices', '', $mark('OLD.media_title_id')),
            $trigger('server_title_inserted', 'INSERT', 'mediaserver_titles', '', $mark('NEW.media_title_id')),
            $trigger(
                'server_title_changed',
                'UPDATE OF media_title_id, connection_id, remote_episode_orders_json, matched_another_work, episode_order_group, remote_episode_order',
                'mediaserver_titles',
                $differs('media_title_id', 'connection_id', 'matched_another_work', 'episode_order_group', 'remote_episode_order') . ' OR ' . $set('remote_episode_orders_json'),
                $both('OLD.media_title_id', 'NEW.media_title_id'),
            ),
            $trigger('server_title_deleted', 'DELETE', 'mediaserver_titles', '', $mark('OLD.media_title_id')),
            $trigger('server_episode_inserted', 'INSERT', 'mediaserver_entries', 'NEW.shown_episode IS NOT NULL OR NEW.tmdb_id IS NOT NULL OR NEW.tvdb_id IS NOT NULL', $mark($ofEntry('NEW.media_entry_id'))),
            $trigger(
                'server_episode_changed',
                'UPDATE OF media_entry_id, connection_id, shown_episode, shown_episode_hidden_at, tmdb_id, tvdb_id',
                'mediaserver_entries',
                $differs('media_entry_id', 'connection_id') . ' OR ' . $set('shown_episode') . ' OR ' . $set('shown_episode_hidden_at') . ' OR ' . $set('tmdb_id') . ' OR ' . $set('tvdb_id'),
                $both($ofEntry('OLD.media_entry_id'), $ofEntry('NEW.media_entry_id')),
            ),
            $trigger('server_episode_deleted', 'DELETE', 'mediaserver_entries', 'OLD.shown_episode IS NOT NULL OR OLD.tmdb_id IS NOT NULL OR OLD.tvdb_id IS NOT NULL', $mark($ofEntry('OLD.media_entry_id'))),
            $trigger('entry_moved', 'UPDATE OF media_title_id', 'media_entries', $differs('media_title_id'), $both('OLD.media_title_id', 'NEW.media_title_id')),
            $trigger('entry_deleted', 'DELETE', 'media_entries', '', $mark('OLD.media_title_id')),
            $trigger('item_moved', 'UPDATE OF media_title_id', 'media_items', $differs('media_title_id'), $both('OLD.media_title_id', 'NEW.media_title_id')),
            $trigger('item_deleted', 'DELETE', 'media_items', '', $mark('OLD.media_title_id')),
            $trigger('file_changed', 'UPDATE OF media_item_id, deleted_at', 'media_files', $differs('media_item_id') . ' OR ' . $set('deleted_at'), $both($ofItem('OLD.media_item_id'), $ofItem('NEW.media_item_id'))),
            $trigger('file_deleted', 'DELETE', 'media_files', '', $mark($ofItem('OLD.media_item_id'))),
            $trigger('connection_inserted', 'INSERT', 'connections', '', $markAll),
            $trigger(
                'connection_changed',
                'UPDATE OF enabled, deleted_at, episodes_unread_since',
                'connections',
                $differs('enabled') . ' OR ' . $set('deleted_at') . ' OR ' . $set('episodes_unread_since'),
                $markAll,
            ),
            $trigger('connection_deleted', 'DELETE', 'connections', '', $markAll),
        ];
    }

    /**
     * The columns of `$tables`, a constant that steps add their columns from, without the episode
     * map's columns that V373EpisodeMapTitles moved from `metadataprovider_titles` into
     * {@see EPISODE_MAP_TITLES}. The steps that shipped add them still, because the steps after them
     * read them there, and a fresh database and the sweep after an update leave them out.
     *
     * @param array<string, array<string, string>> $tables
     * @return array<string, array<string, string>>
     */
    private static function withoutMovedColumns(array $tables): array
    {
        foreach ($tables as $table => $columns) {
            $tables[$table] = array_filter($columns, static fn(string $column): bool => !self::moved($table, $column), ARRAY_FILTER_USE_KEY);
        }

        return $tables;
    }

    /** Whether `$column` of `$table` is one V373EpisodeMapTitles moved into {@see EPISODE_MAP_TITLES}. */
    private static function moved(string $table, string $column): bool
    {
        return $table === 'metadataprovider_titles' && in_array($column, self::EPISODE_MAP_TITLE_COLUMNS, true);
    }

    /**
     * The triggers that mark a series as owed a new grouping when the episode map changes whether
     * its files fit a provider row's order, which {@see EPISODE_MAP_TITLES} holds. A provider row the
     * map has not counted has no row, which reads as NULL, so a new row or a deleted one marks the
     * series only when it held a value. A row deleted with its provider row finds no title, because
     * the provider row's own trigger marked the series already.
     *
     * They are apart from {@see episodeOrderGroupStatements()}, because the steps that made those
     * triggers ran before the table existed.
     *
     * @return list<string>
     */
    public static function episodeMapGroupStatements(): array
    {
        $mark = static fn(string $rowId): string => "INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
        SELECT id, NULL, COALESCE(title, ''), 1 FROM media_titles WHERE id = (SELECT media_title_id FROM metadataprovider_titles WHERE id = {$rowId}) AND kind = 'series'
        ON CONFLICT(media_title_id) DO UPDATE SET owed = 1 WHERE owed = 0;";
        $trigger = static fn(string $name, string $event, string $when, string $rowId): string => 'CREATE TRIGGER IF NOT EXISTS cache_episode_order_groups_' . $name
            . "\n    AFTER " . $event . ' ON metadataprovider_episode_map_titles'
            . "\n    WHEN " . $when . "\n    BEGIN\n        " . $mark($rowId) . "\n    END";

        return [
            $trigger('map_inserted', 'INSERT', 'NEW.episodes_fit IS NOT NULL', 'NEW.provider_title_id'),
            $trigger('map_changed', 'UPDATE OF provider_title_id, episodes_fit', 'OLD.provider_title_id IS NOT NEW.provider_title_id OR OLD.episodes_fit IS NOT NEW.episodes_fit', 'NEW.provider_title_id'),
            $trigger('map_deleted', 'DELETE', 'OLD.episodes_fit IS NOT NULL', 'OLD.provider_title_id'),
        ];
    }

    /**
     * Creates the first-party title-tag catalog and its provenance-aware assignment
     * junction. The composite primary key keeps one owner row per source, and a DISTINCT read
     * over title and tag exposes the effective relationship.
     */
    private function createTitleTagTables(): void
    {
        // A tag belongs to one user-made group or none. See docs/TITLE_TAG_SYNC.md "Identity
        // and catalog".
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS tag_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    name_normalized TEXT NOT NULL UNIQUE,
    color TEXT,
    sort_order INTEGER NOT NULL DEFAULT 0,
    join_filters_json TEXT NOT NULL DEFAULT '[]',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    icon TEXT
)
SQL);

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tag_key TEXT NOT NULL UNIQUE,
                label TEXT NOT NULL,
                label_normalized TEXT NOT NULL UNIQUE,
                description TEXT NOT NULL DEFAULT \'\',
                color TEXT,
                icon TEXT,
                is_archived INTEGER NOT NULL DEFAULT 0,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                group_id INTEGER REFERENCES tag_groups(id),
                archived_at TEXT,
                archive_kind TEXT CHECK (archive_kind IS NULL OR archive_kind IN (\'user\', \'remote_deleted\')),
                archive_connection_id INTEGER REFERENCES connections(id),
                created_by_sync_connection_id INTEGER REFERENCES connections(id),
                follow_group_color INTEGER NOT NULL DEFAULT 0,
                follow_group_icon INTEGER NOT NULL DEFAULT 0,
                show_in_media_panel INTEGER NOT NULL DEFAULT 1 CHECK (show_in_media_panel IN (0, 1))
            )',
        );
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_tags_sync_creator ON tags(created_by_sync_connection_id)');
        $this->db->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS tag_group_appearance_changed
AFTER UPDATE OF color, icon ON tag_groups
BEGIN
    UPDATE tags
       SET color = CASE WHEN follow_group_color = 1 THEN NEW.color ELSE color END,
           icon = CASE WHEN follow_group_icon = 1 THEN NEW.icon ELSE icon END,
           updated_at = NEW.updated_at
     WHERE group_id = NEW.id AND (follow_group_color = 1 OR follow_group_icon = 1);
END;
CREATE TRIGGER IF NOT EXISTS tag_group_membership_changed
AFTER UPDATE OF group_id ON tags
BEGIN
    UPDATE tags
       SET color = CASE WHEN NEW.group_id IS NOT NULL AND NEW.follow_group_color = 1 THEN (SELECT color FROM tag_groups WHERE id = NEW.group_id) ELSE color END,
           icon = CASE WHEN NEW.group_id IS NOT NULL AND NEW.follow_group_icon = 1 THEN (SELECT icon FROM tag_groups WHERE id = NEW.group_id) ELSE icon END,
           follow_group_color = CASE WHEN NEW.group_id IS NULL THEN 0 ELSE NEW.follow_group_color END,
           follow_group_icon = CASE WHEN NEW.group_id IS NULL THEN 0 ELSE NEW.follow_group_icon END
     WHERE id = NEW.id AND (NEW.follow_group_color = 1 OR NEW.follow_group_icon = 1);
END;
CREATE TRIGGER IF NOT EXISTS tag_group_membership_inserted
AFTER INSERT ON tags
WHEN NEW.follow_group_color = 1 OR NEW.follow_group_icon = 1
BEGIN
    UPDATE tags
       SET color = CASE WHEN NEW.follow_group_color = 1 THEN (SELECT color FROM tag_groups WHERE id = NEW.group_id) ELSE color END,
           icon = CASE WHEN NEW.follow_group_icon = 1 THEN (SELECT icon FROM tag_groups WHERE id = NEW.group_id) ELSE icon END
     WHERE id = NEW.id;
END;
SQL);

        $this->db->exec(self::MEDIA_TITLE_TAGS_DDL);

        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS tag_definitions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind TEXT NOT NULL CHECK (kind IN ('rule', 'policy')),
    name TEXT NOT NULL,
    name_normalized TEXT NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    config_json TEXT NOT NULL DEFAULT '{}',
    stats_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (kind, name_normalized)
);
CREATE TABLE IF NOT EXISTS tag_definition_tags (
    definition_id INTEGER NOT NULL,
    tag_id INTEGER NOT NULL,
    PRIMARY KEY (definition_id, tag_id),
    FOREIGN KEY (definition_id) REFERENCES tag_definitions(id),
    FOREIGN KEY (tag_id) REFERENCES tags(id)
);
CREATE INDEX IF NOT EXISTS idx_tag_definition_tags_tag
    ON tag_definition_tags(tag_id);
CREATE TABLE IF NOT EXISTS tag_definition_titles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    definition_id INTEGER NOT NULL,
    media_title_id INTEGER,
    kind TEXT NOT NULL CHECK (kind IN ('exclusion', 'queued')),
    dedupe_key TEXT NOT NULL UNIQUE,
    reason TEXT,
    created_at TEXT NOT NULL,
    FOREIGN KEY (definition_id) REFERENCES tag_definitions(id),
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
);
CREATE INDEX IF NOT EXISTS idx_tag_definition_titles_def
    ON tag_definition_titles(definition_id, kind);
CREATE INDEX IF NOT EXISTS idx_tag_definition_titles_title
    ON tag_definition_titles(media_title_id);
CREATE TABLE IF NOT EXISTS tag_mappings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    connection_id INTEGER NOT NULL,
    remote_key TEXT NOT NULL COLLATE NOCASE,
    remote_name TEXT NOT NULL DEFAULT '',
    direction TEXT NOT NULL CHECK (direction IN ('inbound', 'outbound', 'bidirectional')),
    tag_id INTEGER NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (connection_id) REFERENCES connections(id),
    FOREIGN KEY (tag_id) REFERENCES tags(id)
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_tag_mappings_identity ON tag_mappings(connection_id, remote_key);
CREATE INDEX IF NOT EXISTS idx_tag_mappings_tag ON tag_mappings(tag_id);
SQL);
        // The tag sync settings of each connection that has them, and the remote tags the
        // user unlinked or skipped there. The settings columns carry no defaults, because
        // SettingsRegistry owns them. See docs/TITLE_TAG_SYNC.md "Connection settings".
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS tag_sync_connections (
    connection_id INTEGER PRIMARY KEY,
    sync_kind TEXT NOT NULL CHECK (sync_kind IN ('off', 'review', 'automatic')),
    direction_kind TEXT NOT NULL CHECK (direction_kind IN ('pull', 'both')),
    schedule_kind TEXT NOT NULL CHECK (schedule_kind IN ('with_app', 'own')),
    scope_kind TEXT NOT NULL CHECK (scope_kind IN ('all', 'except', 'only')),
    filters_json TEXT NOT NULL,
    clean_separators INTEGER NOT NULL,
    smart_case INTEGER NOT NULL,
    keep_short_upper INTEGER NOT NULL,
    random_colors INTEGER NOT NULL,
    random_icons INTEGER NOT NULL,
    link_same_names INTEGER NOT NULL,
    remote_delete_kind TEXT NOT NULL CHECK (remote_delete_kind IN ('archive', 'keep', 'delete')),
    last_run_at TEXT,
    last_error TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    group_colors INTEGER NOT NULL DEFAULT 0,
    group_icons INTEGER NOT NULL DEFAULT 0,
    show_in_media_panel INTEGER NOT NULL DEFAULT 1 CHECK (show_in_media_panel IN (0, 1)),
    color TEXT,
    icon TEXT,
    FOREIGN KEY (connection_id) REFERENCES connections(id)
);
CREATE TABLE IF NOT EXISTS tag_remote_skips (
    connection_id INTEGER NOT NULL,
    remote_key TEXT NOT NULL COLLATE NOCASE,
    skip_kind TEXT NOT NULL CHECK (skip_kind IN ('unlinked', 'skipped')),
    created_at TEXT NOT NULL,
    PRIMARY KEY (connection_id, remote_key),
    FOREIGN KEY (connection_id) REFERENCES connections(id)
);
CREATE TABLE IF NOT EXISTS tag_former_links (
    connection_id INTEGER NOT NULL,
    remote_name TEXT NOT NULL COLLATE NOCASE,
    tag_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (connection_id, remote_name),
    FOREIGN KEY (connection_id) REFERENCES connections(id),
    FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
);
SQL);
        // A row keeps one link from asserting its tag on one title, and changes nothing in the
        // app. It goes with its link and with its title.
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS tag_mapping_exclusions (
    mapping_id INTEGER NOT NULL,
    media_title_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (mapping_id, media_title_id),
    FOREIGN KEY (mapping_id) REFERENCES tag_mappings(id) ON DELETE CASCADE,
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_tag_mapping_exclusions_title ON tag_mapping_exclusions(media_title_id);
SQL);
        // staged_outputs holds one row per original whose verified output waits for the user
        // to accept or reject it. `review_reason` says why a task staged an output it was
        // unsure of. Its job cannot be deleted while it waits, because Accept reads the
        // options that run recorded. `media_file_id` has no foreign key, because a row finds
        // its original by `source_path` and waits through a library purge. See
        // docs/TASK_ENGINE.md "Staged output".
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS staged_outputs (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    job_id        INTEGER NOT NULL,
    task_key      TEXT    NOT NULL,
    media_file_id INTEGER NOT NULL,
    source_path   TEXT    NOT NULL,
    source_size   INTEGER NOT NULL,
    source_mtime  INTEGER NOT NULL,
    outputs_json  TEXT    NOT NULL,
    report_json   TEXT,
    bytes         INTEGER NOT NULL DEFAULT 0,
    staged_at     TEXT    NOT NULL,
    review_reason TEXT,
    UNIQUE (task_key, media_file_id),
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT
);
CREATE INDEX IF NOT EXISTS idx_staged_outputs_job ON staged_outputs(job_id);
SQL);
    }

    /**
     * Whether a library scan has the index of the file names set aside: the index exists and its
     * insert trigger is missing, which {@see \App\Library\Scanner\FileNameIndexPause} reads too.
     */
    private function fileNameIndexIsSetAside(): bool
    {
        return $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'fts5_search_file_names'") === 1
            && $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = 'fts5_search_file_names_ai'") === 0;
    }

    /**
     * Returns the canonical column list for media_files, including the FOREIGN KEY clauses,
     * shared between the fresh-database CREATE TABLE and the legacy nullable-migration
     * rebuild so the two cannot drift.
     *
     * A migration may not add a column to `media_files`. It is the append-only backbone of
     * the app: no row is ever hard deleted, and a rename or replacement inserts a new row
     * rather than updating one, so every column is paid for on every row of a table that only
     * grows, about 137k live rows and climbing. These 12 columns are the shape.
     *
     * A new fact goes in one of three places:
     *
     *  - A fact true of a subset of rows goes in its own side table keyed by `media_file_id`.
     *    `media_file_trash_entries` records where a superseded version's bytes were parked.
     *  - Provenance, what happened to this file, goes in `media_file_events`, which carries
     *    the durable per-file change log. Self-write custody in
     *    {@see \App\Library\Files\MediaFileRepository::findProducedFingerprintByPath()}
     *    is built entirely from it with no schema change.
     *  - Regenerable or derived data goes in the mediainfo_* tables or a cache.
     *
     * {@see \Tests\Unit\Library\Database\MediaFilesBackboneColumnsTest} pins this list
     * and fails the build on any addition. The answer to that failure is a side table rather
     * than an edit to the test.
     */
    private function mediaFilesColumnSql(): string
    {
        return 'id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_item_id INTEGER,
                library_id INTEGER,
                file_path TEXT NOT NULL,
                filename TEXT NOT NULL,
                file_extension TEXT NOT NULL,
                file_size INTEGER NOT NULL,
                edge_hash BLOB,
                file_mtime INTEGER NOT NULL,
                deleted_at TEXT,
                deleted_reason TEXT,
                created_at TEXT NOT NULL,
                FOREIGN KEY(media_item_id) REFERENCES media_items(id),
                FOREIGN KEY(library_id) REFERENCES libraries(id)';
    }

    /**
     * Seeks the titles held at one title. It holds only held rows, so a plain no match costs
     * the index nothing.
     */
    public const string MEDIAMANAGER_TITLE_ABSENCES_HELD_BY_INDEX
        = 'CREATE INDEX IF NOT EXISTS idx_mediamanager_title_absences_held_by ON mediamanager_title_absences(held_by_media_title_id) WHERE held_by_media_title_id IS NOT NULL';

    /**
     * Seeks deleted rows by when they were deleted. It holds only deleted rows, so a
     * `deleted_at IS NULL` term can never seek it, and no statistics can make the planner
     * walk every live file through it.
     */
    public const string MEDIA_FILES_DELETED_AT_INDEX
        = 'CREATE INDEX IF NOT EXISTS idx_media_files_deleted_at ON media_files(deleted_at) WHERE deleted_at IS NOT NULL';

    /**
     * Creates all indexes on the media_files table, including the `directory`
     * generated column and its sort/group indexes.
     */
    private function createMediaFilesIndexes(): void
    {
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_library_live ON media_files(library_id, created_at, id) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_sort_created_at ON media_files(created_at, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_sort_file_path ON media_files(file_path, id ASC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_sort_filename ON media_files(filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_sort_size ON media_files(file_size, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_sort_file_mtime ON media_files(file_mtime, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_sort_file_extension ON media_files(file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');

        // The directory-extraction generated column, VIRTUAL and so costing no storage.
        $this->ddl->addGeneratedColumnIfMissing(
            'media_files',
            'directory',
            "TEXT GENERATED ALWAYS AS (COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) VIRTUAL",
        );

        $directoryIndexChanged = $this->ddl->recreateIndexIfDefinitionChanged(
            'idx_media_files_sort_group_created_at',
            'CREATE INDEX idx_media_files_sort_group_created_at ON media_files(directory, created_at, id DESC) WHERE deleted_at IS NULL',
        );
        $directoryIndexChanged = $this->ddl->recreateIndexIfDefinitionChanged(
            'idx_media_files_sort_group_filename',
            'CREATE INDEX idx_media_files_sort_group_filename ON media_files(directory, filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL',
        ) || $directoryIndexChanged;
        $directoryIndexChanged = $this->ddl->recreateIndexIfDefinitionChanged(
            'idx_media_files_sort_group_size',
            'CREATE INDEX idx_media_files_sort_group_size ON media_files(directory, file_size, id DESC) WHERE deleted_at IS NULL',
        ) || $directoryIndexChanged;
        $directoryIndexChanged = $this->ddl->recreateIndexIfDefinitionChanged(
            'idx_media_files_sort_group_file_mtime',
            'CREATE INDEX idx_media_files_sort_group_file_mtime ON media_files(directory, file_mtime, id DESC) WHERE deleted_at IS NULL',
        ) || $directoryIndexChanged;
        $directoryIndexChanged = $this->ddl->recreateIndexIfDefinitionChanged(
            'idx_media_files_sort_group_file_extension',
            'CREATE INDEX idx_media_files_sort_group_file_extension ON media_files(directory, file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL',
        ) || $directoryIndexChanged;
        $directoryIndexChanged = $this->ddl->recreateIndexIfDefinitionChanged(
            'idx_media_files_group_dir_sorted',
            "CREATE INDEX idx_media_files_group_dir_sorted ON media_files(COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL",
        ) || $directoryIndexChanged;
        // The same grouping expression scoped to one library first, so a single-library
        // folder view seeks to its own directories instead of scanning the global path order
        // and discarding the other libraries. It is kept alongside the global index above,
        // which is the right one when no library filter is active. See
        // FolderGroupQueryBuilder::folderGroupIndexFor().
        $directoryIndexChanged = $this->ddl->recreateIndexIfDefinitionChanged(
            'idx_media_files_group_dir_by_library',
            "CREATE INDEX idx_media_files_group_dir_by_library ON media_files(library_id, COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL",
        ) || $directoryIndexChanged;

        if ($directoryIndexChanged) {
            $this->db->exec('ANALYZE media_files');
        }

        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_media_item_id ON media_files(media_item_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_edge_live ON media_files(edge_hash, file_size) WHERE deleted_at IS NULL');
        // Three indexes lead on file_path. idx_media_files_sort_file_path holds the live rows,
        // so a live path range, count or sort reads it without touching the table, at half
        // the time of the full index. idx_media_files_path_range holds every row, for the
        // reads with no deleted_at term. idx_media_files_fast_live holds the live rows with
        // their size and time, which SQLite picks for a scan's question of whether a live file
        // of that path, size, and time is known, see V301RestoredIndexes.
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_path_range ON media_files(file_path)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_files_fast_live ON media_files(file_path, file_size, file_mtime) WHERE deleted_at IS NULL');
        $this->db->exec(self::MEDIA_FILES_DELETED_AT_INDEX);
    }

    /**
     * The episodes and tracks a file's line of versions held before, one row for each entry an
     * item was linked to from `started_at` to `ended_at`, with the position it had there. An item
     * gets a row when its links are written again for other episodes, or when a file renamed to
     * another episode continues its line on another item, so a file's History still lists the
     * episodes it was on, see docs/MEDIA_IDENTITY.md "History by identity". A row is deleted only
     * with its entry or its item, which only the purge a person confirms and Split Apart's own
     * rows do.
     *
     * @var list<string>
     */
    public const array MEDIA_ENTRY_ITEM_HISTORY_DDL = [
        'CREATE TABLE IF NOT EXISTS media_entry_item_spans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            media_entry_id INTEGER NOT NULL,
            media_item_id INTEGER NOT NULL,
            position INTEGER NOT NULL CHECK (position > 0),
            started_at TEXT NOT NULL,
            ended_at TEXT NOT NULL,
            FOREIGN KEY (media_entry_id) REFERENCES media_entries(id) ON DELETE CASCADE,
            FOREIGN KEY (media_item_id) REFERENCES media_items(id) ON DELETE CASCADE
        )',
        'CREATE INDEX IF NOT EXISTS idx_media_entry_item_spans_entry ON media_entry_item_spans(media_entry_id)',
        'CREATE INDEX IF NOT EXISTS idx_media_entry_item_spans_item ON media_entry_item_spans(media_item_id)',
    ];

    /**
     * `media_items` holds one line of versions for each physical file. `kind` says what the file is,
     * a video or audio file, a side file, or a film's extra, and the CHECK lists MediaItemKind::all(),
     * which MediaItemKindTest holds the two to. An extra's line, and the line of a side file of the
     * extra, names the extra in `media_title_extra_id` and carries its key in `extra_key`, so two
     * copies of one extra are two lines with the same key. A side file's line names the line of its
     * video in `video_item_id`, which loses it when that line is purged. See docs/MEDIA_IDENTITY.md
     * "A side file has a line of its own".
     */
    public const string MEDIA_ITEMS_DDL = "CREATE TABLE IF NOT EXISTS media_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                part_number INTEGER NOT NULL DEFAULT 1 CHECK (part_number > 0),
                kind TEXT NOT NULL DEFAULT 'media' CHECK (kind IN ('media', 'companion', 'extra')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                extra_key TEXT,
                media_title_extra_id INTEGER REFERENCES media_title_extras(id),
                video_item_id INTEGER REFERENCES media_items(id) ON DELETE SET NULL,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id),
                CHECK (CASE kind WHEN 'media' THEN extra_key IS NULL WHEN 'extra' THEN extra_key IS NOT NULL ELSE 1 END),
                CHECK ((extra_key IS NULL) = (media_title_extra_id IS NULL)),
                CHECK (video_item_id IS NULL OR kind = 'companion')
            )";

    /**
     * The index that finds the side files of a video's line, which the triggers that keep a side
     * file's line in step with its video read, and so does every reader of a video's side files.
     */
    public const string MEDIA_ITEMS_VIDEO_INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_items_video ON media_items(video_item_id) WHERE video_item_id IS NOT NULL';

    /**
     * The index on the key of a film's extras as `V154FilmExtraItems` made it, unique in its title,
     * which that released step still calls. {@see CURRENT_MEDIA_ITEMS_EXTRA_KEY_INDEX} is the index
     * a database holds now.
     */
    public const string MEDIA_ITEMS_EXTRA_KEY_INDEX = "CREATE UNIQUE INDEX IF NOT EXISTS idx_media_items_extra_key
        ON media_items(media_title_id, extra_key) WHERE kind = 'extra'";

    /**
     * The index that finds the lines of a film's extras by the key, which a companion's key equals or
     * extends. It is not unique, because two copies of one extra are two lines with the extra's key,
     * and the key is unique on `media_title_extras`.
     */
    public const string CURRENT_MEDIA_ITEMS_EXTRA_KEY_INDEX = "CREATE INDEX IF NOT EXISTS idx_media_items_extra_key
        ON media_items(media_title_id, extra_key) WHERE kind = 'extra'";

    /**
     * `media_title_extras` holds one row for each extra of a film, a trailer or a featurette, found by
     * its title and its key, the extra's path below the title path, lowercased and without its
     * extension. It is the extra's identity, and each line of versions of a file of the extra names it
     * in `media_items.media_title_extra_id`, which the second index finds. See docs/MEDIA_IDENTITY.md
     * "Film extras".
     */
    public const array MEDIA_TITLE_EXTRAS_DDL = [
        "CREATE TABLE IF NOT EXISTS media_title_extras (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            media_title_id INTEGER NOT NULL,
            extra_key TEXT NOT NULL CHECK (extra_key <> ''),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
        )",
        'CREATE UNIQUE INDEX IF NOT EXISTS idx_media_title_extras_key ON media_title_extras(media_title_id, extra_key)',
    ];

    /** The index that finds the lines of one extra, which a delete of the extra reads too. */
    public const string MEDIA_ITEMS_TITLE_EXTRA_INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_items_title_extra ON media_items(media_title_extra_id)';

    /** Creates the media_items and entry/item junction indexes. Idempotent. */
    private function createMediaItemsIndexes(): void
    {
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_items_lookup ON media_items(media_title_id, part_number)');
        $this->db->exec(self::CURRENT_MEDIA_ITEMS_EXTRA_KEY_INDEX);
        $this->db->exec(self::MEDIA_ITEMS_TITLE_EXTRA_INDEX);
        $this->db->exec(self::MEDIA_ITEMS_VIDEO_INDEX);
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_media_entry_items_title ON media_entry_items(media_title_id)');
    }

    /**
     * The `notices` table, one row per key, whose prefix names one of three kinds.
     *
     * A `health.` row acknowledges one occurrence of a health issue, and health issues are
     * still computed live on each render. A `help.` row dismisses a help tip at a version. A
     * `refresh.` row is a refresh an upgrade left owed. See {@see \App\Core\Notices\NoticeKind}.
     */
    public static function noticesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS notices (
    notice_key   TEXT NOT NULL PRIMARY KEY,
    fingerprint  TEXT NOT NULL DEFAULT '',
    payload_json TEXT,
    raised_at    TEXT,
    dismissed_at TEXT
);
SQL;
    }

    /**
     * The `connection_versions` table, one row per connection config key.
     *
     * `version` is the version the monitor last saw, empty before the first probe.
     * `met_refreshes_json` lists the version refreshes the connection already raised or met
     * when it was added, so each is raised once. A fresh database holds no row, and a
     * connection with no row raises nothing on its first probe.
     */
    public static function connectionVersionsDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS connection_versions (
    connection_config_key     TEXT NOT NULL PRIMARY KEY,
    version            TEXT NOT NULL DEFAULT '',
    met_refreshes_json TEXT NOT NULL DEFAULT '[]',
    seen_at            TEXT NOT NULL
);
SQL;
    }

    /**
     * The `library_file_generations` table and the triggers that advance it. A library's
     * generation moves on every change to an existing file or link that can change which of
     * its files a folder count includes, so
     * {@see \App\Library\Libraries\FolderGroupCountCacheRepository} keeps a count only
     * while the generations it was taken at stand.
     *
     * The triggers watch every column an unfiltered count reads: a file's path, library,
     * item and deletion, and the primary entry link and item row the media type scope joins.
     * Files outside every library advance row 0. A trigger commits or rolls back with the
     * write that fired it, so no writer, crash or later code path can skip it.
     * {@see \Tests\Unit\Library\Database\LibraryFileGenerationsTest} pins the watched
     * columns against the media_files columns.
     *
     * A new file fires no trigger. A trigger makes each insert keep a statement journal of
     * every index page it touches, which costs a scan about 50 microseconds a file on Linux.
     * An insert raises the `media_files` AUTOINCREMENT sequence instead, and the count stamp
     * reads that sequence.
     *
     * @return list<string>
     */
    public static function libraryFileGenerationStatements(): array
    {
        $advanceNew = 'INSERT INTO library_file_generations (library_id, generation) VALUES (COALESCE(NEW.library_id, 0), 1)
        ON CONFLICT(library_id) DO UPDATE SET generation = generation + 1;';
        $advanceOld = 'INSERT INTO library_file_generations (library_id, generation) VALUES (COALESCE(OLD.library_id, 0), 1)
        ON CONFLICT(library_id) DO UPDATE SET generation = generation + 1;';
        $advanceItemFiles = static fn(string $itemId): string => "INSERT INTO library_file_generations (library_id, generation)
        SELECT DISTINCT COALESCE(library_id, 0), 1 FROM media_files WHERE media_item_id = {$itemId} AND deleted_at IS NULL
        ON CONFLICT(library_id) DO UPDATE SET generation = generation + 1;";

        return [
            'CREATE TABLE IF NOT EXISTS library_file_generations (
                library_id INTEGER PRIMARY KEY,
                generation INTEGER NOT NULL
            )',
            "CREATE TRIGGER IF NOT EXISTS media_files_generation_updated
    AFTER UPDATE OF media_item_id, library_id, file_path, filename, deleted_at ON media_files
    WHEN OLD.media_item_id IS NOT NEW.media_item_id
      OR OLD.library_id IS NOT NEW.library_id
      OR OLD.file_path IS NOT NEW.file_path
      OR OLD.filename IS NOT NEW.filename
      OR OLD.deleted_at IS NOT NEW.deleted_at
    BEGIN
        {$advanceOld}
        {$advanceNew}
    END",
            "CREATE TRIGGER IF NOT EXISTS media_files_generation_deleted
    AFTER DELETE ON media_files
    BEGIN
        {$advanceOld}
    END",
            'CREATE TRIGGER IF NOT EXISTS media_entry_items_generation_inserted
    AFTER INSERT ON media_entry_items
    WHEN NEW.position = 1
    BEGIN
        ' . $advanceItemFiles('NEW.media_item_id') . '
    END',
            'CREATE TRIGGER IF NOT EXISTS media_entry_items_generation_updated
    AFTER UPDATE OF media_entry_id, media_item_id, position ON media_entry_items
    BEGIN
        ' . $advanceItemFiles('OLD.media_item_id') . '
        ' . $advanceItemFiles('NEW.media_item_id') . '
    END',
            'CREATE TRIGGER IF NOT EXISTS media_entry_items_generation_deleted
    AFTER DELETE ON media_entry_items
    WHEN OLD.position = 1
    BEGIN
        ' . $advanceItemFiles('OLD.media_item_id') . '
    END',
            'CREATE TRIGGER IF NOT EXISTS media_items_generation_deleted
    AFTER DELETE ON media_items
    BEGIN
        ' . $advanceItemFiles('OLD.id') . '
    END',
        ];
    }

    /**
     * What a file's line needs to go along with its file to another title, and the index a library scan
     * finds a replaced file by.
     *
     * A line that changes its title takes its files there with one write to `media_items`, which no
     * trigger of `media_files` sees, so two triggers of its own advance the generation of the libraries
     * of its live files and work out the added date of both titles again. The date is worked out only
     * where a file of the line can move it, as the triggers of {@see currentAddedDateStatements()} do.
     *
     * A file that another file replaced at its own path and that stands at another path now, as two files
     * that swapped their names do, is found by its size and edge hash among the replaced rows alone,
     * which are few, see {@see \App\Library\Files\MediaFileRepository::findReplacedFileByEdgeHashAndSize()}.
     *
     * @return list<string>
     */
    public static function movedLineStatements(): array
    {
        $date = self::titleAddedDateSql();

        return [
            "CREATE INDEX IF NOT EXISTS idx_media_files_edge_replaced ON media_files(edge_hash, file_size) WHERE deleted_reason = 'changed'",
            "CREATE TRIGGER IF NOT EXISTS media_items_generation_title
    AFTER UPDATE OF media_title_id ON media_items
    WHEN OLD.media_title_id IS NOT NEW.media_title_id
    BEGIN
        INSERT INTO library_file_generations (library_id, generation)
        SELECT DISTINCT COALESCE(library_id, 0), 1 FROM media_files WHERE media_item_id = NEW.id AND deleted_at IS NULL
        ON CONFLICT(library_id) DO UPDATE SET generation = generation + 1;
    END",
            "CREATE TRIGGER IF NOT EXISTS media_items_title_added_moved
    AFTER UPDATE OF media_title_id ON media_items
    WHEN OLD.media_title_id IS NOT NEW.media_title_id
     AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.media_item_id = NEW.id AND " . self::countsTowardTitleDateSql('mf') . "
                    AND (mf.file_mtime <= IFNULL((SELECT mt.added_at FROM media_titles mt WHERE mt.id = OLD.media_title_id), mf.file_mtime)
                      OR mf.file_mtime < IFNULL((SELECT mt.added_at FROM media_titles mt WHERE mt.id = NEW.media_title_id), mf.file_mtime + 1)))
    BEGIN
        UPDATE media_titles SET added_at = {$date}
         WHERE id IN (OLD.media_title_id, NEW.media_title_id) AND added_at IS NOT {$date};
    END",
        ];
    }

    /**
     * The work a library scan and the background tasks owe, in three tables of the main database.
     *
     * `scan_owed_folders` holds each folder a source asked to scan while a scan of its kind had to
     * wait, one row per folder of each waiting scan, so the queued job of that kind holds no paths
     * of its own. `job_id` names the queued scan the folder waits in, which stands for the kind, and
     * `source` the trigger source that first asked. The files a watcher's events named and the ids
     * a media server's change gave the folders stay in the job's options, as a scan that runs reads
     * them. See {@see \App\Tasks\Jobs\ScanFoldersOwedRepository}.
     *
     * `scan_owed_work_items` is the ledger of the rest of the scan's owed work: one row per subject a later
     * pass owes something, by `reason`, with the `source` that drains it, the `attempts` that
     * failed, and the time it is `due_at`. The reason says whether the subject is `subject_id` or
     * `subject_path`. See {@see \App\Library\Owed\OwedWorkLedger}.
     *
     * Every write of a row takes the next number of `scan_owed_sequences` as its `written_seq`, so a
     * reader that ends the rows it read ends only rows no later write touched, whatever the clock
     * says. Both live in the main database, because a lost folder is a change no scan reads until
     * a scan of its whole library, a lost merge debt leaves a title's columns stale, and a folder
     * leaves its waiting scan in the same transaction that ends the scan.
     *
     * @return list<string>
     */
    public static function owedWorkStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS scan_owed_sequences (
                name  TEXT    PRIMARY KEY,
                value INTEGER NOT NULL
            ) WITHOUT ROWID',
            "INSERT OR IGNORE INTO scan_owed_sequences (name, value) VALUES ('scan_owed_folders', 0), ('scan_owed_work_items', 0)",
            'CREATE TABLE IF NOT EXISTS scan_owed_folders (
                id            INTEGER PRIMARY KEY,
                job_id        INTEGER NOT NULL,
                folder        TEXT    NOT NULL,
                source        TEXT    NOT NULL,
                written_seq   INTEGER NOT NULL,
                written_at    TEXT    NOT NULL,
                UNIQUE (job_id, folder)
            )',
            'CREATE TABLE IF NOT EXISTS scan_owed_work_items (
                id           INTEGER PRIMARY KEY,
                reason       TEXT    NOT NULL,
                source       TEXT    NOT NULL DEFAULT \'\',
                subject_id   INTEGER NOT NULL DEFAULT 0,
                subject_path TEXT    NOT NULL DEFAULT \'\',
                detail       TEXT,
                attempts     INTEGER NOT NULL DEFAULT 0,
                due_at       TEXT,
                written_at   TEXT    NOT NULL,
                written_seq  INTEGER NOT NULL,
                UNIQUE (reason, source, subject_id, subject_path)
            )',
            'CREATE INDEX IF NOT EXISTS idx_scan_owed_work_items_subject ON scan_owed_work_items(reason, subject_id)',
        ];
    }

    /**
     * The indexes and triggers of the owed work the ledger took from tables of its own, which
     * V363OwedTablesIntoTheLedger moved into it.
     *
     * The reasons are written out as {@see \App\Library\Owed\OwedWorkLedger} names them, because
     * the schema reads no domain class. The ledger finds a trash record by its trash path through the index on the reason and the
     * subject path, and an owed folder of a media manager by the item at the service through the
     * index on the connection and the item's ID in the detail, as the tables they came from did.
     *
     * A media server connection turned off or on, or deleted, owes its files a new date from its
     * first file, so `connections_file_added_in_use` writes the reason
     * {@see \App\Library\Owed\OwedWorkLedger::FILE_ADDED_DATES} with the place 0 in the transaction
     * of the change, see {@see \App\Library\Statistics\FileAddedDatesOwed}. A copy that a ledger of
     * the trash records settles the record of its move, so the three triggers on
     * `media_file_trash_entries` and `task_trash_copies` delete the rows of the reason
     * {@see \App\Library\Owed\OwedWorkLedger::TRASH_RECORD} with its trash path in the transaction
     * that records it, see {@see \App\Library\Files\OwedTrashRecords}. Each write of a trigger
     * takes the next number of the ledger's sequence, as every other write does.
     *
     * @return list<string>
     */
    public static function movedOwedWorkStatements(): array
    {
        $trashRecord = "'trash-record'";

        return [
            'CREATE INDEX IF NOT EXISTS idx_scan_owed_work_items_path ON scan_owed_work_items(reason, subject_path)',
            "CREATE INDEX IF NOT EXISTS idx_scan_owed_work_items_remote ON scan_owed_work_items(source, json_extract(detail, '$.remote_id'))
                WHERE reason = 'media-manager-path'",
            "CREATE TRIGGER IF NOT EXISTS connections_file_added_in_use
    AFTER UPDATE OF enabled, deleted_at ON connections
    WHEN " . ConnectionInUseSql::row('OLD') . ' IS NOT ' . ConnectionInUseSql::row('NEW') . "
     AND EXISTS (SELECT 1 FROM mediaserver_files WHERE connection_id = NEW.id)
    BEGIN
        UPDATE scan_owed_sequences SET value = value + 1 WHERE name = 'scan_owed_work_items';
        INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
        VALUES ('file-added-dates', '', NEW.id, '', '0', strftime('%Y-%m-%d %H:%M:%S', 'now'),
                (SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_work_items'))
        ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET detail = '0', written_at = excluded.written_at, written_seq = excluded.written_seq;
    END",
            "CREATE TRIGGER IF NOT EXISTS scan_owed_work_items_settle_trash_entry
    AFTER INSERT ON media_file_trash_entries
BEGIN
    DELETE FROM scan_owed_work_items WHERE reason = {$trashRecord} AND subject_path = NEW.trashed_path;
END",
            "CREATE TRIGGER IF NOT EXISTS scan_owed_work_items_settle_trash_entry_path
    AFTER UPDATE OF trashed_path ON media_file_trash_entries
BEGIN
    DELETE FROM scan_owed_work_items WHERE reason = {$trashRecord} AND subject_path = NEW.trashed_path;
END",
            "CREATE TRIGGER IF NOT EXISTS scan_owed_work_items_settle_trash_copy
    AFTER INSERT ON task_trash_copies
BEGIN
    DELETE FROM scan_owed_work_items WHERE reason = {$trashRecord} AND subject_path = NEW.trash_path;
END",
        ];
    }

    /**
     * The indexes of the owed work the ledger took from runtime.db, which
     * V366OwedWorkFromRuntimeIndexes gives the ledger and R125OwedWorkFromRuntimeIntoTheLedger moves the
     * rows of, see {@see \App\Library\Owed\OwedWorkLedger} for each reason.
     *
     * The waiting asks for a speech profile are read the latest first through an index of the asks
     * that starts with their attempts, which tells a waiting ask from a refused one. The media server
     * reads due by the clock are read by their reason and due time, and the reads that wait on a
     * server library's next scan by the connection, the library, and the file, as the indexes of
     * `mediaserver_owed_reads` read them. Both partial indexes start with a column the statements
     * that read them test, the attempts or the reason, because without one the planner prefers the
     * index on the reason when it has no statistics of the ledger. The rest are found through the
     * index on the reason and the subject, or the reason and the subject path. Each partial index
     * names its reason, so a statement that reads it writes the reason in its text.
     *
     * @return list<string>
     */
    public static function runtimeOwedWorkStatements(): array
    {
        return [
            "CREATE INDEX IF NOT EXISTS idx_scan_owed_work_items_speech ON scan_owed_work_items(attempts, written_at, subject_id)
                WHERE reason = 'speech-profile'",
            'CREATE INDEX IF NOT EXISTS idx_scan_owed_work_items_due ON scan_owed_work_items(reason, due_at)',
            "CREATE INDEX IF NOT EXISTS idx_scan_owed_work_items_server_library ON scan_owed_work_items(reason, source, json_extract(detail, '$.remote_library_id'), subject_id)
                WHERE reason = 'media-server-read' AND json_extract(detail, '$.remote_library_id') IS NOT NULL",
        ];
    }

    /**
     * One row per backup copy a task run kept in the trash that no `media_file_trash_entries`
     * row records. No foreign key holds it: `media_file_id` and `job_id` are logical, so a
     * purge or a job prune leaves the row, and the copy stays reachable until it leaves the
     * trash. See {@see \App\Library\Files\TrashCopyRepository}.
     */
    public static function taskTrashCopiesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS task_trash_copies (
    id            INTEGER PRIMARY KEY,
    media_file_id INTEGER NOT NULL,
    source_path   TEXT    NOT NULL,
    library_root  TEXT,
    job_id        INTEGER NOT NULL,
    task_key      TEXT    NOT NULL,
    role          TEXT    NOT NULL,
    trash_path    TEXT    NOT NULL,
    original_path TEXT,
    track         INTEGER,
    track_json    TEXT,
    file_size     INTEGER,
    created_at    TEXT    NOT NULL,
    trash_volume  TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_task_trash_copies_run ON task_trash_copies(job_id, media_file_id, trash_path);
CREATE INDEX IF NOT EXISTS idx_task_trash_copies_media ON task_trash_copies(media_file_id);
SQL;
    }

    /**
     * One row per move into the trash that no ledger records yet. It is written before the
     * bytes move, so a run that is ended at any point leaves the move findable. The three
     * triggers delete it in the same transaction that records the copy in
     * `media_file_trash_entries` or `task_trash_copies`, whichever writer that is. A row whose
     * owner ended is settled by {@see \App\Library\Files\OwedTrashRecordSettler}.
     *
     * `anchor_path` is the library file the copy belongs to. `held_title_path` names the title
     * a Delete Title run has not yet removed from its media manager, whose files go back if the
     * run ends first. `owner_pid` and `owner_start` name the process that moves the file.
     *
     * Only V242OwedTrashRecords creates it, and V363OwedTablesIntoTheLedger moves its rows into the
     * owed work ledger and drops it with its triggers, so a new database never has it.
     */
    public static function mediaOwedTrashRecordsDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_owed_trash_records (
    id              INTEGER PRIMARY KEY,
    trash_path      TEXT    NOT NULL,
    source_path     TEXT    NOT NULL,
    anchor_path     TEXT    NOT NULL,
    role            TEXT    NOT NULL DEFAULT '',
    media_file_id   INTEGER NOT NULL DEFAULT 0,
    original_path   TEXT,
    held_title_path TEXT,
    job_id          INTEGER NOT NULL DEFAULT 0,
    task_key        TEXT    NOT NULL DEFAULT '',
    owner_pid       INTEGER NOT NULL DEFAULT 0,
    owner_start     TEXT    NOT NULL DEFAULT '',
    created_at      TEXT    NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_media_owed_trash_records_path ON media_owed_trash_records(trash_path);
CREATE INDEX IF NOT EXISTS idx_media_owed_trash_records_job ON media_owed_trash_records(job_id);
CREATE TRIGGER IF NOT EXISTS media_owed_trash_records_settle_entry
    AFTER INSERT ON media_file_trash_entries
BEGIN
    DELETE FROM media_owed_trash_records WHERE trash_path = NEW.trashed_path;
END;
CREATE TRIGGER IF NOT EXISTS media_owed_trash_records_settle_entry_path
    AFTER UPDATE OF trashed_path ON media_file_trash_entries
BEGIN
    DELETE FROM media_owed_trash_records WHERE trash_path = NEW.trashed_path;
END;
CREATE TRIGGER IF NOT EXISTS media_owed_trash_records_settle_copy
    AFTER INSERT ON task_trash_copies
BEGIN
    DELETE FROM media_owed_trash_records WHERE trash_path = NEW.trash_path;
END;
SQL;
    }

    /**
     * The ledger of files a deleting move or an install put in the trash, one row per
     * `media_files` row. The row has no foreign key, so a purge leaves it. `source_path`,
     * `filename`, `file_size`, `trashed_at`, `trashed_reason`, `library_root` and `task_key`
     * hold what the file row and its events said, written when V166 ran and again just before a
     * purge deletes them. A reader prefers the file row while it exists.
     */
    public static function mediaFileTrashEntriesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_file_trash_entries (
    media_file_id  INTEGER PRIMARY KEY,
    trashed_path   TEXT NOT NULL,
    deleted_at     TEXT,
    deleted_reason TEXT,
    source_path    TEXT,
    filename       TEXT,
    file_size      INTEGER,
    trashed_at     TEXT,
    trashed_reason TEXT,
    library_root   TEXT,
    task_key       TEXT,
    trash_volume   TEXT
)
SQL;
    }

    /**
     * What a rejected staged output needs to wait for Accept again, kept while its copies stay
     * in the trash. It has the `staged_outputs` columns and `rejected_at`, and its job cannot be
     * deleted while it can return, because Accept reads the options that run recorded. Removing
     * the last `task_trash_copies` row of the output deletes it. See
     * {@see \App\Tasks\Staging\StagedOutputReturner}.
     */
    public static function stagedOutputRejectionsDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS staged_output_rejections (
    job_id        INTEGER NOT NULL,
    task_key      TEXT    NOT NULL,
    media_file_id INTEGER NOT NULL,
    source_path   TEXT    NOT NULL,
    source_size   INTEGER NOT NULL,
    source_mtime  INTEGER NOT NULL,
    outputs_json  TEXT    NOT NULL,
    report_json   TEXT,
    bytes         INTEGER NOT NULL DEFAULT 0,
    staged_at     TEXT    NOT NULL,
    review_reason TEXT,
    rejected_at   TEXT    NOT NULL,
    PRIMARY KEY (job_id, media_file_id),
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT
)
SQL;
    }

    /**
     * One row per in-place track edit whose old properties Restore can still write back, keyed
     * by the version the edit replaced. A write-back, a later version of the output and a
     * purge each delete it. See {@see \App\Tasks\TrackEdit\TrackRevertRepository}.
     */
    public static function taskTrackRevertsDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS task_track_reverts (
    media_file_id        INTEGER PRIMARY KEY,
    output_media_file_id INTEGER NOT NULL,
    job_id               INTEGER NOT NULL,
    revert_json          TEXT    NOT NULL,
    created_at           TEXT    NOT NULL,
    FOREIGN KEY (media_file_id) REFERENCES media_files(id),
    FOREIGN KEY (output_media_file_id) REFERENCES media_files(id)
);
CREATE INDEX IF NOT EXISTS idx_task_track_reverts_output ON task_track_reverts(output_media_file_id);
SQL;
    }

    /**
     * One row per replaced version, holding its curated MediaInfo as JSON once the
     * `mediainfo_*` rows are gone. It is not part of the identity chain, and expiring a row
     * never touches a version. See {@see \App\MediaInfo\History\MediaInfoSnapshotRepository}.
     */
    public static function mediaFileSnapshotsDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_file_snapshots (
    media_file_id INTEGER PRIMARY KEY,
    captured_at   TEXT    NOT NULL,
    snapshot_json TEXT    NOT NULL,
    FOREIGN KEY (media_file_id) REFERENCES media_files(id)
);
CREATE INDEX IF NOT EXISTS idx_media_file_snapshots_captured_at ON media_file_snapshots(captured_at);
SQL;
    }

    /**
     * One row per title folder whose name the user keeps on purpose. The Find Renamed Title Folders
     * then reports the folder only while its name is still `folder_name` and only for a
     * difference in its id, or once the media manager holds another id than `manager_id`,
     * which reads as `tvdb-81189` and is empty for a title no media manager holds.
     */
    public static function mediaTitleFolderChoicesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_title_folder_choices (
    media_title_id INTEGER PRIMARY KEY,
    folder_name    TEXT    NOT NULL,
    manager_id     TEXT    NOT NULL,
    kept_at        TEXT    NOT NULL,
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
)
SQL;
    }

    /**
     * One row per title a person made a metadata choice for. Each part is NULL until it is chosen.
     * `first_source` is a {@see \App\Config\Model\MetadataSource} value, `provider_language` a language
     * tag, and `certification_country` an ISO 3166-1 code. A series' episode order is in
     * `metadataprovider_title_choices`, because it is one provider's.
     */
    public static function titleMetadataChoicesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_title_metadata_choices (
    media_title_id        INTEGER PRIMARY KEY,
    first_source          TEXT,
    provider_language     TEXT,
    certification_country TEXT,
    use_original_title    INTEGER CHECK (use_original_title IN (0, 1)),
    chosen_at             TEXT NOT NULL,
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
)
SQL;
    }

    /**
     * One row per folder the app wrote a `.plexmatch` into. `media_title_id` is the series it was written
     * for, null once that is purged, because the file is still there. `content_hash` is of the whole
     * file, with that of the bytes before it after a space while they are replaced, and a file with
     * neither hash is someone else's. `lines_json` holds its lines, a path in the
     * folder, a season, and an episode each, and `episode_order` the id of the order of Plex's they are
     * in. An `emptied` one stays until Plex has read that, and `read_owed` is 1 while Plex has not been
     * seen to read a written one. See docs/MEDIA_SERVERS.md "The .plexmatch files".
     */
    public static function plexmatchFilesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS plexmatch_files (
    folder_path    TEXT PRIMARY KEY,
    media_title_id INTEGER,
    state_kind     TEXT NOT NULL CHECK (state_kind IN ('written', 'emptied')),
    content_hash   TEXT NOT NULL,
    lines_json     TEXT NOT NULL,
    episode_order  TEXT NOT NULL,
    read_owed      INTEGER NOT NULL DEFAULT 0 CHECK (read_owed IN (0, 1)),
    written_at     TEXT NOT NULL,
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
)
SQL;
    }

    /**
     * The two tables of the subtitle checks, which hold a person's decisions, so they live in
     * the main database and a backup holds them.
     *
     * A row of `media_subtitle_checks` says that a person checked one subtitle's content on one
     * video's content, because being in sync belongs to the pair. `subtitle_hash` is the xxh128
     * of the subtitle file's whole content, or the key the embedded tracks give a track, and the
     * video is its edge hash and size, so a rename or a move of either file keeps the check.
     *
     * A row of `media_new_subtitles` is one subtitle the New Subtitles page lists, which waits
     * while `checked_at` is empty. It names the subtitle file's latest `media_files` row, or the
     * video's row and `track_number` for a track inside the video, and it follows that file
     * through a rename or a move. Both cascade from the identity they belong to, so only the
     * purge a person confirms removes them. See docs/SUBTITLE_MANAGER.md "Subtitle checks".
     */
    public static function mediaSubtitleChecksDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_subtitle_checks (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    media_item_id   INTEGER NOT NULL,
    subtitle_kind   TEXT    NOT NULL CHECK (subtitle_kind IN ('file', 'track')),
    subtitle_hash   TEXT    NOT NULL,
    video_edge_hash BLOB    NOT NULL,
    video_size      INTEGER NOT NULL,
    check_kind      TEXT    NOT NULL,
    checked_at      TEXT    NOT NULL,
    UNIQUE (subtitle_hash, video_edge_hash, video_size, subtitle_kind, media_item_id),
    FOREIGN KEY (media_item_id) REFERENCES media_items(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_media_subtitle_checks_item ON media_subtitle_checks(media_item_id);
CREATE TABLE IF NOT EXISTS media_new_subtitles (
    id                      INTEGER PRIMARY KEY AUTOINCREMENT,
    media_item_id           INTEGER NOT NULL,
    media_file_id           INTEGER NOT NULL,
    track_number            INTEGER,
    subtitle_hash           TEXT    NOT NULL,
    source_kind             TEXT    NOT NULL,
    reason_kind             TEXT    NOT NULL,
    listed_at               TEXT    NOT NULL,
    checked_at              TEXT,
    media_subtitle_check_id INTEGER,
    FOREIGN KEY (media_item_id) REFERENCES media_items(id) ON DELETE CASCADE,
    FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
    FOREIGN KEY (media_subtitle_check_id) REFERENCES media_subtitle_checks(id) ON DELETE SET NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_media_new_subtitles_file ON media_new_subtitles(media_file_id, ifnull(track_number, -1));
CREATE INDEX IF NOT EXISTS idx_media_new_subtitles_item ON media_new_subtitles(media_item_id);
CREATE INDEX IF NOT EXISTS idx_media_new_subtitles_waiting ON media_new_subtitles(listed_at) WHERE checked_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_media_new_subtitles_check ON media_new_subtitles(media_subtitle_check_id) WHERE media_subtitle_check_id IS NOT NULL;
SQL;
    }

    /**
     * The trigger that keeps a row of `media_new_subtitles` on the media item of the file it
     * names, whatever gives the file another item: a scan that moves a subtitle onto the episode
     * it names, a reading of a name that failed earlier, a film extra that gets its own item, a
     * revive after a purge, a renumbered part, or two titles folded into one.
     *
     * It is a trigger because several statements write `media_files.media_item_id`, and a row left
     * on the earlier item shows no episode on the New Subtitles page, is missed when its video
     * changes, and is deleted with that item when a purge or a fold removes it.
     *
     * The check the row names moves with it when it was made on the earlier item, so a later
     * rewrite of the video still carries it. When the new item already holds a check of the same
     * subtitle on the same video, the row names that one instead, and the earlier check stays. A
     * file that loses its item keeps its row where it was, because a row always names an item.
     */
    public static function newSubtitlesFollowFileTrigger(): string
    {
        return <<<'SQL'
CREATE TRIGGER IF NOT EXISTS media_new_subtitles_follow_file
    AFTER UPDATE OF media_item_id ON media_files
    WHEN NEW.media_item_id IS NOT NULL AND NEW.media_item_id IS NOT OLD.media_item_id
    BEGIN
        UPDATE OR IGNORE media_subtitle_checks
           SET media_item_id = NEW.media_item_id
         WHERE id IN (SELECT n.media_subtitle_check_id FROM media_new_subtitles n
                       WHERE n.media_file_id = NEW.id AND n.media_item_id <> NEW.media_item_id
                         AND n.media_subtitle_check_id = media_subtitle_checks.id
                         AND n.media_item_id = media_subtitle_checks.media_item_id);
        UPDATE media_new_subtitles
           SET media_subtitle_check_id = (SELECT held.id FROM media_subtitle_checks own
                                            JOIN media_subtitle_checks held
                                              ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                                             AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                                             AND held.media_item_id = NEW.media_item_id
                                           WHERE own.id = media_new_subtitles.media_subtitle_check_id)
         WHERE media_file_id = NEW.id AND media_item_id <> NEW.media_item_id
           AND EXISTS (SELECT 1 FROM media_subtitle_checks own
                         JOIN media_subtitle_checks held
                           ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                          AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                          AND held.media_item_id = NEW.media_item_id
                        WHERE own.id = media_new_subtitles.media_subtitle_check_id
                          AND own.media_item_id = media_new_subtitles.media_item_id);
        UPDATE media_new_subtitles
           SET media_item_id = NEW.media_item_id
         WHERE media_file_id = NEW.id AND media_item_id <> NEW.media_item_id;
    END;
SQL;
    }

    /**
     * The trigger that keeps a row of `media_new_subtitles` on the line of the video its file goes
     * with, as {@see newSubtitlesFollowFileTrigger()} kept it on the file's item before each side
     * file had a line of its own, which that form, which earlier released steps call, still does.
     *
     * The line is the video's own line for a video and its tracks, and for a side file the line its
     * own line names in `video_item_id`, or its own line where it names no one video. The check the
     * row names moves with it as before, and a new subtitle and a person's check so stay where they
     * were when each side file got a line of its own.
     */
    public static function currentNewSubtitlesFollowFileTrigger(): string
    {
        return 'CREATE TRIGGER IF NOT EXISTS media_new_subtitles_follow_file
    AFTER UPDATE OF media_item_id ON media_files
    WHEN NEW.media_item_id IS NOT NULL AND NEW.media_item_id IS NOT OLD.media_item_id
    BEGIN
' . self::newSubtitlesFollowStatements('media_file_id = NEW.id', '(SELECT COALESCE(h.video_item_id, h.id) FROM media_items h WHERE h.id = NEW.media_item_id)') . '
    END';
    }

    /**
     * The triggers that keep the line of a side file in step with the line of its video, which the
     * side file's line names in `video_item_id`: the same links at the same positions, the same part,
     * and the same extra and key. A video's live file that moves to another line of its title and
     * leaves no live file behind takes its side files' lines along. A side file's line that takes a line of a video, when it is written
     * or later, takes the video's links, part, and extra at once, and its new subtitles and the checks
     * they name follow it there, as when a side file moved onto its video's item before. A line of a
     * side file that names no video keeps the links its writer gave it. See docs/MEDIA_IDENTITY.md
     * "A side file has a line of its own".
     *
     * @return list<string>
     */
    public static function sideFileLineTriggers(): array
    {
        // The links a side file's line drops are kept in media_entry_item_spans, as a video's are, so
        // its History still lists what it held before.
        $takesVideo = '        INSERT INTO media_entry_item_spans (media_entry_id, media_item_id, position, started_at, ended_at)
            SELECT o.media_entry_id, o.media_item_id, o.position, o.created_at, NEW.updated_at FROM media_entry_items o
             WHERE o.media_item_id = NEW.id
               AND NOT EXISTS (SELECT 1 FROM media_entry_items l WHERE l.media_item_id = NEW.video_item_id AND l.media_entry_id = o.media_entry_id AND l.position = o.position);
        DELETE FROM media_entry_items WHERE media_item_id = NEW.id;
        INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
            SELECT l.media_entry_id, NEW.id, NEW.media_title_id, l.position, l.created_at
              FROM media_entry_items l JOIN media_items v ON v.id = l.media_item_id
             WHERE l.media_item_id = NEW.video_item_id AND v.media_title_id = NEW.media_title_id;
        UPDATE media_items
           SET part_number = (SELECT v.part_number FROM media_items v WHERE v.id = NEW.video_item_id),
               media_title_extra_id = (SELECT v.media_title_extra_id FROM media_items v WHERE v.id = NEW.video_item_id),
               extra_key = (SELECT v.extra_key FROM media_items v WHERE v.id = NEW.video_item_id)
         WHERE id = NEW.id;
';

        return [
            "CREATE TRIGGER IF NOT EXISTS media_items_side_files_follow_link_added
    AFTER INSERT ON media_entry_items
    WHEN EXISTS (SELECT 1 FROM media_items c WHERE c.video_item_id = NEW.media_item_id)
    BEGIN
        INSERT OR IGNORE INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
            SELECT NEW.media_entry_id, c.id, c.media_title_id, NEW.position, NEW.created_at
              FROM media_items c WHERE c.video_item_id = NEW.media_item_id AND c.media_title_id = NEW.media_title_id;
    END",
            "CREATE TRIGGER IF NOT EXISTS media_items_side_files_follow_link_removed
    AFTER DELETE ON media_entry_items
    WHEN EXISTS (SELECT 1 FROM media_items c WHERE c.video_item_id = OLD.media_item_id)
    BEGIN
        INSERT INTO media_entry_item_spans (media_entry_id, media_item_id, position, started_at, ended_at)
            SELECT o.media_entry_id, o.media_item_id, o.position, o.created_at, datetime('now')
              FROM media_entry_items o JOIN media_items c ON c.id = o.media_item_id
             WHERE o.media_entry_id = OLD.media_entry_id AND c.video_item_id = OLD.media_item_id;
        DELETE FROM media_entry_items
         WHERE media_entry_id = OLD.media_entry_id
           AND media_item_id IN (SELECT c.id FROM media_items c WHERE c.video_item_id = OLD.media_item_id);
    END",
            "CREATE TRIGGER IF NOT EXISTS media_items_side_files_follow_line
    AFTER UPDATE OF part_number, media_title_extra_id, extra_key ON media_items
    WHEN NEW.kind <> 'companion'
     AND (NEW.part_number IS NOT OLD.part_number OR NEW.media_title_extra_id IS NOT OLD.media_title_extra_id OR NEW.extra_key IS NOT OLD.extra_key)
    BEGIN
        UPDATE media_items
           SET part_number = NEW.part_number, media_title_extra_id = NEW.media_title_extra_id, extra_key = NEW.extra_key, updated_at = NEW.updated_at
         WHERE video_item_id = NEW.id;
    END",
            "CREATE TRIGGER IF NOT EXISTS media_items_side_file_written_with_video
    AFTER INSERT ON media_items
    WHEN NEW.video_item_id IS NOT NULL
    BEGIN
" . $takesVideo . "    END",
            "CREATE TRIGGER IF NOT EXISTS media_files_side_files_follow_video
    AFTER UPDATE OF media_item_id ON media_files
    WHEN OLD.media_item_id IS NOT NULL AND NEW.media_item_id IS NOT NULL AND NEW.media_item_id IS NOT OLD.media_item_id
     AND NEW.deleted_at IS NULL
     AND EXISTS (SELECT 1 FROM media_items c WHERE c.video_item_id = OLD.media_item_id)
     AND (SELECT kind FROM media_items WHERE id = NEW.media_item_id) <> 'companion'
     AND NOT EXISTS (SELECT 1 FROM media_files o WHERE o.media_item_id = OLD.media_item_id AND o.deleted_at IS NULL)
    BEGIN
        UPDATE media_items SET video_item_id = NEW.media_item_id
         WHERE video_item_id = OLD.media_item_id
           AND media_title_id = (SELECT v.media_title_id FROM media_items v WHERE v.id = NEW.media_item_id);
    END",
            "CREATE TRIGGER IF NOT EXISTS media_items_side_file_takes_video
    AFTER UPDATE OF video_item_id ON media_items
    WHEN NEW.video_item_id IS NOT NULL AND NEW.video_item_id IS NOT OLD.video_item_id
    BEGIN
" . $takesVideo . self::newSubtitlesFollowStatements('media_file_id IN (SELECT f.id FROM media_files f WHERE f.media_item_id = NEW.id)', 'NEW.video_item_id') . "
    END",
            "CREATE TRIGGER IF NOT EXISTS media_items_side_file_leaves_video
    AFTER UPDATE OF video_item_id ON media_items
    WHEN NEW.video_item_id IS NULL AND OLD.video_item_id IS NOT NULL
    BEGIN
" . self::newSubtitlesFollowStatements('media_file_id IN (SELECT f.id FROM media_files f WHERE f.media_item_id = NEW.id)', 'NEW.id') . "
    END",
        ];
    }

    /**
     * The statements that move the rows of `media_new_subtitles` whose file `$files` selects onto the
     * line `$line`, with the checks they name, as {@see newSubtitlesFollowFileTrigger()} moves them.
     */
    private static function newSubtitlesFollowStatements(string $files, string $line): string
    {
        return "        UPDATE OR IGNORE media_subtitle_checks
           SET media_item_id = {$line}
         WHERE id IN (SELECT n.media_subtitle_check_id FROM media_new_subtitles n
                       WHERE n.{$files} AND n.media_item_id <> {$line}
                         AND n.media_subtitle_check_id = media_subtitle_checks.id
                         AND n.media_item_id = media_subtitle_checks.media_item_id);
        UPDATE media_new_subtitles
           SET media_subtitle_check_id = (SELECT held.id FROM media_subtitle_checks own
                                            JOIN media_subtitle_checks held
                                              ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                                             AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                                             AND held.media_item_id = {$line}
                                           WHERE own.id = media_new_subtitles.media_subtitle_check_id)
         WHERE {$files} AND media_item_id <> {$line}
           AND EXISTS (SELECT 1 FROM media_subtitle_checks own
                         JOIN media_subtitle_checks held
                           ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                          AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                          AND held.media_item_id = {$line}
                        WHERE own.id = media_new_subtitles.media_subtitle_check_id
                          AND own.media_item_id = media_new_subtitles.media_item_id);
        UPDATE media_new_subtitles
           SET media_item_id = {$line}
         WHERE {$files} AND media_item_id <> {$line};";
    }

    /**
     * One row per file version whose bytes Record File Checksums read, with the checksum and the
     * size and modified time the file had at that read. `kind` names the checksum, `xxh128`,
     * which is for finding damage and not for security. Check Files Against Checksums reads the
     * file again and compares: the same size and modified time with other bytes is damage that
     * nothing reported, and another size or modified time is an ordinary change.
     *
     * A row belongs to one `media_files` row, one version of a file. A file renamed, moved, or
     * changed at its own path gets a new row, and its checksum is found through the rows it
     * replaced, which share its `media_item_id`, so a rename keeps the checksum and a change is
     * told apart from damage. `checked_at` is when a check last found the bytes the same, and is
     * empty until one has. A purge deletes the checksum before the file's row, in
     * MediaFileRemovalRepository::deleteFilesByIds().
     */
    public static function mediaFileChecksumsDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_file_checksums (
    media_file_id INTEGER PRIMARY KEY,
    kind          TEXT    NOT NULL,
    checksum      TEXT    NOT NULL,
    file_size     INTEGER NOT NULL,
    file_mtime    INTEGER NOT NULL,
    recorded_at   TEXT    NOT NULL,
    checked_at    TEXT,
    FOREIGN KEY (media_file_id) REFERENCES media_files(id)
)
SQL;
    }

    /**
     * What a subtitle manager such as Bazarr recorded about each subtitle it downloaded, which the
     * New Subtitles page shows while the subtitle manager is down, so it lives in the main
     * database beside the subtitle checks.
     *
     * `subtitle_hash` is the subtitle's content hash as the checks key it, so a rename or a move
     * keeps the row. `outcome` is `found` when the history named the download under the ids
     * Tabularr holds for the video, `other_ids` when it named other ids, which means the subtitle
     * manager follows another Sonarr or Radarr, and `not_listed` when it named none. `score` is a
     * percentage, `matches_json` and `missed_matches_json` are JSON lists of the subtitle manager's words,
     * `action` is a `SubtitleDownloadAction`, and `asked` counts the reads, because a download the
     * trigger reports is in the history only seconds after the trigger's call. `connection_id` is
     * the subtitle manager's `connections.id`, whose deletion clears its rows. `sync_offset_ms` and
     * `sync_scale` are what the subtitle manager's own sync did to the subtitle, the offset in
     * milliseconds, later when positive, and the frame rate factor, and are empty when its history
     * holds no sync of the subtitle.
     */
    public static function mediaSubtitleDownloadsDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_subtitle_downloads (
    subtitle_hash       TEXT    PRIMARY KEY,
    connection_id       INTEGER NOT NULL,
    outcome             TEXT    NOT NULL CHECK (outcome IN ('found', 'other_ids', 'not_listed')),
    provider            TEXT    NOT NULL DEFAULT '',
    score               REAL,
    matches_json        TEXT    NOT NULL DEFAULT '[]',
    missed_matches_json TEXT    NOT NULL DEFAULT '[]',
    action              TEXT,
    asked               INTEGER NOT NULL DEFAULT 1,
    read_at             TEXT    NOT NULL,
    sync_offset_ms      INTEGER,
    sync_scale          REAL
);
CREATE INDEX IF NOT EXISTS idx_media_subtitle_downloads_connection ON media_subtitle_downloads(connection_id);
SQL;
    }

    /**
     * One row per title whose new folder Sonarr or Radarr has not taken yet, because it did
     * not answer when the title moved. `from_path` is the local folder the service held the
     * item at, and the folder is sent only while the service still holds the item there. See
     * {@see \App\Connections\Servarr\Updates\ServarrOwedPathSender}.
     *
     * Only V171MediaManagerOwedPaths creates it, and V363OwedTablesIntoTheLedger moves its rows into
     * the owed work ledger and drops it, so a new database never has it.
     */
    public static function mediaManagerOwedPathsDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS mediamanager_owed_paths (
    media_title_id INTEGER NOT NULL,
    connection_id  INTEGER NOT NULL,
    remote_id      TEXT    NOT NULL,
    from_path      TEXT    NOT NULL,
    owed_at        TEXT    NOT NULL,
    attempted_at   TEXT,
    last_error     TEXT,
    PRIMARY KEY (media_title_id, connection_id),
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
    FOREIGN KEY (connection_id) REFERENCES connections(id)
);
CREATE INDEX IF NOT EXISTS idx_mediamanager_owed_paths_remote ON mediamanager_owed_paths(connection_id, remote_id);
SQL;
    }

    /**
     * What a title was last held with, one row per title and media manager connection that let it
     * go. {@see \App\MediaManager\Repositories\MediaManagerTitleRepository::release()} writes it as
     * it deletes the title's row of `mediamanager_titles`, so the title is unmanaged everywhere and
     * only Add Titles Back to Media Manager reads what it was held with. See V338ReleasedTitles.
     */
    public static function mediaManagerReleasedTitlesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS mediamanager_released_titles (
    media_title_id               INTEGER NOT NULL,
    connection_id                INTEGER NOT NULL,
    service                      TEXT    NOT NULL,
    quality_profile              TEXT,
    monitored                    INTEGER,
    series_type                  TEXT,
    genres_json                  TEXT,
    tvdb_id                      INTEGER,
    tmdb_id                      INTEGER,
    musicbrainz_artist_id        TEXT,
    musicbrainz_release_group_id TEXT,
    artist_title                 TEXT,
    released_at                  TEXT    NOT NULL,
    PRIMARY KEY (media_title_id, connection_id),
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
    FOREIGN KEY (connection_id) REFERENCES connections(id)
);
CREATE INDEX IF NOT EXISTS idx_mediamanager_released_titles_connection ON mediamanager_released_titles(connection_id);
SQL;
    }

    /**
     * The `process_leases` table, public so a repository test builds the real table and its
     * CHECK on `role`. `server_pid` and `server_start_mark` name the web server the holder
     * belongs to, as {@see \App\Core\Process\ServerProcess}, and 0 names none.
     */
    public static function processLeasesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS process_leases (
    role           TEXT    PRIMARY KEY CHECK (role IN ('background')),
    instance_token TEXT    NOT NULL DEFAULT '',
    holder_pid     INTEGER NOT NULL DEFAULT 0,
    holder_host    TEXT    NOT NULL DEFAULT '',
    heartbeat_at   TEXT,
    server_pid        INTEGER NOT NULL DEFAULT 0,
    server_start_mark TEXT    NOT NULL DEFAULT ''
);
SQL;
    }

    /** The zero row for the background role, a lease with no holder. It is idempotent. */
    public static function processLeasesSeedSql(): string
    {
        return <<<'SQL'
INSERT OR IGNORE INTO process_leases (role, instance_token, holder_pid, holder_host, heartbeat_at)
VALUES ('background', '', 0, '', NULL);
SQL;
    }

    /**
     * The `triggers` table and its ordered `trigger_task_presets`.
     *
     * A trigger is a stored webhook: a name, the app that calls it, the task it starts and the
     * API token the caller presents. `token_id` is null for a trigger imported from a settings
     * bundle, because tokens never travel. `connection_config_key` is the `connections.config_key` of
     * the connection Setup made the trigger for, and NULL for any other trigger. `uid` names the
     * trigger in its hook URL and survives a settings import. `retired_hook_path` holds the URL
     * path a person must replace in the calling app, until Settings, Triggers says it was copied.
     * A preset a trigger uses cannot be deleted.
     *
     * @return list<string>
     */
    public static function triggerStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS triggers (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                name       TEXT    NOT NULL,
                source     TEXT    NOT NULL,
                task_key   TEXT    NOT NULL,
                token_id   INTEGER,
                is_enabled INTEGER NOT NULL DEFAULT 1 CHECK (is_enabled IN (0, 1)),
                created_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                connection_config_key TEXT,
                uid        TEXT,
                retired_hook_path TEXT,
                FOREIGN KEY (token_id) REFERENCES api_tokens(id) ON DELETE SET NULL
            )',
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_triggers_name ON triggers(name COLLATE NOCASE)',
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_triggers_uid ON triggers(uid)',
            'CREATE TABLE IF NOT EXISTS trigger_task_presets (
                trigger_id INTEGER NOT NULL,
                position   INTEGER NOT NULL,
                preset_id  INTEGER NOT NULL,
                PRIMARY KEY (trigger_id, position),
                UNIQUE (trigger_id, preset_id),
                FOREIGN KEY (trigger_id) REFERENCES triggers(id) ON DELETE CASCADE,
                FOREIGN KEY (preset_id) REFERENCES task_presets(id) ON DELETE RESTRICT
            )',
        ];
    }

    /**
     * The `notification_targets` table and the `notification_subscriptions` of each target.
     *
     * A target is where the app sends its events: a name, a kind such as `webhook`, its
     * settings, its stored secrets and its own path rules. A subscription names one event
     * kind a target receives, with the conditions that narrow it.
     * {@see \App\Notifications\NotificationTargetRepository} owns both.
     *
     * @return list<string>
     */
    public static function notificationStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS notification_targets (
                id                 INTEGER PRIMARY KEY AUTOINCREMENT,
                name               TEXT    NOT NULL,
                kind               TEXT    NOT NULL,
                is_enabled         INTEGER NOT NULL DEFAULT 1 CHECK (is_enabled IN (0, 1)),
                settings_json      TEXT    NOT NULL DEFAULT '{}',
                secrets_json       TEXT    NOT NULL DEFAULT '{}',
                path_mappings_json TEXT    NOT NULL DEFAULT '[]',
                script_name        TEXT,
                script_sha256      TEXT,
                created_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_notification_targets_name ON notification_targets(name COLLATE NOCASE)',
            "CREATE TABLE IF NOT EXISTS notification_subscriptions (
                target_id       INTEGER NOT NULL,
                event_kind      TEXT    NOT NULL,
                conditions_json TEXT    NOT NULL DEFAULT '{}',
                PRIMARY KEY (target_id, event_kind),
                FOREIGN KEY (target_id) REFERENCES notification_targets(id) ON DELETE CASCADE
            ) WITHOUT ROWID",
        ];
    }

    /**
     * The `script_tasks` table, one row per file the data root's tasks folder has held.
     *
     * A row holds the file's state, the declaration and fingerprint the user approved, the
     * latest probe's fingerprint with its declaration or its error, and the state a Missing
     * row had before its file left.
     * {@see \App\Tasks\Scripts\ScriptTaskRepository} owns it.
     *
     * @return list<string>
     */
    public static function scriptTaskStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS script_tasks (
                id                       INTEGER PRIMARY KEY AUTOINCREMENT,
                file_name                TEXT    NOT NULL,
                task_key                 TEXT,
                state                    TEXT    NOT NULL DEFAULT 'new'
                                         CHECK (state IN ('new', 'on', 'off', 'changed', 'failed', 'missing')),
                approved_sha256          TEXT,
                approved_definition_json TEXT,
                approved_at              TEXT,
                probe_sha256             TEXT,
                probe_definition_json    TEXT,
                probe_error              TEXT,
                probed_at                TEXT,
                state_before_missing     TEXT,
                state_changed_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at               TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_script_tasks_file_name ON script_tasks(file_name)',
        ];
    }

    /**
     * The `media_files.deleted_reason` values of a row a newer version of the same file
     * replaced, such as a conversion's original or a file renamed in its folder, so the file
     * itself never left the library. A title's date from its files counts these rows, which
     * keeps the date a rewrite would otherwise move to the day of the rewrite. They are
     * `DeleteReason`'s processed, changed, renamed, moved, consumed, joined,
     * media_manager_upgraded and upload_replaced, which a test holds in step.
     *
     * @var list<string>
     */
    public const array ADDED_DATE_SUCCEEDED_REASONS = [
        'processed', 'changed', 'renamed', 'moved', 'consumed', 'joined', 'media_manager_upgraded', 'upload_replaced',
    ];

    /**
     * A modified time before 1990, as a unix epoch, which is a placeholder rather than a date.
     * It is `LibraryAddedDates::SENTINEL_BEFORE_EPOCH`, which a test holds in step.
     */
    public const int ADDED_DATE_FILE_SINCE = 631_152_000;

    /**
     * The date a title joined the library, as SQL that reads the title row aliased
     * `media_titles`: the earliest `remote_added_at` across the rows its media managers and
     * media servers in use hold, and when none dates it, the oldest `file_mtime` of its files.
     * A connection that is off gives the date nothing, as it gives every other read nothing. A file counts while it
     * is live and after a newer version replaced it (see {@see ADDED_DATE_SUCCEEDED_REASONS}),
     * and a date before 1990 never counts. `COALESCE` reads the files only for a title no source
     * dates.
     */
    public static function titleAddedDateSql(): string
    {
        return 'COALESCE(
            ' . self::titleSourceDateSql() . ",
            (SELECT MIN(mf.file_mtime) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
              WHERE mi.media_title_id = media_titles.id AND " . self::countsTowardTitleDateSql('mf') . '))';
    }

    /**
     * The first half of {@see titleAddedDateSql()}: the earliest `remote_added_at` across the rows
     * the media managers and media servers in use hold for the title row aliased `media_titles`,
     * or null when none dates it, which is when the title takes its files' date.
     */
    public static function titleSourceDateSql(): string
    {
        $since = "'1990-01-01'";

        return "(SELECT MIN(CAST(strftime('%s', added) AS INTEGER)) FROM (
                SELECT remote_added_at AS added FROM mediamanager_titles WHERE media_title_id = media_titles.id AND remote_added_at >= {$since}
                  AND " . ConnectionInUseSql::predicate('connection_id') . "
                UNION ALL
                SELECT remote_added_at FROM mediaserver_titles WHERE media_title_id = media_titles.id AND remote_added_at >= {$since}
                  AND " . ConnectionInUseSql::predicate('connection_id') . '
            ))';
    }

    /** Whether the `media_files` row under `$row` counts toward its title's date, as 0 or 1. */
    public static function countsTowardTitleDateSql(string $row): string
    {
        return "({$row}.file_mtime >= " . self::ADDED_DATE_FILE_SINCE . " AND ({$row}.deleted_at IS NULL OR COALESCE({$row}.deleted_reason, '') IN ('"
            . implode("', '", self::ADDED_DATE_SUCCEEDED_REASONS) . "')))";
    }

    /**
     * Each file's date from its media servers in use, as `media_file_id, added_at` rows, for the
     * files that `$fileCondition` picks from `mediaserver_files`: the earliest `remote_added_at`
     * of a connection in use from 1990 on. A file no such row dates gives no row. The triggers and
     * {@see \App\Library\Statistics\FileAddedDatesOwed} both date a file with it.
     * `$fileCondition` is code-built SQL over `media_file_id`, never a value.
     */
    public static function fileServerAddedDatesSql(string $fileCondition): string
    {
        return "SELECT media_file_id, MIN(CAST(strftime('%s', remote_added_at) AS INTEGER)) FROM mediaserver_files
         WHERE {$fileCondition} AND remote_added_at >= '1990-01-01' AND " . ConnectionInUseSql::predicate('connection_id') . "
         GROUP BY media_file_id HAVING MIN(CAST(strftime('%s', remote_added_at) AS INTEGER)) IS NOT NULL";
    }

    /**
     * When each title and each file joined the library, as unix epochs that triggers keep
     * current. `media_titles.added_at` is {@see titleAddedDateSql()}: its sources' earliest
     * date, else its files' oldest modified time. `media_file_server_added_dates` holds the
     * earliest its media servers in use report for a file, and a file no such server dates has
     * no row. A source date before 1990 is a placeholder, such as `0001-01-01`, and is skipped.
     *
     * A connection turned off or on, or deleted, dates its titles again in the same statement,
     * because a title holds few rows. Its files are dated again in a background run instead,
     * because a media server can hold half a million file rows, which took 3 to 5 seconds to date
     * again: the trigger `connections_file_added_in_use` of {@see movedOwedWorkStatements()} records
     * the connection in the owed work ledger with the place the run has reached, and
     * {@see \App\Library\Statistics\FileAddedDatesOwed} dates its files a range at a time from
     * that place. A connection changed again while the run passes its files starts again from the
     * first file.
     *
     * Triggers keep both, so no writer of the source tables or of the file chain can leave a
     * date stale. A file trigger works the title's date out again only when the change can
     * move it: a file that counts arriving earlier than the date, or one at or before the date
     * leaving, and the title is written only when its date changes. A sync or a scan that
     * changes nothing pays only each trigger's WHEN test. The readers are
     * {@see \App\Library\Statistics\LibraryAddedDates}.
     *
     * @return list<string>
     */
    public static function currentAddedDateStatements(): array
    {
        $since = "'1990-01-01'";
        $date = self::titleAddedDateSql();
        $titleRecompute = static fn(string $id): string => "UPDATE media_titles SET added_at = {$date}
            WHERE id = {$id} AND added_at IS NOT {$date};";
        $fileRecompute = static fn(string $id): string => "DELETE FROM media_file_server_added_dates WHERE media_file_id = {$id};
        INSERT INTO media_file_server_added_dates (media_file_id, added_at)
        " . self::fileServerAddedDatesSql("media_file_id = {$id}") . ';';
        // The title of the item `$row` names, and its stored date.
        $titleOf = static fn(string $row): string => "(SELECT media_title_id FROM media_items WHERE id = {$row}.media_item_id)";
        $dateOf = static fn(string $row): string => "(SELECT mt.added_at FROM media_items mi JOIN media_titles mt ON mt.id = mi.media_title_id WHERE mi.id = {$row}.media_item_id)";
        // A counted file at or before the date leaves, which can make the date later.
        $mayLeave = static fn(string $row): string => self::countsTowardTitleDateSql($row) . " AND {$row}.media_item_id IS NOT NULL
            AND {$row}.file_mtime <= IFNULL(" . $dateOf($row) . ", {$row}.file_mtime)";
        // A counted file earlier than the date, or than no date, arrives, which can make it earlier.
        $mayArrive = static fn(string $row): string => self::countsTowardTitleDateSql($row) . " AND {$row}.media_item_id IS NOT NULL
            AND {$row}.file_mtime < IFNULL(" . $dateOf($row) . ", {$row}.file_mtime + 1)";
        // Such a file's own time is the title's date, unless a source dates the title, because the
        // date was the oldest time of the title's other files. The title's files are not read again,
        // because a title that many titles merge into, or a long series a scan adds to, would read
        // every one of its files for each file that arrives.
        $arrive = static fn(string $row): string => "UPDATE media_titles SET added_at = {$row}.file_mtime
            WHERE id = " . $titleOf($row) . " AND (added_at IS NULL OR {$row}.file_mtime < added_at) AND " . self::titleSourceDateSql() . ' IS NULL;';

        $statements = [
            'CREATE INDEX IF NOT EXISTS idx_media_titles_added_at ON media_titles(added_at)',
            'CREATE TABLE IF NOT EXISTS media_file_server_added_dates (
                media_file_id INTEGER PRIMARY KEY,
                added_at INTEGER NOT NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id)
            )',
            'CREATE INDEX IF NOT EXISTS idx_media_file_server_added_dates_added_at ON media_file_server_added_dates(added_at)',
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_inserted
    AFTER INSERT ON mediaserver_files
    WHEN NEW.remote_added_at >= {$since} AND strftime('%s', NEW.remote_added_at) IS NOT NULL
     AND " . ConnectionInUseSql::predicate('NEW.connection_id') . "
    BEGIN
        INSERT INTO media_file_server_added_dates (media_file_id, added_at)
        VALUES (NEW.media_file_id, CAST(strftime('%s', NEW.remote_added_at) AS INTEGER))
        ON CONFLICT(media_file_id) DO UPDATE SET added_at = MIN(added_at, excluded.added_at);
    END",
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_updated
    AFTER UPDATE OF media_file_id, remote_added_at ON mediaserver_files
    WHEN OLD.media_file_id IS NOT NEW.media_file_id OR OLD.remote_added_at IS NOT NEW.remote_added_at
    BEGIN
        " . $fileRecompute('OLD.media_file_id') . "
        " . $fileRecompute('NEW.media_file_id') . "
    END",
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_deleted
    AFTER DELETE ON mediaserver_files
    WHEN OLD.remote_added_at >= {$since}
    BEGIN
        " . $fileRecompute('OLD.media_file_id') . "
    END",
            "CREATE TRIGGER IF NOT EXISTS media_files_title_added_inserted
    AFTER INSERT ON media_files
    WHEN " . $mayArrive('NEW') . "
    BEGIN
        " . $arrive('NEW') . "
    END",
            // The file's old title is dated again from its files only when the file was at or before
            // its date, and then the title it is at now takes the file's time when that is earlier.
            "CREATE TRIGGER IF NOT EXISTS media_files_title_added_updated
    AFTER UPDATE OF media_item_id, file_mtime, deleted_at, deleted_reason ON media_files
    WHEN (OLD.media_item_id IS NOT NEW.media_item_id OR OLD.file_mtime IS NOT NEW.file_mtime
          OR " . self::countsTowardTitleDateSql('OLD') . ' IS NOT ' . self::countsTowardTitleDateSql('NEW') . ')
     AND ((' . $mayLeave('OLD') . ') OR (' . $mayArrive('NEW') . "))
    BEGIN
        UPDATE media_titles SET added_at = {$date}
         WHERE id = " . $titleOf('OLD') . ' AND (' . $mayLeave('OLD') . ") AND added_at IS NOT {$date};
        UPDATE media_titles SET added_at = NEW.file_mtime
         WHERE id = " . $titleOf('NEW') . ' AND (' . $mayArrive('NEW') . ') AND ' . self::titleSourceDateSql() . " IS NULL;
    END",
            "CREATE TRIGGER IF NOT EXISTS media_files_title_added_deleted
    AFTER DELETE ON media_files
    WHEN " . $mayLeave('OLD') . "
    BEGIN
        " . $titleRecompute($titleOf('OLD')) . "
    END",
        ];
        // A connection turned off or on, or deleted, dates again every title it holds a row of.
        $statements[] = "CREATE TRIGGER IF NOT EXISTS connections_title_added_in_use
    AFTER UPDATE OF enabled, deleted_at ON connections
    WHEN " . ConnectionInUseSql::row('OLD') . ' IS NOT ' . ConnectionInUseSql::row('NEW') . "
    BEGIN
        UPDATE media_titles SET added_at = {$date}
         WHERE id IN (SELECT media_title_id FROM mediamanager_titles WHERE connection_id = NEW.id
                      UNION SELECT media_title_id FROM mediaserver_titles WHERE connection_id = NEW.id)
           AND added_at IS NOT {$date};
    END";
        foreach (['mediamanager_titles', 'mediaserver_titles'] as $table) {
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_inserted
    AFTER INSERT ON {$table}
    WHEN NEW.remote_added_at >= {$since}
    BEGIN
        " . $titleRecompute('NEW.media_title_id') . "
    END";
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_updated
    AFTER UPDATE OF media_title_id, remote_added_at ON {$table}
    WHEN OLD.media_title_id IS NOT NEW.media_title_id OR OLD.remote_added_at IS NOT NEW.remote_added_at
    BEGIN
        " . $titleRecompute('OLD.media_title_id') . "
        " . $titleRecompute('NEW.media_title_id') . "
    END";
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_deleted
    AFTER DELETE ON {$table}
    WHEN OLD.remote_added_at >= {$since}
    BEGIN
        " . $titleRecompute('OLD.media_title_id') . "
    END";
        }

        return $statements;
    }

    /**
     * The added date statements as `V150AddedDates` made them, which that released step still
     * calls: the index, the side table, the media server file triggers, and title triggers that
     * read the sources alone. {@see currentAddedDateStatements()} is the current set, and
     * `V327TitleAddedDatesFromFiles` replaces these title triggers with its own.
     *
     * @return list<string>
     */
    public static function addedDateStatements(): array
    {
        $since = "'1990-01-01'";
        $titleRecompute = static fn(string $id): string => "UPDATE media_titles SET added_at = (
            SELECT MIN(CAST(strftime('%s', added) AS INTEGER)) FROM (
                SELECT remote_added_at AS added FROM mediamanager_titles WHERE media_title_id = {$id} AND remote_added_at >= {$since}
                UNION ALL
                SELECT remote_added_at FROM mediaserver_titles WHERE media_title_id = {$id} AND remote_added_at >= {$since}
            )) WHERE id = {$id};";
        $fileRecompute = static fn(string $id): string => "DELETE FROM media_file_server_added_dates WHERE media_file_id = {$id};
        INSERT INTO media_file_server_added_dates (media_file_id, added_at)
        SELECT media_file_id, MIN(CAST(strftime('%s', remote_added_at) AS INTEGER)) FROM mediaserver_files
         WHERE media_file_id = {$id} AND remote_added_at >= {$since}
         GROUP BY media_file_id HAVING MIN(CAST(strftime('%s', remote_added_at) AS INTEGER)) IS NOT NULL;";

        $statements = [
            'CREATE INDEX IF NOT EXISTS idx_media_titles_added_at ON media_titles(added_at)',
            'CREATE TABLE IF NOT EXISTS media_file_server_added_dates (
                media_file_id INTEGER PRIMARY KEY,
                added_at INTEGER NOT NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id)
            )',
            'CREATE INDEX IF NOT EXISTS idx_media_file_server_added_dates_added_at ON media_file_server_added_dates(added_at)',
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_inserted
    AFTER INSERT ON mediaserver_files
    WHEN NEW.remote_added_at >= {$since} AND strftime('%s', NEW.remote_added_at) IS NOT NULL
    BEGIN
        INSERT INTO media_file_server_added_dates (media_file_id, added_at)
        VALUES (NEW.media_file_id, CAST(strftime('%s', NEW.remote_added_at) AS INTEGER))
        ON CONFLICT(media_file_id) DO UPDATE SET added_at = MIN(added_at, excluded.added_at);
    END",
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_updated
    AFTER UPDATE OF media_file_id, remote_added_at ON mediaserver_files
    WHEN OLD.media_file_id IS NOT NEW.media_file_id OR OLD.remote_added_at IS NOT NEW.remote_added_at
    BEGIN
        " . $fileRecompute('OLD.media_file_id') . "
        " . $fileRecompute('NEW.media_file_id') . "
    END",
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_deleted
    AFTER DELETE ON mediaserver_files
    WHEN OLD.remote_added_at >= {$since}
    BEGIN
        " . $fileRecompute('OLD.media_file_id') . "
    END",
        ];
        foreach (['mediamanager_titles', 'mediaserver_titles'] as $table) {
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_inserted
    AFTER INSERT ON {$table}
    WHEN NEW.remote_added_at >= {$since}
    BEGIN
        " . $titleRecompute('NEW.media_title_id') . "
    END";
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_updated
    AFTER UPDATE OF media_title_id, remote_added_at ON {$table}
    WHEN OLD.media_title_id IS NOT NEW.media_title_id OR OLD.remote_added_at IS NOT NEW.remote_added_at
    BEGIN
        " . $titleRecompute('OLD.media_title_id') . "
        " . $titleRecompute('NEW.media_title_id') . "
    END";
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_deleted
    AFTER DELETE ON {$table}
    WHEN OLD.remote_added_at >= {$since}
    BEGIN
        " . $titleRecompute('OLD.media_title_id') . "
    END";
        }

        return $statements;
    }

    /**
     * The names of the triggers {@see currentAddedDateStatements()} creates that keep a file's
     * date from its media servers, which a step drops before it makes them again.
     */
    public const array FILE_ADDED_DATE_TRIGGERS = [
        'connections_file_added_in_use',
        'mediaserver_files_added_inserted', 'mediaserver_files_added_updated', 'mediaserver_files_added_deleted',
    ];


    /** The names of the triggers {@see currentAddedDateStatements()} creates that keep a title's date. */
    public const array TITLE_ADDED_DATE_TRIGGERS = [
        'connections_title_added_in_use',
        'media_files_title_added_inserted', 'media_files_title_added_updated', 'media_files_title_added_deleted',
        'mediamanager_titles_added_inserted', 'mediamanager_titles_added_updated', 'mediamanager_titles_added_deleted',
        'mediaserver_titles_added_inserted', 'mediaserver_titles_added_updated', 'mediaserver_titles_added_deleted',
    ];

    /**
     * The oldest modified time of the versions of each file's line, which File Added reads when no
     * media server dates the file, see {@see \App\Library\Statistics\LibraryAddedDates::FILE_SQL}.
     *
     * A file's versions are the rows of its `media_items` line that came one after another up to it:
     * walking back from the file by id, every row that ended because a newer version took its place
     * (see {@see ADDED_DATE_SUCCEEDED_REASONS}), up to the first row that is live or ended any other
     * way, such as a file deleted and later found again at the same path, which starts the file again.
     * A modified time before 1990 never counts. `media_file_first_mtimes` holds a row only for a file
     * whose oldest version is older than its own modified time, or whose own time is a placeholder,
     * so a file Tabularr never rewrote, renamed, or moved has none and reads its own time.
     *
     * Three triggers on `media_files` keep it, so no writer can leave a date stale. A row that is
     * added, removed, moved to another line, given another modified time, or that ends or comes back,
     * works out again its own row and the rows after it on its line up to the next row that starts a
     * file again, because only those can follow it. A change on a line that holds no other row pays
     * only the trigger's WHEN test, which is every file of a first scan.
     *
     * @return list<string>
     */
    public static function fileFirstModifiedStatements(): array
    {
        $since = self::ADDED_DATE_FILE_SINCE;
        $reasons = "('" . implode("', '", self::ADDED_DATE_SUCCEEDED_REASONS) . "')";
        // Whether the row `$row` ended because a newer version took its place, as 0 or 1.
        $succeeded = static fn(string $row): string => "({$row}.deleted_at IS NOT NULL AND IFNULL({$row}.deleted_reason, '') IN {$reasons})";
        // The oldest modified time of the versions of `m`'s line up to `m`.
        $first = "(SELECT MIN(v.file_mtime) FROM media_files v
              WHERE v.media_item_id = m.media_item_id AND v.id <= m.id AND v.file_mtime >= {$since}
                AND v.id > IFNULL((SELECT MAX(b.id) FROM media_files b
                                    WHERE b.media_item_id = m.media_item_id AND b.id < m.id AND NOT " . $succeeded('b') . '), -1))';
        // The id of the first row after `$after` on line `$item` that starts a file again, the last row that can follow a change.
        $last = static fn(string $item, string $after): string => "IFNULL((SELECT MIN(b.id) FROM media_files b
                WHERE b.media_item_id = {$item} AND b.id > {$after} AND NOT " . $succeeded('b') . '), 9223372036854775807)';
        // Works out again the rows of line `$item` from id `$from` to the row `$last` names.
        $recompute = static fn(string $item, string $from, string $after, string $also = 'true'): string => "DELETE FROM media_file_first_mtimes
         WHERE {$also} AND media_file_id IN (SELECT id FROM media_files WHERE media_item_id = {$item} AND id BETWEEN {$from} AND " . $last($item, $after) . ");
        INSERT INTO media_file_first_mtimes (media_file_id, first_mtime)
        SELECT id, first_mtime FROM (
            SELECT m.id, m.file_mtime, {$first} AS first_mtime FROM media_files m
             WHERE {$also} AND m.media_item_id = {$item} AND m.id BETWEEN {$from} AND " . $last($item, $after) . "
        ) WHERE first_mtime IS NOT NULL AND first_mtime IS NOT (CASE WHEN file_mtime >= {$since} THEN file_mtime END);";

        return [
            'CREATE TABLE IF NOT EXISTS media_file_first_mtimes (
                media_file_id INTEGER PRIMARY KEY,
                first_mtime   INTEGER NOT NULL
            )',
            "CREATE TRIGGER IF NOT EXISTS media_files_first_mtime_inserted
    AFTER INSERT ON media_files
    WHEN NEW.media_item_id IS NOT NULL
     AND EXISTS (SELECT 1 FROM media_files p WHERE p.media_item_id = NEW.media_item_id AND p.id <> NEW.id)
    BEGIN
        " . $recompute('NEW.media_item_id', 'NEW.id', 'NEW.id') . "
    END",
            "CREATE TRIGGER IF NOT EXISTS media_files_first_mtime_updated
    AFTER UPDATE OF media_item_id, file_mtime, deleted_at, deleted_reason ON media_files
    WHEN (OLD.media_item_id IS NOT NEW.media_item_id OR OLD.file_mtime IS NOT NEW.file_mtime
          OR " . $succeeded('OLD') . ' IS NOT ' . $succeeded('NEW') . ")
     AND (EXISTS (SELECT 1 FROM media_files p WHERE p.media_item_id IN (OLD.media_item_id, NEW.media_item_id) AND p.id <> NEW.id)
          OR EXISTS (SELECT 1 FROM media_file_first_mtimes WHERE media_file_id = OLD.id))
    BEGIN
        DELETE FROM media_file_first_mtimes WHERE media_file_id = OLD.id;
        " . $recompute('OLD.media_item_id', 'OLD.id + 1', 'OLD.id', 'OLD.media_item_id IS NOT NEW.media_item_id') . "
        " . $recompute('NEW.media_item_id', 'NEW.id', 'NEW.id') . "
    END",
            "CREATE TRIGGER IF NOT EXISTS media_files_first_mtime_deleted
    AFTER DELETE ON media_files
    WHEN EXISTS (SELECT 1 FROM media_file_first_mtimes WHERE media_file_id = OLD.id)
      OR EXISTS (SELECT 1 FROM media_files p WHERE p.media_item_id = OLD.media_item_id AND p.id > OLD.id)
    BEGIN
        DELETE FROM media_file_first_mtimes WHERE media_file_id = OLD.id;
        " . $recompute('OLD.media_item_id', 'OLD.id + 1', 'OLD.id') . "
    END",
        ];
    }

    /**
     * Fills `media_file_first_mtimes` for every file a database holds, as its triggers keep it, see
     * {@see fileFirstModifiedStatements()}. Only a line of two rows or more can hold a file whose
     * oldest version is not itself.
     */
    public static function fileFirstModifiedFillSql(): string
    {
        $since = self::ADDED_DATE_FILE_SINCE;
        $reasons = "('" . implode("', '", self::ADDED_DATE_SUCCEEDED_REASONS) . "')";

        return "INSERT OR REPLACE INTO media_file_first_mtimes (media_file_id, first_mtime)
        SELECT id, first_mtime FROM (
            SELECT m.id, m.file_mtime,
                   (SELECT MIN(v.file_mtime) FROM media_files v
                     WHERE v.media_item_id = m.media_item_id AND v.id <= m.id AND v.file_mtime >= {$since}
                       AND v.id > IFNULL((SELECT MAX(b.id) FROM media_files b
                                           WHERE b.media_item_id = m.media_item_id AND b.id < m.id
                                             AND NOT (b.deleted_at IS NOT NULL AND IFNULL(b.deleted_reason, '') IN {$reasons})), -1)) AS first_mtime
              FROM media_files m
             WHERE m.media_item_id IN (SELECT media_item_id FROM media_files WHERE media_item_id IS NOT NULL GROUP BY media_item_id HAVING COUNT(*) > 1)
        ) WHERE first_mtime IS NOT NULL AND first_mtime IS NOT (CASE WHEN file_mtime >= {$since} THEN file_mtime END)";
    }

    /** The names of the triggers {@see fileFirstModifiedStatements()} creates. */
    public const array FILE_FIRST_MODIFIED_TRIGGERS = [
        'media_files_first_mtime_inserted', 'media_files_first_mtime_updated', 'media_files_first_mtime_deleted',
    ];

    /** The names of the triggers {@see liveFileCountStatements()} creates. */
    public const array LIVE_FILE_COUNT_TRIGGERS = [
        'media_files_live_count_inserted', 'media_files_live_count_updated', 'media_files_live_count_deleted',
    ];

    /**
     * The table `media_item_live_files`, which holds for each line the number of its live video and
     * audio files, and the three triggers on `media_files` that keep it. A line that holds none has
     * no row. {@see \App\Library\Identity\MediaIdentityRepository::lineOf()} reads it, so a new file
     * of a place whose every line holds a live file is given a line of its own without reading those
     * files.
     *
     * The triggers run in the statement that writes the file's row, so every writer keeps the count
     * in its own transaction: a scan's new file, a missing file, a purge, a rename, a move, a trade
     * of two names, a merge, Split Apart, a restore, and an Undo. Only a row that comes, goes, moves
     * to another line, or changes its extension between counted and not counted pays more than the
     * WHEN test.
     *
     * A file counts while its row is live, on a line, and of one of `$extensions` or of none, as
     * {@see \App\Library\Identity\MediaIdentityRepository::lineOf()} reads it. A new database counts
     * the video and audio extensions of {@see FileTypeService::primaryMediaExtensions()}, and a step
     * passes the list it shipped with.
     *
     * @param list<string>|null $extensions
     * @return list<string>
     */
    public static function liveFileCountStatements(?array $extensions = null): array
    {
        $live = static fn(string $row): string => self::liveMediaFileCondition($row, $extensions);

        return [
            'CREATE TABLE IF NOT EXISTS media_item_live_files (
                media_item_id INTEGER PRIMARY KEY,
                live_files    INTEGER NOT NULL CHECK (live_files > 0)
            )',
            "CREATE TRIGGER IF NOT EXISTS media_files_live_count_inserted
    AFTER INSERT ON media_files
    WHEN " . $live('NEW') . "
    BEGIN
        INSERT INTO media_item_live_files (media_item_id, live_files) VALUES (NEW.media_item_id, 1)
            ON CONFLICT(media_item_id) DO UPDATE SET live_files = live_files + 1;
    END",
            "CREATE TRIGGER IF NOT EXISTS media_files_live_count_updated
    AFTER UPDATE OF media_item_id, deleted_at, file_extension ON media_files
    WHEN " . $live('OLD') . ' IS NOT ' . $live('NEW') . '
      OR (' . $live('OLD') . " AND OLD.media_item_id IS NOT NEW.media_item_id)
    BEGIN
        DELETE FROM media_item_live_files
         WHERE media_item_id = OLD.media_item_id AND live_files = 1 AND " . $live('OLD') . ";
        UPDATE media_item_live_files SET live_files = live_files - 1
         WHERE media_item_id = OLD.media_item_id AND " . $live('OLD') . ";
        INSERT INTO media_item_live_files (media_item_id, live_files) SELECT NEW.media_item_id, 1 WHERE " . $live('NEW') . "
            ON CONFLICT(media_item_id) DO UPDATE SET live_files = live_files + 1;
    END",
            "CREATE TRIGGER IF NOT EXISTS media_files_live_count_deleted
    AFTER DELETE ON media_files
    WHEN " . $live('OLD') . "
    BEGIN
        DELETE FROM media_item_live_files WHERE media_item_id = OLD.media_item_id AND live_files = 1;
        UPDATE media_item_live_files SET live_files = live_files - 1 WHERE media_item_id = OLD.media_item_id;
    END",
        ];
    }

    /**
     * Fills `media_item_live_files` for every line a database holds, as its triggers keep it, see
     * {@see liveFileCountStatements()}.
     *
     * @param list<string>|null $extensions
     * @return list<string>
     */
    public static function liveFileCountFillStatements(?array $extensions = null): array
    {
        return [
            'DELETE FROM media_item_live_files',
            'INSERT INTO media_item_live_files (media_item_id, live_files)
             SELECT /* bulk-read-allow: the step counts every live file once */ f.media_item_id, COUNT(*) FROM media_files f
              WHERE ' . self::liveMediaFileCondition('f', $extensions) . '
              GROUP BY f.media_item_id',
        ];
    }

    /**
     * Whether the `media_files` row `$row` counts as a live video or audio file of its line, as 1 or
     * 0 and never null, so two rows compare with IS NOT.
     *
     * @param list<string>|null $extensions The extensions that count, the video and audio extensions Tabularr knows for null.
     */
    public static function liveMediaFileCondition(string $row, ?array $extensions = null): string
    {
        $listed = "'" . implode("', '", $extensions ?? FileTypeService::primaryMediaExtensions()) . "'";

        return "(COALESCE({$row}.media_item_id IS NOT NULL AND {$row}.deleted_at IS NULL
            AND ({$row}.file_extension = '' OR lower({$row}.file_extension) IN ({$listed})), 0))";
    }

    /**
     * The `media_file_releases` side table and its indexes, public so a repository test builds
     * the real table.
     *
     * @return list<string>
     */
    public static function mediaFileReleaseStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS media_file_releases (
                media_file_id INTEGER PRIMARY KEY,
                source TEXT,
                resolution INTEGER,
                quality_name TEXT,
                streaming_service TEXT,
                release_group TEXT,
                edition TEXT,
                proper INTEGER NOT NULL DEFAULT 0,
                repack INTEGER NOT NULL DEFAULT 0,
                version TEXT,
                notes TEXT,
                revision_real INTEGER,
                overrides_json TEXT NOT NULL DEFAULT \'[]\',
                parsed_from TEXT NOT NULL,
                parser_version INTEGER NOT NULL,
                edited_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id)
            )',
            'CREATE INDEX IF NOT EXISTS idx_media_file_releases_source ON media_file_releases(source)',
            'CREATE INDEX IF NOT EXISTS idx_media_file_releases_quality_name ON media_file_releases(quality_name)',
            'CREATE INDEX IF NOT EXISTS idx_media_file_releases_release_group ON media_file_releases(release_group)',
            'CREATE INDEX IF NOT EXISTS idx_media_file_releases_streaming_service ON media_file_releases(streaming_service)',
        ];
    }

    /**
     * The `media_title_names` table and its indexes. A source owns the rows of its own
     * connection, a row with none came from an NFO file, and `name_normalized` is the
     * `TitleNormalizer` fold the `fts5_search_title_names` index matches.
     *
     * @return list<string>
     */
    public static function titleNameStatements(): array
    {
        return [self::titleNamesDdl('media_title_names'), ...self::TITLE_NAME_INDEXES];
    }

    /** @var list<string> */
    public const array TITLE_NAME_INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_media_title_names_title ON media_title_names(media_title_id, connection_id)',
        'CREATE INDEX IF NOT EXISTS idx_media_title_names_connection ON media_title_names(connection_id)',
    ];

    /** `media_title_names` under `$table`. */
    public static function titleNamesDdl(string $table): string
    {
        return 'CREATE TABLE IF NOT EXISTS ' . $table . " (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER,
                kind TEXT NOT NULL CHECK (kind IN ('original', 'alternate', 'translation')),
                language TEXT,
                name TEXT NOT NULL,
                name_normalized TEXT NOT NULL,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            )";
    }

    /**
     * The columns a metadata provider's artwork and credits add, by table. A provider credit
     * names the connection that wrote it, the provider's own person id and the photo path, and a
     * credit from Plex or a music tag leaves all three empty. `artwork_flags` is null until a
     * fetch asks the provider for artwork.
     *
     * @var array<string, array<string, string>>
     */
    public const array METADATA_PROVIDER_ARTWORK_COLUMNS = [
        'metadataprovider_titles' => [
            'poster_path'   => 'TEXT',
            'backdrop_path' => 'TEXT',
            'artwork_flags' => 'INTEGER',
        ],
        'media_title_people' => [
            'provider_connection_id' => 'INTEGER',
            'provider_person_id'     => 'TEXT',
            'provider_photo_path'    => 'TEXT',
        ],
    ];

    /**
     * The type of `media_title_people.server_connection_id`, the media server connection whose sync
     * wrote the credit, so a credit of a server that is off is left out as its other values are.
     * A credit no media server wrote, from a metadata provider, an NFO file, or a music tag, leaves
     * it empty, and so does a credit written before step 270 whose title more than one Plex holds.
     */
    public const string TITLE_CREDIT_SERVER_CONNECTION = 'INTEGER';

    /** The type of `library_paths.first_scanned_at`, null until the path's first scan finishes. */
    public const string LIBRARY_PATH_FIRST_SCANNED_AT = 'TEXT';

    /**
     * The type of `library_paths.first_scan_started_at`, null until a library scan indexes a
     * file of the path. A task that registers a file of its own sets nothing here.
     */
    public const string LIBRARY_PATH_FIRST_SCAN_STARTED_AT = 'TEXT';

    /** When a person chose to ignore a row of the New Subtitles page, or NULL. See V255NewSubtitleStates. */
    public const string NEW_SUBTITLE_IGNORED_AT = 'TEXT';
    /**
     * A New Subtitles row's language as an uppercase two-letter code, the codes of a VobSub file with
     * several languages joined by commas, or NULL when it names none. See V255NewSubtitleStates.
     */
    public const string NEW_SUBTITLE_LANGUAGE = 'TEXT';
    /** Whether a New Subtitles row's VobSub file is still to be read for its languages. See V339VobSubLanguagesOwed. */
    public const string NEW_SUBTITLE_OWES_LANGUAGES = 'INTEGER NOT NULL DEFAULT 0';
    public const string NEW_SUBTITLE_OWES_LANGUAGES_INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_new_subtitles_owes_languages ON media_new_subtitles(id) WHERE owes_languages = 1';

    /**
     * The type of `schedules.off_reason` and `triggers.off_reason`, the sentence its row shows
     * while it stays off because Tabularr turned it off, or NULL. Turning the row on clears it.
     */
    public const string OFF_REASON = 'TEXT';

    /**
     * The index of the rows a fast MediaInfo read wrote, which hold `parse_speed` `0`, the value
     * of `MediaInfoParseSpeed::Fast`. Read Detailed MediaInfo finds its files through it.
     */
    /** The index MediaInfoDerivationDuty and the waiting counts read the files whose stamp is older from. */
    public const string DERIVATION_INDEX = 'CREATE INDEX IF NOT EXISTS idx_mediainfo_general_tracks_derivation ON mediainfo_general_tracks(derivation_version, media_file_id)';

    /** The index StatisticsWriterBackfillDuty and the waiting counts read the files that wait for a read from. */
    public const string WAITS_FOR_READ_INDEX = 'CREATE INDEX IF NOT EXISTS idx_mediainfo_general_tracks_waits_for_read ON mediainfo_general_tracks(media_file_id) WHERE waits_for_read = 1';

    public const string FAST_READ_INDEX = "CREATE INDEX IF NOT EXISTS idx_mediainfo_general_tracks_fast_read ON mediainfo_general_tracks(media_file_id) WHERE parse_speed = '0'";

    /** The type of `mediainfo_general_tracks.parse_speed`, a `MediaInfoParseSpeed` value or null for an ffprobe row. */
    public const string MEDIAINFO_PARSE_SPEED = 'TEXT';

    /**
     * The values the merge picks that came after the rest, by table. A `summary_id` is the winning
     * source's own {@see SharedStrings} id, so a merged summary stores no text of its own.
     * `countries_json` holds ISO 3166-1 alpha-2 codes, and `collection` one collection's name.
     *
     * @var array<string, array<string, string>>
     */
    public const array MERGED_TEXT_COLUMNS = [
        'media_title_details' => [
            'summary_id'     => 'INTEGER',
            'tagline'        => 'TEXT',
            'original_title' => 'TEXT',
            'countries_json' => 'TEXT',
            'collection'     => 'TEXT',
        ],
        'media_volumes' => [
            'summary_id' => 'INTEGER',
        ],
        'media_entries' => [
            'summary_id' => 'INTEGER',
        ],
    ];

    /**
     * The ids a media server sends for an episode, and a show's own episode order: the TMDB
     * episode group it is, and the server's id and name for it.
     *
     * @var array<string, array<string, string>>
     */
    public const array MEDIA_SERVER_EPISODE_COLUMNS = [
        'mediaserver_titles'  => [
            'episode_order_group'       => 'TEXT',
            'remote_episode_order'      => 'TEXT',
            'remote_episode_order_name' => 'TEXT',
        ],
        'mediaserver_entries' => [
            'tmdb_id' => 'INTEGER',
            'tvdb_id' => 'INTEGER',
            'imdb_id' => 'TEXT',
        ],
    ];

    /**
     * The season and episode numbers a source shows, where the canonical rows hold the numbers the
     * files are named in: a media server's season number, and Sonarr's season and episode numbers,
     * or Lidarr's disc and track numbers. A Sonarr season also keeps three of Sonarr's figures, its
     * episodes with files, its episodes in total, and its size on disk in bytes, each of which
     * changes only when Sonarr's files or its list of episodes change.
     *
     * @var array<string, array<string, string>>
     */
    public const array SOURCE_NUMBER_COLUMNS = [
        'mediaserver_volumes'  => [
            'volume_number' => 'INTEGER',
        ],
        'mediamanager_volumes' => [
            'volume_number'       => 'INTEGER',
            'episode_file_count'  => 'INTEGER',
            'total_episode_count' => 'INTEGER',
            'size_on_disk'        => 'INTEGER',
        ],
        'mediamanager_entries' => [
            'volume_number' => 'INTEGER',
            'entry_number'  => 'INTEGER',
        ],
    ];

    /**
     * Whether a provider title was fetched and whether its episodes were, as 1 or 0, computed from
     * `fetched_at` and `episodes_fetched_at`. A fetch writes those times again on every row it
     * reads, so a read that asks only whether a row was fetched reads these, which the change
     * counts count by their value. See {@see TableChangeCounts::GENERATED}.
     *
     * @var array<string, string>
     */
    public const array PROVIDER_FETCHED_COLUMNS = [
        'fetched'          => 'INTEGER GENERATED ALWAYS AS (fetched_at IS NOT NULL) VIRTUAL',
        'episodes_fetched' => 'INTEGER GENERATED ALWAYS AS (episodes_fetched_at IS NOT NULL) VIRTUAL',
    ];

    /** The type of `mediaserver_titles.matched_another_work`, 1 when the item matched another work. */
    public const string MEDIASERVER_MATCHED_ANOTHER_WORK = 'INTEGER NOT NULL DEFAULT 0';

    /**
     * The tables whose rows may repeat an NFO file Tabularr wrote, to which V229NfoWriter gave
     * `echoes_nfo` until V375SourceJudgmentTables moved it into {@see NFO_ECHO_TABLES}.
     */
    public const array MEDIASERVER_ECHO_TABLES = ['mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries'];

    /** The type of the `echoes_nfo` V229NfoWriter added, 1 when the row's values come from an NFO file Tabularr wrote. */
    public const string MEDIASERVER_ECHOES_NFO = 'INTEGER NOT NULL DEFAULT 0';

    /** The type of `mediaserver_libraries.reads_nfo`, null where the server does not say. */
    public const string MEDIASERVER_READS_NFO = 'INTEGER';

    /**
     * The type of `mediaserver_libraries.episode_order`, the server's id of the order the library's
     * series follow when they set none, such as Plex's `tmdbAiring` or `aired`, or for Jellyfin and
     * Emby the provider whose aired order that is, `tmdb` or `tvdb`, null where the server does not say.
     */
    public const string MEDIASERVER_LIBRARY_EPISODE_ORDER = 'TEXT';

    /**
     * The type of `mediaserver_titles.episode_order_read_at`, when Tabularr last read the episode
     * order the server shows the show in, as a UTC date and time, null where it has not read it.
     */
    public const string MEDIASERVER_TITLE_EPISODE_ORDER_READ_AT = 'TEXT';

    /**
     * The type of `metadataprovider_entry_matches.set_aside_answer_json`, the provider's episode IDs a
     * person chose for a file that Sonarr manages, as a JSON list, `[]` for no episode, and null where
     * no answer is set aside. The file is on the episode Sonarr has it on, so the answer counts for
     * nothing while Sonarr lists the file, and the episode map makes it the file's answer again once
     * Sonarr no longer does.
     */
    public const string SET_ASIDE_ANSWER = 'TEXT';

    /**
     * One row for each tag that is on for a title, with its last change: who turned it on, and
     * when. `source_kind` is `person` for a person here, `connection` for a change read from a
     * connection, `rule` for an Auto Tagging rule, and `tabularr` for a change Tabularr made itself,
     * such as a merge of two tags. `source_key` is the user's id, the connection's id, or the rule's
     * id, and empty when there is none. `via_connection_id` names the connection whose section of
     * Edit Title Tags a person made the change in. A tag with no row here is off, and
     * `title_tag_removals` holds its last removal when it was ever on. See
     * docs/TITLE_TAG_SYNC.md "A tag's state".
     */
    public const string MEDIA_TITLE_TAGS_DDL = "CREATE TABLE IF NOT EXISTS media_title_tags (
                media_title_id INTEGER NOT NULL,
                tag_id INTEGER NOT NULL,
                source_kind TEXT NOT NULL CHECK (source_kind IN ('person', 'connection', 'rule', 'tabularr')),
                source_key TEXT NOT NULL DEFAULT '',
                via_connection_id INTEGER,
                changed_at TEXT NOT NULL,
                PRIMARY KEY (media_title_id, tag_id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY (tag_id) REFERENCES tags(id)
            )";

    /** The indexes of `media_title_tags`, which the step that rebuilds the table makes again. */
    public const array MEDIA_TITLE_TAGS_INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_media_title_tags_tag_title ON media_title_tags(tag_id, media_title_id)',
        'CREATE INDEX IF NOT EXISTS idx_media_title_tags_source ON media_title_tags(source_kind, source_key)',
    ];

    /**
     * The type of `media_titles.merged_into_id`: the title this title is merged into, or NULL. A
     * merged title holds no file row and keeps its own folder and rows, so Split Apart brings it
     * back as it was. See docs/MEDIA_IDENTITY.md "A title whose folder moved merges by itself".
     */
    /**
     * The type of `media_title_move_pairs.matched_while_away`, which V249 shipped naming. The
     * fresh schema no longer has the table, because V331 drops it.
     */
    public const string MOVE_PAIR_MATCHED_WHILE_AWAY = 'INTEGER NOT NULL DEFAULT 0';

    public const string TITLE_MERGED_INTO = 'INTEGER REFERENCES media_titles(id) ON DELETE SET NULL';

    /**
     * The edition of a disc: empty for a season, a film, and the release that holds an album's songs,
     * and the MusicBrainz release ID, else the album tag, of another release of the album whose song
     * shares a disc and number with one of the first. See {@see \App\Core\Files\AlbumEditions}.
     */
    public const string MEDIA_VOLUME_EDITION = "TEXT NOT NULL DEFAULT ''";

    /** The unique key of a numbered season or disc: its title, its edition, and its number. */
    public const string MEDIA_VOLUMES_TITLE_NUMBER_INDEX = 'CREATE UNIQUE INDEX IF NOT EXISTS idx_media_volumes_title_number ON media_volumes(media_title_id, edition, number) WHERE number IS NOT NULL';

    /**
     * The one row that says when the Title History began, in Unix seconds, for a database that
     * held titles before step 331 kept their history. A database with no row kept the history of
     * every title from the start.
     */
    public const string TITLE_HISTORY_START = 'CREATE TABLE IF NOT EXISTS media_title_history_starts (
                id       INTEGER PRIMARY KEY CHECK (id = 1),
                began_at INTEGER NOT NULL
            )';

    /**
     * The time a Title History trigger writes, in Unix seconds, which SQLite 3.37 reads too, where
     * `unixepoch()` needs 3.38.
     */
    private const string HISTORY_NOW = "CAST(strftime('%s', 'now') AS INTEGER)";

    /**
     * The Title History: the table, its indexes, the triggers that write a row for every change to
     * a title's folder, its merges and splits, and each choice a person makes on it, the index of
     * merged titles, and the pairs a person kept apart.
     *
     * A trigger runs inside the statement's own transaction, so the row commits or rolls back with
     * the change and no writer can change a title without it. A trigger cannot know who acted, so
     * a folder row says Tabularr and a choice row says a person, and
     * `App\Library\TitleHistory\TitleHistory::record()` names the actor, the task run, and the merge
     * or split a row belongs to for the rows written inside it. `action` holds an
     * `App\Library\TitleHistory\TitleEventAction` value, which `TitleHistoryTriggersTest` keeps in
     * step with the numbers here. `value` holds the old folder for a folder row, the tag id for a
     * tag row, and a short JSON of the old and new parts for a choice row. A merge row's `value` is
     * written by the merge, with what Split Apart needs. See docs/MEDIA_IDENTITY.md "Title History".
     *
     * `media_title_split_choices` holds each pair of titles a person kept apart, by Keep Both before
     * V331 or by Split Apart, which Tabularr never merges.
     *
     * @return list<string>
     */
    public static function titleHistoryStatements(): array
    {
        $now = self::HISTORY_NOW;
        $event = static fn(string $title, int $action, string $actor, string $value, string $other = 'NULL'): string
            => "INSERT INTO media_title_events (media_title_id, at, action, actor, other_title_id, value) VALUES ($title, $now, $action, $actor, $other, $value);";
        $trigger = static fn(string $name, string $when, string $table, string $condition, string $body): string
            => "CREATE TRIGGER IF NOT EXISTS title_history_$name AFTER $when ON $table" . ($condition === '' ? '' : " WHEN $condition") . " BEGIN $body END";
        $providerChoice = static fn(string $row): string => "json_object('id', $row.provider_id, 'c', $row.confirmed_at IS NOT NULL, 'eo', $row.episode_order,
            'eon', $row.episode_order_name, 'np', $row.not_on_provider_at IS NOT NULL, 'h', $row.hidden_at IS NOT NULL,
            'oh', $row.episode_orders_hidden_at IS NOT NULL, 'nh', $row.next_episode_hidden_at IS NOT NULL)";
        $metadataChoice = static fn(string $row): string => "json_object('fs', $row.first_source, 'pl', $row.provider_language,
            'cc', $row.certification_country, 'ot', $row.use_original_title)";
        // A row deleted with its title, as a purge's foreign keys delete it, writes nothing, because
        // the title it would name is gone.
        $titleExists = static fn(string $row): string => "EXISTS (SELECT 1 FROM media_titles WHERE id = $row.media_title_id)";
        // A provider choice row that holds no choice, as hiding a title and showing it again leaves
        // one, is no change of the title, so adding or deleting it writes nothing.
        $holdsAChoice = static fn(string $row): string => "($row.provider_id IS NOT NULL OR $row.confirmed_at IS NOT NULL OR $row.episode_order IS NOT NULL
            OR $row.episode_order_name IS NOT NULL OR $row.not_on_provider_at IS NOT NULL OR $row.hidden_at IS NOT NULL
            OR $row.episode_orders_hidden_at IS NOT NULL OR $row.next_episode_hidden_at IS NOT NULL)";
        // An episode's title, which is NULL once the episode is gone, so its triggers write nothing then.
        $titleOfEntry = static fn(string $row): string => "(SELECT media_title_id FROM media_entries WHERE id = $row.media_entry_id)";

        return [
            'CREATE TABLE IF NOT EXISTS media_title_events (
                id             INTEGER PRIMARY KEY,
                media_title_id INTEGER NOT NULL REFERENCES media_titles(id) ON DELETE CASCADE,
                at             INTEGER NOT NULL,
                action         INTEGER NOT NULL,
                actor          INTEGER NOT NULL DEFAULT 0,
                job_id         INTEGER REFERENCES jobs(id) ON DELETE SET NULL,
                part_of        INTEGER,
                other_title_id INTEGER REFERENCES media_titles(id) ON DELETE SET NULL,
                value          TEXT
            )',
            'CREATE INDEX IF NOT EXISTS idx_media_title_events_title ON media_title_events(media_title_id, id)',
            'CREATE INDEX IF NOT EXISTS idx_media_title_events_other ON media_title_events(other_title_id) WHERE other_title_id IS NOT NULL',
            'CREATE INDEX IF NOT EXISTS idx_media_titles_merged_into ON media_titles(merged_into_id) WHERE merged_into_id IS NOT NULL',
            'CREATE TABLE IF NOT EXISTS media_title_split_choices (
                media_title_id       INTEGER NOT NULL REFERENCES media_titles(id) ON DELETE CASCADE,
                other_media_title_id INTEGER NOT NULL REFERENCES media_titles(id) ON DELETE CASCADE,
                kept_apart_at        TEXT    NOT NULL,
                PRIMARY KEY (media_title_id, other_media_title_id)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS idx_media_title_split_choices_other ON media_title_split_choices(other_media_title_id)',
            // 1, a folder moved or renamed: the old folder.
            $trigger(
                'folder',
                'UPDATE OF title_path',
                'media_titles',
                "OLD.title_path IS NOT NEW.title_path AND OLD.title_path <> ''",
                $event('OLD.id', 1, '0', 'OLD.title_path'),
            ),
            // 2 and 3, a merge: on the title kept, and on the title merged into it.
            $trigger(
                'merged',
                'UPDATE OF merged_into_id',
                'media_titles',
                'NEW.merged_into_id IS NOT NULL AND OLD.merged_into_id IS NOT NEW.merged_into_id',
                $event('NEW.merged_into_id', 2, '0', 'NULL', 'OLD.id') . ' ' . $event('OLD.id', 3, '0', 'NULL', 'NEW.merged_into_id'),
            ),
            // 4 and 5, a split: on the title kept, and on the title split from it.
            $trigger(
                'split',
                'UPDATE OF merged_into_id',
                'media_titles',
                'OLD.merged_into_id IS NOT NULL AND NEW.merged_into_id IS NULL',
                $event('OLD.merged_into_id', 4, '0', 'NULL', 'OLD.id') . ' ' . $event('OLD.id', 5, '0', 'NULL', 'OLD.merged_into_id'),
            ),
            // 10 and 11, a tag turned on or off by a person, or by Tabularr for a person: the tag id.
            $trigger(
                'tag_on',
                'INSERT',
                'media_title_tags',
                "NEW.source_kind IN ('person', 'tabularr')",
                $event('NEW.media_title_id', 10, "CASE NEW.source_kind WHEN 'person' THEN 1 ELSE 0 END", 'NEW.tag_id'),
            ),
            $trigger(
                'tag_off',
                'INSERT',
                'title_tag_removals',
                "NEW.source_kind IN ('person', 'tabularr')",
                $event('NEW.media_title_id', 11, "CASE NEW.source_kind WHEN 'person' THEN 1 ELSE 0 END", 'NEW.tag_id'),
            ),
            $trigger(
                'tag_off_again',
                'UPDATE',
                'title_tag_removals',
                "NEW.source_kind IN ('person', 'tabularr') AND NEW.changed_at IS NOT OLD.changed_at",
                $event('NEW.media_title_id', 11, "CASE NEW.source_kind WHEN 'person' THEN 1 ELSE 0 END", 'NEW.tag_id'),
            ),
            // 20, a match, Not on a provider, an episode order, or a hiding.
            $trigger(
                'provider_choice_added',
                'INSERT',
                'metadataprovider_title_choices',
                $holdsAChoice('NEW'),
                $event('NEW.media_title_id', 20, '1', "json_object('s', NEW.service, 'o', NULL, 'n', json(" . $providerChoice('NEW') . '))'),
            ),
            $trigger(
                'provider_choice_changed',
                'UPDATE',
                'metadataprovider_title_choices',
                'OLD.provider_id IS NOT NEW.provider_id
                OR (OLD.confirmed_at IS NULL) <> (NEW.confirmed_at IS NULL) OR OLD.episode_order IS NOT NEW.episode_order
                OR OLD.episode_order_name IS NOT NEW.episode_order_name OR (OLD.not_on_provider_at IS NULL) <> (NEW.not_on_provider_at IS NULL)
                OR (OLD.hidden_at IS NULL) <> (NEW.hidden_at IS NULL) OR (OLD.episode_orders_hidden_at IS NULL) <> (NEW.episode_orders_hidden_at IS NULL)
                OR (OLD.next_episode_hidden_at IS NULL) <> (NEW.next_episode_hidden_at IS NULL)',
                $event('NEW.media_title_id', 20, '1', "json_object('s', NEW.service, 'o', json(" . $providerChoice('OLD') . "), 'n', json(" . $providerChoice('NEW') . '))'),
            ),
            $trigger(
                'provider_choice_removed',
                'DELETE',
                'metadataprovider_title_choices',
                $titleExists('OLD') . ' AND ' . $holdsAChoice('OLD'),
                $event('OLD.media_title_id', 20, '1', "json_object('s', OLD.service, 'o', json(" . $providerChoice('OLD') . "), 'n', NULL)"),
            ),
            // 21, the metadata choices.
            $trigger(
                'metadata_choice_added',
                'INSERT',
                'media_title_metadata_choices',
                '',
                $event('NEW.media_title_id', 21, '1', "json_object('o', NULL, 'n', json(" . $metadataChoice('NEW') . '))'),
            ),
            $trigger(
                'metadata_choice_changed',
                'UPDATE',
                'media_title_metadata_choices',
                'OLD.first_source IS NOT NEW.first_source
                OR OLD.provider_language IS NOT NEW.provider_language OR OLD.certification_country IS NOT NEW.certification_country
                OR OLD.use_original_title IS NOT NEW.use_original_title',
                $event('NEW.media_title_id', 21, '1', "json_object('o', json(" . $metadataChoice('OLD') . "), 'n', json(" . $metadataChoice('NEW') . '))'),
            ),
            $trigger(
                'metadata_choice_removed',
                'DELETE',
                'media_title_metadata_choices',
                $titleExists('OLD'),
                $event('OLD.media_title_id', 21, '1', "json_object('o', json(" . $metadataChoice('OLD') . "), 'n', NULL)"),
            ),
            // 22, the folder name kept on purpose, with the reason Shorten Long Paths for Windows gives
            // a name it shortened.
            $trigger(
                'folder_name_kept',
                'INSERT',
                'media_title_folder_choices',
                '',
                $event('NEW.media_title_id', 22, '1', "json_object('o', NULL, 'n', NEW.folder_name, 'r', NEW.reason)"),
            ),
            $trigger(
                'folder_name_changed',
                'UPDATE',
                'media_title_folder_choices',
                'OLD.folder_name IS NOT NEW.folder_name',
                $event('NEW.media_title_id', 22, '1', "json_object('o', OLD.folder_name, 'n', NEW.folder_name, 'r', NEW.reason)"),
            ),
            $trigger(
                'folder_name_released',
                'DELETE',
                'media_title_folder_choices',
                $titleExists('OLD'),
                $event('OLD.media_title_id', 22, '1', "json_object('o', OLD.folder_name, 'n', NULL)"),
            ),
            // 23, an app tag link hidden on the title or shown again: the link id.
            $trigger(
                'tag_link_hidden',
                'INSERT',
                'tag_mapping_exclusions',
                '',
                $event('NEW.media_title_id', 23, '1', "json_object('m', NEW.mapping_id, 'h', 1)"),
            ),
            $trigger(
                'tag_link_shown',
                'DELETE',
                'tag_mapping_exclusions',
                $titleExists('OLD'),
                $event('OLD.media_title_id', 23, '1', "json_object('m', OLD.mapping_id, 'h', 0)"),
            ),
            // 24, an episode matched by hand, or the match cleared: the episode and the provider's ids.
            $trigger(
                'episode_matched',
                'INSERT',
                'metadataprovider_entry_matches',
                "NEW.state = 'person' AND " . $titleOfEntry('NEW') . ' IS NOT NULL',
                $event($titleOfEntry('NEW'), 24, '1', "json_object('e', NEW.media_entry_id, 's', NEW.service, 'o', NULL, 'n', NEW.provider_id)"),
            ),
            $trigger(
                'episode_match_changed',
                'UPDATE',
                'metadataprovider_entry_matches',
                "(OLD.state = 'person' OR NEW.state = 'person')
                AND (OLD.state IS NOT NEW.state OR OLD.provider_id IS NOT NEW.provider_id) AND " . $titleOfEntry('NEW') . ' IS NOT NULL',
                $event($titleOfEntry('NEW'), 24, '1', "json_object('e', NEW.media_entry_id, 's', NEW.service,
                    'o', CASE WHEN OLD.state = 'person' THEN OLD.provider_id END, 'n', CASE WHEN NEW.state = 'person' THEN NEW.provider_id END)"),
            ),
            $trigger(
                'episode_match_cleared',
                'DELETE',
                'metadataprovider_entry_matches',
                "OLD.state = 'person' AND " . $titleOfEntry('OLD') . ' IS NOT NULL',
                $event($titleOfEntry('OLD'), 24, '1', "json_object('e', OLD.media_entry_id, 's', OLD.service, 'o', OLD.provider_id, 'n', NULL)"),
            ),
        ];
    }

    /**
     * The tables of a tag's off state, of what each link confirmed and owes, and of the items each
     * connection answered for, with their indexes.
     *
     * `title_tag_removals` holds one row for each tag that was on for a title and is off now, with
     * the removal's source as `media_title_tags` holds an addition's.
     *
     * `tag_mapping_titles` holds one row for each link and title that Tabularr confirmed or owes
     * something. `confirmed` is 1 when the connection's last read found the link's tag on every
     * item of the title, 2 when on some of them, as when one Plex library section holds it and
     * another does not, 0 when on none, and NULL until the first read after the update. A pair
     * with no row reads as 0 once the title's items were read. `send_operation` and `send_state` are the
     * send the link owes: `waiting` to be sent, `sent` and not confirmed yet, `refused` after the
     * connection undid it on every attempt, and `copy` for a title the app holds at another folder,
     * which sends nothing. Only a read or an answer confirms a send.
     *
     * `tag_connection_items` holds each item a connection answered for a title: a movie, series,
     * or album of a media server, one per library section, a series or movie of Sonarr or Radarr,
     * and the artist of a Lidarr album. `tags_read_at` is when a read last answered the item's
     * tags, and NULL until the first read after the update. An item id the table does not hold is
     * an item the server made again.
     *
     * @return list<string>
     */
    public static function titleTagStateStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS title_tag_removals (
                media_title_id INTEGER NOT NULL,
                tag_id INTEGER NOT NULL,
                source_kind TEXT NOT NULL CHECK (source_kind IN ('person', 'connection', 'rule', 'tabularr')),
                source_key TEXT NOT NULL DEFAULT '',
                via_connection_id INTEGER,
                changed_at TEXT NOT NULL,
                PRIMARY KEY (media_title_id, tag_id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE,
                FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
            )",
            'CREATE INDEX IF NOT EXISTS idx_title_tag_removals_tag ON title_tag_removals(tag_id, media_title_id)',
            "CREATE TABLE IF NOT EXISTS tag_mapping_titles (
                id INTEGER PRIMARY KEY,
                mapping_id INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                confirmed INTEGER CHECK (confirmed IN (0, 1, 2)),
                confirmed_at TEXT,
                send_operation TEXT CHECK (send_operation IN ('add', 'remove')),
                send_state TEXT CHECK (send_state IN ('waiting', 'sent', 'refused', 'copy')),
                attempts INTEGER NOT NULL DEFAULT 0,
                last_error TEXT,
                available_at TEXT,
                sent_at TEXT,
                UNIQUE (mapping_id, media_title_id),
                FOREIGN KEY (mapping_id) REFERENCES tag_mappings(id) ON DELETE CASCADE,
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE
            )",
            'CREATE INDEX IF NOT EXISTS idx_tag_mapping_titles_title ON tag_mapping_titles(media_title_id)',
            'CREATE INDEX IF NOT EXISTS idx_tag_mapping_titles_send ON tag_mapping_titles(send_state, available_at, mapping_id)
                WHERE send_state IS NOT NULL',
            'CREATE TABLE IF NOT EXISTS tag_connection_items (
                connection_id INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                remote_item_id TEXT NOT NULL,
                tags_read_at TEXT,
                PRIMARY KEY (connection_id, media_title_id, remote_item_id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS idx_tag_connection_items_title ON tag_connection_items(media_title_id)',
        ];
    }

    /**
     * One row for each Lidarr link and artist whose albums carry the tag one by one: an album of the
     * artist carries it from a link of Plex, Jellyfin, or Emby that pulls the tag, or from a person
     * or a rule here while such a link exists. Lidarr's pull then gives the tag to none of the
     * artist's albums that such a link has, and the pull deletes the row once Lidarr no longer
     * carries the tag on the artist. `artist_remote_id` is Lidarr's artist id, as
     * `mediamanager_titles.artist_remote_id` stores it. `is_artist_tag` is 1 when Lidarr's pull had
     * given the tag to the artist's albums before the row was made, so the tag is the artist's own in
     * Lidarr, and the albums that no media server link of the tag has keep it from Lidarr. See
     * V325ArtistsTaggedAlbumByAlbum.
     */
    public const string SPLIT_ARTISTS_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS tag_mapping_split_artists (
    mapping_id INTEGER NOT NULL,
    artist_remote_id TEXT NOT NULL,
    is_artist_tag INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    PRIMARY KEY (mapping_id, artist_remote_id),
    FOREIGN KEY (mapping_id) REFERENCES tag_mappings(id) ON DELETE CASCADE
)
SQL;

    /** The albums of one Lidarr artist, which the tag pull and push of a Lidarr link read together. */
    public const string MEDIAMANAGER_TITLES_ARTIST_INDEX = 'CREATE INDEX IF NOT EXISTS idx_mediamanager_titles_artist
        ON mediamanager_titles(connection_id, artist_remote_id) WHERE artist_remote_id IS NOT NULL';

    /**
     * `mediamanager_entries.remote_file_id`: the record of the file Sonarr has on the episode, its
     * `episodeFileId`, NULL where Sonarr has no file on it or the row was not read since the step.
     * The episode map places a file Sonarr manages on the episode whose row names the file's record,
     * see `EpisodeMapRepository::files()`.
     */
    public const string MANAGER_EPISODE_FILE_RECORD = 'INTEGER';

    /**
     * The column of each table that keeps how many of an order's files at another number are
     * episodes the order lists only among its specials, null while the order is not counted.
     *
     * @var array<string, string>
     */
    public const array EPISODE_ORDER_SPECIALS_COLUMNS = [
        'metadataprovider_titles'         => 'episodes_at_special',
        'metadataprovider_episode_orders' => 'at_special',
    ];

    /**
     * The MediaInfo fields common enough to leave `misc_json` for a column of their own, by
     * table. A column stores the value alone, where `misc_json` repeats the key on every row.
     * The audio encoder settings hold a {@see SharedStrings} id, as the video track's do.
     *
     * @var array<string, array<string, string>>
     */
    public const array MEDIAINFO_PROMOTED_COLUMNS = [
        'mediainfo_video_tracks' => [
            'bit_rate_mode'            => 'TEXT',
            'bit_rate_maximum'         => 'INTEGER',
            'bit_rate_nominal'         => 'INTEGER',
            'buffer_size'              => 'INTEGER',
            'frame_rate_mode_original' => 'TEXT',
            'frame_rate_original'      => 'REAL',
            'stored_width'             => 'INTEGER',
            'stored_height'            => 'INTEGER',
            'format_settings_gop'      => 'TEXT',
        ],
        'mediainfo_audio_tracks' => [
            'bit_rate_minimum'            => 'INTEGER',
            'encoded_library_settings_id' => 'INTEGER',
        ],
    ];

    /**
     * The image paths a metadata provider answers beyond a title's poster and backdrop, by table:
     * a title's banner, a season's poster and an episode's still. TMDB has no banner.
     *
     * @var array<string, array<string, string>>
     */
    public const array METADATA_PROVIDER_IMAGE_COLUMNS = [
        'metadataprovider_titles'  => ['banner_path' => 'TEXT'],
        'metadataprovider_volumes' => ['poster_path' => 'TEXT'],
        'metadataprovider_entries' => ['still_path' => 'TEXT'],
    ];

    /**
     * What the episode map counts and keeps beside its rows, by table. A title row counts the
     * files that stand at their own number in its order, at another, and on no episode, and holds
     * the key of what the map was last built from. A season row says whether the files of its
     * number are its episodes. See docs/METADATA_PROVIDERS.md "The episode map".
     *
     * @var array<string, array<string, string>>
     */
    public const array METADATA_PROVIDER_EPISODE_MAP_COLUMNS = [
        'metadataprovider_titles' => [
            'episodes_at_number'    => 'INTEGER',
            'episodes_at_another'   => 'INTEGER',
            'episodes_without_match' => 'INTEGER',
            'episode_map_key'       => 'TEXT',
        ],
        'metadataprovider_volumes' => [
            'joined' => 'INTEGER NOT NULL DEFAULT 0 CHECK (joined IN (0, 1))',
        ],
    ];

    /**
     * A metadata provider's plots, tagline, and episode crew, and what its answer was asked with, by
     * table. A plot is a {@see SharedStrings} id. `asked_language` and `asked_country` are the
     * settings the request was sent under and `own_key` is 1 when the connection's own key answered
     * and 0 when the build's did, all null on a row from before they were recorded. The title row
     * keeps the same for its seasons and episodes, because they are fetched and replaced whole.
     *
     * @var array<string, array<string, string>>
     */
    public const array METADATA_PROVIDER_PLOT_COLUMNS = [
        'metadataprovider_titles' => [
            'summary_id'              => 'INTEGER',
            'tagline'                 => 'TEXT',
            'asked_language'          => 'TEXT',
            'asked_country'           => 'TEXT',
            'own_key'                 => 'INTEGER CHECK (own_key IN (0, 1))',
            'episodes_asked_language' => 'TEXT',
            'episodes_own_key'        => 'INTEGER CHECK (episodes_own_key IN (0, 1))',
        ],
        'metadataprovider_volumes' => [
            'summary_id' => 'INTEGER',
        ],
        'metadataprovider_entries' => [
            'summary_id'     => 'INTEGER',
            'directors_json' => 'TEXT',
            'writers_json'   => 'TEXT',
        ],
    ];

    /**
     * What the Episode Matching and Media Server Episodes areas of Metadata Matches read, by table.
     * `episode_lists_fetched_at` is when a title's other orders were fetched, and
     * `newest_episode_fits` says whether its newest file stands at its own number.
     * `remote_episode_orders_json` holds the orders a media server offers for a show, Plex, Jellyfin, or
     * Emby alike, in the shape `ShowOrder::listJson()` writes. `shown_episode` says that a media server
     * shows another episode than the file holds, or none.
     *
     * @var array<string, array<string, string>>
     */
    public const array EPISODE_ORDER_COLUMNS = [
        'metadataprovider_titles' => [
            'episode_lists_fetched_at' => 'TEXT',
            'newest_episode_fits'      => 'INTEGER CHECK (newest_episode_fits IN (0, 1))',
        ],
        'metadataprovider_title_choices' => [
            'episode_orders_hidden_at' => 'TEXT',
        ],
        'mediaserver_titles' => [
            'remote_episode_orders_json' => 'TEXT',
        ],
        'mediaserver_entries' => [
            'shown_episode'             => 'TEXT',
            'shown_episode_since'       => 'TEXT',
            'shown_episode_notified_at' => 'TEXT',
            'shown_episode_hidden_at'   => 'TEXT',
        ],
    ];

    /**
     * `episodes_to_review` counts a series' files whose episode a person has to judge, null until
     * they are counted. `shown_episode_event_id` is the event that names a file a media server shows
     * wrong, from before the event is kept until it is.
     *
     * @var array<string, array<string, string>>
     */
    public const array EPISODE_REVIEW_COLUMNS = [
        'metadataprovider_titles' => [
            'episodes_to_review' => 'INTEGER',
        ],
        'mediaserver_entries' => [
            'shown_episode_event_id' => 'TEXT',
        ],
    ];

    /** When a media server was turned on again, null once a sync has read it since. See ShownEpisodeRepository. */
    public const string CONNECTION_EPISODES_UNREAD_SINCE = 'TEXT';

    /**
     * Finds the few entries a media server shows wrong, and holds every column Metadata Matches
     * sorts and counts them by, so Media Server: No Match and Hidden Files read every marked row from
     * the index's own pages rather than from rows spread over the whole table. See V285ShownEpisodeIndexes.
     */
    /**
     * The indexes on the date a media server added a title, a season, or an episode, which the
     * Preview of a style such as Recently Added reads one server's rows added this week by. The
     * tables hold every service's rows, so the indexes lead with the service.
     * {@see \App\Core\Database\Migration\Steps\V290DateAddedIndexes} made them.
     */
    public const array SERVER_ADDED_INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_mediaserver_titles_added ON mediaserver_titles(service, remote_added_at)',
        'CREATE INDEX IF NOT EXISTS idx_mediaserver_volumes_added ON mediaserver_volumes(service, remote_added_at)',
        'CREATE INDEX IF NOT EXISTS idx_mediaserver_entries_added ON mediaserver_entries(service, remote_added_at)',
    ];

    /** The indexes on the date a Servarr app added a title or a file, which V290 made beside {@see self::SERVER_ADDED_INDEXES}. */
    public const array MEDIAMANAGER_ADDED_INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_mediamanager_titles_added ON mediamanager_titles(remote_added_at)',
        'CREATE INDEX IF NOT EXISTS idx_mediamanager_files_added ON mediamanager_files(remote_added_at)',
    ];

    public const string SHOWN_EPISODE_INDEX = 'CREATE INDEX IF NOT EXISTS idx_mediaserver_entries_shown_episode
        ON mediaserver_entries(shown_episode, shown_episode_hidden_at, shown_episode_since, connection_id, media_entry_id) WHERE shown_episode IS NOT NULL';

    /**
     * Finds what each media server shows of an episode, and holds the columns Episode Matching
     * counts by, so the counts under each series read the index alone. See V285ShownEpisodeIndexes.
     */
    public const string MEDIASERVER_ENTRY_INDEX = 'CREATE INDEX IF NOT EXISTS idx_mediaserver_entries_media_entry
        ON mediaserver_entries(media_entry_id, connection_id, shown_episode, shown_episode_hidden_at)';

    /**
     * `metadataprovider_episode_orders`: each order a provider offers for a series whose files do
     * not fit its Aired order, with the place of every episode in it and how the files fit. A row
     * of the provider's own numbering has an empty `order_id`. `members_json` lists
     * `[season, number, absolute, id]`, with the name and the date on the Aired row alone.
     * `score_key` is the episode map the counts were read from. `members_json` is the last column, so a
     * read of the counts never walks its pages. An order that never answered is a row with no season,
     * and `failure`, `failures`, and `next_try_at` say why the last fetch failed, how often it has, and
     * when it is asked again.
     */
    public static function episodeOrdersDdl(string $table = 'metadataprovider_episode_orders'): string
    {
        return 'CREATE TABLE IF NOT EXISTS ' . $table . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                episode_order TEXT NOT NULL,
                order_id TEXT NOT NULL,
                name TEXT,
                seasons_json TEXT NOT NULL,
                at_number INTEGER,
                at_another INTEGER,
                needs_review INTEGER,
                without_match INTEGER,
                newest_fits INTEGER CHECK (newest_fits IN (0, 1)),
                score_key TEXT,
                failure TEXT,
                failures INTEGER NOT NULL DEFAULT 0,
                next_try_at TEXT,
                fetched_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                members_json TEXT NOT NULL,
                UNIQUE (media_title_id, connection_id, episode_order, order_id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )';
    }

    /**
     * `mediamanager_empty_tag_catalogs`: how many tag refreshes in a row found a Sonarr, Radarr, or
     * Lidarr with no tags at all. A row exists only while the app answers with none, and goes as
     * soon as a refresh lists a tag. One such answer is as likely an app that was not ready yet, so
     * the tag sync holds the links to the app's tag numbers only from the second answer on.
     */
    public const string EMPTY_TAG_CATALOG_ANSWERS_DDL = 'CREATE TABLE IF NOT EXISTS mediamanager_empty_tag_catalogs (
                connection_id INTEGER PRIMARY KEY,
                answers INTEGER NOT NULL,
                answered_at TEXT NOT NULL,
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )';

    /**
     * `mediaserver_order_changes`: the last episode order the app set for each show of a media
     * server, with the one from before, which Undo writes. It names the show by the server's GUID, because
     * the server keeps the order by it. An empty order is the library's. `server_id` is the server's own id,
     * because another server at the connection's address holds the same GUIDs. '' is a row whose server
     * was not known yet, which the first server the connection reaches takes.
     */
    public const string MEDIA_SERVER_ORDER_CHANGES_DDL = "CREATE TABLE IF NOT EXISTS mediaserver_order_changes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                server_id TEXT NOT NULL DEFAULT '',
                guid TEXT NOT NULL,
                title TEXT NOT NULL,
                order_before TEXT NOT NULL,
                order_before_name TEXT NOT NULL,
                order_after TEXT NOT NULL,
                order_after_name TEXT NOT NULL,
                outcome TEXT NOT NULL DEFAULT '',
                outcome_kind TEXT NOT NULL DEFAULT '' CHECK (outcome_kind IN ('', 'good', 'warning')),
                changed_at TEXT NOT NULL,
                UNIQUE (connection_id, server_id, guid),
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )";

    /**
     * `mediaserver_field_locks`: each field of a media server's item that the app locked, which undo and Unlock take
     * away. `text_hash` tells the text it was set on, since a locked text that differs was changed by a person or
     * another app. `server_id` tells the server, because an item's id means another item on another one, also one at
     * the same address. `job_id` is the run that locked it, null once the run is pruned.
     */
    public const string MEDIA_SERVER_FIELD_LOCKS_DDL = "CREATE TABLE IF NOT EXISTS mediaserver_field_locks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                server_id TEXT NOT NULL,
                show_remote_id TEXT NOT NULL,
                remote_id TEXT NOT NULL,
                kind TEXT NOT NULL CHECK (kind IN ('episode', 'season', 'show', 'movie')),
                field TEXT NOT NULL CHECK (field IN ('title', 'summary')),
                text_hash TEXT NOT NULL,
                job_id INTEGER,
                locked_at TEXT NOT NULL,
                UNIQUE (connection_id, server_id, remote_id, field),
                FOREIGN KEY (connection_id) REFERENCES connections(id),
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL
            )";

    /** Finds a series' locks. */
    public const string MEDIA_SERVER_FIELD_LOCKS_SHOW_INDEX = 'CREATE INDEX IF NOT EXISTS idx_mediaserver_field_locks_show
        ON mediaserver_field_locks(connection_id, show_remote_id)';

    /** Finds a run's locks, and the ones a pruned run leaves. */
    public const string MEDIA_SERVER_FIELD_LOCKS_JOB_INDEX = 'CREATE INDEX IF NOT EXISTS idx_mediaserver_field_locks_job
        ON mediaserver_field_locks(job_id)';

    /** Finds the oldest episode orders, which the expiry deletes. */
    public const string METADATA_PROVIDER_EPISODE_ORDERS_INDEX = 'CREATE INDEX IF NOT EXISTS idx_metadataprovider_episode_orders_fetched
        ON metadataprovider_episode_orders(fetched_at)';

    /**
     * The source order and choices of a title as the merge last saw them, by column of
     * `media_title_details`. `first_source` is the source that goes first for the title, chosen or
     * not, and `metadata_choices_json` the parts a person chose, null where none is.
     *
     * @var array<string, string>
     */
    public const array MERGED_CHOICE_COLUMNS = [
        'first_source'          => 'TEXT',
        'metadata_choices_json' => 'TEXT',
    ];

    /**
     * How many of a title's descriptive fields each source won in its last merge, as a JSON object
     * of counts in rank order, which `MetadataSourceCounts` writes and reads.
     */
    public const string METADATA_SOURCES_COLUMN = 'TEXT';

    /**
     * Why a title folder's name is kept on purpose: empty for a name the user kept in Find Renamed
     * Title Folders, and one of the reasons of {@see \App\MediaManager\TitleFolders\MediaTitleFolderChoice}
     * for a name a task gave the folder.
     */
    public const string FOLDER_CHOICE_REASON = "TEXT NOT NULL DEFAULT ''";

    /**
     * One row per file Shorten Long Paths for Windows gave a shorter name, by the path the file has
     * now, with the name it had before. Rename Files in Media Manager skips a file whose path is
     * here, so Sonarr or Radarr does not give the long name back. A file renamed since by anything
     * else has another path, so its row no longer matches it. A library location move rewrites the
     * path, as {@see \App\Library\Libraries\Location\MediaLocationMoveRepository::PATH_COLUMNS} lists.
     */
    public static function mediaFileShortenedNamesDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS media_file_shortened_names (
    file_path      TEXT PRIMARY KEY,
    shortened_from TEXT NOT NULL,
    shortened_at   TEXT NOT NULL
)
SQL;
    }

    /** Where a saved preset came from, as `PresetSource` writes it, or an empty text. */
    /**
     * The unique index on `ui_presets.uid` and the trigger that gives a new row one. Every place
     * that inserts a preset then writes a uid without naming it, and a settings import that
     * keeps the file's uid replaces it after the insert.
     *
     * @return list<string>
     */
    public static function uiPresetUidStatements(): array
    {
        return [
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_ui_presets_uid ON ui_presets(uid)',
            'CREATE TRIGGER IF NOT EXISTS ui_presets_uid_given
AFTER INSERT ON ui_presets WHEN NEW.uid IS NULL
BEGIN
    UPDATE ui_presets SET uid = lower(hex(randomblob(16))) WHERE id = NEW.id;
END',
        ];
    }

    public const string PRESET_SOURCE_COLUMN = "TEXT NOT NULL DEFAULT ''";

    /** A column, filter, style, or rename preset's description, which its menus show under its name. */
    public const string PRESET_DESCRIPTION_COLUMN = "TEXT NOT NULL DEFAULT ''";

    /**
     * A series' next dated episode, by table. `next_episode` is the number and the date in one, as
     * the column shows them, and `next_episode_fit` says how the number stands in the metadata
     * provider's order.
     *
     * @var array<string, array<string, string>>
     */
    public const array NEXT_EPISODE_COLUMNS = [
        'media_title_details' => [
            'next_episode'        => 'TEXT',
            'next_episode_number' => 'TEXT',
            'next_episode_date'   => 'TEXT',
            'next_episode_fit'    => "TEXT CHECK (next_episode_fit IN ('same', 'other', 'missing'))",
            'next_episode_place'  => 'TEXT',
            'next_episode_order'  => 'TEXT',
        ],
        'metadataprovider_title_choices' => [
            'next_episode_hidden_at' => 'TEXT',
        ],
    ];

    /** Finds the few series whose stored next episode has aired. */
    public const string NEXT_EPISODE_INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_title_details_next_episode
        ON media_title_details(next_episode_date) WHERE next_episode_date IS NOT NULL';

    /**
     * The small facts a metadata provider answers beside what the merge reads, which the media
     * table shows, by table. A list is short JSON as `genres_json` is, a word from a fixed set is
     * the small number its enum declares, a flag is 0 or 1, money is whole US dollars, and a date is
     * `Y-m-d`. `refetch_due_by` is the day by which the daily refresh fetches a title again, set
     * on every fetched title when Tabularr starts keeping new facts and cleared by the next fetch.
     * See docs/METADATA_PROVIDERS.md "Facts kept for the media table".
     *
     * @var array<string, array<string, string>>
     */
    public const array METADATA_PROVIDER_FACT_COLUMNS = [
        'metadataprovider_titles' => [
            'networks_json'             => 'TEXT',
            'vote_count'                => 'INTEGER',
            'wikidata_id'               => 'TEXT',
            'eidr_id'                   => 'TEXT',
            'season_count'              => 'INTEGER',
            'series_kind'               => 'INTEGER',
            'in_production'             => 'INTEGER CHECK (in_production IN (0, 1))',
            'last_air_date'             => 'TEXT',
            'next_air_date'             => 'TEXT',
            'next_season_number'        => 'INTEGER',
            'next_episode_number'       => 'INTEGER',
            'production_countries_json' => 'TEXT',
            'homepage'                  => 'TEXT',
            'adult'                     => 'INTEGER CHECK (adult IN (0, 1))',
            'softcore'                  => 'INTEGER CHECK (softcore IN (0, 1))',
            'collection_id'             => 'INTEGER',
            'budget'                    => 'INTEGER',
            'box_office'                => 'INTEGER',
            'box_office_us'             => 'INTEGER',
            'video'                     => 'INTEGER CHECK (video IN (0, 1))',
            'default_order_kind'       => 'INTEGER',
            'order_randomized'          => 'INTEGER CHECK (order_randomized IN (0, 1))',
            'slug'                      => 'TEXT',
            'airs_days_json'            => 'TEXT',
            'airs_time'                 => 'TEXT',
            'refetch_due_by'            => 'TEXT',
        ],
        'metadataprovider_volumes' => [
            'rating_tmdb' => 'REAL',
        ],
        'metadataprovider_entries' => [
            'finale_kind'         => 'INTEGER',
            'production_code'     => 'TEXT',
            'rating_tmdb'         => 'REAL',
            'vote_count'          => 'INTEGER',
            'airs_before_season'  => 'INTEGER',
            'airs_before_episode' => 'INTEGER',
            'airs_after_season'   => 'INTEGER',
            'is_movie'            => 'INTEGER CHECK (is_movie IN (0, 1))',
        ],
    ];

    /** Finds the fetched titles the daily refresh owes a fetch for the facts Tabularr started keeping. */
    public const string METADATA_PROVIDER_REFETCH_DUE_INDEX = 'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_refetch_due
        ON metadataprovider_titles(connection_id, refetch_due_by) WHERE refetch_due_by IS NOT NULL';

    /** The type of `metadataprovider_titles.collection`, the one collection a provider puts a movie in. */
    public const string METADATA_PROVIDER_COLLECTION = 'TEXT';

    /**
     * The indexes the counts of Metadata Matches read, so each count reads an index rather than
     * every row of its table: the episodes each media server shows of its series from the index
     * alone, and the episode count of each season for Different Seasons. See V291MatchesCountIndexes.
     *
     * @var list<string>
     */
    public const array MATCHES_COUNT_INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_mediaserver_titles_series_leaves
        ON mediaserver_titles(connection_id, library_type, leaf_count)',
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_volumes_seasons
        ON metadataprovider_volumes(media_title_id, connection_id, season_number, episode_count)',
    ];

    /**
     * The index of the fetched rows of `metadataprovider_titles` with the ids the counts compare, so
     * the counts of Title Matching and Compare Providers read the index rather than a row of the
     * table for each title. It is partial, so only a statement that asks for `fetched = 1` reads it.
     * See V293MatchesFetchedIndex.
     */
    public const string MATCHES_FETCHED_INDEX = 'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_fetched
        ON metadataprovider_titles(connection_id, media_title_id, provider_id, tvdb_id, tmdb_id) WHERE fetched = 1';

    /**
     * The provider records of `metadataprovider_titles` by each ID a record names, its TMDB, TheTVDB,
     * and IMDb ID, each with its title, so a search of Metadata Matches by an ID finds the titles
     * whose records name it in the indexes rather than by reading every record of the table, which
     * took about 55 ms on a large library. Each is partial, because most records name
     * only some of the three. See V308ProviderIdSearchIndexes.
     *
     * @var list<string>
     */
    public const array PROVIDER_ID_SEARCH_INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_tmdb_id
        ON metadataprovider_titles(tmdb_id, media_title_id) WHERE tmdb_id IS NOT NULL',
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_tvdb_id
        ON metadataprovider_titles(tvdb_id, media_title_id) WHERE tvdb_id IS NOT NULL',
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_imdb_id
        ON metadataprovider_titles(imdb_id, media_title_id) WHERE imdb_id IS NOT NULL',
    ];

    /**
     * The live files by their media item, with the column that makes them live, so the statement
     * that builds the Posters view's set, which counts each title's live files, reads this index of
     * about 13 MB rather than the 320 MB of `media_files` on a library of more than 500,000 files, and reads
     * the media items in the order of their ids. With the table not in memory that statement took
     * 9.4 seconds and takes 0.6 with the index. See V294PostersMatchIndex.
     */
    public const string POSTERS_MATCH_INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_files_item_live
        ON media_files(media_item_id, deleted_at) WHERE deleted_at IS NULL';

    /**
     * The key a title's credit is unique on: a person in a role, once from the sources that are no
     * metadata provider, which are a media server, an NFO file, and a music tag, and once from each
     * metadata provider connection. TheTVDB's cast and TMDB's cast of a title are then stored side by
     * side, and so is a provider's cast beside the cast of a media server that is off, a person both
     * name included, and every read shows the one that wins, see
     * {@see \App\Connections\Registry\ConnectionInUseSql::creditCounts()}. The index leads with the
     * title, so it serves every read of one title's credits too. An insert names the same expression
     * as its conflict target.
     */
    public const string TITLE_CREDIT_UNIQUE_INDEX = 'CREATE UNIQUE INDEX IF NOT EXISTS idx_media_title_people_source_credit
        ON media_title_people(media_title_id, person_id, role_kind, IFNULL(provider_connection_id, 0))';

    /**
     * Finds whether a title holds a credit that no metadata provider wrote, by the media server that
     * wrote it, which a provider's credit asks before it counts, see
     * {@see \App\Connections\Registry\ConnectionInUseSql::creditCounts()}. It holds only such credits,
     * so a seek reads no table row, and a read over the whole library takes the titles from it alone.
     */
    public const string TITLE_SERVER_CREDIT_INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_title_people_server_credit
        ON media_title_people(media_title_id, server_connection_id) WHERE provider_connection_id IS NULL';

    /** Finds a provider connection's credits and the oldest of them, which the expiry deletes. */
    public const string PROVIDER_CREDITS_INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_title_people_provider
        ON media_title_people(provider_connection_id, updated_at) WHERE provider_connection_id IS NOT NULL';

    /**
     * What the episode map works out for each provider row of a series, keyed by that row, which
     * keeps only what the provider answered and how it was asked. `episodes_fit` says whether every
     * file stands at its own number in the order the row's episodes were fetched in, and
     * `episodes_at_number`, `episodes_at_another`, `episodes_at_special`, and
     * `episodes_without_match` count the files at their own number, at another, at another that the
     * order lists only among its specials, and on no episode. `episodes_to_review` counts the files
     * whose episode a person has to judge, `newest_episode_fits` says whether the newest file stands
     * at its own number, and `episode_map_key` is the key of what the map was last built from. A
     * provider row the map has not counted has no row. See docs/METADATA_PROVIDERS.md "The episode map".
     *
     * @var list<string>
     */
    public const array EPISODE_MAP_TITLE_COLUMNS = [
        'episodes_fit', 'episodes_at_number', 'episodes_at_another', 'episodes_at_special',
        'episodes_without_match', 'episodes_to_review', 'newest_episode_fits', 'episode_map_key',
    ];

    /**
     * Which source of each title names other IDs than the title's other sources, Tabularr's comparison
     * that the media table shows as ID Conflict: a row for each source that does, a metadata
     * provider's row of the title by its connection, or the title's NFO file, whose connection is 0.
     * A title's deletion takes its rows. See {@see \App\MetadataProvider\Support\TitleIdConflicts}.
     */
    public const string TITLE_ID_CONFLICTS = 'CREATE TABLE IF NOT EXISTS media_title_id_conflicts (
        media_title_id INTEGER NOT NULL REFERENCES media_titles(id) ON DELETE CASCADE,
        connection_id INTEGER NOT NULL,
        PRIMARY KEY (media_title_id, connection_id)
    ) WITHOUT ROWID';

    /**
     * Takes the conflict of a provider row that is deleted, whichever path deletes it, because the
     * table keys a provider's source by the title and the connection rather than by the row.
     */
    public const string TITLE_ID_CONFLICTS_PROVIDER_DELETED = 'CREATE TRIGGER IF NOT EXISTS media_title_id_conflicts_provider_deleted
    AFTER DELETE ON metadataprovider_titles
    BEGIN
        DELETE FROM media_title_id_conflicts WHERE media_title_id = OLD.media_title_id AND connection_id = OLD.connection_id;
    END';

    /**
     * For each table of media server rows, the table that marks its rows that repeat an NFO file
     * Tabularr wrote, which is Tabularr's judgment of the row rather than what the server gave. Each
     * holds the id of a marked row in {@see NFO_ECHO_ROW} and nothing for any other row. See
     * {@see \App\MediaServer\Support\MediaServerNfoEcho}.
     *
     * @var array<string, string>
     */
    public const array NFO_ECHO_TABLES = [
        'mediaserver_titles'  => 'mediaserver_title_nfo_echoes',
        'mediaserver_volumes' => 'mediaserver_volume_nfo_echoes',
        'mediaserver_entries' => 'mediaserver_entry_nfo_echoes',
    ];

    /** The column of each table of {@see NFO_ECHO_TABLES}, the id of a marked server row. */
    public const string NFO_ECHO_ROW = 'server_row_id';

    /**
     * The tables of Tabularr's judgments of what its sources gave, kept beside the sources' own tables,
     * and the trigger that keeps the ID conflicts in step with the provider rows: {@see NFO_ECHO_TABLES},
     * each hanging off its server row with `ON DELETE CASCADE`, and {@see TITLE_ID_CONFLICTS}.
     *
     * @return list<string>
     */
    public static function sourceJudgmentStatements(): array
    {
        $statements = [];
        foreach (self::NFO_ECHO_TABLES as $rows => $echoes) {
            $statements[] = 'CREATE TABLE IF NOT EXISTS ' . $echoes . ' (
        ' . self::NFO_ECHO_ROW . ' INTEGER PRIMARY KEY REFERENCES ' . $rows . '(id) ON DELETE CASCADE
    )';
        }

        return [...$statements, self::TITLE_ID_CONFLICTS, self::TITLE_ID_CONFLICTS_PROVIDER_DELETED];
    }

    /** The table of {@see EPISODE_MAP_TITLE_COLUMNS}, one row per counted provider row. */
    public const string EPISODE_MAP_TITLES = 'CREATE TABLE IF NOT EXISTS metadataprovider_episode_map_titles (
        provider_title_id INTEGER PRIMARY KEY REFERENCES metadataprovider_titles(id) ON DELETE CASCADE,
        episodes_fit INTEGER CHECK (episodes_fit IN (0, 1)),
        episodes_at_number INTEGER,
        episodes_at_another INTEGER,
        episodes_at_special INTEGER,
        episodes_without_match INTEGER,
        episodes_to_review INTEGER,
        newest_episode_fits INTEGER CHECK (newest_episode_fits IN (0, 1)),
        episode_map_key TEXT
    )';

    /**
     * The metadata provider tables, tables first and then indexes. Public so the migration step
     * and a repository test build the real tables.
     *
     * `metadataprovider_titles` holds one row per title and provider connection, because two
     * titles can hold one provider id. `metadataprovider_title_choices` holds the match a person
     * confirmed per provider type, which a connection's deletion keeps.
     *
     * V174MetadataProviderTitles built the provider table from this list, with `id_conflict`, which
     * the steps after it count until V375SourceJudgmentTables moves it into
     * {@see TITLE_ID_CONFLICTS}, so the list keeps the column unless `$current` asks for the table a
     * fresh database holds.
     *
     * @return list<string>
     */
    public static function metadataProviderStatements(bool $current = false): array
    {
        $statements = self::providerTableStatements();

        return $current ? array_map(static fn(string $sql): string => str_replace(self::PROVIDER_ID_CONFLICT_COLUMN, '', $sql), $statements) : $statements;
    }

    /**
     * The definition of the `id_conflict` column V174MetadataProviderTitles gave the provider table,
     * as {@see providerTableStatements()} writes it, with the line it stands on.
     */
    private const string PROVIDER_ID_CONFLICT_COLUMN = "
                id_conflict INTEGER NOT NULL DEFAULT 0 CHECK (id_conflict IN (0, 1)),";

    /**
     * The statements of {@see metadataProviderStatements()} as V174MetadataProviderTitles built them.
     *
     * @return list<string>
     */
    private static function providerTableStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS metadataprovider_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                provider_id TEXT NOT NULL,
                match_kind TEXT NOT NULL CHECK (match_kind IN (\'user\', \'source_id\', \'converted_id\', \'folder_id\', \'search\')),
                match_source TEXT,
                match_scheme TEXT,
                match_external_id TEXT,
                match_score REAL,
                id_conflict INTEGER NOT NULL DEFAULT 0 CHECK (id_conflict IN (0, 1)),
                title TEXT,
                original_title TEXT,
                year INTEGER,
                release_date TEXT,
                original_language TEXT,
                original_language_code TEXT,
                origin_countries_json TEXT,
                spoken_languages_json TEXT,
                status TEXT,
                duration REAL,
                certification TEXT,
                genres_json TEXT,
                studio TEXT,
                rating_tmdb REAL,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                fetched_at TEXT,
                failed_at TEXT,
                failure TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                episode_order TEXT,
                episode_order_name TEXT,
                episode_order_request TEXT,
                episode_order_source TEXT,
                episode_order_fell_back INTEGER NOT NULL DEFAULT 0 CHECK (episode_order_fell_back IN (0, 1)),
                episode_orders_json TEXT,
                episodes_fetched_at TEXT,
                episodes_failure TEXT,
                UNIQUE (media_title_id, connection_id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )',
            self::METADATA_PROVIDER_TITLE_CHOICES_DDL,
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_provider_id ON metadataprovider_titles(connection_id, provider_id)',
            ...self::metadataProviderDetailStatements(),
        ];
    }

    /**
     * The tables of what a provider connection keeps only while its Details to Keep is Detailed,
     * tables first and then indexes. Each kind of value has a lookup table, which keeps a value
     * that many titles share once, and a link table from a title's row to its values.
     *
     * - `metadataprovider_keywords` holds TMDB's keywords and TheTVDB's tags, by the provider's
     *   own id, with TheTVDB's category in `category`. It is not named for tags, because `tags`
     *   are the person's own.
     * - `metadataprovider_companies` holds the companies by the provider's own id, with the
     *   country as an ISO 3166-1 alpha-2 code, and a link names the company's `role`.
     * - `metadataprovider_ratings` holds one row per country, rating, and description, which
     *   both providers share, and `label` is the name a cell and a filter show, such as
     *   TV-14 (US).
     * - `metadataprovider_lists` holds TheTVDB's official lists by their id.
     *
     * A link is keyed by `media_title_id` and `connection_id`, as the title's row is, so every
     * path that deletes a title's provider rows deletes its links by the same keys, and a lookup
     * row no link names is swept when Detailed is turned off.
     *
     * @return list<string>
     */
    public static function metadataProviderDetailStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS metadataprovider_keywords (
                id INTEGER PRIMARY KEY,
                service TEXT NOT NULL,
                provider_keyword_id TEXT NOT NULL,
                name TEXT NOT NULL,
                category TEXT,
                UNIQUE (service, provider_keyword_id)
            )',
            'CREATE TABLE IF NOT EXISTS metadataprovider_title_keywords (
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                keyword_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                PRIMARY KEY (media_title_id, connection_id, keyword_id)
            ) WITHOUT ROWID',
            'CREATE TABLE IF NOT EXISTS metadataprovider_companies (
                id INTEGER PRIMARY KEY,
                service TEXT NOT NULL,
                provider_company_id TEXT NOT NULL,
                name TEXT NOT NULL,
                country TEXT,
                UNIQUE (service, provider_company_id)
            )',
            "CREATE TABLE IF NOT EXISTS metadataprovider_title_companies (
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                company_id INTEGER NOT NULL,
                role TEXT NOT NULL CHECK (role IN ('production', 'network', 'studio', 'distributor', 'special_effects')),
                position INTEGER NOT NULL,
                PRIMARY KEY (media_title_id, connection_id, company_id, role)
            ) WITHOUT ROWID",
            "CREATE TABLE IF NOT EXISTS metadataprovider_ratings (
                id INTEGER PRIMARY KEY,
                country TEXT NOT NULL,
                rating TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT '',
                label TEXT NOT NULL,
                UNIQUE (country, rating, description)
            )",
            'CREATE TABLE IF NOT EXISTS metadataprovider_title_ratings (
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                rating_id INTEGER NOT NULL,
                PRIMARY KEY (media_title_id, connection_id, rating_id)
            ) WITHOUT ROWID',
            'CREATE TABLE IF NOT EXISTS metadataprovider_lists (
                id INTEGER PRIMARY KEY,
                service TEXT NOT NULL,
                provider_list_id TEXT NOT NULL,
                name TEXT NOT NULL,
                UNIQUE (service, provider_list_id)
            )',
            'CREATE TABLE IF NOT EXISTS metadataprovider_title_lists (
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                list_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                PRIMARY KEY (media_title_id, connection_id, list_id)
            ) WITHOUT ROWID',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_keywords_name ON metadataprovider_keywords(name)',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_title_keywords_keyword ON metadataprovider_title_keywords(keyword_id)',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_companies_name ON metadataprovider_companies(name)',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_title_companies_company ON metadataprovider_title_companies(company_id)',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_ratings_label ON metadataprovider_ratings(label)',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_title_ratings_rating ON metadataprovider_title_ratings(rating_id)',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_lists_name ON metadataprovider_lists(name)',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_title_lists_list ON metadataprovider_title_lists(list_id)',
        ];
    }

    /**
     * `metadataprovider_title_choices`: what a person decided for a title per provider type, a
     * confirmed match or that the title is not on the provider, and an episode order. Each part is
     * NULL until it is decided. `not_on_provider_folder` is the folder name the decision was made
     * under, so a renamed folder is searched again. `hidden_at` keeps the title out of Metadata
     * Matches for the provider until the person unhides it.
     */
    public const string METADATA_PROVIDER_TITLE_CHOICES_DDL = 'CREATE TABLE IF NOT EXISTS metadataprovider_title_choices (
                media_title_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                provider_id TEXT,
                confirmed_at TEXT,
                episode_order TEXT,
                episode_order_group TEXT,
                episode_order_name TEXT,
                episode_order_chosen_at TEXT,
                not_on_provider_at TEXT,
                not_on_provider_folder TEXT,
                hidden_at TEXT,
                PRIMARY KEY (media_title_id, service),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
            )';

    /**
     * The metadata provider season and episode tables and the owed merges, tables first and then
     * indexes. Public so the migration step and a repository test build the real tables.
     *
     * A season or episode row is keyed by its numbers in the title's resolved episode order, not
     * by `media_volumes` or `media_entries`, because a provider lists every episode and the disk
     * holds some. The episode map joins them to the files. The titles a source's data was deleted
     * from and that are not yet merged again are rows of the owed work ledger, see
     * {@see \App\Library\Merge\MediaTitleOwedMergeRepository}.
     *
     * @return list<string>
     */
    public static function metadataProviderEpisodeStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS metadataprovider_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                season_number INTEGER NOT NULL,
                name TEXT,
                air_date TEXT,
                episode_count INTEGER,
                fetched_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (media_title_id, connection_id, season_number),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )',
            self::metadataProviderEntriesDdl('metadataprovider_entries'),
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_volumes_fetched ON metadataprovider_volumes(fetched_at)',
            ...self::METADATA_PROVIDER_ENTRIES_INDEXES,
            self::METADATA_PROVIDER_ENTRIES_PROVIDER_ID_INDEX,
            self::METADATA_PROVIDER_ENTRY_MATCHES_DDL,
            self::episodeOrdersDdl(),
            self::METADATA_PROVIDER_EPISODE_ORDERS_INDEX,
            self::MEDIA_SERVER_ORDER_CHANGES_DDL,
            self::MEDIA_SERVER_FIELD_LOCKS_DDL,
            self::MEDIA_SERVER_FIELD_LOCKS_SHOW_INDEX,
            self::MEDIA_SERVER_FIELD_LOCKS_JOB_INDEX,
        ];
    }

    /** 0 for an owed merge of a title that only gained values. */
    public const string OWED_MERGE_DATA_WENT = 'INTEGER NOT NULL DEFAULT 1';

    /** @var list<string> */
    public const array METADATA_PROVIDER_ENTRIES_INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_entries_absolute ON metadataprovider_entries(media_title_id, absolute_number)',
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_entries_fetched ON metadataprovider_entries(fetched_at)',
    ];

    /**
     * `metadataprovider_entries` under `$table`. `position` is 1 for the first episode at its
     * season and episode number and counts up over any others there, which season 0 of a TMDB
     * episode group can hold. A reader that joins by number takes the first.
     */
    public static function metadataProviderEntriesDdl(string $table): string
    {
        return 'CREATE TABLE IF NOT EXISTS ' . $table . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                season_number INTEGER NOT NULL,
                episode_number INTEGER NOT NULL,
                position INTEGER NOT NULL DEFAULT 1,
                absolute_number INTEGER,
                provider_id TEXT,
                name TEXT,
                air_date TEXT,
                duration REAL,
                still_path TEXT,
                fetched_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (media_title_id, connection_id, season_number, episode_number, position),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )';
    }

    /** Finds a title's episodes by the provider's id, which the episode map names them by. */
    public const string METADATA_PROVIDER_ENTRIES_PROVIDER_ID_INDEX = 'CREATE INDEX IF NOT EXISTS idx_metadataprovider_entries_provider_id
        ON metadataprovider_entries(media_title_id, connection_id, provider_id)';

    /**
     * `metadataprovider_entry_matches`, the episode map: which of a provider's episodes each media
     * entry is. It is keyed by the provider's type, as a person's other choices are, so an answer
     * outlives the connection. `provider_id` is the first of the provider's episodes the entry
     * holds, `provider_ids_json` lists them all where there are several, and `joined` is 1 where
     * the provider's text belongs to the entry. The `converted_*` columns hold the provider's own
     * answer for another provider's id of the entry, `converted_id` empty where it named none.
     */
    public const string METADATA_PROVIDER_ENTRY_MATCHES_DDL = 'CREATE TABLE IF NOT EXISTS metadataprovider_entry_matches (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                state TEXT NOT NULL CHECK (state IN (\'sure\', \'review\', \'none\', \'person\')),
                provider_id TEXT,
                provider_ids_json TEXT,
                proofs_json TEXT,
                joined INTEGER NOT NULL DEFAULT 0 CHECK (joined IN (0, 1)),
                converted_from TEXT,
                converted_id TEXT,
                converted_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (media_entry_id, service),
                FOREIGN KEY (media_entry_id) REFERENCES media_entries(id)
            )';

    /**
     * The `connection_data_clears` table: the connections whose stored data is still being
     * deleted, because the connection was deleted or its data cleared. The row is written with
     * the deletion and outlives a stopped task. `service` is the connection type that stored the data,
     * which a connection added again under its key may no longer have. Public so the migration step
     * and a test build it.
     */
    public static function connectionDataClearsDdl(): string
    {
        return 'CREATE TABLE IF NOT EXISTS connection_data_clears (
                connection_id INTEGER PRIMARY KEY,
                service TEXT NOT NULL DEFAULT \'\',
                reason_kind TEXT NOT NULL CHECK (reason_kind IN (\'deleted\', \'cleared\')),
                rows_total INTEGER NOT NULL DEFAULT 0,
                rows_done INTEGER NOT NULL DEFAULT 0,
                requested_at TEXT NOT NULL,
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )';
    }

    /**
     * The media manager satellites, the Servarr custom formats and the Lidarr artist-folder
     * cache, tables first and then indexes. Public so a repository test builds the real
     * tables.
     *
     * @return list<string>
     */
    public static function mediaManagerStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS mediamanager_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_id TEXT,
                title TEXT,
                slug TEXT,
                title_sort TEXT,
                original_title TEXT,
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
                tvmaze_id INTEGER,
                episode_order TEXT,
                episode_order_name TEXT,
                metadata_language TEXT,
                summary_id INTEGER,
                home_release_date TEXT,
                collection TEXT,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_title_id, connection_id)
            )',
            'CREATE TABLE IF NOT EXISTS mediamanager_volumes (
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
            'CREATE TABLE IF NOT EXISTS mediamanager_entries (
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
                explicit INTEGER,
                musicbrainz_track_id TEXT,
                musicbrainz_recording_id TEXT,
                remote_updated_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                summary_id INTEGER,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_entry_id, connection_id)
            )',
            'CREATE TABLE IF NOT EXISTS mediamanager_files (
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
                custom_format_score INTEGER,
                quality_cutoff_not_met INTEGER NOT NULL DEFAULT 0,
                edition TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            )',
            // `roles_json` holds, per `RemoteTagRole`, the ids of the app settings that use the
            // tag, as the tag refresh last read them from `/tag/detail`.
            'CREATE TABLE IF NOT EXISTS mediamanager_tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                title_count INTEGER NOT NULL DEFAULT 0,
                roles_json TEXT NOT NULL DEFAULT \'{}\',
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_tag_id)
            )',
            self::EMPTY_TAG_CATALOG_ANSWERS_DDL,
            // Each Sonarr, Radarr or Lidarr auto tagging rule, as the tag refresh last read it.
            // `tag_ids_json` lists the remote tag ids the rule adds. This app never edits a rule.
            'CREATE TABLE IF NOT EXISTS mediamanager_auto_tag_rules (
                connection_id INTEGER NOT NULL,
                remote_rule_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                remove_automatically INTEGER NOT NULL CHECK (remove_automatically IN (0, 1)),
                tag_ids_json TEXT NOT NULL,
                PRIMARY KEY (connection_id, remote_rule_id),
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )',
            // A row says the title was offered to its media manager and came back without an
            // item of its own. The freshness stamp says when a title was synced, and this says
            // whether it was asked about at all, which a scan interrupted before its
            // media-manager phase cannot otherwise tell apart. Never written on a transport
            // failure. `held_by_media_title_id` names the title that holds the item, as for a
            // Lidarr album whose track files sit in two folders, and null means no such item.
            // See V58ServarrTitleProbes and V189HeldElsewhereProbes.
            'CREATE TABLE IF NOT EXISTS mediamanager_title_absences (
                media_title_id INTEGER PRIMARY KEY,
                probed_at TEXT NOT NULL,
                held_by_media_title_id INTEGER
            )',
            self::mediaTitleFolderChoicesDdl(),
            self::titleMetadataChoicesDdl(),
            self::plexmatchFilesDdl(),
            'CREATE TABLE IF NOT EXISTS mediamanager_custom_formats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                remote_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                include_when_renaming INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            )',
            // A file's custom formats, in the order its media manager lists them. A join table
            // rather than a JSON list, so a one-format filter seeks the format index instead
            // of reading every file row. See V98MediaManagerFileCustomFormats.
            'CREATE TABLE IF NOT EXISTS mediamanager_file_custom_formats (
                mediamanager_file_id INTEGER NOT NULL,
                mediamanager_custom_format_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                PRIMARY KEY (mediamanager_file_id, mediamanager_custom_format_id),
                FOREIGN KEY(mediamanager_file_id) REFERENCES mediamanager_files(id) ON DELETE CASCADE,
                FOREIGN KEY(mediamanager_custom_format_id) REFERENCES mediamanager_custom_formats(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_titles_connection ON mediamanager_titles(connection_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_titles_remote_id ON mediamanager_titles(remote_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_volumes_connection ON mediamanager_volumes(connection_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_entries_connection ON mediamanager_entries(connection_id)',
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_mediamanager_files_media_file_id ON mediamanager_files(media_file_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_files_remote_file_id ON mediamanager_files(remote_file_id)',
            'CREATE INDEX IF NOT EXISTS idx_mediamanager_file_custom_formats_format ON mediamanager_file_custom_formats(mediamanager_custom_format_id, mediamanager_file_id)',
            self::MEDIAMANAGER_TITLE_ABSENCES_HELD_BY_INDEX,
            ...self::MEDIAMANAGER_ADDED_INDEXES,
        ];
    }
}
