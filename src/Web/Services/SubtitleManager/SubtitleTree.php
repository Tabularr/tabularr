<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\CountFormatter;

/**
 * Everything the Edit Subtitles tree renders for one scope.
 *
 * `unmatched` lists the subtitle files in the scope's folders that no video claims, with the
 * reason. `unlistedFolders` are folders the app could not list, whose external files come
 * from the library index and may be out of date. `truncated` is true when the scope held
 * more than `limit` videos. `openedIds` are the rows of the subtitle files the modal was
 * opened on, which it selects, and it previews the first of them.
 */
final readonly class SubtitleTree
{
    /**
     * @param list<SubtitleTreeVideo> $videos
     * @param list<array{fileName: string, reason: string, opened: bool}> $unmatched
     * @param list<string> $unlistedFolders
     * @param array<string, string> $languages code to name, in the order the filter lists them
     * @param list<string> $openedIds
     */
    public function __construct(
        public array $videos,
        public array $unmatched,
        public array $unlistedFolders,
        public bool $truncated,
        public int $limit,
        public array $languages,
        public array $openedIds = [],
    ) {}

    /**
     * The same tree, opened on these rows, as Review opens on every subtitle it named. The first
     * row is the one the dialog previews.
     *
     * @param list<string> $openedIds
     */
    public function withOpenedIds(array $openedIds): self
    {
        return new self($this->videos, $this->unmatched, $this->unlistedFolders, $this->truncated, $this->limit, $this->languages, $openedIds);
    }

    /**
     * How many subtitles each kind filter covers. An image-based one counts twice, under where
     * it is and under `image_based`.
     *
     * @return array{external: int, embedded: int, image_based: int}
     */
    public function kindCounts(): array
    {
        $counts = ['external' => 0, 'embedded' => 0, 'image_based' => 0];
        foreach ($this->videos as $video) {
            foreach ($video->tracks as $track) {
                $counts[$track->external ? 'external' : 'embedded']++;
                $counts['image_based'] += $track->imageBased ? 1 : 0;
            }
        }

        return $counts;
    }

    public function sourceCount(): int
    {
        return array_sum(array_map(static fn(SubtitleTreeVideo $video): int => count($video->tracks), $this->videos));
    }

    /** The header's count, such as `8 files, 37 subtitles`. */
    public function summary(): string
    {
        $files = count($this->videos);
        $sources = $this->sourceCount();

        return CountFormatter::withNoun($files, 'file', 'files') . ', ' . CountFormatter::withNoun($sources, 'subtitle', 'subtitles');
    }
}
