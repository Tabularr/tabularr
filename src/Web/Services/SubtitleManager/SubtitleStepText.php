<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Files\TempDirectoryNames;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * One subtitle's text as a step 2 preview reads it, or why it has none yet.
 *
 * `path` is the file the text came from: the external file, the embedded text cache's copy
 * of the track, or the copy that waits in Staged Files that holds the track. `extension` is the
 * format of the text. `fingerprint` dates the source as the
 * preview read it, an external file by its own size and time and a track by its video's, with the
 * text it read.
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
        return self::readFromTrack($text, $path, TempDirectoryNames::extensionOf($path), $fingerprint);
    }

    /** The text of a track read out of the video at `$path`, in the format of `$extension`. */
    public static function readFromTrack(string $text, string $path, string $extension, ?SourceFingerprint $fingerprint): self
    {
        $extension = strtolower($extension);

        return new self(SubtitlePreviewState::Ready, '', $text, $path, $extension, $fingerprint?->ofText($text, $extension));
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
