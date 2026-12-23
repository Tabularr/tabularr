<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Library\Libraries\LibraryPathAffinitySql;

/**
 * The library a path belongs to, as SQL, so the file insert that stamps `media_files.library_id`
 * and the scan that opens the library's media-server settle before that insert name the same
 * library for one path.
 */
final class LibraryOfPathSql
{
    /**
     * A file's folder, spelled with bare column names, so SQLite matches it to
     * `idx_media_files_group_dir_sorted`, the index of the live files by their folders without
     * regard to case. A prefix such as `mf.` stops the match.
     */
    private const string FOLDER_OF_FILE = "COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '')";

    /**
     * The id of the live library whose live path holds the path, the longest when paths nest, as
     * a parenthesized subquery. `$pathExpression` is a placeholder or column the caller spells as
     * a literal, never a value. A path no library holds gives NULL.
     */
    public static function libraryIdOf(string $pathExpression): string
    {
        return self::holdingFolder('lp.library_id', $pathExpression);
    }

    /**
     * The id of the library folder that holds the path, as text, the `library_paths` row whose
     * library {@see libraryIdOf()} names, as a parenthesized subquery. A file's Library Folder is
     * this folder, so a rule compares it with the ids a person picked, which are stored as text.
     */
    public static function libraryFolderIdOf(string $pathExpression): string
    {
        return self::holdingFolder('CAST(lp.id AS TEXT)', $pathExpression);
    }

    /** The path of that library folder, as a parenthesized subquery, which the Library Folder column shows. */
    public static function libraryFolderPathOf(string $pathExpression): string
    {
        return self::holdingFolder('lp.path', $pathExpression);
    }

    /**
     * Whether the `media_files` row `$alias` lies in one of the library folders whose ids, as text,
     * `$folderIds` lists, a parenthesized list of placeholders, as a parenthesized condition that is
     * never NULL. It answers what {@see libraryFolderIdOf()} answers for the row's path.
     *
     * {@see libraryFolderIdOf()} names the folder of each file it is asked about by reading every
     * library folder, so a condition built on it read every file of the library on every request,
     * about a minute for an empty Media Table on a library of more than 500,000 files. This finds the live
     * files of each chosen folder through ranges of their folders instead, which
     * `idx_media_files_group_dir_sorted` seeks without regard to case: the files whose folder is the
     * library folder or lies under it, and a file whose path is the library folder itself, less
     * the files of a deeper library folder, which holds them because the longest folder does. The
     * files are listed once for the statement, and each row is looked up in that list. The chosen
     * folders come first in each join, which `CROSS JOIN` holds SQLite to, so each folder seeks the
     * index rather than each file reading the folders. A file a scan
     * found gone is in no such index, so its folder is named as before, which only a statement over
     * gone files asks for.
     */
    public static function rowLiesInFolders(string $alias, string $folderIds): string
    {
        $folder = self::FOLDER_OF_FILE;
        $parent = "rtrim(rtrim(rtrim(lp.path, '/'), replace(rtrim(lp.path, '/'), '/', '')), '/')";
        $liesIn = LibraryPathAffinitySql::pathLiesIn('file_path');
        $deeperLiesIn = LibraryPathAffinitySql::pathLiesIn('lp.path', 'x.path');
        $notDeeper = 'NOT EXISTS (SELECT 1 FROM _lf_deeper WHERE length(_lf_deeper.path) > length(lp.path) AND '
            . LibraryPathAffinitySql::pathLiesIn('file_path', '_lf_deeper.path') . ')';

        return "({$alias}.id IN (
                    WITH _lf_chosen(path) AS MATERIALIZED (
                        SELECT lp.path FROM library_paths lp INNER JOIN libraries l ON l.id = lp.library_id
                         WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL AND CAST(lp.id AS TEXT) IN {$folderIds}
                    ), _lf_deeper(path) AS MATERIALIZED (
                        SELECT lp.path FROM _lf_chosen x, library_paths lp INNER JOIN libraries l ON l.id = lp.library_id
                         WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL AND length(lp.path) > length(x.path) AND {$deeperLiesIn}
                    )
                    SELECT media_files.id FROM _lf_chosen lp
                      CROSS JOIN media_files ON {$folder} COLLATE NOCASE >= rtrim(lp.path, '/') AND {$folder} COLLATE NOCASE < rtrim(lp.path, '/') || '0'
                     WHERE media_files.deleted_at IS NULL AND {$liesIn} AND {$notDeeper}
                    UNION ALL
                    SELECT media_files.id FROM _lf_chosen lp
                      CROSS JOIN media_files ON {$folder} COLLATE NOCASE = {$parent}
                     WHERE media_files.deleted_at IS NULL AND file_path = lp.path COLLATE NOCASE AND {$notDeeper}
                )
                OR ({$alias}.deleted_at IS NOT NULL AND COALESCE(" . self::libraryFolderIdOf("{$alias}.file_path") . " IN {$folderIds}, 0)))";
    }

    /**
     * Whether no live library folder holds the `media_files` row `$alias`, as a parenthesized
     * condition, which answers what {@see libraryFolderIdOf()} IS NULL answers.
     *
     * The rows are the ones {@see LibraryPathAffinitySql::unclaimedFilesSource()} finds between the
     * folders' ranges of `idx_media_files_path_range`, gone files included, and with no live
     * library folder at all every row lies in none.
     */
    public static function rowLiesInNoFolder(string $alias): string
    {
        return '(NOT EXISTS (' . LibraryPathAffinitySql::activePathCountSql() . ' HAVING COUNT(*) > 0)
                OR ' . $alias . '.id IN (' . LibraryPathAffinitySql::unclaimedFilesCte() . '
                    SELECT mf.id ' . LibraryPathAffinitySql::unclaimedFilesSource(false) . '))';
    }

    /**
     * `$column` of the live library path that holds the path, the longest when paths nest, which
     * {@see LibraryPathAffinitySql::pathLiesIn()} decides as it does for a purge.
     */
    private static function holdingFolder(string $column, string $pathExpression): string
    {
        return "(SELECT {$column}
                   FROM library_paths lp
                   INNER JOIN libraries l ON l.id = lp.library_id
                  WHERE lp.deleted_at IS NULL
                    AND l.deleted_at IS NULL
                    AND " . LibraryPathAffinitySql::pathLiesIn($pathExpression) . "
                  ORDER BY length(lp.path) DESC
                  LIMIT 1)";
    }
}
