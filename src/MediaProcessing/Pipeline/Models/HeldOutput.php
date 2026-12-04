<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * A verified output that {@see \App\MediaProcessing\Pipeline\Services\FileInstaller} held for
 * Staged Files instead of installing.
 *
 * `tempPath` is where the output waits, a name in `.tmp/` no processor knows, and
 * `finalPath` is the new-version path it would have been installed at. The original is
 * untouched, so no {@see FileReplacement} exists for the item.
 */
final readonly class HeldOutput
{
    public function __construct(
        public string $tempPath,
        public string $finalPath,
    ) {}
}
