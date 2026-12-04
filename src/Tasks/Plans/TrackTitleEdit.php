<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * Explicit title operation in TrackEditPlan v2.
 */
final readonly class TrackTitleEdit
{
    public function __construct(
        public string $operation = 'leave',
        public ?string $value = null,
        public ?string $pattern = null,
        public ?string $replacement = null,
        public string $flags = '',
    ) {}
}
