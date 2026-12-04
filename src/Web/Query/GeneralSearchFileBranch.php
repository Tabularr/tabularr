<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\Model\LibraryKind;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;

/**
 * What the app-wide search asks of filenames, beside the names that start with the query.
 *
 * A term matches anywhere in the filename, as the media table's search does, so a number, a
 * release group or the part after a dot is found. A removed file and a file of a work folder
 * are left out, as the table leaves them out.
 *
 * The names come from `idx_media_files_sort_filename`, which holds every live filename in name
 * order. The search's first answer seeks the names that start with the query. The names that
 * hold it elsewhere take a walk of the whole index, which is a request of its own, read in
 * slices by {@see \App\Web\Repositories\GeneralSearchFileScan} so it can stop.
 */
final class GeneralSearchFileBranch
{
    /** The index every read of the names uses. An unhinted read with a library test can leave it. */
    public const string INDEX = 'idx_media_files_sort_filename';

    /** The order of the names, which is the index's own. */
    public const string NAME_ORDER = 'mf.filename COLLATE NOCASE ASC, mf.id DESC';

    private function __construct() {}

    /**
     * The terms a filename has to hold, none for a query that names no text a filename could
     * match, as an id operator alone does.
     *
     * @return list<string>
     */
    public static function terms(ParsedSearchQuery $parsed, string $rawTerm): array
    {
        if ($parsed->isEmpty()) {
            return trim($rawTerm) === '' ? [] : [trim($rawTerm)];
        }

        return $parsed->year === null ? $parsed->terms : [...$parsed->terms, (string) $parsed->year];
    }

    /**
     * Whether the query also matches names that do not start with it, which takes the walk. An
     * id operator reads its title's own files instead.
     */
    public static function needsWalk(ParsedSearchQuery $parsed, string $rawTerm): bool
    {
        $terms = self::terms($parsed, $rawTerm);

        return $terms !== [] && !$parsed->hasIdOperator() && !FilenameTerm::matchesStartOnly(...$terms);
    }

    /**
     * The test that `mf` is a live file outside the work folders whose name holds every term.
     *
     * @param non-empty-list<string> $terms
     */
    public static function conditions(array $terms, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $conditions = [SqlFragment::raw('mf.deleted_at IS NULL')];
        foreach ($terms as $term) {
            $conditions[] = FilenameTerm::fragment($term, 'mf.filename', $allocator);
        }
        $kindName = $allocator->next();
        $conditions[] = new SqlFragment(
            "COALESCE(mf.library_id, 0) NOT IN (SELECT id FROM libraries WHERE kind = {$kindName})",
            [$kindName => [LibraryKind::WorkFolder->value, SQLITE3_TEXT]],
        );

        return SqlFragment::merge(' AND ', ...$conditions);
    }

    /**
     * The files of the titles the query's id operators name whose names hold its terms, read
     * from each title's own files.
     *
     * @param non-empty-list<string> $terms
     */
    public static function ofTitles(ParsedSearchQuery $parsed, array $terms, int $limit): BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $ids = SqlFragment::merge(' AND ', ...GeneralSearchNames::operatorConditions($parsed, $allocator));
        $where = self::conditions($terms, $allocator);

        return new BuiltQuery(
            'SELECT mf.id AS id, mf.filename AS name
               FROM media_titles mt
               CROSS JOIN media_items mi ON mi.media_title_id = mt.id
               CROSS JOIN media_files mf ON mf.media_item_id = mi.id'
                . " WHERE {$ids->sql} AND {$where->sql}"
                . ' ORDER BY ' . self::NAME_ORDER . ' LIMIT ' . $limit,
            array_merge($ids->bindings, $where->bindings),
        );
    }
}
