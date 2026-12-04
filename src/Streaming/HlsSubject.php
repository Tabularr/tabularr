<?php

declare(strict_types=1);

namespace App\Streaming;

use Closure;

/**
 * The file an HLS session converts, with the key that names its sessions and a way to learn
 * its length.
 *
 * Three kinds of file play converted: a library file addressed by its `media_files` id, a
 * staged output addressed by its staged row and its index in that row, and a trash copy
 * addressed by its `task_trash_copies` id. Each kind has its own key, so the sessions of one
 * file never share a folder with another's, and {@see HlsSessionStopper::stopSubjects()} can
 * end every session of a staged output when its row is accepted or rejected.
 *
 * The length is asked only when a session starts or merges its playlist, because a trash
 * copy's length comes from running MediaInfo on it.
 */
final readonly class HlsSubject
{
    /** What a key may be: a library file's id, a staged output's `st<row>o<index>`, or a trash copy's `tc<id>`. */
    public const string KEY_PATTERN = '(?:\d+|st\d+o\d+|tc\d+)';

    /**
     * @param non-empty-string $key
     * @param non-empty-string $path The file's real path, which the caller has already checked.
     * @param Closure(): ?float $duration The file's length in seconds, or null when it is unknown.
     */
    private function __construct(
        public string  $key,
        public string  $path,
        private Closure $duration,
    ) {}

    /**
     * @param non-empty-string $path
     * @param Closure(): ?float $duration
     */
    public static function mediaFile(int $mediaFileId, string $path, Closure $duration): self
    {
        return new self(self::mediaFileKey($mediaFileId), $path, $duration);
    }

    /**
     * @param non-empty-string $path
     * @param Closure(): ?float $duration
     */
    public static function stagedOutput(int $stagedId, int $index, string $path, Closure $duration): self
    {
        return new self(self::stagedOutputKey($stagedId, $index), $path, $duration);
    }

    /**
     * @param non-empty-string $path
     * @param Closure(): ?float $duration
     */
    public static function trashCopy(int $copyId, string $path, Closure $duration): self
    {
        return new self(self::trashCopyKey($copyId), $path, $duration);
    }

    /** @return non-empty-string */
    public static function mediaFileKey(int $mediaFileId): string
    {
        return (string) $mediaFileId;
    }

    /** @return non-empty-string */
    public static function stagedOutputKey(int $stagedId, int $index): string
    {
        return 'st' . $stagedId . 'o' . $index;
    }

    /** @return non-empty-string */
    public static function trashCopyKey(int $copyId): string
    {
        return 'tc' . $copyId;
    }

    /** The file's length in seconds, or null when it is unknown or not positive. */
    public function duration(): ?float
    {
        $seconds = ($this->duration)();

        return $seconds !== null && $seconds > 0 ? $seconds : null;
    }
}
