<?php

declare(strict_types=1);

namespace App\Web\PresetPreview;

/**
 * A drawn table: its headers and, for each file of the invented library, its cells as HTML.
 */
final readonly class PreviewTable
{
    /**
     * @param list<array{key: string, label: string, width: string, align: string}> $columns
     * @param list<array{id: int, cells: list<string>}> $rows
     */
    public function __construct(
        public array $columns,
        public array $rows,
    ) {}
}
