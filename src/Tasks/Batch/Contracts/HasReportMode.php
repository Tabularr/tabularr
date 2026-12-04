<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A task that changes files on some runs and only reports on others, as Repair Unreadable
 * Containers does with Rebuild Unreadable Containers off.
 *
 * A run that only reports leaves no `task_processed_files` memory, so Skip Processed Files never
 * keeps a later run that changes files from a file the report named. A task that only ever
 * reports does not implement it and keeps marking what it checked. TaskReportModeInventoryTest
 * holds the list. See docs/TASK_FILE_REPORTS.md "A run that only reports".
 */
interface HasReportMode
{
    /** Whether this run, with the options it resolved, changes no file and only reports. */
    public function runOnlyReports(): bool;
}
