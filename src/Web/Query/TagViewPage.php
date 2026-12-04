<?php

declare(strict_types=1);

namespace App\Web\Query;

/**
 * One server-sorted page of a title tag view.
 *
 * `$counts` holds the totals a view's switch shows, such as `imported`, `skipped` and `all`
 * for an app, or `all` and `app:{id}` for To review. `$failures` lists the Review
 * connections whose rows could not load, outside the paging.
 *
 * @template T of TagViewTagRow|TagViewRemoteRow|TagViewDefinitionRow
 */
final readonly class TagViewPage
{
    /**
     * @param list<T> $rows
     * @param array<string, int> $counts
     * @param list<TagViewRemoteRow> $failures
     */
    public function __construct(
        public array $rows,
        public int $total,
        public int $page,
        public int $per,
        public array $counts = [],
        public array $failures = [],
    ) {}

    public function pageCount(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->per)));
    }
}
