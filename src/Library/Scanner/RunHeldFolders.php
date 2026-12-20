<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Models\Result;
use App\Library\ValueObjects\LeftFolder;

/**
 * The folders a running run takes files from or puts files into, which a library scan leaves as they
 * are until the run is done with them. The run writes a folder down before it touches the disk, so a
 * scan that asks after it looked at the disk never takes a half moved folder for a new one, or a
 * moved file for a missing one. See docs/LIBRARY_SCAN_CONTRACT.md "A scan leaves a running move alone".
 */
interface RunHeldFolders
{
    /**
     * The folder at or above `$path` that a running run holds, or null where none does. The folder is
     * then owed a library scan, which Tabularr queues once the run is done with it.
     *
     * @return Result<LeftFolder|null>
     */
    public function leave(string $path): Result;
}
