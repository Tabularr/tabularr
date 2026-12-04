<?php

declare(strict_types=1);

namespace App\Backup;

use App\Core\Utils\Cast;

/**
 * What one restore did: the half of the post-restore report only the restore itself knows,
 * which has to survive until somebody is looking at a page again.
 *
 * A successful restore answers with `HX-Refresh: true`, so the page that asked for it is
 * replaced a moment later, and on the deferred Windows path the whole process is replaced.
 * Either way the response body is gone before it can be read, so the facts are written to
 * a small JSON file under the runtime directory and shown on the next render of Settings,
 * Database. See {@see \App\Backup\RestoreReportService}.
 *
 * The row counts are not in here. They are read from the live database when the report is
 * rendered, which is what lets one report shape serve both restore paths. On the deferred
 * path this object is written before the swap, so a count taken then would describe the
 * database being thrown away. Counting at render time describes the database the user is
 * on.
 */
final readonly class RestoreOutcome
{
    /**
     * @param string $backupName the archive that was restored, as the history table names it
     * @param string $backupTakenAt UTC `Y-m-d H:i:s`, when that backup was written
     * @param string $restoredAt UTC `Y-m-d H:i:s`, when the restore was performed
     * @param string $safetyBackupName the pre-restore snapshot taken first, '' when the
     *        `backups.auto_backup_before_restore` setting is off
     * @param list<string> $schedulesRealigned schedule names pushed forward rather than
     *        allowed to fire the work they "missed" while the backup sat on disk
     * @param list<string> $notes anything the restore could not put back verbatim
     */
    public function __construct(
        public int    $backupId,
        public string $backupName,
        public string $backupTakenAt,
        public string $restoredAt,
        public string $safetyBackupName,
        public array  $schedulesRealigned,
        public bool   $migrating,
        public bool   $deferred,
        public string $configRecoveredPath,
        public array  $notes,
    ) {}

    /**
     * Rebuilds from the stored JSON. Every field carries a default, because the file sits
     * on disk between two runs of the app, and on the deferred path between two builds of
     * it, so a report written by an older version still renders rather than blanking the
     * dialog.
     *
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            backupId           : Cast::toInt($payload['backup_id'] ?? 0),
            backupName         : Cast::toString($payload['backup_name'] ?? ''),
            backupTakenAt      : Cast::toString($payload['backup_taken_at'] ?? ''),
            restoredAt         : Cast::toString($payload['restored_at'] ?? ''),
            safetyBackupName   : Cast::toString($payload['safety_backup_name'] ?? ''),
            schedulesRealigned : Cast::toTrimmedNonEmptyStringList($payload['schedules_realigned'] ?? null),
            migrating          : (bool) ($payload['migrating'] ?? false),
            deferred           : (bool) ($payload['deferred'] ?? false),
            configRecoveredPath: Cast::toString($payload['config_recovered_path'] ?? ''),
            notes              : Cast::toTrimmedNonEmptyStringList($payload['notes'] ?? null),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'backup_id'             => $this->backupId,
            'backup_name'           => $this->backupName,
            'backup_taken_at'       => $this->backupTakenAt,
            'restored_at'           => $this->restoredAt,
            'safety_backup_name'    => $this->safetyBackupName,
            'schedules_realigned'   => $this->schedulesRealigned,
            'migrating'             => $this->migrating,
            'deferred'              => $this->deferred,
            'config_recovered_path' => $this->configRecoveredPath,
            'notes'                 => $this->notes,
        ];
    }

    /**
     * The same outcome once the deferred swap has landed, carrying the work that could only
     * be done on the far side of it.
     *
     * `deferred` is cleared here and only here. The parked copy is written before the
     * swap, so it says "staged, applied at the next start". By the time this is called the
     * database is in place, and a dialog still saying that would ask the user to wait for a
     * restart that has happened. Everything else this adds, the schedules pushed forward
     * and the notes from applying the backup's settings, is work that has no live database
     * to run against until now.
     *
     * @param list<string> $schedulesRealigned
     * @param list<string> $notes appended to the ones already recorded
     */
    public function landedWith(array $schedulesRealigned, array $notes): self
    {
        return new self(
            $this->backupId,
            $this->backupName,
            $this->backupTakenAt,
            $this->restoredAt,
            $this->safetyBackupName,
            $schedulesRealigned,
            $this->migrating,
            false,
            $this->configRecoveredPath,
            array_values([...$this->notes, ...$notes]),
        );
    }

}
