<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

/**
 * Canonical DDL for the FTS-backed general-search indexes.
 *
 * The virtual tables use external content, so the canonical media tables remain the source of
 * truth, and triggers keep the indexes synchronized after the one-time migration rebuild.
 *
 * The `fts5_` prefix groups the shadow tables. SQLite derives four of them, `_data`, `_idx`,
 * `_docsize` and `_config`, from every FTS5 virtual table's name, so five indexes occupy
 * twenty-five rows in `sqlite_master`, and one prefix keeps them together and machine-owned.
 */
final class GeneralSearchIndexSchema
{
    /** The trigram index of the file names, which {@see fileNameDdl()} makes. */
    public const string FILE_NAMES = 'fts5_search_file_names';

    /**
     * The five FTS5 virtual tables this class owns, in one place.
     *
     * The rebuild and optimize commands below and {@see \App\Library\Cleanup\SearchIndexCompactor}
     * derive their lists from here rather than restating them, because a hand-copied list is
     * how an index gets added and then skipped by maintenance.
     *
     * @return list<string>
     */
    public static function tableNames(): array
    {
        return [
            'fts5_search_titles',
            'fts5_search_title_names',
            'fts5_search_entries',
            'fts5_search_people',
            self::FILE_NAMES,
        ];
    }

    /**
     * The table each index takes its content from, keyed by the index.
     *
     * @return array<string, string>
     */
    public static function contentTables(): array
    {
        return [
            'fts5_search_titles'      => 'media_titles',
            'fts5_search_title_names' => 'media_title_names',
            'fts5_search_entries'     => 'media_entries',
            'fts5_search_people'      => 'people',
            self::FILE_NAMES          => 'media_files',
        ];
    }

