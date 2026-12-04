<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * One subtitle's text as a step 2 preview reads it, or why it has none yet.
 *
 * `path` is the file the text came from: the external file, or the embedded text cache's copy
 * of the track. `extension` is that file's format. `fingerprint` dates the source as the
 * preview read it, an external file by its own size and time and a track by its video's.
 */
final readonly class SubtitleStepText
{
    private function __construct(
        public SubtitlePreviewState $state,
        public string $reason,
        public string $text,
        public string $path,
        public string $extension,
        public ?SourceFingerprint $fingerprint,
    ) {}

    public static function read(string $text, string $path, ?SourceFingerprint $fingerprint): self
    {
        return new self(SubtitlePreviewState::Ready, '', $text, $path, strtolower(pathinfo($path, PATHINFO_EXTENSION)), $fingerprint);
    }

    public static function pending(): self
    {
        return new self(SubtitlePreviewState::Pending, '', '', '', '', null);
    }

    public static function failed(string $reason, ?SourceFingerprint $fingerprint = null): self
    {
        return new self(SubtitlePreviewState::Failed, $reason, '', '', '', $fingerprint);
    }

    public function isRead(): bool
    {
        return $this->state === SubtitlePreviewState::Ready;
    }
}
