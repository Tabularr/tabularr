<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Cues\CueList;

/** The plain cues and the measured changes made to one SRT. */
final readonly class AssSrtConversion
{
    /**
     * @param array<string, int> $translated
     * @param array<string, int> $removed
     */
    public function __construct(
        public CueList $cues,
        public array $translated = [],
        public array $removed = [],
        public int $merged = 0,
        public int $trimmed = 0,
        public int $deleted = 0,
        public int $largestMergedLines = 0,
        public int $mergedGroups = 0,
    ) {}

    public function changed(): bool
    {
        return $this->translated !== [] || $this->removed !== [];
    }
}
