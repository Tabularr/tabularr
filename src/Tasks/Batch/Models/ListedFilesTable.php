<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Core\Models\Result;

/**
 * The working table a run that works a page of titles at a time lists its files in
 * ({@see \App\Tasks\Batch\Processors\RunList}), as the listener that writes the run's list of
 * files for the Task Monitor sees it: each file at its place in the run's order in
 * `temp.run_list`, its season or title row in `temp.run_unit_of`, and its library ID in
 * `temp.run_ids` once {@see resolveIds()} found it. The temporary tables live on the connection
 * of the main database, which the run's own list in `runtime` shares, so the list is written
 * from them in SQL and no file passes through PHP.
 */
interface ListedFilesTable
{
    /**
     * Finds the library ID of each listed file after place `$afterSeq` up to place `$lastSeq`, as
     * the run's list names a file by it, and keeps it in `temp.run_ids`.
     *
     * @return Result<null>
     */
    public function resolveIds(int $afterSeq, int $lastSeq): Result;
}
