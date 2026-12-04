<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * One file of a comparison table: where it sits in its title, its size and dates, and its
 * tracks.
 *
 * A file that holds two episodes carries both entries, and a file the scan has not matched to
 * an episode or a track carries none and no volume. A film's extra names its type, which the
 * table shows in place of a release group. The quality, the streaming service and the edition
 * are the app's own release facts, parsed from the name or edited, and empty where it has none.
 */
final readonly class MediaComparisonFile
{
    /**
     * @param list<array{number: int, name: string}> $entries in the file's own order
     * @param list<MediaComparisonTrack> $tracks the video first, then audio, then subtitles
     * @param string $titleName the title the file belongs to, read for a selection's files only
     * @param string $titleKind that title's kind, such as `series`, read with its name
     * @param string $extra the type of a film's extra, such as `Trailer`, or empty for any other file
     * @param string $quality such as `WEBDL-1080p`
     * @param string $service the streaming service's code in capitals, such as `AMZN`
     * @param string $edition such as `Director's Cut`
     */
    public function __construct(
        public int $id,
        public string $path,
        public string $filename,
        public int $size,
        public int $mtime,
        public ?int $volume,
        public array $entries,
        public string $aired,
        public ?float $duration,
        public ?int $bitrate,
        public string $releaseGroup,
        public array $tracks,
        public string $titleName = '',
        public string $titleKind = '',
        public string $extra = '',
        public string $quality = '',
        public string $service = '',
        public string $edition = '',
    ) {}

    /** @return list<MediaComparisonTrack> */
    public function tracksOf(string $kind): array
    {
        return array_values(array_filter($this->tracks, static fn(MediaComparisonTrack $track): bool => $track->kind === $kind));
    }
}
