<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * The path a new version installs under, and the path it asked for before
 * {@see \App\Core\Files\LongNamePolicy} fitted its name. The two differ only when the name
 * was shortened.
 */
final readonly class PlannedName
{
    public function __construct(
        public string $path,
        public string $requestedPath,
    ) {}

    public function isShortened(): bool
    {
        return $this->path !== $this->requestedPath;
    }
}
