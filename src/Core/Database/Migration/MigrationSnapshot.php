<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Utils\CountFormatter;

/**
 * One reading of {@see MigrationState}, saying what the migration was doing when the state was
 * last written.
 *
 * It is a plain value object with no behavior beyond arithmetic on its own fields, because it is
 * read in places that have no container and, during a migration, no usable database: the kernel
 * gate, the status endpoint and the progress page.
 */
final readonly class MigrationSnapshot
{
    public function __construct(
        public MigrationStatus $status,
        /** Schema version the run started from. */
        public int             $fromVersion,
        /** Version the database has reached, which moves as each step is stamped. */
        public int             $currentVersion,
        /** Version the run is working towards, {@see SchemaMigrator::SCHEMA_VERSION}. */
        public int             $targetVersion,
        /** Human description of the step in flight, or the one that failed. */
        public string          $stepLabel = '',
        /** Failure message. Empty unless {@see MigrationStatus::Failed}. */
        public string          $error = '',
        /** Unix time of the write. 0 when no state has ever been recorded. */
        public int             $updatedAt = 0,
        /** The oldest version this release migrates. Recorded with {@see MigrationStatus::TooOld}, 0 otherwise. */
        public int             $oldestVersion = 0,
        /**
         * The backup this update starts from: the one it made before its first step, or the
         * restored backup a restore hands it. '' until there is one, and once the update ends.
         */
        public string          $updateBackup = '',
        /**
         * Whether this run made its own backup before the first schema step, which then counts
         * as step 1, so nine schema steps read "Step 1 of 10" while the backup is made. A run
         * that starts from a restored backup, or from the backup an earlier run of the same
         * update made, has no backup step. The backup is done once `updateBackup` names it.
         */
        public bool            $backupStep = false,
        /**
         * Whether this update made no backup because the data root holds throwaway data, which
         * {@see UpdateBackup::skippedBecause()} says, so the Updating the Database page says that
         * no backup was made rather than naming one.
         */
        public bool            $backupSkipped = false,
        /**
         * How many times this update has started at the step it is on, this try included, which
         * {@see SchemaMigrator} counts so a step that keeps failing stops after
         * {@see \App\Config\SettingsRegistry::MIGRATION_TRIES} tries.
         */
        public int             $tries = 0,
        /**
         * The version of Tabularr that last opened this database before the update, as the database
         * recorded it, so the page of a stopped update can name the version to go back to. '' when
         * the database recorded none.
         */
        public string          $previousVersion = '',
        /**
         * Why the last try at the step this update is on failed, which every later write of the
         * same update keeps until a step finishes, so the update that stops after its tries gives
         * that reason, though each start records the update as running first. '' when no try at
         * this step has failed with a reason.
         */
        public string          $lastTryError = '',
    ) {}

    /** The default reading when no state file exists, meaning nothing has ever migrated here. */
    public static function idle(): self
    {
        return new self(MigrationStatus::Idle, 0, 0, 0);
    }

    /**
     * How far along the run is, from 0 to 100.
     *
     * It is measured in steps, the backup and the schema versions, rather than in elapsed time,
     * because that is the only quantity known in advance. Steps differ widely in cost, with an
     * index build against the largest table next to a one-line ALTER, so this bar advances
     * unevenly. A bar that lies smoothly would be worse than one that jumps.
     */
    public function progressPercent(): int
    {
        $total = $this->targetVersion - $this->fromVersion + ($this->backupStep ? 1 : 0);
        if ($total <= 0) {
            return $this->status === MigrationStatus::Running ? 0 : 100;
        }

        return max(0, min(100, (int) round($this->stepsDone() / $total * 100)));
    }

    /**
     * The steps finished, the backup among them once it is made, for the progress page's
     * headline, as in "Step 3 of 10". It needs both ends to mean anything.
     */
    public function stepsDone(): int
    {
        return max(0, $this->currentVersion - $this->fromVersion) + ($this->backupStep && $this->updateBackup !== '' ? 1 : 0);
    }

    /**
     * The steps of this run, the backup among them when the run makes one. Zero for a database
     * below the floor, from a newer release, or not backed up, because no step runs from there.
     */
    public function stepsTotal(): int
    {
        if ($this->status === MigrationStatus::TooOld || $this->status === MigrationStatus::TooNew || $this->status === MigrationStatus::NotBackedUp) {
            return 0;
        }

        return max(0, $this->targetVersion - $this->fromVersion) + ($this->backupStep ? 1 : 0);
    }

    /**
     * The step a person reads, as in "Step 3 of 10", which the progress line and the failed
     * page both show, or an empty string when the run counts no step.
     */
    public function stepLine(): string
    {
        $total = $this->stepsTotal();

        return $total > 0 ? 'Step ' . CountFormatter::format(min($this->stepsDone() + 1, $total)) . ' of ' . CountFormatter::format($total) : '';
    }

    /** @return array<string, mixed> The wire shape for /migration-status. */
    public function toArray(): array
    {
        return [
            'status'         => $this->status->value,
            'fromVersion'    => $this->fromVersion,
            'currentVersion' => $this->currentVersion,
            'targetVersion'  => $this->targetVersion,
            'stepLabel'      => $this->stepLabel,
            'error'          => $this->error,
            'stepsDone'      => $this->stepsDone(),
            'stepsTotal'     => $this->stepsTotal(),
            'stepLine'       => $this->stepLine(),
            'percent'        => $this->progressPercent(),
            'updatedAt'      => $this->updatedAt,
            'oldestVersion'  => $this->oldestVersion,
            'updateBackup'   => $this->updateBackup,
            'backupStep'     => $this->backupStep,
            'backupSkipped'  => $this->backupSkipped,
            'tries'          => $this->tries,
            'previousVersion' => $this->previousVersion,
            'lastTryError'   => $this->lastTryError,
        ];
    }

    /**
     * The snapshot for a caller that is not signed in, which the gate's status answer and its
     * refusals are. It is {@see toArray()} with the backup named by its file name alone, as the
     * Updating the Database page names it, and without the text of a failure, which can name
     * folders on this computer, and without the version that last opened the database, because
     * where Tabularr keeps its files and which build it runs are not for a visitor to learn. The page shows that text to a visitor who may read it and polls nothing for it.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        $public = $this->toArray();
        $public['updateBackup'] = basename(str_replace('\\', '/', $this->updateBackup));
        // The version a visitor would go back to tells which build ran here, which the page shows
        // only to a visitor who may read the text of a failure.
        unset($public['error'], $public['previousVersion'], $public['lastTryError']);

        return $public;
    }
}
