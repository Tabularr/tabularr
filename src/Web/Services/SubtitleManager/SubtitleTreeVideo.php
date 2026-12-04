<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

/**
 * One video's file row in the Edit Subtitles tree, with its subtitles' rows.
 *
 * `code` is the episode code, such as `S01E04`, or empty for a video that is not an episode.
 * `title` is the episode's name, else the title's name, else the file name without its
 * extension. `detailsRead` is true once the subtitles' text has been read for this row.
 */
final readonly class SubtitleTreeVideo
{
    /** @param list<SubtitleTreeTrack> $tracks */
    public function __construct(
        public int $videoId,
        public string $code,
        public string $title,
        public string $fileName,
        public array $tracks,
        public bool $open,
        public bool $detailsRead,
    ) {}

    /** Whether a read of the text could add anything to the rows. */
    public function hasText(): bool
    {
        foreach ($this->tracks as $track) {
            if (!$track->imageBased) {
                return true;
            }
        }

        return false;
    }

    /** The file row's status, such as `3 subtitles`. */
    public function summary(): string
    {
        $count = count($this->tracks);

        return match ($count) {
            0 => 'No subtitles',
            1 => '1 subtitle',
            default => $count . ' subtitles',
        };
    }
}
