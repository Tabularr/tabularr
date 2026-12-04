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
        return "(SELECT lp.library_id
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
