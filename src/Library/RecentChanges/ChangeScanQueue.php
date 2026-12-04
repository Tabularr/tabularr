<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Core\Models\Result;

/**
 * Queues a plain targeted scan of folders a service changed and the library has not walked,
 * the way the folder watcher queues one, so a running full scan takes it in.
 */
interface ChangeScanQueue
{
    /**
     * The folders of `$folders` a scan may read now. A folder of a library whose first scan has
     * not started is left out, because that scan reads it.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    public function foldersToScan(array $folders): array;

    /**
     * @param list<string> $folders
     * @param array<string, array<string, list<string>>> $feedItemIds every id each media server's change gave a folder, by connection key and then by title folder, which the scan fetches the folder's title by
     * @return Result<int> the queued job, which may be a watch scan that took the folders in
     */
    public function queue(array $folders, array $feedItemIds = []): Result;
}
