<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\ValueObjects\ScanWorkload;
use Override;

/**
 * The read of the NFO files the walk found new or changed, priced per file. A walk finds out how
 * many it owes and the read counts them before it reads one, so the step is sized by its own
 * count and the walk gives it nothing.
 */
final class NfoStep extends ScanStep
{
    /**
     * Time in microseconds one NFO file takes to read and write. The lab's first read of a large library's
     * files took 2.7 ms a file over SMB and 0.5 ms on a local disk.
     */
    public const int FILE_COST_MICROSECONDS = 3_000;

    #[Override]
    protected function estimateFrom(ScanWorkload $whole): float
    {
        return 0.0;
    }

    #[Override]
    public function unitSeconds(): float
    {
        return self::seconds(self::FILE_COST_MICROSECONDS);
    }

    #[Override]
    public function goesOverFiles(): bool
    {
        return true;
    }
}
