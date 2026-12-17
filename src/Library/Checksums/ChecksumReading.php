<?php

declare(strict_types=1);

namespace App\Library\Checksums;

/**
 * What one whole read of a file gave: its checksum, and the size and modified time the file had
 * when the read began. `changedWhileRead` is true when the size or the modified time was another
 * after the read, or the read ended at another length, because something wrote to the file
 * meanwhile, so the checksum describes no one version of it.
 */
final readonly class ChecksumReading
{
    public function __construct(
        public string $kind,
        public string $checksum,
        public int    $fileSize,
        public int    $fileMtime,
        public bool   $changedWhileRead = false,
    ) {}
}
