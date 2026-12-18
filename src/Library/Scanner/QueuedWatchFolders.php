<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * The folders waiting scans owed when a running scan read them, the files their watcher's events
 * named there, the number of the last write to those folders the read saw, and each folder's row,
 * which {@see QueuedWatchScans::takeWalked()} ends unless a later write touched it.
 */
final readonly class QueuedWatchFolders
{
    /**
     * @param list<string> $folders
     * @param list<string> $files
     * @param list<OwedFolder> $rows
     */
    public function __construct(
        public array $folders,
        public int   $readSeq,
        public array $files = [],
        public array $rows = [],
    ) {}
}
