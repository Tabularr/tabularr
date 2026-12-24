<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Process\WindowsLongPath;

/**
 * Names one video's extracted text tracks by the video's identity and fingerprint.
 *
 * The fingerprint is the video's size and mtime, so a video that changes gets a new key and
 * the entry made from its old bytes is never served for it.
 *
 * A key with an image track names the copy of that one image-based track, which the Spelling step draws
 * the images of its cues from, by the track's place among the video's subtitle tracks, counted from 0. It
 * has an entry of its own beside the text's, because the text of a video is read without its images.
 */
final readonly class EmbeddedTextKey
{
    private const string DIRECTORY_PATTERN = '/^([1-9]\d*)-(\d+)-(\d+)(?:-image(\d+))?$/';

    public function __construct(
        public int $mediaFileId,
        public int $size,
        public int $mtime,
        public ?int $imageTrack = null,
    ) {}

    /** The key for the video as it is on disk now, or null when it cannot be stat'ed. */
    public static function forFile(int $mediaFileId, string $path, ?int $imageTrack = null): ?self
    {
        if ($mediaFileId < 1 || $path === '') {
            return null;
        }

        clearstatcache(true, $path);
        $stat = @stat(WindowsLongPath::forPhp($path));
        if ($stat === false) {
            return null;
        }

        return new self($mediaFileId, $stat['size'], $stat['mtime'], $imageTrack);
    }

    /** Parses a name {@see directoryName()} produced, or returns null for any other name. */
    public static function fromDirectoryName(string $name): ?self
    {
        if (preg_match(self::DIRECTORY_PATTERN, $name, $matches) !== 1) {
            return null;
        }

        return new self((int) $matches[1], (int) $matches[2], (int) $matches[3], isset($matches[4]) ? (int) $matches[4] : null);
    }

    /** The entry's directory name, which holds only digits, dashes, and the word that marks an image track. */
    public function directoryName(): string
    {
        return $this->mediaFileId . '-' . $this->size . '-' . $this->mtime . ($this->imageTrack === null ? '' : '-image' . $this->imageTrack);
    }

    public function equals(self $other): bool
    {
        return $this->isOfSameFile($other) && $this->imageTrack === $other->imageTrack;
    }

    /** Whether the other key names the same video as it is now, whichever of its entries it names. */
    public function isOfSameFile(self $other): bool
    {
        return $this->mediaFileId === $other->mediaFileId
            && $this->size === $other->size
            && $this->mtime === $other->mtime;
    }
}
