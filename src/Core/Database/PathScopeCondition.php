<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;

/**
 * The one way to say in SQL that a row's path is inside a scope.
 *
 * A scan hands its cleanup step a set of directory scopes and file scopes, and the
 * repositories that hard-delete regenerable data from the `mediainfo_*` tables and
 * `mediamanager_files` turn that set into a `WHERE` predicate over `media_files.file_path`. Every
 * question of the form "under this path" goes through here: the scan's live snapshot and
 * start-of-scan dedupe, the purge and soft-delete path predicates, the subtitle sibling
 * lookup, the move and copy dialog's folder expansion, the scoped Plex passes, the
 * folder-growth chart and the folder-exists probe.
 *
 * A LIKE spelling is invisible to the planner. LIKE is case-insensitive by default, so
 * SQLite uses an index for it only when that index is NOCASE, and `media_files`' path
 * b-trees, such as `idx_media_files_path_range`, are BINARY, while an explicit
 * `COLLATE NOCASE` rules the index out. The predicate then degrades to a full scan
 * of `media_files`. On the live 138k-row library that measured about 23 ms per statement, six
 * statements per scan finalization, all inside the media write transaction, and the cost is
 * the same whether the scope is the whole library or one directory that lost one file.
 * Every LIKE-spelled caller measured between 93 and 267 ms per call to answer a question
 * about a single directory.
 *
 * Emitting {@see PathNormalizer::prefixRange()} half-open ranges lets the planner answer the
 * same question with a MULTI-INDEX OR over `idx_media_files_path_range`, at 0.17 ms for a
 * 21-directory scope with a byte-identical result set.
 *
 * The case-fold is dropped rather than preserved. Production is Linux, where two paths
 * differing only in case are two files, so NOCASE could purge a live file's regenerable
 * data, and the scope strings come from the {@see PathNormalizer} pipeline that wrote
 * `file_path`, so there is no spelling to reconcile.
 */
final class PathScopeCondition
{
    /**
     * The `INDEXED BY` clause for a `media_files` reference whose only selective predicate is
     * a scope from {@see chunks()}. It goes right after the table name or its alias, and
     * nowhere else.
     *
     * It is needed when the query also filters `deleted_at IS NULL` and the scope has many
     * branches. With no statistics, as a first scan has, SQLite then walks a whole live index
     * and applies the path test to every row. On a large copy of 2026-11-14 a
     * 200-folder scope read in 2.5 ms hinted and 7.6 s unhinted, and a 10-folder scope 0.19 ms
     * against 0.24 ms. With the statistics a finished scan records, the planner seeks the same
     * MULTI-INDEX OR unaided. It is the planner failure and the remedy the folder-view hints in
     * {@see \App\Web\Query\MediaTableIndexHints::buildIndexHint()} carry.
     *
     * A `deleted_at IS NOT NULL` query needs it as well, which {@see DELETED_SCOPE_INDEX_HINT} says.
     *
     * Measured on that copy with no statistics, as rows returned, then hinted against
     * unhinted, for the scoped select:
     *
     *   one album directory          18 →   0.02 ms vs     0.02 ms
     *   Videos root              36,000 →  14.8 ms  vs    14.5 ms
     *   Music root              317,000 → 102.0 ms  vs   133.3 ms
     *   200 folders               1,537 →   2.5 ms  vs 7,641.6 ms
     *
     * An ALL-scope run passes no scope, so it never reaches this branch.
     *
     * `INDEXED BY` is a hard constraint, so it is never applied on a code path where the
     * scope may be absent, or the query loses its only usable index.
     *
     * It names a `media_files` index, so it belongs to a {@see PathScopeColumn::FilePath}
     * scope. {@see TITLE_SCOPE_INDEX_HINT} is the `media_titles` counterpart.
     */
    public const string LIVE_SCOPE_INDEX_HINT = ' INDEXED BY idx_media_files_path_range';

