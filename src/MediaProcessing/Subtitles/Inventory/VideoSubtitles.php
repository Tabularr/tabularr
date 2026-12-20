<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\EpisodeCode;

/**
 * One video and its subtitle sources in display order: external files by name, then
 * embedded tracks by stream order.
 *
 * `episodes` are every episode the video holds, each as its season and its number, which name it and
 * which a subtitle's name is matched with. They come from the library's identity, or from the file
 * name when the video has no episode entry. `entryTitle` is the episode's name, the names of several
 * joined, or empty. `videoListed` is whether the folder listing holds the video itself, or null when
 * the folder was not listed.
 */
final readonly class VideoSubtitles
{
    /**
     * @param list<array{int|null, int}> $episodes
     * @param list<SubtitleSource> $sources
     */
    public function __construct(
        public int $videoId,
        public string $path,
        public string $titleName,
        public array $episodes,
        public string $entryTitle,
        public ?float $runtimeSeconds,
        public SourceFingerprint $fingerprint,
        public array $sources,
        public ?bool $videoListed = null,
    ) {}

    public function fileName(): string
    {
        return basename($this->path);
    }

    /**
     * The episode code a file row shows, such as `S01E04`, `S01E01-E02`, or `S02E18, E20`, or empty for
     * a video that is not an episode.
     */
    public function episodeCode(): string
    {
        return EpisodeCode::ofFile($this->episodes);
    }
}
