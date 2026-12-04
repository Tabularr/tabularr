<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** One file a media manager tracks for a title, with the audio languages it records for it. */
final readonly class MediaManagerLanguageFile
{
    /**
     * @param int $fileId The media manager's id for the file.
     * @param string $path The file's path as the media manager reports it, empty when it reports none.
     * @param string $relativePath The path under the title folder, empty when it reports none.
     * @param list<string> $languages ISO 639-1 codes, each once, in the media manager's order.
     */
    public function __construct(
        public int    $fileId,
        public string $path,
        public string $relativePath,
        public array  $languages,
    ) {}
}
