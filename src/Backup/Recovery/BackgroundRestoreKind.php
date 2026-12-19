<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

/**
 * Which page started a restore that runs in the background: the page of data from a newer
 * version, which {@see NewerDataRestore} restores for, or the page of a database that does not
 * open, which {@see DatabaseRecovery} restores for.
 */
enum BackgroundRestoreKind: string
{
    case Offer = 'offer';

    case Recovery = 'recovery';
}
