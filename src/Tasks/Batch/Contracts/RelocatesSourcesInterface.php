<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor whose items can be at another path than the one their library row holds, because
 * an earlier item of the run moved them or a stopped run left them there.
 *
 * Renaming a folder link moves every file below it at once, so a later item's path is gone
 * before that item runs. A split or a join whose install stopped after the original went to the
 * trash leaves the original's row at a path that holds nothing, and Accept finishes that install.
 * {@see \App\Tasks\Batch\Processors\BatchFileDiscoverer} keeps a named file that is not at its
 * path when this processor says where it is, the launch does not trade its path for another
 * live file of the same item, and {@see \App\Tasks\Batch\Processors\BatchItemProcessor} checks
 * the file where it is now instead of skipping it as not found. The item keeps its original path,
 * which is the path its library row holds, so the run's result is booked on that row.
 */
interface RelocatesSourcesInterface
{
    /** Where `$path` is now, when an earlier item of this run or a stopped run moved it, or null when nothing did. */
    public function relocatedSource(string $path): ?string;
}
