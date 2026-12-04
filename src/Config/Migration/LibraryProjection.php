<?php

declare(strict_types=1);

namespace App\Config\Migration;

use App\Core\Models\Result;

/**
 * Writes config.json's libraries into the database tables that project them.
 *
 * A config.json migration that changes a library path calls it, so the tables follow the
 * file the way they do after a library save.
 * {@see \App\Library\Services\LibraryConfigSyncService} implements it, and the kernel
 * binds it.
 */
interface LibraryProjection
{
    /** @return Result<mixed> */
    public function projectLibrariesFromConfig(): Result;
}
