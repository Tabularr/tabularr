<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;

/**
 * The SQL twin of {@see ScanExclusionPolicy::suppressesEnrichment()}, negated: true for a
 * `media_files mf` row the Tier-B rules enrich. Every query that asks which files lack
 * mediainfo reads it, so the gap fill, the library statistics and the media table's
 * MediaInfo filter all agree on which files are owed a probe.
 *
 * Three clause kinds over two axes, all bound and never interpolated.
 *
 *  - Extension, compared against `media_files.file_extension`, the column the scanner
 *    filled with the same lowercase, dot-less rule {@see ScanExclusionPolicy::extensionOf()}
 *    applies in memory. A file skipped by the in-memory guard but not by this clause is
 *    re-selected on every scan, so the two must agree. Two clauses ride this axis, the
 *    only-list as `IN` and the exclude list as `NOT IN`, and they compose by AND as the
 *    in-memory policy composes them.
 *  - Path glob, as `lower(file_path) NOT GLOB ?`. The settings field takes a glob rather than
 *    a regex because SQLite has `GLOB` and no regex, so one written rule is enforceable on
 *    both sides of the boundary. {@see GlobPattern} compiles the same dialect for the PHP
 *    side, and an equivalence test runs both engines over the same matrix.
 *
 * `COALESCE(mf.file_extension, '')` under an `IN` clause means a NULL or empty stored
 * extension is never covered once an only-list is set. That is the SQL statement of the rule
 * the in-memory policy applies to a dot-file or an extensionless name.
 *
 * No clause is sargable, and none needs to be. Each is a filter applied to rows another
 * predicate already found.
 */
final class EnrichmentScopePredicate
{
    /**
     * The predicate and its bindings, or a constant `1` when no Tier-B rule is set. The
     * placeholders come from `$allocator`, so a statement that reads the predicate twice
     * passes the same allocator both times.
     */
    public static function covers(ScanExclusionPolicy $policy, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        if (!$policy->hasEnrichmentRules()) {
            return SqlFragment::raw('1');
        }

        return ExclusionScopeSql::covers($policy->enrichOnlyExtensions(), $policy->noEnrichExtensions(), $policy->noEnrichGlobs(), $allocator);
    }
}
