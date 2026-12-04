<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Models\Result;

/**
 * Queues the run that asks Sonarr, Radarr or Lidarr to rescan titles and then reads them again.
 *
 * `App\Tasks` implements it, because the rescan and the read that follows it are a task.
 */
interface MediaManagerRescanRequest
{
    /**
     * Queues one rescan of `$titlePaths` in the media managers that hold them.
     *
     * @param list<string> $titlePaths
     * @return Result<mixed>
     */
    public function queueRescan(array $titlePaths): Result;

    /**
     * The first path at or below `$titlePath` that the file use check finds in use, folders
     * included, or null when none is. A file still arriving there is one a rescan would record
     * partly copied.
     */
    public function firstInUse(string $titlePath): ?string;
}
