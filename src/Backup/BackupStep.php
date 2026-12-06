<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * The steps of a backup that take long enough on a large database for its run to say how far it
 * is: the copy, the integrity check of the copy, and the compression. Back Up Database turns each
 * into a share of its progress and a line Backup History shows on the backup's Creating row.
 */
enum BackupStep: string
{
    case Copy = 'copy';
    case Check = 'check';
    case Compress = 'compress';
}