    /**
     * The columns of its content table each index holds, with the row id it is keyed by, keyed by
     * the index. The index's own triggers keep it in step with those columns, so what a statement
     * reads from an index it could read from them, and {@see \App\Core\Database\Changes\ConnectionChangeProbe}
     * counts such a read as a read of them.
     *
     * @return array<string, list<string>>
     */
    public static function indexedColumns(): array
    {
        return [
            'fts5_search_titles'      => ['id', 'title_normalized', 'artist'],
            'fts5_search_title_names' => ['id', 'name_normalized'],
            'fts5_search_entries'     => ['id', 'name'],
            'fts5_search_people'      => ['id', 'name'],
            self::FILE_NAMES          => ['id', 'filename'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function ddl(): array
    {
        return [
            "CREATE VIRTUAL TABLE IF NOT EXISTS fts5_search_titles USING fts5(
                title_normalized,
                artist,
                content='media_titles',
                content_rowid='id',
                tokenize='unicode61 remove_diacritics 2',
                prefix='2 3'
            )",
            // The names a source gives a title besides its main title, with the tokenizer and
            // prefixes of the title index, so a title is found by either.
            "CREATE VIRTUAL TABLE IF NOT EXISTS fts5_search_title_names USING fts5(
                name_normalized,
                content='media_title_names',
                content_rowid='id',
                tokenize='unicode61 remove_diacritics 2',
                prefix='2 3'
            )",
            "CREATE VIRTUAL TABLE IF NOT EXISTS fts5_search_entries USING fts5(
                name,
                content='media_entries',
                content_rowid='id',
                tokenize='unicode61 remove_diacritics 2',
                prefix='2 3'
            )",
            "CREATE VIRTUAL TABLE IF NOT EXISTS fts5_search_people USING fts5(
                name,
                content='people',
                content_rowid='id',
                tokenize='unicode61 remove_diacritics 2',
                prefix='2 3'
            )",
            'CREATE TRIGGER IF NOT EXISTS fts5_search_titles_ai
                AFTER INSERT ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(rowid, title_normalized, artist)
                    VALUES (new.id, new.title_normalized, new.artist);
                END',
            'CREATE TRIGGER IF NOT EXISTS fts5_search_titles_ad
                AFTER DELETE ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(
                        fts5_search_titles, rowid, title_normalized, artist
                    ) VALUES (\'delete\', old.id, old.title_normalized, old.artist);
                END',
            'CREATE TRIGGER IF NOT EXISTS fts5_search_titles_au
                AFTER UPDATE OF title_normalized, artist ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(
                        fts5_search_titles, rowid, title_normalized, artist
                    ) VALUES (\'delete\', old.id, old.title_normalized, old.artist);
                    INSERT INTO fts5_search_titles(rowid, title_normalized, artist)
                    VALUES (new.id, new.title_normalized, new.artist);
                END',
            'CREATE TRIGGER IF NOT EXISTS fts5_search_title_names_ai
                AFTER INSERT ON media_title_names BEGIN
                    INSERT INTO fts5_search_title_names(rowid, name_normalized)
                    VALUES (new.id, new.name_normalized);
                END',
            "CREATE TRIGGER IF NOT EXISTS fts5_search_title_names_ad
                AFTER DELETE ON media_title_names BEGIN
                    INSERT INTO fts5_search_title_names(fts5_search_title_names, rowid, name_normalized)
                    VALUES ('delete', old.id, old.name_normalized);
                END",
            "CREATE TRIGGER IF NOT EXISTS fts5_search_title_names_au
                AFTER UPDATE OF name_normalized ON media_title_names BEGIN
                    INSERT INTO fts5_search_title_names(fts5_search_title_names, rowid, name_normalized)
                    VALUES ('delete', old.id, old.name_normalized);
                    INSERT INTO fts5_search_title_names(rowid, name_normalized)
                    VALUES (new.id, new.name_normalized);
                END",
            'CREATE TRIGGER IF NOT EXISTS fts5_search_entries_ai
                AFTER INSERT ON media_entries BEGIN
                    INSERT INTO fts5_search_entries(rowid, name)
                    VALUES (new.id, new.name);
                END',
            'CREATE TRIGGER IF NOT EXISTS fts5_search_entries_ad
                AFTER DELETE ON media_entries BEGIN
                    INSERT INTO fts5_search_entries(fts5_search_entries, rowid, name)
                    VALUES (\'delete\', old.id, old.name);
                END',
            'CREATE TRIGGER IF NOT EXISTS fts5_search_entries_au
                AFTER UPDATE OF name ON media_entries BEGIN
                    INSERT INTO fts5_search_entries(fts5_search_entries, rowid, name)
                    VALUES (\'delete\', old.id, old.name);
                    INSERT INTO fts5_search_entries(rowid, name)
                    VALUES (new.id, new.name);
                END',
            'CREATE TRIGGER IF NOT EXISTS fts5_search_people_ai
                AFTER INSERT ON people BEGIN
                    INSERT INTO fts5_search_people(rowid, name)
                    VALUES (new.id, new.name);
                END',
            'CREATE TRIGGER IF NOT EXISTS fts5_search_people_ad
                AFTER DELETE ON people BEGIN
                    INSERT INTO fts5_search_people(fts5_search_people, rowid, name)
                    VALUES (\'delete\', old.id, old.name);
                END',
            'CREATE TRIGGER IF NOT EXISTS fts5_search_people_au
                AFTER UPDATE OF name ON people BEGIN
                    INSERT INTO fts5_search_people(fts5_search_people, rowid, name)
                    VALUES (\'delete\', old.id, old.name);
                    INSERT INTO fts5_search_people(rowid, name)
                    VALUES (new.id, new.name);
                END',
            'CREATE INDEX IF NOT EXISTS idx_media_titles_imdb_id
                ON media_titles(imdb_id)',
            'CREATE INDEX IF NOT EXISTS idx_people_name_nocase
                ON people(name COLLATE NOCASE)',
            ...self::nameIndexes(),
        ];
    }

    /**
     * The trigram index of every file's name and the triggers that keep it, which the Media table's
     * Search box reads, so a search finds the files whose name holds a word without reading every
     * file. See {@see \App\Web\Query\MediaTableSearchCandidates} and V299FileNameSearchIndex.
     *
     * The trigram tokenizer indexes every run of three characters, so the index finds a word
     * anywhere in a name, as the search's LIKE does, with the case of every letter folded, where
     * LIKE folds only A to Z. It holds the positions of each run, `detail=full`, because a word of
     * more than three characters is found as a phrase of its runs, which the smaller details refuse.
     * It holds every row, a removed file's too, because the Media table lists a run's removed
     * files, and its rows are the files' own ids, `content_rowid='id'`. A name is about 60
     * characters, so the index is about 240 bytes a file, 254 MB for 1,076,730 files.
     *
     * These statements are kept apart from {@see ddl()}, which V214NfoTables also runs, so a
     * database migrated from before V299 gets them only from V299, after every step that rebuilds
     * `media_files`.
     *
     * @return list<string>
     */
    public static function fileNameDdl(): array
    {
        return [
            "CREATE VIRTUAL TABLE IF NOT EXISTS fts5_search_file_names USING fts5(
                filename,
                content='media_files',
                content_rowid='id',
                tokenize='trigram',
                detail=full
            )",
            'CREATE TRIGGER IF NOT EXISTS fts5_search_file_names_ai
                AFTER INSERT ON media_files BEGIN
                    INSERT INTO fts5_search_file_names(rowid, filename)
                    VALUES (new.id, new.filename);
                END',
            "CREATE TRIGGER IF NOT EXISTS fts5_search_file_names_ad
                AFTER DELETE ON media_files BEGIN
                    INSERT INTO fts5_search_file_names(fts5_search_file_names, rowid, filename)
                    VALUES ('delete', old.id, old.filename);
                END",
            "CREATE TRIGGER IF NOT EXISTS fts5_search_file_names_au
                AFTER UPDATE OF filename ON media_files BEGIN
                    INSERT INTO fts5_search_file_names(fts5_search_file_names, rowid, filename)
                    VALUES ('delete', old.id, old.filename);
                    INSERT INTO fts5_search_file_names(rowid, filename)
                    VALUES (new.id, new.filename);
                END",
        ];
    }

    /**
     * The indexes that list names in order, from which a search reads the names that start with
     * what is typed. Each holds all its read needs, so no row is read for a name that is not shown.
     *
     * @return list<string>
     */
    public static function nameIndexes(): array
    {
        return [
            'CREATE INDEX IF NOT EXISTS idx_media_titles_search_name
                ON media_titles(title_normalized, kind, release_year)',
            'CREATE INDEX IF NOT EXISTS idx_media_titles_search_artist
                ON media_titles(artist COLLATE NOCASE, kind) WHERE artist IS NOT NULL',
            'CREATE INDEX IF NOT EXISTS idx_media_title_names_search_name
                ON media_title_names(name_normalized, media_title_id)',
            'CREATE INDEX IF NOT EXISTS idx_media_entries_search_name
                ON media_entries(name COLLATE NOCASE)',
        ];
    }

    /**
     * The `rebuild` command for one index, which discards the index and re-derives it from
     * the content table. Its cost follows the rows left in that table, and it repairs any
     * drift between the index and the table.
     */
    public static function rebuildSqlFor(string $table): string
    {
        return "INSERT INTO {$table}({$table}) VALUES ('rebuild')";
    }

    /**
     * The `optimize` command for one index, which merges its segments into one and drops the
     * delete markers. It reads no content table, so its cost follows the index's size.
     */
    public static function optimizeSqlFor(string $table): string
    {
        return "INSERT INTO {$table}({$table}) VALUES ('optimize')";
    }
}
