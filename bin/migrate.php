<?php

declare(strict_types=1);

use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Logging\BootError;
use App\Core\Utils\ResultHandler;
use App\Tasks\System\CompressUpdateBackupsLauncher;

require_once __DIR__ . '/_cli_bootstrap.php';

/**
 * Applies pending schema migrations, out of band from the web tier.
 *
 * Spawned detached by {@see \App\Core\Database\Migration\MigrationRunnerLauncher} so the app
 * serves an honest progress page while the work runs. Under FrankenPHP worker mode a
 * migration inside web boot runs before the process accepts connections, which hangs the
 * user's browser and risks the worker-startup grace kill.
 *
 * The lock is taken here, before anything else. Every gated web request may ask for a
 * runner, so several spawns can race. The first to take {@see MigrationLock} does the
 * migration and the rest exit at once. It is acquired before `cli_boot()` because booting
 * the container opens the database, and the losers would do real work before discovering
 * they had lost.
 *
 * Nothing here calls the migrator directly. `cli_boot()` runs `Bootstrap::initialize()`
 * with `deferMigrations` left false, which only the web tier sets, so this script is an
 * ordinary boot that exists for its side effect. That keeps one migration path in the
 * codebase rather than two that can drift.
 *
 * A migrated database gets its background runner from here. The web boot holds the runner
 * while a migration is pending, because the lease it reads is one of the tables a migration
 * may reshape, and a server that receives no request would otherwise start none.
 *
 * The backup the update made before its first step is compressed by the Compress Update Backups
 * task, which this script queues before it starts the runner, to start once
 * `SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS` have passed, so the person who waited on
 * the update page meets a calm Tabularr. The runner starts the run when that wait ends. This
 * script compresses nothing itself, so it ends once the runner has started, and no work runs
 * after the update page that the Tasks page does not show.
 */

$lock = MigrationLock::atDefaultPath();
if ($lock->isHeldByAnother()) {
    BootError::log('Another migration runner holds the lock; exiting.', 'migrate', 'INFO');
    exit(0);
}

if (!$lock->acquire()) {
    // The lock file could not be opened at all, which is a broken data root rather than
    // contention. It carries on regardless, because refusing to migrate over an
    // unavailable lock file would leave the app gated forever.
    BootError::log('Could not take the migration lock; continuing without it.', 'migrate', 'WARNING');
}

try {
    BootError::log('Starting schema migration.', 'migrate', 'INFO');

    // The migration happens inside this call, via SchemaMigrator::migrate().
    [$bootstrap, $container] = cli_boot([
        'write-log-file' => true,
        'formatting' => false,  // no terminal in a detached process
    ], landsEventsOfAnEarlyEnd: true);

    $snapshot = MigrationState::atDefaultPath()->read();
    if ($snapshot->status->retriesAfterHold() || $snapshot->status === MigrationStatus::Stopped) {
        // Kept separate from the success line below so the exit code and the log agree.
        BootError::log(
            'Migration ' . ($snapshot->status === MigrationStatus::Stopped ? 'STOPPED' : 'FAILED') . ' at ' . $snapshot->stepLabel . ': ' . $snapshot->error,
            'migrate',
            'ERROR',
        );
        $lock->release();
        exit(1);
    }

    // The state file only carries a version when steps actually ran; a fresh database is
    // built directly to current shape without touching it, and "finished at v0" would
    // read as a database stamped to nothing.
    BootError::log(
        $snapshot->currentVersion > 0
            ? 'Schema migration finished at v' . $snapshot->currentVersion . '.'
            : 'Schema migration finished (nothing was pending).',
        'migrate',
        'INFO',
    );
    $lock->release();

    // The runner belongs to the server that started this process, which the launcher named
    // in this process's environment. A refused database gets none, as at the web boot.
    if (!$bootstrap->databaseRefused()) {
        /** @var ResultHandler $resultHandler */
        $resultHandler = $container->get(ResultHandler::class);
        // The backup taken before the first step was copied and checked then, and its compression
        // is queued now, to start once the startup wait ends, which the runner started below sees.
        /** @var CompressUpdateBackupsLauncher $compression */
        $compression = $container->get(CompressUpdateBackupsLauncher::class);
        $compression->queueAfterUpdate()->log($resultHandler, 'migrate');
        /** @var BackgroundSupervisor $backgroundSupervisor */
        $backgroundSupervisor = $container->get(BackgroundSupervisor::class);
        $backgroundSupervisor->ensureRunning(true)->log($resultHandler, 'migrate');
    }
    exit(0);
} catch (Throwable $throwable) {
    // BootError::capture() is the report, because this process is detached and a throw
    // here would otherwise vanish. The lock is released so the next attempt is not
    // blocked, though the OS releases it on exit anyway.
    BootError::capture($throwable, 'migrate');
    $lock->release();
    exit(1);
}
