<?php

declare(strict_types=1);

namespace App\Tasks\System;

/** The three things a backup copy's button can do. */
enum BackupCopyActionKind: string
{
    /** Restore Backup Copy moves the copy into the library. */
    case Restore = 'restore';

    /** Restore Backup Copy brings a rejected output back to Staged Files. */
    case ReturnToStaged = 'return';

    /** Restore File Version makes the copy's version live again. */
    case RestoreVersion = 'version';
}
