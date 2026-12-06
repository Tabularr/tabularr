<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\SettingsRegistry;

/**
 * How a backup that did not finish ended, which Backup History shows for a day on its row.
 *
 * A backup a person stopped, one that stopped when Tabularr stopped, and one that failed each
 * keep their `system_backups` row with the status `stopped` or `failed`, and the row's
 * `metadata_json` says why under {@see REASON} and when under {@see ENDED_AT}, rather than in
 * columns of their own. Neither kind has a file, because a run removes its partial copy when it
 * ends, so Backup History shows the row with no Download or Restore button, retention never
 * counts it, and {@see StoppedBackups} removes it once {@see SettingsRegistry::ENDED_BACKUP_ROW_SECONDS}
 * have passed.
 */
final class BackupEnd
{
    /** The metadata key of the job that ran the backup, which tells a person's stop from Tabularr's. */
    public const string JOB_ID = 'job_id';

    /** The metadata key of the reason, {@see BY_PERSON}, {@see BY_TABULARR}, or a failure's sentence. */
    public const string REASON = 'end_reason';

    /** The metadata key of when the backup ended, as `Y-m-d H:i:s` in UTC. */
    public const string ENDED_AT = 'ended_at';

    /** The reason of a backup a person stopped from the task monitor or the Task Dashboard. */
    public const string BY_PERSON = 'Stopped by a person';

    /** The reason of a backup that stopped because Tabularr stopped, as for a restart or an update. */
    public const string BY_TABULARR = 'Stopped when Tabularr stopped';

    /** The reason of a failed backup whose failure says nothing a person can act on. */
    public const string COPY_FAILED = 'Tabularr could not copy the database.';

    /** The reason of a backup whose copy or move ran out of space. */
    public const string DISK_FULL = 'The disk was full.';

    private function __construct() {}

    /**
     * The reason Backup History shows for a row that ended without a backup, or '' for any other
     * row. A stopped row from before the reason was kept reads as stopped by Tabularr.
     */
    public static function reason(SystemBackup $backup): string
    {
        if ($backup->status !== BackupStatus::Stopped->value && $backup->status !== BackupStatus::Failed->value) {
            return '';
        }
        $reason = $backup->metadata[self::REASON] ?? '';
        if (is_string($reason) && trim($reason) !== '') {
            return trim($reason);
        }

        return $backup->status === BackupStatus::Stopped->value ? self::BY_TABULARR : self::COPY_FAILED;
    }

    /** Whether a failure's text says that the disk ran out of space. */
    public static function saysDiskFull(string $failure): bool
    {
        return preg_match('/\b(disk is full|database or disk is full|no space left|not enough space|disk full)\b/i', $failure) === 1;
    }
}
