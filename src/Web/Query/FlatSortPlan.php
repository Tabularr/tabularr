<?php

declare(strict_types=1);

namespace App\Web\Query;

/**
 * How {@see FlatSortPlanBuilder} pages a flat table by a key that lives on a source row.
 *
 * `$sourceSql` selects each source row's `source_id` and its sort key `k`, which is NULL for a
 * row with no value. `$noSourceSql` selects the one key `k` a file with no source row sorts by,
 * which the ordinary sort reads from the same projection over nothing: NULL for most columns, and
 * a value such as 0 for a calculated count that reads none as 0. `$emptyLast` says whether the
 * files with no value follow every value in both directions, as every column that sorts by its
 * projected value does, or come first when the sort ascends, as the Title column's do.
 */
final readonly class FlatSortPlan
{
    public function __construct(
        public string $sourceSql,
        public string $noSourceSql,
        public string $grain,
        public bool $emptyLast,
        public bool $materialize,
    ) {}
}
