<?php

declare(strict_types=1);

namespace App\Library\Contracts;

use App\Core\Models\Result;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;

interface LibraryScannerInterface
{
    /**
     * @param ScanStart $start Who started the scan. A caller that does not know leaves it
     *        automatic, which the bulk-deletion guard judges more strictly.
     * @return Result<mixed>
     */
    public function scan(ScanGates $gates, ScanStart $start = ScanStart::Automatic): Result;
}
