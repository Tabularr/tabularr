<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * The `status` of a `system_backups` row.
 *
 * A run writes its row at `creating` and sets `created` once its file is whole and checked.
 * {@see StoppedBackups} sets `stopped` on a row whose run is gone and whose file is not a whole,
 * checked backup. Only a `created` row is restored.
 */
enum BackupStatus: string
{
    case Creating = 'creating';
    case Created = 'created';
    case Stopped = 'stopped';

    /** The name Backup History shows. */
    public function label(): string
    {
        return match ($this) {
            self::Creating => 'Creating',
            self::Created => 'Created',
            self::Stopped => 'Stopped',
        };
    }
}
