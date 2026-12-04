<?php

declare(strict_types=1);

namespace App\Tasks\System\ViewExport;

/** What one export of a media table view wrote. */
final readonly class ViewExportCounts
{
    /**
     * @param int $rows The rows written, the header row not counted.
     * @param int $purged The view's files that were purged from the library before their rows
     *        were read, which the file has no row for.
     */
    public function __construct(public int $rows, public int $purged) {}
}
