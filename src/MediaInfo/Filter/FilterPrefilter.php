<?php

declare(strict_types=1);

namespace App\MediaInfo\Filter;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;

/**
 * A run's MediaInfo filter as a condition on `media_files mf`, with the conditions it holds
 * and the ones left to the per-file check. {@see FilterSqlCompiler} builds it.
 */
final readonly class FilterPrefilter
{
    /**
     * @param list<string> $compiled The resolved conditions the SQL narrows by.
     * @param list<string> $perFile The resolved conditions only the per-file check tests.
     */
    public function __construct(
        public SqlFragment $condition,
        public array $compiled,
        public array $perFile,
    ) {}

    /**
     * `$query`'s rows that can pass the filter, or null when the two bind a placeholder of
     * one name, so the caller compiles the filter again under another prefix.
     */
    public function narrow(BuiltQuery $query): ?BuiltQuery
    {
        if (array_intersect_key($query->bindings, $this->condition->bindings) !== []) {
            return null;
        }
        $inner = rtrim($query->sql, " \t\n\r;");

        return new BuiltQuery(
            "SELECT q.file_path FROM (\n{$inner}\n) q\nWHERE EXISTS (SELECT 1 FROM media_files mf WHERE mf.file_path = q.file_path AND mf.deleted_at IS NULL AND {$this->condition->sql})",
            [...$query->bindings, ...$this->condition->bindings],
        );
    }
}
