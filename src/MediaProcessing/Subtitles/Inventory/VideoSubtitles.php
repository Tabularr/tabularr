<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\EpisodeCode;

/**
 * One video and its subtitle sources in display order: external files by name, then
 * embedded tracks by stream order.
 *
 * `season` and `episodes` come from the library's identity, or from the file name when the
 * video has no episode entry, and they are what a subtitle's name is matched with. `numbers` holds
 * each episode with its own season, which names a video of two seasons, and is empty without an
 * episode entry. `entryTitle` is the episode's name, the names of several joined, or empty.
 * `videoListed` is whether the folder listing holds the video itself, or null when the folder was
 * not listed.
 */
final readonly class VideoSubtitles
{
    /**
     * @param list<int> $episodes
     * @param list<SubtitleSource> $sources
     * @param list<array{int|null, int}> $numbers
     */
    public function __construct(
        public int $videoId,
        public string $path,
        public string $titleName,
        public ?int $season,
        public array $episodes,
        public string $entryTitle,
        public ?float $runtimeSeconds,
        public SourceFingerprint $fingerprint,
        public array $sources,
        public ?bool $videoListed = null,
        public array $numbers = [],
    ) {}

    public function fileName(): string
    {
        return basename($this->path);
    }

    /**
     * The episode code a file row shows, such as `S01E04`, `S01E01-E02`, or `S01E04, E06`, or
     * empty for a video that is not an episode.
     */
    public function episodeCode(): string
    {
        return EpisodeCode::ofFile($this->numbers !== [] ? $this->numbers : array_map(fn(int $episode): array => [$this->season, $episode], $this->episodes));
    }
}
