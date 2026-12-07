<?php

declare(strict_types=1);

namespace App\Library\Contracts;

use App\Core\Models\Result;

/**
 * Whether a library scan runs or waits to run, for work below the task engine that steps aside
 * while one does, such as the subtitle extractions Read New Subtitles starts.
 *
 * The task engine answers it with {@see \App\Tasks\Jobs\ActiveLibraryScans}, because only the
 * engine knows its jobs, and the kernel binds the two.
 */
interface LibraryScanActivity
{
    /** @return Result<bool> */
    public function any(): Result;
}
