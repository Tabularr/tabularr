<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * One part's subtitle, cut from the multi-episode subtitle at `fromPath` and written to
 * `tempPath`, which the install moves to `finalPath`, the part's own name with the subtitle's
 * suffix.
 */
final readonly class SplitSubtitlePart
{
    public function __construct(
        public string $tempPath,
        public string $finalPath,
        public string $fromPath,
    ) {}
}
