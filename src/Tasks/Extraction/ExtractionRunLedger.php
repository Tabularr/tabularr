<?php

declare(strict_types=1);

namespace App\Tasks\Extraction;

use App\Core\Utils\PathNormalizer;

/**
 * Records which source claimed each output path during one run.
 * Two sources that share a stem plan the same name in a destination folder, and the second
 * one must not replace the first one's output, whatever `overwrite_existing` says.
 */
final class ExtractionRunLedger
{
    /** @var array<string, string> */
    private array $owners = [];

    /** True when the path is unclaimed or already belongs to this source. */
    public function claim(string $path, string $source): bool
    {
        $key = PathNormalizer::onDiskKey($path);
        $owner = PathNormalizer::onDiskKey($source);
        if (isset($this->owners[$key]) && $this->owners[$key] !== $owner) {
            return false;
        }
        $this->owners[$key] = $owner;
        return true;
    }
}
