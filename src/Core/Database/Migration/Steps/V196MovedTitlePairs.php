<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * v195 to v196: creates `moved_title_pairs` and records the pairs the library already holds.
 *
 * A scan records a pair only for the titles it changes, so a copy then a delete that happened
 * before this version is recorded here, once, by the rule `App\Library\Identity\MovedTitlePairs`
 * applies: a title of the same kind sharing a TheTVDB, TMDB or MusicBrainz release group id
 * with none differing, the same folder name, an album's with its artist folder, and an old
 * title that holds no live file and whose most recently removed file went missing or moved, a
 * rename being no removal, while the new title holds one. Nothing folds without the user.
 */
final class V196MovedTitlePairs implements MigrationStep
{
    /** The table as this step made it, under the name it had then. */
    private const string TABLE = <<<'SQL'
CREATE TABLE IF NOT EXISTS moved_title_pairs (
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    media_title_id     INTEGER NOT NULL,
    new_media_title_id INTEGER NOT NULL,
    found_at           TEXT    NOT NULL,
    kept_apart_at      TEXT,
    UNIQUE (media_title_id, new_media_title_id),
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE,
    FOREIGN KEY (new_media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_moved_title_pairs_new_title ON moved_title_pairs(new_media_title_id);
SQL;

    /** The old and new title of every pair the library holds, before the name check. About 1 s on production's copy of 2026-11-22. */
    private const string CANDIDATES_SQL = "WITH emptied AS MATERIALIZED (
            SELECT t.id FROM media_titles t
             WHERE NOT EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                                WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL)
               AND (SELECT mf.deleted_reason FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                     WHERE mi.media_title_id = t.id AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IS NOT 'renamed'
                     ORDER BY mf.deleted_at DESC, mf.id DESC LIMIT 1) IN ('missing', 'moved')
        ), shared AS (
            SELECT e.id AS old_id, n.id AS new_id FROM emptied e JOIN media_titles o ON o.id = e.id
              JOIN media_titles n ON n.tvdb_id = o.tvdb_id AND n.kind = o.kind AND n.id <> o.id
            UNION
            SELECT e.id, n.id FROM emptied e JOIN media_titles o ON o.id = e.id
              JOIN media_titles n ON n.tmdb_id = o.tmdb_id AND n.kind = o.kind AND n.id <> o.id
            UNION
            SELECT e.id, n.id FROM emptied e JOIN media_titles o ON o.id = e.id
              JOIN media_titles n ON n.musicbrainz_release_group_id = o.musicbrainz_release_group_id COLLATE NOCASE
                                 AND n.kind = o.kind AND n.id <> o.id
        )
        SELECT s.old_id, s.new_id, o.kind, o.title_path AS old_path, n.title_path AS new_path,
               o.tvdb_id AS old_tvdb_id, n.tvdb_id AS new_tvdb_id, o.tmdb_id AS old_tmdb_id, n.tmdb_id AS new_tmdb_id,
               o.imdb_id AS old_imdb_id, n.imdb_id AS new_imdb_id,
               o.musicbrainz_release_group_id AS old_musicbrainz_release_group_id, n.musicbrainz_release_group_id AS new_musicbrainz_release_group_id
          FROM shared s JOIN media_titles o ON o.id = s.old_id JOIN media_titles n ON n.id = s.new_id
         WHERE EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                        WHERE mi.media_title_id = n.id AND mf.deleted_at IS NULL)";

    /** @var list<string> The ids two titles of a pair may not hold different values of. */
    private const array ID_COLUMNS = ['tvdb_id', 'tmdb_id', 'imdb_id', 'musicbrainz_release_group_id'];

    public function targetVersion(): int
    {
        return 196;
    }

    public function describe(): string
    {
        return 'Holding the titles a copy then a delete left at two folders';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec(self::TABLE)) {
            return Result::databaseFailure('Could not create moved_title_pairs: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $runner = new SqliteStatementRunner($db, $logger);
        $candidates = $runner->fetchAll('/* bulk-read-allow: one row for each emptied title and a title sharing its id, a few hundred at most */ ' . self::CANDIDATES_SQL, [], 'Read the moved title pairs the library holds', $category);
        if ($candidates->isFailure()) {
            return Result::databaseFailure('Could not read the moved title pairs: ' . $candidates->getMessage())->withCategory($category);
        }
        $now = DbClock::now();
        $recorded = 0;
        foreach ($candidates->getValue() as $row) {
            if (!self::isPair($row)) {
                continue;
            }
            $write = $runner->execute(
                'INSERT OR IGNORE INTO moved_title_pairs (media_title_id, new_media_title_id, found_at) VALUES (:old, :new, :now)',
                [
                    ':old' => [RowCast::int($row['old_id'] ?? null), SQLITE3_INTEGER],
                    ':new' => [RowCast::int($row['new_id'] ?? null), SQLITE3_INTEGER],
                    ':now' => [$now, SQLITE3_TEXT],
                ],
                'Record a moved title pair',
                $category,
            );
            if ($write->isFailure()) {
                return Result::databaseFailure('Could not record a moved title pair: ' . $write->getMessage())->withCategory($category);
            }
            $recorded += $write->getValue();
        }
        if ($recorded > 0) {
            $logger->info(sprintf('%d title(s) whose files are all gone carry the folder name and ID of a title at another folder. Metadata Matches offers each pair on Moved Titles.', $recorded), $category);
        }

        return Result::success('Moved title pair table ensured.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Whether a candidate keeps the same folder name, an album's with its artist folder, and
     * holds no id that differs between its two titles.
     *
     * @param array<string, mixed> $row
     */
    private static function isPair(array $row): bool
    {
        $old = RowCast::string($row['old_path'] ?? null);
        $new = RowCast::string($row['new_path'] ?? null);
        if ($old === '' || $new === '' || basename($old) !== basename($new)) {
            return false;
        }
        if (RowCast::string($row['kind'] ?? null) === 'album' && basename(dirname($old)) !== basename(dirname($new))) {
            return false;
        }
        foreach (self::ID_COLUMNS as $column) {
            $a = strtolower(RowCast::string($row['old_' . $column] ?? null));
            $b = strtolower(RowCast::string($row['new_' . $column] ?? null));
            if ($a !== '' && $a !== '0' && $b !== '' && $b !== '0' && $a !== $b) {
                return false;
            }
        }

        return true;
    }
}
