<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Utils;

use App\Config\Cli\RunOptions;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;

/**
 * Builds the SQL path-filter clause for query-mode search tasks, translating the master
 * `--dir` option into SQL.
 *
 * `--include-paths` and `--exclude-paths` are regular expressions or text tested on the whole
 * path, which no range can express, so they add nothing here. `FileFilter` tests both on
 * every path the query lists, as it does on every path a walk finds.
 *
 * The values come straight from the user, through the CLI flags and the Run Task panel's
 * master options, so they are bound rather than escaped. Hand-rolled quoting of user input
 * is what {@see SqlFragment} exists to stop.
 *
 * The predicate comes from {@see PathScopeCondition::directoryFragment()} as half-open byte
 * ranges. That hinted range form is used rather than `LIKE :root_slash_percent`, which has
 * two faults. It binds the root without escaping LIKE's wildcards, so `--dir
 * /media/tv_shows` also matches `/media/tvXshows`, for tasks that convert the files they
 * match. It is also planner-invisible against the BINARY `file_path` b-trees, so the
 * discovery query walks every live row: on the live 138k-row library that is about 48 ms per
 * task start averaged over 150 real scopes, against 2.8 ms for the hinted range form, which
 * returns identical rows.
 * Matching is byte-exact, so `BatchFileDiscoverer` names each `--dir` as the library
 * stores it before a query reads it.
 *
 * A run of more than {@see LIST_FROM} folders passes them as one bound JSON list instead, which
 * `json_each()` reads, because SQLite refuses a chain of about 330 folder conditions joined by
 * OR as an expression tree too large, and binds at most 32,766 values in one statement. The
 * list keeps the seek: SQLite reads each folder's range from the path index and tests the
 * run's files against that set, so 1,000 folders cost about what 1,000 seeks cost. A run of a
 * few folders keeps the chain, whose plan is the one measured above.
 *
 * The emitted column is the unqualified `file_path`;
 * {@see \App\Core\Database\PathScopeColumn} says why the enum spells it that way. Every
 * consuming query joins `media_files mf` only to `mediainfo_*` tables, none of which carry
 * a `file_path` column, so the unqualified name resolves to `mf.file_path` in all of them.
 */
class QueryPathFilter
{
    /** The number of folders above which they are passed as one bound list rather than a chain of conditions. */
    public const int LIST_FROM = 64;

    /**
     * The WHERE-clause fragment for the configured path constraints, or null when there
     * are none. It is packaged with the `media_files` index hint the consuming task
     * interpolates after `FROM media_files mf`; see {@see PathFilterClause}.
     *
     * @param SqlPlaceholderAllocator|null $allocator Pass the caller's allocator when the
     *                           surrounding query binds values of its own, so the two
     *                           cannot pick the same placeholder name.
     */
    public function buildPathFilterClause(
        RunOptions               $runOptions,
        ?SqlPlaceholderAllocator $allocator = null,
    ): ?PathFilterClause {
        $allocator ??= new SqlPlaceholderAllocator();

        $directories = $runOptions->getDirectories();
        if (count($directories) > self::LIST_FROM) {
            $list = self::folderList($directories, $allocator);
            if ($list !== null) {
                return PathFilterClause::seekable($list);
            }
        }

        // Keep files at or under one of the run's folders, a range the forced index seeks.
        $parts = [];
        foreach ($directories as $root) {
            $part = PathScopeCondition::directoryFragment($root, $allocator);
            if ($part !== null) {
                $parts[] = $part;
            }
        }
        if ($parts === []) {
            return null;
        }

        return PathFilterClause::seekable(self::wrap('(', SqlFragment::merge(' OR ', ...$parts), ')'));
    }

    /**
     * The files at or under one of `$directories`, with the folders bound as one JSON list: each
     * folder is the path itself and the range of paths that start with it and a slash, as
     * {@see PathScopeCondition::directoryFragment()} writes for one folder. It is null when no
     * folder is left after normalizing, or when a path is not valid UTF-8, which JSON cannot
     * carry, so the caller writes the chain.
     *
     * @param array<string> $directories
     */
    private static function folderList(array $directories, SqlPlaceholderAllocator $allocator): ?SqlFragment
    {
        $folders = [];
        foreach ($directories as $directory) {
            $normalized = PathNormalizer::normalize($directory);
            if ($normalized !== '') {
                $folders[$normalized] = true;
            }
        }
        $json = Json::encodeValue(array_map('strval', array_keys($folders)));
        if ($folders === [] || $json === null) {
            return null;
        }
        $name = $allocator->next();

        return new SqlFragment(
            "(file_path IN (SELECT listed.file_path FROM json_each({$name}) AS folder"
            . " JOIN media_files AS listed ON (listed.file_path >= folder.value || '/' AND listed.file_path < folder.value || '0')"
            . ' OR listed.file_path = folder.value))',
            [$name => [$json, SQLITE3_TEXT]],
        );
    }

    private static function wrap(string $open, SqlFragment $fragment, string $close): SqlFragment
    {
        return new SqlFragment($open . $fragment->sql . $close, $fragment->bindings);
    }
}
