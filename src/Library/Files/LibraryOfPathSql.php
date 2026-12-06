<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * The library a path belongs to, as SQL, so the file insert that stamps `media_files.library_id`
 * and the scan that opens the library's media-server settle before that insert name the same
 * library for one path.
 */
final class LibraryOfPathSql
{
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

    /** `$column` of the live library path that holds the path, the longest when paths nest. */
    private static function holdingFolder(string $column, string $pathExpression): string
    {
        return "(SELECT {$column}
                   FROM library_paths lp
                   INNER JOIN libraries l ON l.id = lp.library_id
                  WHERE lp.deleted_at IS NULL
                    AND l.deleted_at IS NULL
                    AND (
                        {$pathExpression} = lp.path COLLATE NOCASE
                        OR {$pathExpression} = rtrim(lp.path, '/') || '/' COLLATE NOCASE
                        OR {$pathExpression} LIKE rtrim(lp.path, '/') || '/%' COLLATE NOCASE
                    )
                  ORDER BY length(lp.path) DESC
                  LIMIT 1)";
    }
}
