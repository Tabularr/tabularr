<?php

declare(strict_types=1);

namespace App\Web\Query;

/** The sort values a list of the table stores for each file, and the order it sorts them by. */
final readonly class RowListKeys
{
    /**
     * @param list<string> $columns The columns the values are stored in.
     * @param string $selectSql A SELECT of `id` and then each of `$columns`.
     * @param string $orderBy The ORDER BY terms over `id` and `$columns`.
     */
    public function __construct(
        public array $columns,
        public string $selectSql,
        public string $orderBy,
    ) {}
}
