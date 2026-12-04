<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use Tests\Support\Temp\TemporaryDirectory;

/**
 * Throwaway {@see MigrationState} files for tests that run a migration.
 *
 * It is a safety rail rather than a convenience. {@see MigrationState::atDefaultPath()} resolves
 * under the real data root, and a test that migrates a temp database would otherwise write the
 * live installation's state file. A suite interrupted between `markRunning()` and
 * `markComplete()` leaves `status: running` behind, and the next real boot serves every request
 * the "Updating the database" gate for a migration that is not happening and will never finish.
 *
 * Each call gets its own directory, which {@see TemporaryDirectory} removes at shutdown.
 * A directory rather than a bare file, because {@see MigrationLock} keeps a handle on the
 * lock it holds and a sidecar beside a file is invisible to a teardown that names the file.
 */
final class MigrationStates
{
    public static function temporary(): MigrationState
    {
        return new MigrationState(TemporaryDirectory::create('migration-state') . '/state.json');
    }

    /**
     * A throwaway migration lock, for the same reason as the state file.
     *
     * The real one lives under the data root and serializes every process that could migrate. A
     * suite that used it would have its tests queue behind each other for no benefit, and behind
     * a genuine migration if one were ever running on the machine.
     */
    public static function temporaryLock(): MigrationLock
    {
        return new MigrationLock(TemporaryDirectory::create('migration-lock') . '/migration.lock');
    }
}
