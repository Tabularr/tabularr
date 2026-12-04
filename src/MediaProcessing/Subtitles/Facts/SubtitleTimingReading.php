<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;

/**
 * One measure of a subtitle's cues against its video, as a row of New Subtitles says it: a short
 * label for the row, such as "Ends 41 minutes late", and the whole sentence for the label's
 * tooltip and for Edit Subtitles' strip.
 */
final readonly class SubtitleTimingReading
{
    /**
     * @param string $label a few words without a full stop, which the row shows
     * @param string $sentence the whole sentence, which the label's tooltip and Edit Subtitles show
     * @param SubtitleSpeed|null $speed the Basic Sync speed that explains an overrun, or null when none does
     */
    public function __construct(
        public SubtitleTimingKind $kind,
        public string $label,
        public string $sentence,
        public ?SubtitleSpeed $speed = null,
    ) {}

    public function isWarning(): bool
    {
        return $this->kind->isWarning();
    }
}
