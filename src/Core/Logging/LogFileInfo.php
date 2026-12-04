<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * One entry of a log-directory listing, which is what the Settings, Logs page shows per
 * file.
 *
 * `$isArchive` and `$isCompressed` carry {@see LogArchive}'s classification. A live `.log`
 * is never an archive, and only an archive can be compressed. The name is a bare basename,
 * because the log directory is flat, and it is what the viewer and download endpoints
 * address a file by.
 */
final readonly class LogFileInfo
{
    public function __construct(
        public string $name,
        public string $path,
        public int    $sizeBytes,
        public int    $mtime,
        public bool   $isArchive,
        public bool   $isCompressed,
    ) {}
}
