<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

/**
 * The tables that hold what NFO files say. See docs/NFO_FILES.md "The tables".
 *
 * A title, a season, and an episode may have several files, and `is_winner` marks the one that
 * speaks. A season has one winner per `role_kind`, because a name comes from `tvshow.nfo` and a plot
 * usually from `season.nfo`. The first of the two that `speaks` holds both.
 *
 * `nfo_files` holds one row per NFO file and has its own path, because a file whose extension is
 * in Files to Skip has no `media_files` row. Every other table hangs off it by `nfo_file_id`, so
 * a file's values leave with it. `media_title_id` stands on each of them, because a purge clears
 * them by title.
 */
final class NfoSchema
{
    /** The rating, id, and free columns a title's file and an episode's block share. */
    private const string SHARED_COLUMNS = '
                title TEXT,
                title_sort TEXT,
                original_title TEXT,
                english_title TEXT,
                summary_id INTEGER,
                tagline TEXT,
                year INTEGER,
                release_date TEXT,
                duration REAL,
                rating_imdb REAL,
                rating_tmdb REAL,
                rating_metacritic INTEGER,
                rating_rt_critic INTEGER,
                rating_rt_audience INTEGER,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                tvmaze_id INTEGER,
                edition TEXT,
                release_source TEXT,
                user_note TEXT,
                original_file_name TEXT,
                people_json TEXT,';

