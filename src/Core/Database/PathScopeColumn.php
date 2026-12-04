<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The path columns {@see PathScopeCondition} knows how to scope.
 *
 * It is a closed set rather than a `string $column` parameter, because the value is
 * interpolated into SQL and the two columns that carry a filesystem path in this schema are
 * known at compile time. Adding a case means adding an entry to
 * `MediaFilesScopeQueryPlanTest`.
 *
 * The names are unqualified. No table joined alongside `media_files` or `media_titles`
 * carries either column, so `file_path` resolves unambiguously even in a statement that
 * aliases its tables, and an unqualified name is the only spelling that works across all of
 * them, because the alias is the caller's choice.
 */
enum PathScopeColumn: string
{
    /** `media_files.file_path`, which holds one row per file on disk. */
    case FilePath = 'file_path';

    /**
     * `media_titles.title_path`, which holds one row per title carrying the title's own
     * directory.
     *
     * Its b-tree, `idx_media_titles_title_path`, is BINARY too, so it has the same LIKE
     * blindness. Being about 10 times smaller than `media_files` makes the scan cheaper
     * rather than cheap.
     */
    case TitlePath = 'title_path';
}
