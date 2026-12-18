<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFile;
use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFiles;

/** The subtitle files a test says wait in Staged Files, none unless it names some. */
final readonly class WaitingFiles implements WaitingSubtitleFiles
{
    /** @param list<WaitingSubtitleFile> $files */
    public function __construct(private array $files = []) {}

    #[\Override]
    public function forVideos(array $videoIds): array
    {
        $found = [];
        foreach ($this->files as $file) {
            if (in_array($file->videoId, $videoIds, true)) {
                $found[$file->videoId][] = $file;
            }
        }

        return $found;
    }

    #[\Override]
    public function at(string $path): ?WaitingSubtitleFile
    {
        foreach ($this->files as $file) {
            if ($file->path === $path) {
                return $file;
            }
        }

        return null;
    }
}