    /** Whose file names an id, which says whether another title's does too. */
    public const array ID_INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_nfo_titles_tmdb ON nfo_titles(tmdb_id) WHERE is_winner = 1 AND tmdb_id IS NOT NULL',
        'CREATE INDEX IF NOT EXISTS idx_nfo_titles_tvdb ON nfo_titles(tvdb_id) WHERE is_winner = 1 AND tvdb_id IS NOT NULL',
        'CREATE INDEX IF NOT EXISTS idx_nfo_titles_imdb ON nfo_titles(imdb_id) WHERE is_winner = 1 AND imdb_id IS NOT NULL',
    ];

    /**
     * The status the NFO column shows, as a JSON list, because Locked stands beside another. A file
     * Tabularr wrote, whose bytes nobody changed since, is Written before anything else.
     */
    public const string FILE_STATUS = "TEXT GENERATED ALWAYS AS ('[\"' || CASE
                    WHEN written_hash IS NOT NULL AND written_hash = content_hash THEN 'written'
                    WHEN state_kind = 'read' AND numbers_differ = 1 THEN 'numbers_differ'
                    WHEN state_kind IN ('read', 'not_nfo') THEN state_kind
                    WHEN state_kind IS NOT NULL THEN 'unreadable'
                END || '\"' || CASE locked WHEN 1 THEN ',\"locked\"' ELSE '' END || ']') VIRTUAL";

    /** The file's name alone. */
    public const string FILE_NAME = "TEXT GENERATED ALWAYS AS (replace(file_path, rtrim(file_path, replace(file_path, '/', '')), '')) VIRTUAL";

    /** Whether a block of the file holds another episode number than its video. */
    public const string NUMBERS_DIFFER = 'INTEGER NOT NULL DEFAULT 0';

    /**
     * The source of each value Tabularr put into a file it wrote, as JSON: one object per block, of
     * field to source. Null on a file whose record was lost.
     */
    public const string WRITTEN_SOURCES = 'TEXT';

    /**
     * The tags Fill Missing Tags added to somebody else's file and that still stand there as written, as
     * JSON: one object per block, of tag to its source and its exact text. Null on a file with none.
     */
    public const string FILLED = 'TEXT';

    /** The files Tabularr wrote, which a writer finds by their bytes. */
    public const string WRITTEN_INDEX = 'CREATE INDEX IF NOT EXISTS idx_nfo_files_written ON nfo_files(written_hash) WHERE written_hash IS NOT NULL';

    /**
     * The files Fill Missing Tags filled, which the check of whether any file was filled reads, so
     * it reads none of the other files. See V298NfoFilledIndex.
     */
    public const string FILLED_INDEX = 'CREATE INDEX IF NOT EXISTS idx_nfo_files_filled ON nfo_files(id) WHERE filled_json IS NOT NULL';

    /** The files Tabularr wrote, which a scan finds by their size and time where they moved. */
    public const string WRITTEN_STAT_INDEX = 'CREATE INDEX IF NOT EXISTS idx_nfo_files_written_stat ON nfo_files(file_size, file_mtime) WHERE written_hash IS NOT NULL';

    /**
     * The type of the `id_conflict` V226NfoIdConflict gave `nfo_titles`, whether a media manager, a media
     * server, a provider's record, or the folder names another id than the file, until
     * V375SourceJudgmentTables moved it into {@see CurrentSchema::TITLE_ID_CONFLICTS}.
     */
    public const string ID_CONFLICT = 'INTEGER NOT NULL DEFAULT 0 CHECK (id_conflict IN (0, 1))';

    /** Whether the row holds what the files of its season say together, in `season_title` and `season_summary_id`. */
    public const string SPEAKS = 'INTEGER NOT NULL DEFAULT 0 CHECK (speaks IN (0, 1))';

    /** The one row of a season that holds what its files say together. */
    public const string SPEAKS_INDEX = 'CREATE UNIQUE INDEX IF NOT EXISTS idx_nfo_volumes_speaks ON nfo_volumes(media_title_id, volume_number) WHERE speaks = 1';

    /** Whose file names a release, which says whether another album's does too. */
    public const string RELEASE_INDEX = 'CREATE INDEX IF NOT EXISTS idx_nfo_titles_release ON nfo_titles(musicbrainz_release_id) WHERE is_winner = 1 AND musicbrainz_release_id IS NOT NULL';

    /** The file that speaks of a person, of those that join one. */
    public const string PERSON_WINNER_INDEX = 'CREATE UNIQUE INDEX IF NOT EXISTS idx_nfo_people_winner ON nfo_people(person_id) WHERE is_winner = 1';

    /** How an artist's file joined its person, or why it joined none. Null until it was asked. */
    public const string JOIN_KIND = "TEXT CHECK (join_kind IN ('musicbrainz', 'name', 'several', 'unknown', 'other_id', 'written'))";

    /** Whether an artist's file is the one that speaks of its person. */
    public const string PERSON_WINNER = 'INTEGER NOT NULL DEFAULT 0 CHECK (is_winner IN (0, 1))';

    private const string FILE_STATUS_DDL = 'numbers_differ ' . self::NUMBERS_DIFFER . ',
                status_json ' . self::FILE_STATUS . ',
                file_name ' . self::FILE_NAME . ',
                written_sources_json ' . self::WRITTEN_SOURCES . ',
                filled_json ' . self::FILLED . ',';

    /**
     * Every table, then every index.
     *
     * @return list<string>
     */
    public static function ddl(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS nfo_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                file_path TEXT NOT NULL UNIQUE,
                role_kind TEXT NOT NULL CHECK (role_kind IN ('movie', 'series', 'season', 'episode', 'album', 'artist')),
                media_title_id INTEGER,
                file_size INTEGER NOT NULL,
                file_mtime INTEGER NOT NULL,
                content_hash BLOB,
                state_kind TEXT CHECK (state_kind IN ('read', 'unreadable', 'not_nfo', 'wrong_root', 'too_large')),
                problem_kind TEXT,
                problem_line INTEGER,
                root_name TEXT,
                skipped_tags_json TEXT,
                locked INTEGER NOT NULL DEFAULT 0 CHECK (locked IN (0, 1)),
                read_owed INTEGER NOT NULL DEFAULT 1 CHECK (read_owed IN (0, 1)),
                read_at TEXT,
                written_hash BLOB,
                written_at TEXT,
                pinned_id TEXT,
                deleted_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                " . self::FILE_STATUS_DDL . "
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
            )",
            'CREATE TABLE IF NOT EXISTS nfo_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nfo_file_id INTEGER NOT NULL UNIQUE,
                media_title_id INTEGER,
                is_winner INTEGER NOT NULL DEFAULT 0 CHECK (is_winner IN (0, 1)),
                ' . self::SHARED_COLUMNS . '
                local_title TEXT,
                status TEXT,
                studio TEXT,
                studios_json TEXT,
                countries_json TEXT,
                genres_json TEXT,
                tags_json TEXT,
                languages_json TEXT,
                certifications_json TEXT,
                collection_title TEXT,
                episode_order TEXT,
                artist TEXT,
                album_type TEXT,
                record_label TEXT,
                musicbrainz_artist_id TEXT,
                musicbrainz_release_group_id TEXT,
                musicbrainz_release_id TEXT,
                address_ids_json TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                styles_json TEXT,
                episode_group TEXT,
                episode_group_name TEXT,
                FOREIGN KEY (nfo_file_id) REFERENCES nfo_files(id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
            )',
            "CREATE TABLE IF NOT EXISTS nfo_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nfo_file_id INTEGER NOT NULL,
                media_title_id INTEGER,
                role_kind TEXT NOT NULL CHECK (role_kind IN ('series', 'season')),
                volume_number INTEGER NOT NULL,
                is_winner INTEGER NOT NULL DEFAULT 0 CHECK (is_winner IN (0, 1)),
                title TEXT,
                summary_id INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                speaks " . self::SPEAKS . ",
                season_title TEXT,
                season_summary_id INTEGER,
                UNIQUE (nfo_file_id, volume_number),
                FOREIGN KEY (nfo_file_id) REFERENCES nfo_files(id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
            )",
            'CREATE TABLE IF NOT EXISTS nfo_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nfo_file_id INTEGER NOT NULL,
                position INTEGER NOT NULL CHECK (position > 0),
                media_title_id INTEGER,
                media_entry_id INTEGER,
                numbers_fit INTEGER CHECK (numbers_fit IN (0, 1)),
                is_winner INTEGER NOT NULL DEFAULT 0 CHECK (is_winner IN (0, 1)),
                volume_number INTEGER,
                entry_number INTEGER,
                last_entry_number INTEGER,
                display_volume_number INTEGER,
                display_entry_number INTEGER,
                display_after_volume_number INTEGER,
                ' . self::SHARED_COLUMNS . '
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (nfo_file_id, position),
                FOREIGN KEY (nfo_file_id) REFERENCES nfo_files(id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY (media_entry_id) REFERENCES media_entries(id) ON DELETE SET NULL
            )',
            // One row per artist.nfo. The dates are the file's own text.
            'CREATE TABLE IF NOT EXISTS nfo_people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nfo_file_id INTEGER NOT NULL UNIQUE,
                person_id INTEGER,
                name TEXT,
                name_sort TEXT,
                summary_id INTEGER,
                genres_json TEXT,
                styles_json TEXT,
                born_on TEXT,
                formed_on TEXT,
                died_on TEXT,
                disbanded_on TEXT,
                musicbrainz_artist_id TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                join_kind ' . self::JOIN_KIND . ',
                is_winner ' . self::PERSON_WINNER . ',
                FOREIGN KEY (nfo_file_id) REFERENCES nfo_files(id),
                FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE SET NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_nfo_files_title ON nfo_files(media_title_id) WHERE media_title_id IS NOT NULL',
            self::WRITTEN_INDEX,
            self::WRITTEN_STAT_INDEX,
            self::FILLED_INDEX,
            'CREATE INDEX IF NOT EXISTS idx_nfo_files_owed ON nfo_files(file_path) WHERE read_owed = 1 AND deleted_at IS NULL',
            'CREATE INDEX IF NOT EXISTS idx_nfo_titles_title ON nfo_titles(media_title_id) WHERE media_title_id IS NOT NULL',
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_nfo_titles_winner ON nfo_titles(media_title_id) WHERE is_winner = 1',
            ...self::ID_INDEXES,
            self::RELEASE_INDEX,
            'CREATE INDEX IF NOT EXISTS idx_nfo_volumes_title ON nfo_volumes(media_title_id, volume_number) WHERE media_title_id IS NOT NULL',
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_nfo_volumes_winner ON nfo_volumes(media_title_id, volume_number, role_kind) WHERE is_winner = 1',
            self::SPEAKS_INDEX,
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_nfo_entries_winner ON nfo_entries(media_entry_id) WHERE is_winner = 1',
            'CREATE INDEX IF NOT EXISTS idx_nfo_entries_title ON nfo_entries(media_title_id) WHERE media_title_id IS NOT NULL',
            'CREATE INDEX IF NOT EXISTS idx_nfo_entries_entry ON nfo_entries(media_entry_id) WHERE media_entry_id IS NOT NULL',
            'CREATE INDEX IF NOT EXISTS idx_nfo_people_person ON nfo_people(person_id) WHERE person_id IS NOT NULL',
            self::PERSON_WINNER_INDEX,
        ];
    }
}
