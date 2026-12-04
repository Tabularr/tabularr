<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * One page of the title folder exceptions list, with what the pager needs to draw it.
 */
final readonly class TitleFolderListPage
{
    /**
     * @param list<TitleFolderRow> $rows
     */
    public function __construct(
        public array $rows,
        public int   $total,
        public int   $page,
        public int   $perPage,
    ) {}

    public function totalPages(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }
}