    /**
     * The `INDEXED BY` clause for a `media_files` reference that reads deleted rows in a scope from
     * {@see chunks()}, such as the purges of the data of gone files a library scan runs, a chunk of
     * 200 folders at a time inside the write lock.
     *
     * The deleted rows have an index of their own, `idx_media_files_deleted_at`, and the planner
     * takes it for `deleted_at IS NOT NULL` once it has statistics, though it then reads every
     * deleted row of the library and tests each one against every branch of the scope. On a copy of
     * 1,037,453 rows, 346,046 of them deleted, a chunk of 200 folders read 4,271 rows in 4,767 ms
     * that way and in 6.5 ms through the paths, and a library scan that found 2,000 folders gone
     * held every other writer for about 42 s of its purges on a data root of 72,000 rows. The paths
     * index holds the deleted rows too, so it is the same index the live reads name.
     */
    public const string DELETED_SCOPE_INDEX_HINT = ' INDEXED BY idx_media_files_path_range';

    /**
     * The `INDEXED BY` clause for a `media_titles` reference scoped by a
     * {@see PathScopeColumn::TitlePath} range.
     *
     * A `media_titles`-only statement does not need it, because there is no
     * `deleted_at IS NULL` term to out-rank the range and the planner reaches for
     * `idx_media_titles_title_path` unaided. It is needed once the statement also joins down
     * to `media_files` and the database has no statistics: the planner then walks a live
     * `media_files` index and joins up to test the title path. On the 138,000-file copy of
     * 2026-11-14 the folder-exists probe over 10 folders took about 5.3 ms that way against
     * 0.16 ms driving from the title range.
     */
    public const string TITLE_SCOPE_INDEX_HINT = ' INDEXED BY idx_media_titles_title_path';

