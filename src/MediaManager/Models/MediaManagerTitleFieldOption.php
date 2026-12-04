<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** One option of a choice field, or one tag token of a tags field. */
final readonly class MediaManagerTitleFieldOption
{
    public function __construct(
        public string $value,
        public string $label,
    ) {}
}
