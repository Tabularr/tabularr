<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Models\Result;

/**
 * The folders that waiting plain scans owe, which a running library scan walks and then takes.
 *
 * The read changes no folder, and the take runs once the walk has returned, so a folder the scan
 * could not open, a cancel, and a crash all leave the folder owed to its waiting scan. The
 * interface lives beside the scanner and the task engine implements it, so `App\Library` does
 * not depend on `App\Tasks`. See {@see ScanChangeAbsorber}.
 */
interface QueuedWatchScans
{
    /**
     * The folders inside `$roots` that waiting plain scans owe, or every folder when `$roots` is
     * empty. No folder changes. The number of the last write the read saw is kept on the running
     * scan `$byJobId`, so the task list shows as taken in only the scans its take will end.
     *
     * @param list<string> $roots
     * @return Result<QueuedWatchFolders>
     */
    public function foldersWithin(array $roots, int $byJobId): Result;

    /**
     * Ends every folder of `$read` inside one of `$walked` that no write touched since the read. A
     * waiting scan left with none ends, its line naming `$byJobId`. A folder asked for again
     * meanwhile stays owed, because the change may have come after the walk passed it.
     *
     * @param list<string> $walked
     * @return Result<int> The number of jobs that ended.
     */
    public function takeWalked(QueuedWatchFolders $read, array $walked, int $byJobId): Result;
}
