<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * One video and its subtitle sources in display order: external files by name, then
 * embedded tracks by stream order.
 *
 * `season` and `episodes` come from the library's identity, or from the file name when the
 * video has no episode entry. `entryTitle` is the episode's name, or empty. `videoListed` is
 * whether the folder listing holds the video itself, or null when the folder was not listed.
 */
final readonly class VideoSubtitles
{
    /**
     * @param list<int> $episodes
     * @param list<SubtitleSource> $sources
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
    ) {}

    public function fileName(): string
    {
        return basename($this->path);
    }

    /**
     * The episode code a file row shows, such as `S01E04` or `S01E01-E02`, or empty for a
     * video that is not an episode.
     */
    public function episodeCode(): string
    {
        if ($this->episodes === []) {
            return '';
        }

        $prefix = $this->season === null ? '' : sprintf('S%02d', $this->season);
        $first = min($this->episodes);
        $last = max($this->episodes);
        $code = $prefix . sprintf('E%02d', $first);

        return $last === $first ? $code : $code . sprintf('-E%02d', $last);
    }
}
