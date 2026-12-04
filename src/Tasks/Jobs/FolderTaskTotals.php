<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * A run's files in each folder of the media table, and how many it has finished and failed.
 *
 * `finished` counts every file the run resolved, the failed ones included. A run too large to
 * total carries no folders, and so does a run that keeps no file list, such as a scan.
 */
final readonly class FolderTaskTotals
{
    /**
     * @param bool $active Whether the run is still queued or working.
     * @param bool $holdsFiles Whether the run's file list names any file.
     * @param array<string, array{total: int, finished: int, failed: int}> $byFolder Keyed by the folder's path.
     */
    public function __construct(
        public string $taskKey,
        public bool   $active,
        public array  $byFolder,
        public bool   $tooLarge,
        public bool   $holdsFiles,
    ) {}

    public static function tooLarge(string $taskKey, bool $active): self
    {
        return new self($taskKey, $active, [], true, true);
    }
}
