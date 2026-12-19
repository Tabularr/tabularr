<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The migration's state, kept in a file rather than a row.
 *
 * That is the design decision worth pinning: everything that reads this. The kernel gate,
 * the status endpoint, the progress page. Needs an answer at the exact moment the
 * database cannot give one, because it is mid-migration or half-applied. A `migrations`
 * table would have to be read through the very connection whose schema is changing.
 */
final class MigrationStateTest extends TestCase
{
    use AssertsResults;
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;
    use CreatesTemporaryDirectories;

    private string $path = '';

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('migration-state-test') . '/migration-state-test.json';
    }

    private function state(): MigrationState
    {
        return new MigrationState($this->path);
    }

    public function testUnencodableStateReturnsFailureWithoutWriting(): void
    {
        $result = $this->state()->markRunning(50, 55, "Invalid\xFF");
        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::InvalidJsonFailure, $result->getSubtype());
        self::assertFileDoesNotExist($this->path);
    }

    public function testNoFileMeansNothingHasEverMigratedHere(): void
    {
        $snapshot = $this->state()->read();

        self::assertSame(MigrationStatus::Idle, $snapshot->status);
        self::assertFalse($snapshot->status->blocksRequests());
    }

    public function testRunningIsReadBackWithItsVersionsAndStep(): void
    {
        self::assertSucceeded($this->state()->markRunning(50, 55, 'Adding mediaserver service indexes'));

        $snapshot = $this->state()->read();

        self::assertSame(MigrationStatus::Running, $snapshot->status);
        self::assertSame(50, $snapshot->fromVersion);
        self::assertSame(50, $snapshot->currentVersion);
        self::assertSame(55, $snapshot->targetVersion);
        self::assertSame('Adding mediaserver service indexes', $snapshot->stepLabel);
        self::assertTrue($snapshot->status->blocksRequests());
    }

    public function testFailureCarriesTheStepAndTheMessage(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'V53LibraryPathMediaServers', 'no such column: service'));

        $snapshot = $this->state()->read();

        self::assertSame(MigrationStatus::Failed, $snapshot->status);
        self::assertSame(52, $snapshot->currentVersion);
        self::assertSame('V53LibraryPathMediaServers', $snapshot->stepLabel);
        self::assertStringContainsString('no such column', $snapshot->error);
        self::assertTrue($snapshot->status->blocksRequests());
    }

    /** A database below the floor is read back with the floor it missed, and no step to run. */
    public function testTooOldCarriesTheOldestVersionAndNoStep(): void
    {
        self::assertSucceeded($this->state()->markTooOld(80, 81, 123));

        $snapshot = $this->state()->read();

        self::assertSame(MigrationStatus::TooOld, $snapshot->status);
        self::assertSame([80, 80, 123, 81], [$snapshot->fromVersion, $snapshot->currentVersion, $snapshot->targetVersion, $snapshot->oldestVersion]);
        self::assertSame(['', '', 0, 0], [$snapshot->stepLabel, $snapshot->error, $snapshot->stepsDone(), $snapshot->stepsTotal()]);
        self::assertTrue($snapshot->status->blocksRequests());
        self::assertTrue($snapshot->status->needsAction());
        self::assertSame(81, $snapshot->toArray()['oldestVersion']);
    }

    /**
     * Only a failed step, an update that stopped after its tries, a database below the floor, one
     * from a newer release, and an update whose backup could not be made wait for a person.
     */
    public function testOnlyFailedStoppedTooOldTooNewAndNotBackedUpNeedAction(): void
    {
        $needsAction = [];
        foreach (MigrationStatus::cases() as $status) {
            $needsAction[$status->value] = $status->needsAction();
        }

        self::assertSame(['idle' => false, 'running' => false, 'failed' => true, 'too_old' => true, 'too_new' => true, 'not_backed_up' => true, 'stopped' => true], $needsAction);
    }

    /**
     * Completion is written, not deleted, so "finished" stays distinguishable from
     * "never ran". The progress page needs that transition to know when to reload.
     */
    public function testCompletionClearsTheBlockButLeavesARecord(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error'));
        self::assertSucceeded($this->state()->markComplete(55));

        $snapshot = $this->state()->read();

        self::assertSame(MigrationStatus::Idle, $snapshot->status);
        self::assertFalse($snapshot->status->blocksRequests());
        self::assertSame(55, $snapshot->currentVersion);
        self::assertFileExists($this->path);
    }

    /**
     * A corrupted state file must not become an outage. Refusing to serve because a
     * diagnostic got truncated would be a worse failure than the one it describes.
     */
    public function testUnreadableContentDegradesToIdleRatherThanBlocking(): void
    {
        file_put_contents($this->path, '{ this is not json');

        self::assertSame(MigrationStatus::Idle, $this->state()->read()->status);
    }

    public function testAnUnknownStatusValueIsTreatedAsIdle(): void
    {
        file_put_contents($this->path, json_encode(['status' => 'exploded']));

        self::assertSame(MigrationStatus::Idle, $this->state()->read()->status);
    }

    /** Progress is measured in schema versions. The only quantity known up front. */
    public function testProgressIsCountedInSchemaVersions(): void
    {
        self::assertSucceeded($this->state()->markStepComplete(50, 52, 55, 'next step'));

        $snapshot = $this->state()->read();

        self::assertSame(2, $snapshot->stepsDone());
        self::assertSame(5, $snapshot->stepsTotal());
        self::assertSame(40, $snapshot->progressPercent());
    }

    /**
     * An update that makes its own backup counts it as step 1, so nine schema steps read "Step 1
     * of 10" while the backup is made, "Step 2 of 10" for the first schema step, and a step that
     * failed names the number the progress line showed for it.
     */
    public function testTheBackupIsTheFirstStepOfAnUpdateThatMakesOne(): void
    {
        $lines = [];
        self::assertSucceeded($this->state()->markRunning(246, 255, 'Backing up the database before the update', '', true));
        $lines[] = $this->state()->read()->stepLine();
        self::assertSucceeded($this->state()->markRunning(246, 255, 'the first schema step', '/backups/pre_update.db.gz', true));
        $lines[] = $this->state()->read()->stepLine();
        self::assertSucceeded($this->state()->markStepComplete(246, 247, 255, 'the second schema step', '/backups/pre_update.db.gz', true));
        $lines[] = $this->state()->read()->stepLine();
        self::assertSucceeded($this->state()->markFailed(246, 247, 255, 'the second schema step', 'locked', '/backups/pre_update.db.gz', true));
        $failed = $this->state()->read();
        $lines[] = $failed->stepLine();

        self::assertSame(['Step 1 of 10', 'Step 2 of 10', 'Step 3 of 10', 'Step 3 of 10'], $lines);
        self::assertSame(20, $failed->progressPercent(), 'The backup and one schema step of ten are done.');
        self::assertSame('Step 3 of 10', $failed->toArray()['stepLine'], 'The polling page reads the same line.');
    }

    /**
     * Every try of one update counts its steps from the schema version the update started at, so
     * a step keeps the number its first try gave it while it is tried again, when the update
     * stops, and after Try Again. The writes are the ones the migrator makes: the web tier's
     * announcement with no tries, each try's start with its count of tries, and its failure.
     */
    public function testEveryTryOfAnUpdateCountsFromTheVersionTheUpdateStartedAt(): void
    {
        $backup = '/backups/pre_update_v0.2.0_from_v323.db';
        $label = 'Giving each file its own line of versions';
        $lines = [];

        self::assertSucceeded($this->state()->markRunning(323, 359, 'Backing up the database before the update', '', true, false, 1, '0.1.0'));
        self::assertSucceeded($this->state()->markStepComplete(323, 355, 359, $label, $backup, true));
        self::assertSucceeded($this->state()->markFailed(323, 355, 359, $label, 'locked', $backup, true));
        $lines['first try failed'] = $this->state()->read()->stepLine();

        self::assertSucceeded($this->state()->markRunning(355, 359, $label, $backup, true));
        $lines['announced again'] = $this->state()->read()->stepLine();
        self::assertSucceeded($this->state()->markRunning(355, 359, $label, $backup, true, false, 2, '0.1.0'));
        $lines['tried again'] = $this->state()->read()->stepLine();
        self::assertSucceeded($this->state()->markFailed(355, 355, 359, $label, 'locked', $backup, true));
        self::assertSucceeded($this->state()->markStopped($this->state()->read(), 'locked'));
        $stopped = $this->state()->read();
        $lines['stopped'] = $stopped->stepLine();

        self::assertTrue($this->state()->tryAgain());
        self::assertSucceeded($this->state()->markRunning(355, 359, $label, $backup, true, false, 1, '0.1.0'));
        $lines['after Try Again'] = $this->state()->read()->stepLine();
        self::assertSucceeded($this->state()->markStepComplete(355, 356, 359, 'the next step', $backup, true));
        $lines['next step'] = $this->state()->read()->stepLine();

        self::assertSame([
            'first try failed' => 'Step 34 of 37',
            'announced again'  => 'Step 34 of 37',
            'tried again'      => 'Step 34 of 37',
            'stopped'          => 'Step 34 of 37',
            'after Try Again'  => 'Step 34 of 37',
            'next step'        => 'Step 35 of 37',
        ], $lines);
        self::assertSame(323, $stopped->fromVersion, 'The stopped page names the schema the update started at.');
    }

    /** A restore starts an update of its own, which counts from the version it restored. */
    public function testARestoreCountsFromTheVersionItRestored(): void
    {
        self::assertSucceeded($this->state()->markFailed(323, 355, 359, 'a step', 'locked', '/backups/pre_update.db', true));
        self::assertSucceeded($this->state()->startFromRestoredBackup(340, 359, '/backups/scheduled.db'));
        self::assertSucceeded($this->state()->markRunning(340, 359, 'a step', '/backups/scheduled.db', false, false, 1, '0.1.0'));

        self::assertSame('Step 1 of 19', $this->state()->read()->stepLine());
    }

    /** The line groups thousands as every count does, and the last step stays the last once every step is done. */
    public function testTheStepLineGroupsThousandsAndStopsAtTheLastStep(): void
    {
        self::assertSucceeded($this->state()->markStepComplete(0, 1233, 2345, 'a step'));
        self::assertSame('Step 1,234 of 2,345', $this->state()->read()->stepLine());

        self::assertSucceeded($this->state()->markStepComplete(0, 2345, 2345, ''));
        self::assertSame('Step 2,345 of 2,345', $this->state()->read()->stepLine());
    }

    /** A run handed a backup it does not count, such as the one a restore names, counts only its schema steps. */
    public function testARunHandedItsBackupCountsOnlyTheSchemaSteps(): void
    {
        self::assertSucceeded($this->state()->markRunning(246, 255, 'the first schema step', '/backups/restored.db.gz'));

        self::assertSame('Step 1 of 9', $this->state()->read()->stepLine());
    }

    /** A run with nothing to do must not divide by zero on its way to reporting 100%. */
    public function testAZeroLengthRunReportsCompleteRatherThanDividingByZero(): void
    {
        self::assertSucceeded($this->state()->markComplete(55));

        self::assertSame(100, $this->state()->read()->progressPercent());
    }

    /**
     * Written via a temp file and renamed, so a reader arriving mid-write sees the
     * previous complete state instead of half a JSON document. The observable
     * consequence: no `.tmp` residue is left behind.
     */
    public function testWritesLeaveNoTemporaryFileBehind(): void
    {
        self::assertSucceeded($this->state()->markRunning(50, 55));

        $strays = glob(dirname($this->path) . '/' . basename($this->path) . '.*.tmp');

        self::assertSame([], $strays === false ? [] : $strays);
    }

    public function testClearRemovesTheFileEntirely(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error'));
        $this->state()->clear();

        self::assertFileDoesNotExist($this->path);
        self::assertSame(MigrationStatus::Idle, $this->state()->read()->status);
    }
}
