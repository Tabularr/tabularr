<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * v94 to v95: the descriptive values the metadata merge resolves for a title move from
 * `media_titles` into `media_title_details`, and `media_titles` keeps the title's identity.
 *
 * A title gets a `media_title_details` row when it holds at least one of those values. The
 * table cascades from `media_titles`. `media_titles` is rebuilt without the moved columns,
 * because `DROP COLUMN` leaves every page as full as before. The rebuild keeps every id, the
 * AUTOINCREMENT high-water mark, the indexes and search triggers, and each index's
 * `sqlite_stat1` row. See docs/DATABASE.md "Schema and migrations", session 4B.
 */
final class V95TitleDetails implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The columns that move to `media_title_details`, in its column order. */
    public const array MOVED_COLUMNS = [
        'release_date', 'original_language', 'status', 'duration', 'certification',
        'genres_json', 'studio', 'rating_imdb', 'rating_tmdb', 'rating_rt_critic',
        'rating_rt_audience', 'rating_metacritic', 'release_kind',
    ];

    /** The columns `media_titles` keeps, in its column order. */
    public const array KEPT_COLUMNS = [
        'id', 'title', 'title_normalized', 'title_path', 'release_year', 'tvdb_id', 'tmdb_id',
        'imdb_id', 'kind', 'created_at', 'updated_at', 'artist', 'musicbrainz_artist_id',
        'musicbrainz_release_group_id', 'musicbrainz_release_id',
    ];

    private const string DETAILS_DDL = 'CREATE TABLE IF NOT EXISTS media_title_details (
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
            )';

    private const string TITLES_DDL = 'CREATE TABLE media_titles_v95 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT,
                title_normalized TEXT,
                title_path TEXT NOT NULL,
                release_year INTEGER,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                kind TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                artist TEXT,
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
        return 95;
    }

    public function describe(): string
    {
        return 'Moving the resolved title metadata into media_title_details';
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
        if ($db->exec(self::DETAILS_DDL) === false) {
            return Result::databaseFailure('Could not create media_title_details: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$ddl->columnExists('media_titles', 'status')) {
            return Result::success('media_titles already narrow.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $titlesBefore = $db->querySingle('SELECT COUNT(*) FROM media_titles');
        $orphansBefore = $this->titleOrphans($db);
        $statistics = $this->titleStatistics($db);

        $copied = $this->copyDetails($db);
        if ($copied->isFailure()) {
            return $copied;
        }
        $rebuilt = $this->rebuildTitles($db);
        if ($rebuilt->isFailure()) {
            return $rebuilt;
        }
        $restored = $this->restoreStatistics($db, $statistics);
        if ($restored->isFailure()) {
            return $restored;
        }

        $titlesAfter = $db->querySingle('SELECT COUNT(*) FROM media_titles');
        if ($titlesAfter !== $titlesBefore) {
            return Result::databaseFailure(sprintf('The media_titles rebuild holds %s rows against %s before.', var_export($titlesAfter, true), var_export($titlesBefore, true)))->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $orphansAfter = $this->titleOrphans($db);
        if ($orphansAfter > $orphansBefore) {
            return Result::databaseFailure(sprintf(
                'The media_titles rebuild left %s rows referencing no title, against %s before.',
                CountFormatter::format($orphansAfter),
                CountFormatter::format($orphansBefore),
            ))->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info(sprintf('Moved the resolved metadata of %s titles into media_title_details.', CountFormatter::format($copied->getValue())), LogCategory::forClass(self::CATEGORY));

        return Result::success('Title details moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Copies each title that holds a moved value into `media_title_details`.
     *
     * @return Result<int> the rows copied
     */
    private function copyDetails(SqliteConnection $db): Result
    {
        $columns = implode(', ', array_map(static fn(string $column): string => (string) SqlIdentifier::quote($column), self::MOVED_COLUMNS));
        $anyValue = implode(' OR ', array_map(static fn(string $column): string => SqlIdentifier::quote($column) . ' IS NOT NULL', self::MOVED_COLUMNS));

        /* sql-identifier: MOVED_COLUMNS names, each quoted by SqlIdentifier */
        $sql = 'INSERT INTO media_title_details (media_title_id, ' . $columns . ') SELECT id, ' . $columns . ' FROM media_titles WHERE ' . $anyValue;
        if ($db->exec($sql) === false) {
            return Result::databaseFailure('Could not copy the title details: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::successWithInt($db->changes(), 'Title details copied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Rebuilds `media_titles` with the kept columns, keeping every id and the
     * AUTOINCREMENT high-water mark.
     *
     * @return Result<null>
     */
    private function rebuildTitles(SqliteConnection $db): Result
    {
        $highWater = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'media_titles'");
        $columns = implode(', ', array_map(static fn(string $column): string => (string) SqlIdentifier::quote($column), self::KEPT_COLUMNS));

        $statements = [
            'DROP TABLE IF EXISTS media_titles_v95',
            self::TITLES_DDL,
            /* sql-identifier: KEPT_COLUMNS names, each quoted by SqlIdentifier */
            'INSERT INTO media_titles_v95 (' . $columns . ') SELECT ' . $columns . ' FROM media_titles',
            'DROP TABLE media_titles',
            'ALTER TABLE media_titles_v95 RENAME TO media_titles',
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
     * The `sqlite_stat1` rows of `media_titles`, read before `DROP TABLE` deletes them. Every
     * index is rebuilt under its own name on its own columns, so each row stays true.
     *
     * @return list<array{tbl: string, idx: string|null, stat: string}>
     */
    private function titleStatistics(SqliteConnection $db): array
    {
        if (!$this->tableExists($db, 'sqlite_stat1')) {
            return [];
        }
        $json = $db->querySingle("SELECT COALESCE(json_group_array(json_object('idx', idx, 'stat', stat)), '[]') FROM sqlite_stat1 WHERE tbl = 'media_titles'");
        $rows = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($rows)) {
            return [];
        }

        $statistics = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $statistics[] = [
                'tbl'  => 'media_titles',
                'idx'  => is_string($row['idx'] ?? null) ? $row['idx'] : null,
                'stat' => is_string($row['stat'] ?? null) ? $row['stat'] : '',
            ];
        }

        return $statistics;
    }

    /**
     * Writes the carried `media_titles` statistics back, and the row count of
     * `media_title_details`, which has no index but its primary key.
     *
     * @param list<array{tbl: string, idx: string|null, stat: string}> $statistics
     * @return Result<null>
     */
    private function restoreStatistics(SqliteConnection $db, array $statistics): Result
    {
        if (!$this->tableExists($db, 'sqlite_stat1')) {
            return Result::success('No statistics table.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $insert = $db->prepare('INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES (:tbl, :idx, :stat)');
        if ($insert === false) {
            return Result::databaseFailure('Could not prepare the statistics copy: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($db->exec("DELETE FROM sqlite_stat1 WHERE tbl IN ('media_titles', 'media_title_details')") === false) {
            $insert->close();
            return Result::databaseFailure('Could not clear the title statistics: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $details = $db->querySingle('SELECT COUNT(*) FROM media_title_details');
        $rows = $statistics;
        if (is_int($details) && $details > 0) {
            $rows[] = ['tbl' => 'media_title_details', 'idx' => null, 'stat' => (string) $details];
        }
        foreach ($rows as $row) {
            $insert->reset();
            $insert->bindValue(':tbl', $row['tbl'], SQLITE3_TEXT);
            if ($row['idx'] === null) {
                $insert->bindValue(':idx', null, SQLITE3_NULL);
            } else {
                $insert->bindValue(':idx', $row['idx'], SQLITE3_TEXT);
            }
            $insert->bindValue(':stat', $row['stat'], SQLITE3_TEXT);
            if ($insert->execute() === false) {
                $insert->close();
                return Result::databaseFailure('Could not copy the title statistics: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $insert->close();

        return Result::success('Statistics copied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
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

    private function tableExists(SqliteConnection $db, string $table): bool
    {
        $count = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'");

        return is_int($count) && $count > 0;
    }
}
