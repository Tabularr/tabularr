<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * The `status` of a `system_backups` row.
 *
 * A run writes its row at `creating` and sets `created` once its file is whole and checked, or
 * `failed` when its copy, its check, or its move into the backup folder fails.
 * {@see StoppedBackups} sets `stopped` on a row whose run is gone and whose file is not a whole,
 * checked backup. Only a `created` row is restored, and a `stopped` or `failed` row stays in
 * Backup History for a day with its reason, which {@see BackupEnd} keeps.
 */
enum BackupStatus: string
{
    case Creating = 'creating';
    case Created = 'created';
    case Stopped = 'stopped';
    case Failed = 'failed';

    /** The name Backup History shows. */
    public function label(): string
    {
        return match ($this) {
            self::Creating => 'Creating',
            self::Created => 'Created',
            self::Stopped => 'Stopped',
            self::Failed => 'Failed',
        };
    }

    /** Whether the row is one of a backup that ended without a file, which Backup History shows for a day. */
    public function endedWithoutBackup(): bool
    {
        return $this === self::Stopped || $this === self::Failed;
    }
}
