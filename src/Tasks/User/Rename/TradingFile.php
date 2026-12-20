<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Library\Rename\SidecarMove;

/** One file of a run that trades names with others of the run, and what the run writes down about it. */
final readonly class TradingFile
{
    /**
     * @param list<SidecarMove> $sidecars The subtitles, the other files, and the folders that go with it.
     * @param int $itemId The library's item of the file, where the rename changes its episode number.
     * @param array<string, string> $lines What the app's `.plexmatch` says now of files the rename gives other numbers.
     * @param string $along The path of the video the file goes with as one of the files beside it, or '' for a file of the ring.
     */
    public function __construct(
        public string $path,
        public string $newPath,
        public array $sidecars,
        public int $mediaFileId,
        public int $itemId = 0,
        public array $lines = [],
        public string $along = '',
    ) {}
}
