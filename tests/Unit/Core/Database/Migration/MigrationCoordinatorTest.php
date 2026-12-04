<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Config\SettingsRegistry;
use App\Core\Database\Migration\MigrationCoordinator;
use App\Core\Database\Migration\MigrationRunnerLauncher;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;

/**
 * The hand-off policy between the web tier and the detached migration runner.
 *
 * Two behaviors here are guards against loops, and both were real before they were
 * guarded. Every gated request re-enters {@see MigrationCoordinator::handOff()}. The
 * page load, its ten-second meta refresh, its two-second poll. So anything handOff does
 * unconditionally, it does *continuously* for the whole gated period:
 *
 *  - Re-announcing over a `running` state rewrote `fromVersion` mid-run, resetting the
 *    runner's "step 4 of 5" to "step 1 of 2" on the page the user was watching.
 *  - Re-announcing over a fresh `failed` state overwrote the failure record the user was
 *    reading and respawned the failing step every few seconds, forever, flapping the gate
 *    between "updating" and "failed".
 */
final class MigrationCoordinatorTest extends TestCase
{
    use AssertsResults;
    private MigrationState $state;

    /** @var MockObject&SchemaMigrator */
    private SchemaMigrator $migrator;

    /** @var MockObject&MigrationRunnerLauncher */
    private MigrationRunnerLauncher $launcher;

    protected function setUp(): void
    {
        $this->state = MigrationStates::temporary();
        $this->migrator = $this->createMock(SchemaMigrator::class);
        $this->launcher = $this->createMock(MigrationRunnerLauncher::class);
    }

    private function coordinator(): MigrationCoordinator
    {
        return new MigrationCoordinator(
            $this->migrator,
            $this->launcher,
            $this->state,
            self::createStub(LoggerInterface::class),
        );
    }

    /** Write a failed record whose age this test controls. MigrationState stamps `time()`. */
    private function writeFailedState(int $ageSeconds): void
    {
        file_put_contents($this->state->path(), json_encode([
            'status'         => 'failed',
            'fromVersion'    => 50,
            'currentVersion' => 52,
            'targetVersion'  => 55,
            'stepLabel'      => 'V53LibraryPathMediaServers',
            'error'          => 'no such column: service',
            'updatedAt'      => time() - $ageSeconds,
        ]));
    }

    public function testAnUnannouncedMigrationIsAnnouncedAndTheRunnerStarted(): void
    {
        $this->migrator->expects(self::once())->method('announcePending');
        $this->launcher->expects(self::once())->method('ensureRunning')
            ->willReturn(Result::success('started'));

        $this->coordinator()->handOff();
    }

    /**
     * The runner maintains the state file with the true fromVersion while it works; a
     * re-announce from the web tier would reset the progress the user is watching.
     */
    public function testARunningStateIsNotReAnnouncedButTheRunnerIsStillEnsured(): void
    {
        self::assertSucceeded($this->state->markStepComplete(50, 53, 55, 'Adding search indexes'));

        $this->migrator->expects(self::never())->method('announcePending');
        // Still ensured: a stale `running` record from a crashed runner must be revived,
        // and the launcher's own lock check is what makes this near-free while one lives.
        $this->launcher->expects(self::once())->method('ensureRunning')
            ->willReturn(Result::success('already active'));

        $this->coordinator()->handOff();
    }

    /**
     * A fresh failure holds still. Without the hold, every page load and meta refresh
     * would overwrite the failure record and re-run the failing step, forever.
     */
    public function testAFreshFailureIsNeitherReAnnouncedNorRetried(): void
    {
        $this->writeFailedState(ageSeconds: 5);

        $this->migrator->expects(self::never())->method('announcePending');
        $this->launcher->expects(self::never())->method('ensureRunning');

        $this->coordinator()->handOff();
    }

    /**
     * After the hold, one request gets to retry, which is also what makes "restart the
     * app after an upgrade" recover on its own, with no restart detection anywhere.
     */
    public function testAFailureOlderThanTheHoldIsRetried(): void
    {
        $this->writeFailedState(ageSeconds: SettingsRegistry::MIGRATION_FAILED_RETRY_HOLD_SECONDS + 5);

        $this->migrator->expects(self::once())->method('announcePending');
        $this->launcher->expects(self::once())->method('ensureRunning')
            ->willReturn(Result::success('started'));

        $this->coordinator()->handOff();
    }
}
