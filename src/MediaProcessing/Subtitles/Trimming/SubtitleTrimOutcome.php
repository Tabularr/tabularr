<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Trimming;

use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;

/** Records the tracks trimmed or left within the video's duration. */
final readonly class SubtitleTrimOutcome
{
    /**
     * @param list<SubtitleTrackSummary> $trimmed
     * @param list<SubtitleTrackSummary> $withinDuration
     * @param list<SubtitleTrackSummary> $empty
     */
    public function __construct(
        public array $trimmed = [],
        public array $withinDuration = [],
        public array $empty = [],
        public bool $dryRun = false,
        public ?string $embeddedFile = null,
    ) {}
}
