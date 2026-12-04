<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Models\Result;

/**
 * Deletes the task engine's per-file history for files {@see LibraryDataPurger} removes.
 *
 * The purge owns every row that names a purged file, including the task engine's. The
 * interface lives here and the task history implements it, so `App\Library` does not
 * depend on `App\Tasks`.
 */
interface TaskFileHistoryPurge
{
    /**
     * Deletes the processed-file memory of the given files. An empty list deletes nothing.
     *
     * @param int[] $mediaFileIds
     * @return Result<int> Rows deleted.
     */
    public function deleteLastRunByMediaFileIds(array $mediaFileIds): Result;

    /**
     * Deletes the per-file job rows that name the given files. An empty list deletes nothing.
     *
     * @param int[] $mediaFileIds
     * @return Result<int> Rows deleted.
     */
    public function deleteJobFilesByMediaFileIds(array $mediaFileIds): Result;
}
