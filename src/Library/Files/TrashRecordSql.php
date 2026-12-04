<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * The SQL fragments the trash ledgers share, for the page that reads them and the purge that
 * carries a file's facts onto its entry. Each argument is a column reference the caller spells
 * as a literal, never a value.
 */
final class TrashRecordSql
{
    /**
     * The task whose run replaced or trashed the file, from the newest event that says so, as a
     * parenthesized subquery. A file with no such event gives NULL.
     */
    public static function changeTaskKey(string $fileIdColumn, string $reasonColumn): string
    {
        return "(SELECT COALESCE(NULLIF(TRIM(j.task_key), ''), NULLIF(TRIM(ev.task_key), ''), '')
                   FROM media_file_events ev
                   LEFT JOIN jobs j ON j.id = ev.job_id
                  WHERE ev.media_file_id = {$fileIdColumn}
                    AND ((ev.new_media_file_id IS NOT NULL AND ev.new_media_file_id <> ev.media_file_id)
                         OR ({$reasonColumn} = 'trashed' AND ev.details_json LIKE '%\"trash_files\"%'))
                  ORDER BY ev.created_at DESC, ev.id DESC
                  LIMIT 1)";
    }

    /**
     * The root of the live library path holding a path, the longest when paths nest, as a
     * parenthesized subquery. The prefix test uses `substr()`, because `_` in a folder name is a
     * `LIKE` wildcard.
     */
    public static function libraryRootOf(string $pathExpression): string
    {
        return "(SELECT rtrim(lp.path, '/')
                   FROM library_paths lp
                   JOIN libraries l ON l.id = lp.library_id
                  WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL
                    AND substr({$pathExpression}, 1, length(rtrim(lp.path, '/')) + 1) = rtrim(lp.path, '/') || '/' COLLATE NOCASE
                  ORDER BY length(lp.path) DESC
                  LIMIT 1)";
    }

    private function __construct() {}
}
