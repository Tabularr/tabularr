<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

/**
 * What a read of subtitle tracks by the Matroska index found: every block of each asked track, or
 * the reason the index cannot give them, which sends the read to the whole file.
 */
final readonly class IndexedSubtitleRead
{
    /**
     * @param array<int, array{track: MatroskaSubtitleTrack, frames: list<MatroskaSubtitleFrame>}>|null $tracks
     *     Each asked track by its id, null when the index cannot give them.
     * @param string $reason Why the index cannot give them, a clause that follows "because".
     * @param int $bytesRead The bytes read from the file, its index included.
     */
    private function __construct(
        public ?array $tracks,
        public string $reason,
        public int $bytesRead,
    ) {}

    /** @param array<int, array{track: MatroskaSubtitleTrack, frames: list<MatroskaSubtitleFrame>}> $tracks */
    public static function read(array $tracks, int $bytesRead): self
    {
        return new self($tracks, '', $bytesRead);
    }

    public static function notByTheIndex(string $reason, int $bytesRead = 0): self
    {
        return new self(null, $reason, $bytesRead);
    }

    /** The number of blocks read, over every track. */
    public function blocks(): int
    {
        $blocks = 0;
        foreach ($this->tracks ?? [] as $track) {
            $blocks += count($track['frames']);
        }

        return $blocks;
    }
}
