<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

/**
 * The timing options of a cover, in milliseconds.
 *
 * The defaults are the values measured on the user's sample. A zero or a switch off skips
 * its step in {@see CoverTiming}.
 */
final readonly class CoverTimingOptions
{
    public function __construct(
        public int $startEarlierMs = 200,
        public int $endLaterMs = 200,
        public bool $closeGaps = true,
        public int $closeGapsUpToMs = 1000,
        public int $gapLeftMs = 0,
        public bool $includeTopLines = false,
    ) {}
}
