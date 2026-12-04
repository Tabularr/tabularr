<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Models\Result;

/**
 * The folders that queued watch scans hold, which a running library scan walks and then takes.
 *
 * The read changes no job, and the take runs once the walk has returned, so a folder the scan
 * could not open, a cancel and a crash all leave the watch scan queued with its folders. The
 * interface lives beside the scanner and the task engine implements it, so `App\Library` does
 * not depend on `App\Tasks`. See {@see ScanChangeAbsorber}.
 */
interface QueuedWatchScans
{
    /**
     * The folders inside `$roots` that queued watch scans hold, or every folder when `$roots`
     * is empty. No job changes. The time of the read is kept for the running scan `$byJobId`,
     * so the task list shows as taken in only the jobs its take will end.
     *
     * @param list<string> $roots
     * @return Result<QueuedWatchFolders>
     */
    public function foldersWithin(array $roots, int $byJobId): Result;

    /**
     * Takes every folder inside one of `$walked` out of each queued watch scan unchanged since
     * `$read`. A job left with none ends, its line naming `$byJobId`. A job the watcher changed
     * meanwhile keeps every folder, because its change may postdate the walk.
     *
     * @param list<string> $walked
     * @return Result<int> The number of jobs that ended.
     */
    public function takeWalked(QueuedWatchFolders $read, array $walked, int $byJobId): Result;
}
