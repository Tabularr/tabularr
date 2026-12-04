<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * What one integrity check reads and what it counts as damage.
 *
 * A tolerance or gap limit of 0 turns that comparison off.
 */
final readonly class IntegrityCheckOptions
{
    /**
     * @param list<string> $ignoredErrorPatterns Lowercase substrings of ffmpeg error lines that do not count.
     */
    public function __construct(
        public array $ignoredErrorPatterns = [],
        public HardwareDecoding $hardwareDecoding = HardwareDecoding::Software,
        public IntegrityTrackScope $trackScope = IntegrityTrackScope::All,
        public bool $checkAudioChecksums = true,
        public float $durationToleranceSeconds = 0.0,
        public float $timestampGapSeconds = 0.0,
    ) {}

    /** Whether the check scans the file's timestamps before it decodes. */
    public function needsTimeline(): bool
    {
        return $this->durationToleranceSeconds > 0.0 || $this->timestampGapSeconds > 0.0;
    }
}
