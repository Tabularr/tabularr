<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

/**
 * What every row waiting for a decision in Staged Files adds up to, which the page's totals, task
 * pills, and run menu show whatever page or filter is open: how many rows wait, the bytes Accept
 * replaces and the bytes of the outputs, how many rows their task was unsure of, and the rows of
 * each task and each run, each in the order its newest row was staged. A row its own run is
 * putting in place right now waits for nobody, so it is in none of them.
 */
final readonly class WaitingRowsSummary
{
    /**
     * @param list<array{taskKey: string, count: int}> $tasks
     * @param list<array{jobId: int, taskKey: string, count: int, stagedAt: string}> $runs each run with its task and its newest row's date
     */
    public function __construct(
        public int   $count = 0,
        public int   $originalBytes = 0,
        public int   $outputBytes = 0,
        public int   $needsLook = 0,
        public array $tasks = [],
        public array $runs = [],
        public int   $addedBytes = 0,
        public int   $replacingRows = 0,
    ) {}
}
