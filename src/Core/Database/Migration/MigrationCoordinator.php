<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Config\SettingsRegistry;
use App\Core\Database\PendingSchemaMigration;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * Decides who runs a pending migration, this process or a detached one.
 *
 * The two halves it joins do not know about each other. {@see SchemaMigrator} knows the schema,
 * which version the database is at and what each step does, and nothing about processes.
 * {@see MigrationRunnerLauncher} knows how to start `bin/migrate.php` and nothing about schemas.
 * This is the policy between them, and it exists so {@see \App\Kernel\Bootstrap} expresses the
 * decision in one call rather than orchestrating three collaborators at the composition root.
 */
final class MigrationCoordinator implements PendingSchemaMigration
{
    public function __construct(
        private readonly SchemaMigrator          $migrator,
        private readonly MigrationRunnerLauncher $launcher,
        private readonly MigrationState          $state,
        private readonly LoggerInterface         $logger,
    ) {}

    public function isPending(): bool
    {
        return $this->migrator->isPending();
    }

    /**
     * Announces the migration when nobody has, then starts the process that will perform it.
     *
     * The announcement comes first, and the order is load-bearing, because the kernel gate reads
     * the state file on the next request, so a window in which the runner exists and nothing says
     * so is a window in which the app serves normally against a database that is about to be
     * rewritten underneath it.
     *
     * It announces only when the file does not already say `running`, and that guard is as
     * load-bearing as the order. Every gated request lands here while the detached runner is
     * rewriting the same file with the real progress, its own `fromVersion` and the step it is
     * on. Re-announcing from the web tier resets `fromVersion` to whatever the header reads
     * mid-run, which turns step 4 of 5 back into step 1 of 2 on the page the user is watching. A
     * stale `running` record, left by a runner that died, costs nothing here, because the label
     * is already right and {@see MigrationRunnerLauncher::ensureRunning()} below is what revives
     * it.
     *
     * A launcher failure is logged rather than thrown, and the state is left saying `running`.
     * The app then shows the progress page and each subsequent request retries the spawn, which
     * is right for the usual causes of a transient permissions or process limit, and for a
     * permanent one leaves a page explaining the situation rather than an app serving a schema it
     * does not match.
     */
    public function handOff(string $startsFromBackup = ''): void
    {
        $snapshot = $this->state->read();

        // A recorded failure is a page to hold still on rather than a loop to enter. The gate
        // keeps serving the failure page, and only after the hold does a request trigger the
        // retry by falling through to the announce and spawn below. A restore is no retry, so
        // it is not held.
        // A stopped update waits for a person, who chooses Try Again or goes back to the version
        // they had, so no request starts it.
        if ($startsFromBackup === '' && $snapshot->status === MigrationStatus::Stopped) {
            return;
        }

        if ($startsFromBackup === ''
            && $snapshot->status->retriesAfterHold()
            && (time() - $snapshot->updatedAt) < SettingsRegistry::MIGRATION_FAILED_RETRY_HOLD_SECONDS
        ) {
            return;
        }

        if ($snapshot->status !== MigrationStatus::Running || $startsFromBackup !== '') {
            $this->migrator->announcePending($startsFromBackup !== '' ? $startsFromBackup : $this->carriedBackup($snapshot));
        }

        $launch = $this->launcher->ensureRunning();
        if ($launch->isFailure()) {
            $this->logger->error($launch->getMessage(), LogCategory::forClass(self::class));

            return;
        }

        $this->logger->debug($launch->getMessage(), LogCategory::forClass(self::class));
    }

    /**
     * The backup a failed walk of this update already made, which its retry keeps, so the
     * migrator makes no second one. A walk of another update names none.
     */
    private function carriedBackup(MigrationSnapshot $snapshot): string
    {
        return $snapshot->status === MigrationStatus::Failed && $snapshot->targetVersion === SchemaMigrator::SCHEMA_VERSION
            ? $snapshot->updateBackup
            : '';
    }
}
