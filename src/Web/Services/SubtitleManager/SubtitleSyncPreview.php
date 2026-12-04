<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetiming;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * One subtitle's Basic Sync preview in step 2: its cues, the text the Apply writes, and what
 * the sync removes, or why there is nothing to show.
 *
 * `sourceText` and `retiming` are read as UTF-8, which the video shows. The task retimes the
 * file's own bytes, and the times come out the same.
 */
final readonly class SubtitleSyncPreview
{
    private function __construct(
        public SubtitlePreviewState $state,
        public string $reason,
        public ?SourceFingerprint $fingerprint,
        public string $extension,
        public string $sourceText,
        public ?CueList $cues,
        public ?SubtitleRetiming $retiming,
    ) {}

    public static function ready(string $extension, string $sourceText, CueList $cues, ?SubtitleRetiming $retiming, ?SourceFingerprint $fingerprint): self
    {
        return new self(SubtitlePreviewState::Ready, '', $fingerprint, $extension, $sourceText, $cues, $retiming);
    }

    public static function pending(): self
    {
        return new self(SubtitlePreviewState::Pending, '', null, '', '', null, null);
    }

    public static function failed(string $reason, ?SourceFingerprint $fingerprint = null): self
    {
        return new self(SubtitlePreviewState::Failed, $reason, $fingerprint, '', '', null, null);
    }

    /** Whether the subtitle's times are ASS hundredths. */
    public function isAss(): bool
    {
        return in_array($this->extension, ['ass', 'ssa'], true);
    }
}
