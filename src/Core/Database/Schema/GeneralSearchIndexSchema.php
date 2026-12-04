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
 * `_docsize` and `_config`, from every FTS5 virtual table's name, so four indexes occupy
 * twenty rows in `sqlite_master`, and one prefix keeps them together and machine-owned.
 */
final class GeneralSearchIndexSchema
{
    /**
     * The four FTS5 virtual tables this class owns, in one place.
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
