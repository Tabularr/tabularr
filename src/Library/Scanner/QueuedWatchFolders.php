<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * The folders queued watch scans held when a running scan read them, the files their watcher's
 * events named there, and the database's time of that read, which
 * {@see QueuedWatchScans::takeWalked()} compares each job's `updated_at` with.
 */
final readonly class QueuedWatchFolders
{
    /**
     * @param list<string> $folders
     * @param list<string> $files
     */
    public function __construct(
        public array  $folders,
        public string $readAt,
        public array  $files = [],
    ) {}
}
