<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * v89 to v90: the identity and MediaInfo tables take the schema naming standard, and the
 * indexes that a sibling index already serves or that no statement uses are dropped.
 *
 * Table and column names follow docs/CODING_STANDARDS.md "Schema naming". Every index on
 * a renamed table is rebuilt under its table's new name, and its `sqlite_stat1` row moves
 * with it, so the planner keeps the statistics it had. `media_titles` is rebuilt so its
 * `title_path` uniqueness lives in the named index that `INDEXED BY` hints name.
 *
 * `people.tmdb_person_id`, `plex_person_guid` and `thumb_url` held no value on any row,
 * because no source supplies them. `release_kind` values outside the MusicBrainz
 * release-group types become the first known type they contain, or `Other`. See
 * docs/DATABASE.md "Schema and migrations", session 2B.
 */
final class V90IdentitySchemaNames implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** @var array<string, string> */
    public const array TABLE_RENAMES = [
        'mediainfo_general'        => 'mediainfo_general_tracks',
        'mediainfo_video'          => 'mediainfo_video_tracks',
        'mediainfo_audio'          => 'mediainfo_audio_tracks',
        'mediainfo_text'           => 'mediainfo_text_tracks',
        'mediainfo_music'          => 'mediainfo_music_tags',
        'mediainfo_video_settings' => 'mediainfo_video_track_settings',
        'media_file_release'       => 'media_file_releases',
        'media_file_trash'         => 'media_file_trash_entries',
    ];

    /**
     * Table, old column and new column, spelled with the table's new name.
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    public const array COLUMN_RENAMES = [
        ['mediainfo_general_tracks', 'extra', 'extra_json'],
        ['mediainfo_general_tracks', 'misc', 'misc_json'],
        ['mediainfo_video_tracks', 'extra', 'extra_json'],
        ['mediainfo_video_tracks', 'misc', 'misc_json'],
        ['mediainfo_audio_tracks', 'extra', 'extra_json'],
        ['mediainfo_audio_tracks', 'misc', 'misc_json'],
        ['mediainfo_text_tracks', 'extra', 'extra_json'],
        ['mediainfo_text_tracks', 'misc', 'misc_json'],
        ['mediainfo_video_track_settings', 'mediainfo_video_id', 'mediainfo_video_track_id'],
        ['media_title_people', 'role_type', 'role_kind'],
        ['media_entry_people', 'role_type', 'role_kind'],
        ['media_file_trash_entries', 'removed_at', 'deleted_at'],
        ['media_file_trash_entries', 'removed_reason', 'deleted_reason'],
    ];

    /**
     * Each dropped index and the unique index whose leading column serves every plan it
     * served. Measured on 6,788 statements from the test suite and 2,101 from 939 media
     * table loads: dropping each one changed only the index name in any plan.
     *
     * @var array<string, string>
     */
    public const array REDUNDANT_INDEXES = [
        'idx_media_entries_volume'     => 'sqlite_autoindex_media_entries_2',
        'idx_media_entry_items_entry'  => 'sqlite_autoindex_media_entry_items_1',
        'idx_media_entry_items_item'   => 'sqlite_autoindex_media_entry_items_2',
        'idx_media_title_people_title' => 'sqlite_autoindex_media_title_people_1',
        'idx_media_entry_people_entry' => 'sqlite_autoindex_media_entry_people_1',
    ];

    /**
     * Indexes no statement uses. The MediaInfo freshness check loads a row by
     * `media_file_id` and compares its source size and mtime in PHP.
     *
     * @var list<string>
     */
    public const array UNUSED_INDEXES = [
        'idx_mediainfo_general_source',
    ];

    /** @var array<string, string> Each dropped `people` column and the index built on it. */
    public const array PEOPLE_DROPPED_COLUMNS = [
        'tmdb_person_id'   => 'idx_people_tmdb',
        'plex_person_guid' => 'idx_people_plex_guid',
        'thumb_url'        => '',
    ];

    /** @var array<string, string> Lowercased release-group type to its stored spelling. */
    private const array RELEASE_KINDS = [
        'album' => 'Album', 'single' => 'Single', 'ep' => 'EP', 'broadcast' => 'Broadcast',
        'compilation' => 'Compilation', 'soundtrack' => 'Soundtrack', 'spokenword' => 'Spokenword',
        'interview' => 'Interview', 'audiobook' => 'Audiobook', 'audio drama' => 'Audio drama',
        'live' => 'Live', 'remix' => 'Remix', 'dj-mix' => 'DJ-mix', 'mixtape/street' => 'Mixtape/Street',
        'demo' => 'Demo', 'field recording' => 'Field recording', 'other' => 'Other',
    ];

    /** The `media_titles` columns a v87 database holds, old name to new name. */
    private const array TITLE_COLUMNS = [
        'id' => 'id', 'title' => 'title', 'title_normalized' => 'title_normalized',
        'title_path' => 'title_path', 'release_date' => 'release_date', 'release_year' => 'release_year',
        'original_language' => 'original_language', 'status' => 'status', 'duration' => 'duration',
        'tvdb_id' => 'tvdb_id', 'tmdb_id' => 'tmdb_id', 'imdb_id' => 'imdb_id',
        'certification' => 'certification', 'genres' => 'genres_json', 'kind' => 'kind',
        'studio' => 'studio', 'rating_imdb' => 'rating_imdb', 'rating_tmdb' => 'rating_tmdb',
        'rating_rt_critic' => 'rating_rt_critic', 'rating_rt_audience' => 'rating_rt_audience',
        'rating_metacritic' => 'rating_metacritic', 'created_at' => 'created_at',
        'updated_at' => 'updated_at', 'artist' => 'artist', 'sub_type' => 'release_kind',
        'musicbrainz_artist_id' => 'musicbrainz_artist_id',
        'musicbrainz_release_group_id' => 'musicbrainz_release_group_id',
        'musicbrainz_release_id' => 'musicbrainz_release_id',
    ];

    private const string TITLES_DDL = 'CREATE TABLE media_titles_v90 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT,
                title_normalized TEXT,
                title_path TEXT NOT NULL,
                release_date TEXT,
                release_year INTEGER,
                original_language TEXT,
                status TEXT,
                duration REAL,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                certification TEXT,
                genres_json TEXT,
                kind TEXT,
                studio TEXT,
                rating_imdb REAL,
                rating_tmdb REAL,
                rating_rt_critic INTEGER,
                rating_rt_audience INTEGER,
                rating_metacritic INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                artist TEXT,
                release_kind TEXT,
                musicbrainz_artist_id TEXT,
                musicbrainz_release_group_id TEXT,
                musicbrainz_release_id TEXT
            )';

    /** @var list<string> The indexes and search triggers `DROP TABLE media_titles` takes with it. */
    private const array TITLES_OBJECTS = [
        'CREATE UNIQUE INDEX idx_media_titles_title_path ON media_titles(title_path)',
        'CREATE INDEX idx_media_titles_tvdb_id ON media_titles(tvdb_id)',
        'CREATE INDEX idx_media_titles_tmdb_id ON media_titles(tmdb_id)',
        'CREATE INDEX idx_media_titles_imdb_id ON media_titles(imdb_id)',
        'CREATE INDEX idx_media_titles_musicbrainz_artist ON media_titles(musicbrainz_artist_id COLLATE NOCASE)',
        'CREATE INDEX idx_media_titles_musicbrainz_release_group ON media_titles(musicbrainz_release_group_id COLLATE NOCASE)',
        'CREATE INDEX idx_media_titles_musicbrainz_release ON media_titles(musicbrainz_release_id COLLATE NOCASE)',
        'CREATE TRIGGER fts5_search_titles_ai
                AFTER INSERT ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(rowid, title_normalized, artist)
                    VALUES (new.id, new.title_normalized, new.artist);
                END',
        'CREATE TRIGGER fts5_search_titles_ad
                AFTER DELETE ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(
                        fts5_search_titles, rowid, title_normalized, artist
                    ) VALUES (\'delete\', old.id, old.title_normalized, old.artist);
                END',
        'CREATE TRIGGER fts5_search_titles_au
                AFTER UPDATE OF title_normalized, artist ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(
                        fts5_search_titles, rowid, title_normalized, artist
                    ) VALUES (\'delete\', old.id, old.title_normalized, old.artist);
                    INSERT INTO fts5_search_titles(rowid, title_normalized, artist)
                    VALUES (new.id, new.title_normalized, new.artist);
                END',
    ];

    public function targetVersion(): int
    {
        return 90;
    }

    public function describe(): string
    {
        return 'Renaming the identity and MediaInfo tables to the schema naming standard and dropping duplicate indexes';
    }

    /**
     * Foreign keys are off for the rebuild, because dropping `media_titles` with them on
     * deletes or refuses every row that references a title.
     *
     * @return Result<null>
     */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $foreignKeys = $db->querySingle('PRAGMA foreign_keys') === 1;
        if ($foreignKeys && $db->exec('PRAGMA foreign_keys = OFF') === false) {
            return Result::databaseFailure('Could not turn foreign keys off: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        try {
            return $this->applyInTransaction($db, $ddl, $logger);
        } finally {
            if ($foreignKeys) {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /** @return Result<null> */
    private function applyInTransaction(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $applied = $this->applySteps($db, $ddl, $logger);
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
    private function applySteps(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $stats = $this->readStatistics($db);
        if ($stats->isFailure()) {
            return $stats;
        }
        $orphansBefore = $this->titleOrphans($db);
        $indexRenames = [];

        $steps = [
            fn(): Result => $this->rebuildTitles($db, $ddl),
            fn(): Result => $this->dropRedundantIndexes($db),
            function () use ($db, $ddl, &$indexRenames): Result {
                return $this->renameTables($db, $ddl, $indexRenames);
            },
            fn(): Result => $this->renameColumns($db, $ddl),
            fn(): Result => $this->dropPeopleColumns($db, $ddl),
            fn(): Result => $this->canonicalizeReleaseKinds($db, $ddl, 'media_titles', 'release_kind'),
            fn(): Result => $this->canonicalizeReleaseKinds($db, $ddl, 'mediainfo_music_tags', 'release_type'),
        ];
        foreach ($steps as $step) {
            $result = $step();
            if ($result->isFailure()) {
                return $result;
            }
        }

        $restored = $this->restoreStatistics($db, $stats->getValue(), $indexRenames);
        if ($restored->isFailure()) {
            return $restored;
        }

        $orphansAfter = $this->titleOrphans($db);
        if ($orphansAfter > $orphansBefore) {
            return Result::databaseFailure(sprintf(
                'The media_titles rebuild left %s rows referencing no title, against %s before.',
                CountFormatter::format($orphansAfter),
                CountFormatter::format($orphansBefore),
            ))->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info(sprintf(
            'Renamed the identity schema and rebuilt %s indexes under their new table names.',
            CountFormatter::format(count($indexRenames)),
        ), LogCategory::forClass(self::CATEGORY));

        return Result::success('Identity schema renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Rebuilds `media_titles` without its inline UNIQUE, with `genres_json` and
     * `release_kind`, keeping every id and the AUTOINCREMENT high-water mark.
     *
     * @return Result<null>
     */
    private function rebuildTitles(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        if ($ddl->columnExists('media_titles', 'release_kind')) {
            return Result::success('media_titles already rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $source = [];
        $target = [];
        foreach (self::TITLE_COLUMNS as $old => $new) {
            if ($ddl->columnExists('media_titles', $old)) {
                $source[] = (string) SqlIdentifier::quote($old);
                $target[] = (string) SqlIdentifier::quote($new);
            }
        }
        $highWater = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'media_titles'");

        $statements = [
            'DROP TABLE IF EXISTS media_titles_v90',
            self::TITLES_DDL,
            /* sql-identifier: TITLE_COLUMNS names, each quoted by SqlIdentifier */
            'INSERT INTO media_titles_v90 (' . implode(', ', $target) . ') SELECT ' . implode(', ', $source) . ' FROM media_titles',
            'DROP TABLE media_titles',
            'ALTER TABLE media_titles_v90 RENAME TO media_titles',
            ...self::TITLES_OBJECTS,
        ];
        foreach ($statements as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not rebuild media_titles: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        if (is_int($highWater)) {
            $statement = $db->prepare("UPDATE sqlite_sequence SET seq = MAX(seq, :seq) WHERE name = 'media_titles'");
            if ($statement === false) {
                return Result::databaseFailure('Could not prepare the media_titles sequence update: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $statement->bindValue(':seq', $highWater, SQLITE3_INTEGER);
            $executed = $statement->execute();
            $statement->close();
            if ($executed === false) {
                return Result::databaseFailure('Could not keep the media_titles sequence: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::success('media_titles rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Renames each table, then rebuilds each index whose name carries the old table name.
     *
     * @param array<string, string> $indexRenames Filled with old index name to new name.
     * @return Result<null>
     */
    private function renameTables(SqliteConnection $db, SchemaDdlOperations $ddl, array &$indexRenames): Result
    {
        foreach (self::TABLE_RENAMES as $old => $new) {
            if (!$this->tableExists($db, $old)) {
                continue;
            }
            if ($db->exec('ALTER TABLE ' . SqlIdentifier::quote($old) . ' RENAME TO ' . SqlIdentifier::quote($new)) === false) {
                return Result::databaseFailure('Could not rename ' . $old . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        foreach (self::TABLE_RENAMES as $old => $new) {
            $indexes = $this->indexSql($db, $new, 'idx_' . $old . '_');
            if ($indexes->isFailure()) {
                return $indexes;
            }
            foreach ($indexes->getValue() as $name => $sql) {
                if (str_starts_with($name, 'idx_' . $new . '_')) {
                    continue;
                }
                $renamed = 'idx_' . $new . '_' . substr($name, strlen('idx_' . $old . '_'));
                $create = preg_replace('/^(CREATE (?:UNIQUE )?INDEX\s+)(["`]?)' . preg_quote($name, '/') . '\2/i', '$1' . $renamed, $sql, 1, $count);
                if (!is_string($create) || $count !== 1) {
                    return Result::databaseFailure('Could not respell index ' . LogText::name($name) . ': ' . $sql)->withCategory(LogCategory::forClass(self::CATEGORY));
                }
                if ($db->exec('DROP INDEX ' . SqlIdentifier::quote($name)) === false
                    || $db->exec($create /* sql-identifier: the index's own sqlite_master text under its new name */) === false
                ) {
                    return Result::databaseFailure('Could not rebuild index ' . LogText::name($name) . ' as ' . $renamed . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
                }
                $indexRenames[$name] = $renamed;
            }
        }

        return Result::success('Tables renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function renameColumns(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        foreach (self::COLUMN_RENAMES as [$table, $old, $new]) {
            if (!$ddl->columnExists($table, $old) || $ddl->columnExists($table, $new)) {
                continue;
            }
            $sql = 'ALTER TABLE ' . SqlIdentifier::quote($table) . ' RENAME COLUMN ' . SqlIdentifier::quote($old) . ' TO ' . SqlIdentifier::quote($new);
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not rename ' . $table . '.' . $old . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::success('Columns renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function dropPeopleColumns(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        foreach (self::PEOPLE_DROPPED_COLUMNS as $column => $index) {
            if ($index !== '' && $db->exec('DROP INDEX IF EXISTS ' . SqlIdentifier::quote($index)) === false) {
                return Result::databaseFailure('Could not drop ' . $index . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            if (!$ddl->columnExists('people', $column)) {
                continue;
            }
            if ($db->exec('ALTER TABLE people DROP COLUMN ' . SqlIdentifier::quote($column)) === false) {
                return Result::databaseFailure('Could not drop people.' . $column . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::success('people columns dropped.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function dropRedundantIndexes(SqliteConnection $db): Result
    {
        foreach ([...array_keys(self::REDUNDANT_INDEXES), ...self::UNUSED_INDEXES] as $index) {
            if ($db->exec('DROP INDEX IF EXISTS ' . SqlIdentifier::quote($index)) === false) {
                return Result::databaseFailure('Could not drop ' . $index . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::success('Redundant indexes dropped.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Rewrites each distinct stored release type to its canonical spelling.
     *
     * @return Result<null>
     */
    private function canonicalizeReleaseKinds(SqliteConnection $db, SchemaDdlOperations $ddl, string $table, string $column): Result
    {
        if (!$ddl->columnExists($table, $column)) {
            return Result::success($table . '.' . $column . ' absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $quotedTable = SqlIdentifier::quote($table);
        $quotedColumn = SqlIdentifier::quote($column);
        $values = $this->jsonRows($db, "SELECT DISTINCT {$quotedColumn} AS value FROM {$quotedTable} WHERE {$quotedColumn} IS NOT NULL", ['value']);
        if ($values->isFailure()) {
            return $values;
        }
        $rewrites = [];
        foreach ($values->getValue() as $row) {
            $value = is_string($row['value'] ?? null) ? $row['value'] : '';
            $canonical = self::canonicalReleaseKind($value);
            if ($canonical !== $value) {
                $rewrites[$value] = $canonical;
            }
        }

        $statement = $db->prepare("UPDATE {$quotedTable} SET {$quotedColumn} = :new WHERE {$quotedColumn} = :old");
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the ' . $table . ' rewrite: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ($rewrites as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            if ($new === null) {
                $statement->bindValue(':new', null, SQLITE3_NULL);
            } else {
                $statement->bindValue(':new', $new, SQLITE3_TEXT);
            }
            if ($statement->execute() === false) {
                $statement->close();
                return Result::databaseFailure('Could not rewrite ' . $table . '.' . $column . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $statement->close();

        return Result::success('Release kinds rewritten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The first known release-group type in a stored value, `Other` when it names none, or
     * null when it is blank. A step keeps its own copy of the vocabulary.
     */
    public static function canonicalReleaseKind(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $whole = self::RELEASE_KINDS[strtolower($value)] ?? null;
        if ($whole !== null) {
            return $whole;
        }
        $parts = preg_split('~\s*(?:\x00|\\\\{2}|//|;|,)\s*|\s+[\\\\/|]\s+~u', $value);
        foreach ($parts === false ? [$value] : $parts as $part) {
            $known = self::RELEASE_KINDS[strtolower(trim($part))] ?? null;
            if ($known !== null) {
                return $known;
            }
        }

        return 'Other';
    }

    /**
     * The `sqlite_stat1` rows of every table this step touches, read before any DDL drops
     * them.
     *
     * @return Result<list<array{tbl: string, idx: string|null, stat: string}>>
     */
    private function readStatistics(SqliteConnection $db): Result
    {
        if (!$this->tableExists($db, 'sqlite_stat1')) {
            return Result::successWithArray([], 'No statistics table.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $rows = $this->jsonRows($db, 'SELECT tbl, idx, stat FROM sqlite_stat1', ['tbl', 'idx', 'stat']);
        if ($rows->isFailure()) {
            return $rows;
        }

        $tables = array_merge(array_keys(self::TABLE_RENAMES), ['media_titles', 'people', 'media_entries', 'media_entry_items', 'media_title_people', 'media_entry_people']);
        $touched = [];
        foreach ($rows->getValue() as $row) {
            $table = is_string($row['tbl'] ?? null) ? $row['tbl'] : '';
            if (!in_array($table, $tables, true)) {
                continue;
            }
            $touched[] = [
                'tbl'  => $table,
                'idx'  => is_string($row['idx'] ?? null) ? $row['idx'] : null,
                'stat' => is_string($row['stat'] ?? null) ? $row['stat'] : '',
            ];
        }

        return Result::successWithArray($touched, 'Statistics read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Writes the statistics back under the renamed tables and indexes, leaving out the
     * indexes this step dropped.
     *
     * @param list<array{tbl: string, idx: string|null, stat: string}> $rows
     * @param array<string, string> $indexRenames
     * @return Result<null>
     */
    private function restoreStatistics(SqliteConnection $db, array $rows, array $indexRenames): Result
    {
        if ($rows === []) {
            return Result::success('No statistics.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $dropped = array_merge(
            array_keys(self::REDUNDANT_INDEXES),
            self::UNUSED_INDEXES,
            array_values(array_filter(self::PEOPLE_DROPPED_COLUMNS)),
            ['sqlite_autoindex_media_titles_1'],
        );
        $delete = $db->prepare('DELETE FROM sqlite_stat1 WHERE tbl = :tbl');
        $insert = $db->prepare('INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES (:tbl, :idx, :stat)');
        if ($delete === false || $insert === false) {
            return Result::databaseFailure('Could not prepare the statistics copy: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $tables = [];
        foreach ($rows as $row) {
            $table = self::TABLE_RENAMES[$row['tbl']] ?? $row['tbl'];
            $tables[$row['tbl']] = true;
            $tables[$table] = true;
        }
        foreach (array_keys($tables) as $table) {
            $delete->reset();
            $delete->bindValue(':tbl', $table, SQLITE3_TEXT);
            if ($delete->execute() === false) {
                return Result::databaseFailure('Could not clear the statistics of ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        foreach ($rows as $row) {
            if ($row['idx'] !== null && in_array($row['idx'], $dropped, true)) {
                continue;
            }
            $insert->reset();
            $insert->bindValue(':tbl', self::TABLE_RENAMES[$row['tbl']] ?? $row['tbl'], SQLITE3_TEXT);
            if ($row['idx'] === null) {
                $insert->bindValue(':idx', null, SQLITE3_NULL);
            } else {
                $insert->bindValue(':idx', $indexRenames[$row['idx']] ?? $row['idx'], SQLITE3_TEXT);
            }
            $insert->bindValue(':stat', $row['stat'], SQLITE3_TEXT);
            if ($insert->execute() === false) {
                return Result::databaseFailure('Could not copy the statistics of ' . $row['tbl'] . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $delete->close();
        $insert->close();

        return Result::success('Statistics copied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Each index on $table whose name starts with $prefix, with its CREATE text.
     *
     * @return Result<array<string, string>>
     */
    private function indexSql(SqliteConnection $db, string $table, string $prefix): Result
    {
        $rows = $this->jsonRows($db, "SELECT name, tbl_name, sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL", ['name', 'tbl_name', 'sql']);
        if ($rows->isFailure()) {
            return $rows;
        }
        $indexes = [];
        foreach ($rows->getValue() as $row) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            if (($row['tbl_name'] ?? null) === $table && str_starts_with($name, $prefix)) {
                $indexes[$name] = is_string($row['sql'] ?? null) ? $row['sql'] : '';
            }
        }

        return Result::successWithArray($indexes, 'Indexes listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Rows of every table with a foreign key to `media_titles` that reference no title. It
     * checks only those tables, so an orphan elsewhere in the library never blocks the step.
     */
    private function titleOrphans(SqliteConnection $db): int
    {
        $orphans = $db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master m, pragma_foreign_key_check(m.name) f
              WHERE m.type = 'table' AND f.parent = 'media_titles'
                AND m.name IN (SELECT c.name FROM sqlite_master c, pragma_foreign_key_list(c.name) k
                                WHERE c.type = 'table' AND k.\"table\" = 'media_titles')",
        );

        return is_int($orphans) ? $orphans : PHP_INT_MAX;
    }

    /**
     * The rows of $sql as arrays keyed by $columns, read in one statement.
     *
     * @param list<string> $columns
     * @return Result<list<array<string, mixed>>>
     */
    private function jsonRows(SqliteConnection $db, string $sql, array $columns): Result
    {
        $pairs = [];
        foreach ($columns as $column) {
            $pairs[] = "'" . $column . "', " . SqlIdentifier::quote($column);
        }
        $json = $db->querySingle("SELECT COALESCE(json_group_array(json_object(" . implode(', ', $pairs) . ")), '[]') FROM ({$sql})");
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

    private function tableExists(SqliteConnection $db, string $table): bool
    {
        $count = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'");

        return is_int($count) && $count > 0;
    }
}
