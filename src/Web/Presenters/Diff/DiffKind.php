<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * One kind of change a diff names: its key, the label its chip and its note line show, its
 * tone, and its icon. A dashed kind draws its rows' edge dashed.
 *
 * A feature lists its kinds in the order its chips show them.
 */
final readonly class DiffKind
{
    public function __construct(
        public string $key,
        public string $label,
        public DiffTone $tone,
        public string $iconHtml = '',
        public string $tooltip = '',
        public bool $dashed = false,
    ) {}
}
