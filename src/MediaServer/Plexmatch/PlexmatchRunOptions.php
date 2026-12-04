<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** What one run was asked to do. */
final readonly class PlexmatchRunOptions
{
    /**
     * @param bool $saveWatchHistory Whether the run saves what people watched first, and puts it back after.
     * @param bool $refresh Whether Plex is asked to read each changed file.
     * @param string $reason Why the watch history is saved, as its list says it.
     * @param list<string> $titlePaths Every title folder of the run, so one save holds them all.
     */
    public function __construct(
        public bool $saveWatchHistory,
        public bool $refresh,
        public bool $dryRun,
        public string $reason,
        public array $titlePaths,
    ) {}
}
