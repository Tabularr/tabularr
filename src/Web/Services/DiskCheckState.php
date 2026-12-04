<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * What Check Files on Disk found for a file or a folder, as {@see MediaDiskCheck} answers it
 * and `app/disk-check` reads it. A folder is only ever present or missing.
 */
enum DiskCheckState: string
{
    case Present = 'present';
    case Missing = 'missing';
    case Stale = 'stale';
}
