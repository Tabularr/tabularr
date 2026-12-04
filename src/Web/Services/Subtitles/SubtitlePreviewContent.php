<?php

declare(strict_types=1);

namespace App\Web\Services\Subtitles;

use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * What the preview column shows for one source: its cues, or why there are none.
 *
 * `textPath` is the file the raw view and the player read as text, and `imagePath` the PGS
 * stream the player draws. Either is null when the source has none. `bytes` is the size of
 * the file the cues came from, and `legacyEncoding` says it was not UTF-8.
 */
final readonly class SubtitlePreviewContent
{
    private function __construct(
        public SubtitlePreviewState $state,
        public CueList $cues,
        public string $reason,
        public ?string $textPath,
        public ?string $imagePath,
        public ?int $bytes,
        public bool $legacyEncoding,
    ) {}

    public static function ready(CueList $cues, ?string $textPath, ?string $imagePath, ?int $bytes, bool $legacyEncoding = false): self
    {
        return new self(SubtitlePreviewState::Ready, $cues, '', $textPath, $imagePath, $bytes, $legacyEncoding);
    }

    public static function pending(): self
    {
        return new self(SubtitlePreviewState::Pending, new CueList([]), '', null, null, null, false);
    }

    public static function failed(string $reason): self
    {
        return new self(SubtitlePreviewState::Failed, new CueList([]), $reason, null, null, null, false);
    }

    public static function unreadable(string $reason): self
    {
        return new self(SubtitlePreviewState::Unreadable, new CueList([]), $reason, null, null, null, false);
    }
}
