<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

/**
 * SQL over `mediamanager_file_custom_formats`, the join table that holds each file's custom
 * formats in the order its media manager lists them.
 *
 * Every reader that shows or renames by a file's formats takes the same remote id list from
 * here, so the table cell, the rename tokens and the file record cannot disagree on order.
 */
final class MediaManagerFileCustomFormatSql
{
    /**
     * A scalar subquery yielding the file's remote custom format ids as a JSON array in list
     * order, such as `[95,87]`, or `[]` when it has none. `$fileAlias` names the
     * `mediamanager_files` row in scope, and a NULL row from a LEFT JOIN yields `[]`.
     */
    public static function remoteIdsJson(string $fileAlias): string
    {
        return '(SELECT json_group_array(_cf_ids.remote_id) FROM ('
            . 'SELECT _cf.remote_id FROM mediamanager_file_custom_formats _cf_link'
            . ' JOIN mediamanager_custom_formats _cf ON _cf.id = _cf_link.mediamanager_custom_format_id'
            . ' WHERE _cf_link.mediamanager_file_id = ' . $fileAlias . '.id'
            . ' ORDER BY _cf_link.position) _cf_ids)';
    }
}
