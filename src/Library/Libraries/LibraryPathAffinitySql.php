<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Library\Files\MediaFileRemovalRepository;

/**
 * The single source of truth for the affinity predicate that decides which library a media_files
 * row belongs to.
 *
 * {@see \App\Library\Libraries\LibraryRepository::recomputeMediaFileLibraryAffinity()} writes
 * media_files.library_id for live rows. {@see MediaFileRemovalRepository::collectFileIdsForLibrary()}
 * and {@see MediaFileRemovalRepository::collectOrphanedFileIds()} scope a purge, and
 * {@see MediaFileRemovalRepository::countLiveOrphanedFiles()} feeds the health row.
 *
 * Resolution is by longest-matching path among the currently active library paths, never by the
 * media_files.library_id column, which is populated only for live rows because
 * `recomputeMediaFileLibraryAffinity()` filters on `deleted_at IS NULL`. Scoping a purge by that
 * column skips every soft-deleted row with no symptom, and a soft-deleted row can still sit under
 * an active library's path and has to be reachable by that library's purge.
 */
final class LibraryPathAffinitySql
{
    /**
     * A correlated scalar subquery resolving $fileColumn to the library_id of its
     * longest-matching active library path, or NULL when none matches. It carries no deleted_at
     * filter, because each caller adds its own.
     *
     * $fileColumn may be a file path or a directory path, because a library path is always an
     * ancestor directory of the files it owns, so both resolve to the same library.
     * `recomputeMediaFileLibraryAffinity()` uses that and passes the generated
     * `media_files.directory` column, which collapses one evaluation per file into one per
     * directory.
     */
    public static function resolvedLibraryIdSubquery(string $fileColumn): string
    {
        return "(
            SELECT lp.library_id
            FROM library_paths lp
            INNER JOIN libraries l ON l.id = lp.library_id
            WHERE lp.deleted_at IS NULL
              AND l.deleted_at IS NULL
              AND " . self::pathLiesIn($fileColumn) . "
            ORDER BY length(lp.path) DESC
            LIMIT 1
        )";
    }

    /**
     * Whether `$pathExpression` is the library path `$folderPath`, `lp.path` unless another is
     * named, or lies under it, with ASCII letters compared without regard to case, as a
     * parenthesized condition.
     *
     * The path is compared with the folder's own characters rather than by `LIKE`, because `LIKE`
     * reads an `_` or a `%` in the folder's name as a wildcard, so a library folder named
     * `TV_Shows` would also hold the files of `TV Shows` beside it, and with the two of one length
     * either library could be named for both, which a purge of one would then take. The second
     * comparison is the folder followed by a slash at the start of the path, so `/media/movies2`
     * never lies under `/media/movies`.
     */
    public static function pathLiesIn(string $pathExpression, string $folderPath = 'lp.path'): string
    {
        return "( {$pathExpression} = {$folderPath} COLLATE NOCASE
                 OR substr({$pathExpression}, 1, length(rtrim({$folderPath}, '/')) + 1) = rtrim({$folderPath}, '/') || '/' COLLATE NOCASE )";
    }

    /**
     * The `WITH` clause {@see unclaimedFilesSource()} reads: the byte ranges that lie between
     * the active library paths.
     *
     * Each path claims the half-open range `[path/, path0)` that
     * {@see \App\Core\Utils\PathNormalizer::prefixRange()} describes, and a gap runs from the
     * highest end seen so far to the next start. The running maximum keeps a nested path from
     * reopening its parent's range. The last gap ends at byte `0xFF`, which sorts after every
     * UTF-8 string.
     */
    public static function unclaimedFilesCte(): string
    {
        return "WITH library_path_bounds(lo, hi) AS (
            SELECT DISTINCT rtrim(lp.path, '/') || '/', rtrim(lp.path, '/') || '0'
            FROM library_paths lp
            INNER JOIN libraries l ON l.id = lp.library_id
            WHERE lp.deleted_at IS NULL
              AND l.deleted_at IS NULL
        ), library_path_gaps(lo, hi) AS (
            SELECT COALESCE(MAX(hi) OVER (ORDER BY lo ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), ''), lo
            FROM library_path_bounds
            UNION ALL
            SELECT MAX(hi), CAST(X'FF' AS TEXT) FROM library_path_bounds
        )";
    }

    /**
     * The `FROM` and `WHERE` of a read over the media_files rows no active library path
     * claims, aliased `mf`, after {@see unclaimedFilesCte()}.
     *
     * The rows are exactly those {@see resolvedLibraryIdSubquery()} answers NULL for. The
     * gaps are a byte-wise prefilter over `idx_media_files_path_range`, and the subquery then
     * decides each row in a gap, so its case-insensitive match still claims a row whose
     * spelling differs from its library path. The subquery alone walks the whole table, at
     * 4.9 s for the live rows of a 710,000-row library against 10 ms here.
     *
     * With no active library path there is no gap to join, and the read returns nothing.
     */
    public static function unclaimedFilesSource(bool $liveOnly): string
    {
        $live = $liveOnly ? 'mf.deleted_at IS NULL AND ' : '';
        $resolvedLibraryId = self::resolvedLibraryIdSubquery('mf.file_path');

        return "FROM library_path_gaps g
            INNER JOIN media_files mf INDEXED BY idx_media_files_path_range
                ON mf.file_path >= g.lo AND mf.file_path < g.hi
            WHERE {$live}{$resolvedLibraryId} IS NULL";
    }

    /**
     * A `SELECT` of the ids of the rows of `$table` whose `$pathColumn` resolves to the library
     * bound as `:library_id`, exactly the rows for which {@see resolvedLibraryIdSubquery()} answers
     * that library, read from `$pathIndex`, a byte-wise index of the column, rather than by
     * resolving every row of the table.
     *
     * The rows of a library lie under its paths, so the read takes the byte ranges that
     * {@see unclaimedFilesCte()} gives each path, `[path/, path0)`, of every active path one of
     * the library's paths lies in, its own and any parent folder another library holds, and the
     * gaps between all active paths. A row under a path of the library whose range holds no other
     * active path, and whose spelling no other active path shares in another case, belongs to the
     * library with no further test, because no longer path can claim it. Every other row the read
     * takes is decided by the subquery, which stays the check that no row outside the library is
     * taken. A row the library claims only through a spelling in another case lies in one of those
     * ranges or in a gap, so none is missed.
     *
     * On a copy of a library of a million files, the Music library's 317,117 files took 23 s to
     * find by resolving every row of the table, and a fraction of a second this way.
     *
     * `$table`, `$pathColumn`, and `$pathIndex` are names the caller writes as literals.
     */
    public static function libraryRowIdsSql(string $table, string $pathColumn, string $pathIndex): string
    {
        $resolvedLibraryId = self::resolvedLibraryIdSubquery('r.' . $pathColumn);
        $ownPathLiesInScopePath = self::pathLiesIn('own.path', 'scope.path');
        $otherPathLiesInScopePath = self::pathLiesIn('other.path', 'scope.path');

        return self::unclaimedFilesCte() . ", library_scope_ranges(lo, hi, own) AS (
            SELECT DISTINCT rtrim(scope.path, '/') || '/', rtrim(scope.path, '/') || '0',
                   scope.library_id = :library_id AND NOT EXISTS (
                       SELECT 1 FROM library_paths other
                       INNER JOIN libraries other_library ON other_library.id = other.library_id
                       WHERE other.deleted_at IS NULL AND other_library.deleted_at IS NULL
                         AND other.id <> scope.id
                         AND {$otherPathLiesInScopePath}
                   )
            FROM library_paths scope
            INNER JOIN libraries scope_library ON scope_library.id = scope.library_id
            WHERE scope.deleted_at IS NULL AND scope_library.deleted_at IS NULL
              AND EXISTS (
                  SELECT 1 FROM library_paths own
                  INNER JOIN libraries own_library ON own_library.id = own.library_id
                  WHERE own.library_id = :library_id AND own.deleted_at IS NULL AND own_library.deleted_at IS NULL
                    AND {$ownPathLiesInScopePath}
              )
        )
        SELECT r.id FROM library_scope_ranges s
            INNER JOIN {$table} r INDEXED BY {$pathIndex} ON r.{$pathColumn} >= s.lo AND r.{$pathColumn} < s.hi
            WHERE CASE WHEN s.own THEN 1 ELSE {$resolvedLibraryId} = :library_id END
        UNION
        SELECT r.id FROM library_path_gaps g
            INNER JOIN {$table} r INDEXED BY {$pathIndex} ON r.{$pathColumn} >= g.lo AND r.{$pathColumn} < g.hi
            WHERE {$resolvedLibraryId} = :library_id";
    }

    /**
     * Counts the library paths {@see resolvedLibraryIdSubquery()} can resolve against.
     *
     * With none configured that subquery answers NULL for every row in the table, which is the
     * answer it also gives for a genuinely orphaned file and means the opposite thing. It means
     * no library has been described yet rather than no library wanting the file. A caller that
     * reads NULL as permission to delete asks this first.
     */
    public static function activePathCountSql(): string
    {
        return 'SELECT COUNT(*) AS c
                FROM library_paths lp
                INNER JOIN libraries l ON l.id = lp.library_id
                WHERE lp.deleted_at IS NULL
                  AND l.deleted_at IS NULL';
    }
}
