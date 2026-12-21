<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\PathNormalizer;

/**
 * What subtitles each video in a scope has, built without probing a video.
 *
 * `unlistedFolders` are folders whose listing was skipped or failed. Their external files
 * come from the library index alone and may be stale. `truncated` is true when a folder
 * scope held more videos than the limit it was read with.
 */
final readonly class SubtitleInventory
{
    /**
     * @param list<VideoSubtitles> $videos
     * @param list<UnmatchedSubtitle> $unmatched
     * @param list<string> $unlistedFolders
     * @param array<string, string> $renamed the key each subtitle of a replaced video has now, by the
     *   key an open page knows it by
     * @param array<int, int> $replacedBy the video listed in place of each replaced one that was asked for
     */
    public function __construct(
        public array $videos,
        public array $unmatched,
        public array $unlistedFolders,
        public bool $truncated,
        public array $renamed = [],
        public array $replacedBy = [],
    ) {}

    public function sourceCount(): int
    {
        return array_sum(array_map(static fn(VideoSubtitles $video): int => count($video->sources), $this->videos));
    }

    /**
     * The source with this {@see SubtitleSource::key()}, or null. The key of a subtitle of a video
     * that was replaced answers the same subtitle in the video that took its place, because an open
     * page knows it by the old key.
     */
    public function find(string $key): ?SubtitleSource
    {
        $key = $this->keyNow($key);
        foreach ($this->videos as $video) {
            foreach ($video->sources as $source) {
                if ($source->key() === $key) {
                    return $source;
                }
            }
        }

        return null;
    }

    /** The key a subtitle has now, which is another one when its video was replaced, or the same key. */
    public function keyNow(string $key): string
    {
        return $this->renamed[$key] ?? $key;
    }

    /** The video listed for `$videoId`, which is the one that took its place when it was replaced. */
    public function video(int $videoId): ?VideoSubtitles
    {
        $now = $this->replacedBy[$videoId] ?? $videoId;

        return array_find($this->videos, static fn(VideoSubtitles $video): bool => $video->videoId === $now);
    }

    /**
     * The on-disk key of every subtitle file the folder listings hold, matched or not. A
     * name taken in the scope's folders is found here without a stat per name.
     *
     * @return array<string, true>
     */
    public function listedPathKeys(): array
    {
        $keys = [];
        foreach ($this->videos as $video) {
            foreach ($video->sources as $source) {
                if ($source->isExternal()) {
                    $keys[PathNormalizer::onDiskKey($source->path)] = true;
                }
            }
        }
        foreach ($this->unmatched as $file) {
            $keys[PathNormalizer::onDiskKey($file->path)] = true;
        }

        return $keys;
    }
}
