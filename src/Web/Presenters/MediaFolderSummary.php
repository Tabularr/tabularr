<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Repositories\MediaComparisonFile;

/**
 * What a title folder or a season folder holds, for the band and the Overview when the panel
 * shows a folder rather than a file: how many files, their size and runtime together, the
 * episodes' air dates, and the video and default audio most files share.
 *
 * A folder whose files all fall in one volume is that volume's folder, such as Season 01, and
 * carries its number, so the band can show `S01` and the Overview a season block. The media
 * files are `fileCount`, and `allFileCount` counts the subtitles, artwork and text beside them
 * too, as the Files pane lists them, or is 0 when it was not read.
 */
final readonly class MediaFolderSummary
{
    public function __construct(
        public string $path,
        public int $fileCount,
        public int $size,
        public float $duration,
        public ?int $volume,
        public string $airedFrom,
        public string $airedTo,
        public string $video,
        public string $audio,
        public string $volumeName = '',
        public string $volumeSummary = '',
        public int $allFileCount = 0,
    ) {}

    /** @param list<MediaComparisonFile> $files */
    public static function fromFiles(string $path, array $files): self
    {
        $size = 0;
        $duration = 0.0;
        $volumes = [];
        $aired = [];
        $videos = [];
        $audios = [];
        foreach ($files as $file) {
            $size += $file->size;
            $duration += $file->duration ?? 0.0;
            $volumes[$file->volume === null ? 'none' : (string) $file->volume] = $file->volume;
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $file->aired, $match) === 1) {
                $aired[] = $match[0];
            }
            $videos[] = MediaComparisonTable::videoLabel($file);
            // The usual audio leaves out the other tracks' count, so `EN EAC3 5.1 +1` and the
            // same track alone read as one.
            $audios[] = (string) preg_replace('/ \+\d+$/', '', MediaComparisonTable::audioLabel($file));
        }
        sort($aired);

        return new self(
            path: $path,
            fileCount: count($files),
            size: $size,
            duration: $duration,
            volume: count($volumes) === 1 ? array_values($volumes)[0] : null,
            airedFrom: $aired[0] ?? '',
            airedTo: $aired === [] ? '' : $aired[count($aired) - 1],
            video: self::mostCommon($videos),
            audio: self::mostCommon($audios),
        );
    }

    /** The same summary with the volume's own name and summary from a media server. */
    public function withVolumeText(string $name, string $summary): self
    {
        return new self(
            $this->path,
            $this->fileCount,
            $this->size,
            $this->duration,
            $this->volume,
            $this->airedFrom,
            $this->airedTo,
            $this->video,
            $this->audio,
            $name,
            $summary,
            $this->allFileCount,
        );
    }

    /** The same summary with the count of every file under the folder, of any type. */
    public function withAllFileCount(int $count): self
    {
        return new self(
            $this->path,
            $this->fileCount,
            $this->size,
            $this->duration,
            $this->volume,
            $this->airedFrom,
            $this->airedTo,
            $this->video,
            $this->audio,
            $this->volumeName,
            $this->volumeSummary,
            $count,
        );
    }

    /** @param list<string> $values */
    private static function mostCommon(array $values): string
    {
        $values = array_values(array_filter($values, static fn(string $value): bool => $value !== ''));
        if ($values === []) {
            return '';
        }
        $counts = array_count_values($values);
        arsort($counts);

        return (string) array_key_first($counts);
    }
}
