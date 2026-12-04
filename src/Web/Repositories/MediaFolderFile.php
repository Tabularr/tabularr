<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * One file of a folder's Files pane, of any type: a video, its subtitles, the artwork or a
 * text file beside it. It carries what the file is on disk, not what it holds.
 */
final readonly class MediaFolderFile
{
    /**
     * @param string $extension lowercase, without the dot, or empty for a file with none
     * @param string $added when the scan first saw the file, as the database stores it
     */
    public function __construct(
        public int $id,
        public string $path,
        public string $filename,
        public string $extension,
        public int $size,
        public int $mtime,
        public string $added,
    ) {}
}
