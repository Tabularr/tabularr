<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

/**
 * Which rows waiting in Staged Files a page holds: those of one task, or those their task was
 * unsure of, those of one run, and those whose original or output file names hold the search.
 * An empty task, a run of 0, and an empty search narrow nothing.
 */
final readonly class WaitingRowsFilter
{
    /**
     * @param string $taskKey the task's key, empty for every task
     * @param bool $needsLook whether only the rows their task was unsure of are wanted
     * @param string $search lowercased text the file names hold, empty for every row
     */
    public function __construct(
        public string $taskKey = '',
        public bool   $needsLook = false,
        public int    $jobId = 0,
        public string $search = '',
    ) {}
}