    /**
     * The scope predicate, split across as many statements as it takes to stay inside
     * SQLite's expression-depth cap. It returns one {@see SqlFragment} per chunk, and an
     * empty list when no scope was given.
     *
     * A caller loops. There is no entry point that builds the whole predicate, because a
     * scope is one OR-branch per entry, SQLite caps expression depth at 1000, and a full
     * library scan scopes itself by one directory per distinct folder, which is 15,400 on the
     * reference library. A single-statement API would make `prepare()` return false there,
     * and the regenerable-data cleanup and the mediainfo gap-fill would skip themselves on
     * every full scan. See {@see SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES}.
     *
     * An empty list means no scope was given, and the caller decides whether that matches
     * everything, as the ALL-scope population runs do, or nothing, as the scoped deletes do.
     * It is not `1 = 0`, because these predicates drive DELETEs and a caller that forgot to
     * check fails to compile a statement rather than deleting nothing, or everything if the
     * sense were inverted.
     *
     * Chunks are independent OR-branches of one predicate, so a row may satisfy more than one
     * of them under nested scopes such as `/a` and `/a/b`. That is harmless for a DELETE,
     * where the second pass matches no rows, and a SELECT caller de-duplicates its
     * accumulated rows.
     *
     * A directory scope matches the paths underneath it and the directory path itself, so a
     * scope entry that is a single file still purges that file's rows.
     *
     * Each chunk gets a fresh placeholder allocator, so chunks of the same shape are
     * byte-identical SQL and the statement cache prepares them once. Keys are ignored on both
     * arrays, because a placeholder name never comes from the caller's indices and a sparse
     * or string-keyed scope list cannot collide two bindings onto one name.
     *
     * `$column` picks which path column the predicate reads. It is a closed enum because the
     * name lands verbatim in SQL. See {@see PathScopeColumn}.
     *
     * @param array<array-key, string> $directoryScopes
     * @param array<array-key, string> $fileScopes
     * @return list<SqlFragment>
     */
    public static function chunks(
        array $directoryScopes,
        array $fileScopes,
        PathScopeColumn $column = PathScopeColumn::FilePath,
    ): array {
        $directories = self::normalizedUnique($directoryScopes);
        $files = self::normalizedUnique($fileScopes);
        if ($directories === [] && $files === []) {
            return [];
        }

        /** @var list<array{0: string, 1: string}> $entries kind => normalized path */
        $entries = [];
        foreach ($directories as $directory) {
            $entries[] = ['dir', $directory];
        }
        foreach ($files as $file) {
            $entries[] = ['file', $file];
        }

        $chunks = [];
        foreach (array_chunk($entries, SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $entryChunk) {
            $allocator = new SqlPlaceholderAllocator();
            $parts = [];
            foreach ($entryChunk as [$kind, $path]) {
                $parts[] = $kind === 'dir'
                    ? self::directoryPart($path, $allocator, $column)
                    : self::filePart($path, $allocator, $column);
            }
            $chunks[] = SqlFragment::merge(' OR ', ...$parts);
        }

        return $chunks;
    }

    /**
     * The name of the CTE {@see valueRowChunks()} feeds and {@see matchesScopeRow()} reads.
     * One constant keeps the two halves of a scope-driven statement together.
     */
    public const string SCOPE_CTE = 'path_scope';

    /**
     * The same scope as {@see chunks()}, as `VALUES` rows to JOIN against rather than an
     * OR-list to filter with, at one `(lo, hi, eq)` triple per entry.
     *
     * Use it only when the statement also groups by the scoped path column. The OR-list form
     * from {@see chunks()} is the default and is correct everywhere else. Measured on the
     * 138,000-file copy at a full 200-entry chunk, the plain scoped statements
     * `getLiveMediaFileIdsInScope`, `getLiveFileSnapshotForScope` and
     * `cleanupDeletedRowsInScope` all still plan as a MULTI-INDEX OR seek.
     *
     * `GROUP BY file_path` is the shape that breaks them, and it breaks them without an
     * error. The grouping column is the index's column with the index's collation, so SQLite
     * can retire the temp B-tree by walking `idx_media_files_path_range` in order, and it
     * prefers that to the seek, which turns the scope from a lookup into a filter applied to
     * every live row of a large library. Cost then scales with rows times OR-branches rather than with the scope:
     *
     * | scope entries | OR-list, `chunks()`      | scope-driven, this method |
     * |---------------|--------------------------|---------------------------|
     * | 1             | 0.3 ms, MULTI-INDEX OR   | 0.3 ms                    |
     * | 10            | 296.9 ms, SCAN           | 3.0 ms                    |
     * | 50            | 1110.1 ms, SCAN          | 6.3 ms                    |
     * | 200           | 3803.4 ms, SCAN          | 18.2 ms                   |
     *
     * The flip is a planner heuristic that lands between 5 and 7 branches, so a fixture scope
     * of two or three directories proves nothing. The three-entry fixture in
     * {@see \Tests\Unit\Core\Database\MediaFilesScopeQueryPlanTest} passed throughout.
     *
     * A file scope becomes a triple whose range is empty, with `lo === hi` so
     * `path >= lo AND path < hi` is never true, and whose `eq` is the file. Those are
     * `filePart()`'s semantics carried in the same three columns, so one CTE shape serves
     * both kinds.
     *
     * It is chunked and allocator-scoped like {@see chunks()}, with the same contract. A
     * caller loops, chunks are independent OR-branches of one predicate, and a row may
     * satisfy more than one, so a caller counting rows per group counts them DISTINCT, as
     * {@see \App\Library\Files\MediaFileRemovalRepository::dedupeDuplicateLivePathsInScope()}
     * does.
     *
     * @param array<array-key, string> $directoryScopes
     * @param array<array-key, string> $fileScopes
     * @return list<SqlFragment> Each `sql` is a `(:a, :b, :c), (:d, :e, :f), ...` row list.
     */
    public static function valueRowChunks(array $directoryScopes, array $fileScopes): array
    {
        $directories = self::normalizedUnique($directoryScopes);
        $files = self::normalizedUnique($fileScopes);
        if ($directories === [] && $files === []) {
            return [];
        }

        /** @var list<array{0: string, 1: string, 2: string}> $rows [lo, hi, eq] */
        $rows = [];
        foreach ($directories as $directory) {
            [$lo, $hi] = PathNormalizer::prefixRange($directory);
            $rows[] = [$lo, $hi, $directory];
        }
        foreach ($files as $file) {
            // An empty range plus the file itself, which is `filePart()`'s `path = :v` in
            // three columns.
            $rows[] = [$file, $file, $file];
        }

        $chunks = [];
        foreach (array_chunk($rows, SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $rowChunk) {
            $allocator = new SqlPlaceholderAllocator();
            $parts = [];
            foreach ($rowChunk as [$lo, $hi, $eq]) {
                $loName = $allocator->next();
                $hiName = $allocator->next();
                $eqName = $allocator->next();
                $parts[] = new SqlFragment(
                    sprintf('(%s, %s, %s)', $loName, $hiName, $eqName),
                    [
                        $loName => [$lo, SQLITE3_TEXT],
                        $hiName => [$hi, SQLITE3_TEXT],
                        $eqName => [$eq, SQLITE3_TEXT],
                    ],
                );
            }
            $chunks[] = SqlFragment::merge(', ', ...$parts);
        }

        return $chunks;
    }

    /**
     * The join predicate that matches `$qualifiedColumn` against one {@see SCOPE_CTE} row.
     *
     * It is identifier-only and binds nothing, because the values live in the CTE's `VALUES`
     * rows.
     */
    public static function matchesScopeRow(string $qualifiedColumn): string
    {
        return sprintf(
            '((%1$s >= %2$s.lo AND %1$s < %2$s.hi) OR %1$s = %2$s.eq)',
            $qualifiedColumn,
            self::SCOPE_CTE,
        );
    }

    /**
     * One directory's scope predicate, matching the directory itself or anything under it,
     * as a fragment allocated from the caller's allocator. It returns null when the path
     * normalizes to empty.
     *
     * It is the entry point for a query that embeds the scope alongside bound values of its
     * own, as {@see \App\MediaProcessing\Pipeline\Utils\QueryPathFilter} does. {@see chunks()}
     * gives every chunk a fresh allocator starting at `:v1`, so equal-shaped chunks stay
     * byte-identical for the statement cache, which means one of its fragments cannot be
     * composed into a statement that also binds `:v1`.
     *
     * A single directory is one OR-group of four expressions, so no chunking contract
     * applies. The fragment is one OR-branch, and a caller combining several parenthesizes
     * the disjunction itself.
     */
    public static function directoryFragment(
        string $directory,
        SqlPlaceholderAllocator $allocator,
        PathScopeColumn $column = PathScopeColumn::FilePath,
    ): ?SqlFragment {
        $normalized = PathNormalizer::normalize($directory);
        if ($normalized === '') {
            return null;
        }

        return self::directoryPart($normalized, $allocator, $column);
    }

    private static function directoryPart(
        string $directory,
        SqlPlaceholderAllocator $allocator,
        PathScopeColumn $column,
    ): SqlFragment {
        [$lo, $hi] = PathNormalizer::prefixRange($directory);
        $loName = $allocator->next();
        $hiName = $allocator->next();
        $eqName = $allocator->next();

        return new SqlFragment(
            sprintf(
                '((%1$s >= %2$s AND %1$s < %3$s) OR %1$s = %4$s)',
                $column->value,
                $loName,
                $hiName,
                $eqName,
            ),
            [
                $loName => [$lo, SQLITE3_TEXT],
                $hiName => [$hi, SQLITE3_TEXT],
                $eqName => [$directory, SQLITE3_TEXT],
            ],
        );
    }

    private static function filePart(
        string $file,
        SqlPlaceholderAllocator $allocator,
        PathScopeColumn $column,
    ): SqlFragment {
        $name = $allocator->next();

        return new SqlFragment($column->value . ' = ' . $name, [$name => [$file, SQLITE3_TEXT]]);
    }

    /**
     * @param array<array-key, string> $scopes
     * @return list<string>
     */
    private static function normalizedUnique(array $scopes): array
    {
        $normalized = [];
        foreach ($scopes as $scope) {
            $path = PathNormalizer::normalize($scope);
            if ($path !== '') {
                $normalized[$path] = true;
            }
        }

        return array_keys($normalized);
    }
}
