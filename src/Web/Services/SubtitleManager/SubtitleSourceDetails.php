<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;

/**
 * What a read of one subtitle's text adds to its tree row after the first paint.
 *
 * `size` and `mtime` are an external file's fingerprint, and null for an embedded track or a
 * file that could not be stat'ed. `cueCount` is null when the text was not read. `readsAs`
 * is a lower-case two-letter code, set only when the language detector is reliable and
 * disagrees with the subtitle's tag. `unreadable` is why a file could not be read.
 */
final readonly class SubtitleSourceDetails
{
    private function __construct(
        public ?int $size,
        public ?int $mtime,
        public ?int $cueCount,
        public string $readsAs,
        public string $unreadable,
    ) {}

    /** A text that was read. */
    public static function read(?SourceFingerprint $fingerprint, ?int $cueCount, string $readsAs): self
    {
        return new self($fingerprint?->size, $fingerprint?->mtime, $cueCount, $readsAs, '');
    }

    /** A file with no text to read, such as an image-based one. */
    public static function withoutText(SourceFingerprint $fingerprint): self
    {
        return new self($fingerprint->size, $fingerprint->mtime, null, '', '');
    }

    /** A file that could not be read, and why. */
    public static function unreadable(?SourceFingerprint $fingerprint, string $reason): self
    {
        return new self($fingerprint?->size, $fingerprint?->mtime, null, '', $reason);
    }

    /** The external file's fingerprint, or null when there is none. */
    public function fingerprint(): ?SourceFingerprint
    {
        return $this->size === null || $this->mtime === null ? null : new SourceFingerprint($this->size, $this->mtime);
    }
}
