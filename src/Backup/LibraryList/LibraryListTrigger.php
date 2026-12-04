<?php

declare(strict_types=1);

namespace App\Backup\LibraryList;

/** What started a library list export: the button on Settings, Backups or a database backup. */
enum LibraryListTrigger: string
{
    case Manual = 'manual';
    case Backup = 'backup';
}
