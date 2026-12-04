<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * Reports that the database in front of the caller may be at an older schema, and hands the
 * upgrade off.
 *
 * {@see \App\Core\Database\Migration\MigrationCoordinator} implements it and owns the
 * decision, announcing the migration so the gate closes and then handing the work to a
 * detached runner. This is the two-method port the one caller outside boot needs.
 *
 * That caller is the backup restore. Restoring a backup taken by an older build puts a
 * database at an older `user_version` in front of a process that has already booted, and
 * `SchemaMigrator` runs at boot, so without this the app serves a schema it does not match.
 * {@see \App\Web\Services\MigrationGate} exists to prevent that.
 *
 * It is an interface rather than the concrete class for the reason {@see ReplaceableDatabase}
 * is. It keeps `App\Backup` from depending on the migration internals in
 * `App\Core\Database\Migration`, and it is the seam a restore test needs to assert that an
 * older backup hands off and a current one does not, without standing up a migration runner.
 */
interface PendingSchemaMigration
{
    /** Whether the database is behind the schema this build expects. */
    public function isPending(): bool;

    /**
     * Announces the migration and starts the process that will perform it.
     *
     * It returns at once, because the migration runs detached, so a caller does not assume
     * the schema is current when it returns.
     *
     * @param string $startsFromBackup The backup file the database was just restored from,
     *                                 which is the backup of what the update changes, so the
     *                                 update makes no second copy of it. '' for any other start.
     */
    public function handOff(string $startsFromBackup = ''): void;
}
