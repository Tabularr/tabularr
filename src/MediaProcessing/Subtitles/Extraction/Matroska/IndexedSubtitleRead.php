<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

/**
 * What a read of subtitle tracks by the Matroska index did: it read every block of each asked track,
 * or it says why the index cannot give them, which sends the read to the whole file.
 */
final readonly class IndexedSubtitleRead
{
    /**
     * @param array<int, MatroskaSubtitleTrack>|null $tracks Each asked track by its id, null when
     *     the index cannot give them.
     * @param int $blocks The blocks read, over every track.
     * @param string $reason Why the index cannot give them, a clause that follows "because".
     * @param int $bytesRead The bytes read from the file, its index included.
     */
    private function __construct(
        public ?array $tracks,
        public int $blocks,
        public string $reason,
        public int $bytesRead,
    ) {}

    /** @param array<int, MatroskaSubtitleTrack> $tracks */
    public static function read(array $tracks, int $blocks, int $bytesRead): self
    {
        return new self($tracks, $blocks, '', $bytesRead);
    }

    public static function notByTheIndex(string $reason, int $bytesRead = 0): self
    {
        return new self(null, 0, $reason, $bytesRead);
    }
}
