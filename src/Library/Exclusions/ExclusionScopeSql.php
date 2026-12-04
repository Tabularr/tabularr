<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;

/**
 * The SQL of one tier of the exclusion rules, true for a `media_files mf` row the tier keeps.
 *
 * {@see EnrichmentScopePredicate} says why the clauses agree with the in-memory policy.
 */
final class ExclusionScopeSql
{
    /**
     * The predicate and its bindings, or a constant `1` when the tier has no rule.
     *
     * @param list<string> $onlyExtensions
     * @param list<string> $excludedExtensions
     * @param list<string> $globs in SQLite `GLOB` form
     */
    public static function covers(array $onlyExtensions, array $excludedExtensions, array $globs, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $clauses = [];
        $bindings = [];

        // The only-list comes first, mirroring the in-memory order, so a file outside it is
        // settled before the exclude lists are consulted.
        foreach ([['IN', $onlyExtensions], ['NOT IN', $excludedExtensions]] as [$operator, $extensions]) {
            if ($extensions === []) {
                continue;
            }
            $names = [];
            foreach ($extensions as $extension) {
                $name = $allocator->next();
                $names[] = $name;
                $bindings[$name] = [$extension, SQLITE3_TEXT];
            }
            $clauses[] = 'lower(COALESCE(mf.file_extension, \'\')) ' . $operator . ' (' . implode(', ', $names) . ')';
        }
        foreach ($globs as $glob) {
            $name = $allocator->next();
            $bindings[$name] = [$glob, SQLITE3_TEXT];
            $clauses[] = 'lower(mf.file_path) NOT GLOB ' . $name;
        }

        return $clauses === [] ? SqlFragment::raw('1') : new SqlFragment('(' . implode(' AND ', $clauses) . ')', $bindings);
    }
}
