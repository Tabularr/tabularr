<?php

declare(strict_types=1);

namespace App\Tasks\System\ViewExport;

use App\Core\Models\Result;
use App\Core\Utils\CsvWriter;

/**
 * The rows of a media table view, as the table shows them, for Export Table View as CSV.
 *
 * The task engine sits below the web layer that renders the table, so it asks through this
 * port and the kernel binds the web layer's answer.
 */
interface MediaViewRows
{
    /**
     * Writes the visible column labels and then every file row of the view `$viewQuery`
     * names, in the table's order, a block at a time. The rows are the view's at one moment, and
     * each is written once. `$progress` hears the rows written and the view's total after each
     * block, and the export stops when it answers false.
     *
     * @param \Closure(int, int): bool $progress
     * @return Result<ViewExportCounts>
     */
    public function write(string $viewQuery, CsvWriter $csv, \Closure $progress): Result;
}
