<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\ParkedCompanions;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The swap exists for one reason, and {@see testTheSwapSurvivesTheStaleWalThatDefeatsACopy}
 * is that reason written down: on 2026-08-12 a restore copied a 5.87 GB backup over the
 * live database, logged "Restore completed", and left a 1 MB file behind.
 */
final class SqliteFileSwapTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('swap');
    }

    protected function tearDown(): void
    {
        SqliteFileSwap::resetForTests();
    }

    /**
     *  The trap, reproduced. And the reason the fixture below can be trusted.
     *
     * A WAL's commit frames each record the database size *after* that commit, so
     * checkpointing a stale one does not merely re-add old rows: it truncates the main
     * file back to what the old database was. Copying a backup over a live database
     * therefore lands the whole file and loses it again the moment anything opens the
     * database and checkpoints the `-wal` sitting beside it.
     *
     * This test asserts the FAILURE, on purpose. Without it the swap test below could
     * pass against a fixture that had quietly stopped being dangerous. A stale WAL that
     * SQLite no longer replays proves nothing about a swap that removes it.
     */
    public function testCopyingOverALiveDatabaseIsUndoneByItsStaleWal(): void
    {
        $livePath = $this->stagedTrap();
        $incoming = $this->writeIncomingDatabase($this->dir . '/incoming.db');

        // What the restore used to do.
        copy($incoming, $livePath);

        $reader = new SqliteConnection($livePath);
        $restored = @$reader->querySingle('SELECT a FROM restored');
        $outgoing = @$reader->querySingle('SELECT a FROM tiny');
        $reader->close();

        self::assertFalse($restored, 'the copied-in database should have been lost');
        self::assertSame('outgoing', $outgoing, 'and the old one rolled back over it');
    }

    /**
     *  The regression this class was written for.
     *
     * The same fixture, restored the way {@see SqliteFileSwap} does it. The assertion is
     * about CONTENT rather than byte count: the point is that the incoming database is
     * still readable and still holds its rows after everything that could have replayed
     * the outgoing one has had its chance.
     */
    public function testTheSwapSurvivesTheStaleWalThatDefeatsACopy(): void
    {
        $livePath = $this->stagedTrap();
        $staging = SqliteFileSwap::stagingPath($livePath);
        $this->writeIncomingDatabase($staging);

        $result = SqliteFileSwap::swapIntoPlace($staging, $livePath);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $reader = new SqliteConnection($livePath);
        self::assertSame('incoming', $reader->querySingle('SELECT a FROM restored'));
        $reader->close();
    }

    /**
     * A live database with a genuinely stale `-wal`/`-shm` beside it, and no handle open.
     *
     * The sidecars are captured while a second connection holds them (a lone `close()`
     * checkpoints and removes the WAL, which is exactly why the old restore's single
     * `close()` was useless against a worker pool) and copied back afterwards. That
     * reproduces the on-disk state without depending on open-handle semantics, which
     * differ between platforms: Windows refuses to rename over a file another handle
     * holds, so a fixture built on live connections could only ever run on Linux.
     *
     * @return string the live database path
     */
    private function stagedTrap(): string
    {
        $livePath = $this->dir . '/live.db';

        $outgoing = new SqliteConnection($livePath);
        $outgoing->exec('PRAGMA journal_mode=WAL');
        $outgoing->exec('CREATE TABLE tiny (a TEXT)');
        $outgoing->exec("INSERT INTO tiny VALUES ('outgoing')");
        $holder = new SqliteConnection($livePath);
        $holder->querySingle('SELECT count(*) FROM tiny');

        self::assertFileExists($livePath . '-wal', 'the fixture must produce a real WAL');
        copy($livePath . '-wal', $this->dir . '/kept.wal');
        copy($livePath . '-shm', $this->dir . '/kept.shm');

        $holder->close();
        $outgoing->close();
        copy($this->dir . '/kept.wal', $livePath . '-wal');
        copy($this->dir . '/kept.shm', $livePath . '-shm');

        return $livePath;
    }

    /** A distinct, valid SQLite database at `$path`. The thing being restored. */
    private function writeIncomingDatabase(string $path): string
    {
        $incoming = new SqliteConnection($path);
        $incoming->exec('CREATE TABLE restored (a TEXT)');
        $incoming->exec("INSERT INTO restored VALUES ('incoming')");
        $incoming->close();

        return $path;
    }

    public function testTheSwapTakesTheOutgoingSidecarsWithIt(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'outgoing');
        file_put_contents($livePath . '-wal', 'stale wal');
        file_put_contents($livePath . '-shm', 'stale shm');

        $staging = SqliteFileSwap::stagingPath($livePath);
        file_put_contents($staging, 'incoming');

        self::assertTrue(SqliteFileSwap::swapIntoPlace($staging, $livePath)->isSuccess());

        self::assertSame('incoming', (string) file_get_contents($livePath));
        self::assertFileDoesNotExist($livePath . '-wal');
        self::assertFileDoesNotExist($livePath . '-shm');
    }

    /** The staging file must be a sibling, or `rename()` cannot be relied on to work. */
    public function testStagingPathSitsBesideTheDatabase(): void
    {
        $livePath = $this->dir . '/live.db';

        $staging = SqliteFileSwap::stagingPath($livePath);

        self::assertSame($this->dir, dirname($staging));
        self::assertStringStartsWith($livePath, $staging);
        self::assertStringEndsWith(SqliteFileSwap::STAGING_SUFFIX, $staging);
    }

    /** Two restores in flight must not build the same file. */
    public function testStagingPathsAreUnique(): void
    {
        $livePath = $this->dir . '/live.db';

        self::assertNotSame(
            SqliteFileSwap::stagingPath($livePath),
            SqliteFileSwap::stagingPath($livePath),
        );
    }

    /** The sweep's glob must match what stagingPath() produces, and nothing else. */
    public function testStagingGlobMatchesStagingPathsOnly(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the database itself');
        file_put_contents($livePath . '-wal', 'a sidecar');
        $staging = SqliteFileSwap::stagingPath($livePath);
        file_put_contents($staging, 'a staged restore');

        self::assertSame([$staging], glob(SqliteFileSwap::stagingGlob($livePath)) ?: []);
    }

    public function testSwapReportsFailureWhenNothingWasStaged(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'untouched');

        $result = SqliteFileSwap::swapIntoPlace($this->dir . '/never-written.tmp', $livePath);

        self::assertTrue($result->isFailure());
        // The database must be exactly as it was: a failed swap is a no-op, not a
        // half-applied restore.
        self::assertSame('untouched', (string) file_get_contents($livePath));
    }

    //  The config snapshot travels with the pending database

    /**
     *  The two halves of a restore have to land together.
     *
     * Libraries and connections live in config.json, not in the database, so a restore is
     * only a restore when both move. On the deferred path they cannot move at the same
     * moment. The database is swapped in a constructor, the settings need a container.
     * so the rename below is the handshake: the snapshot becomes *applicable* only once
     * the database it belongs to is actually live.
     */
    public function testAPendingConfigBecomesApplicableOnlyWhenItsDatabaseLands(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the old database');
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'the restored database');
        self::assertTrue(ParkedCompanions::config($livePath, '{"libraries":[]}'));

        // Before the swap it is inert: nothing looks at the pending name.
        self::assertFileExists(SqliteFileSwap::pendingConfigPath($livePath));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableConfigPath($livePath));

        $applied = SqliteFileSwap::applyPending($livePath);

        self::assertNotNull($applied);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame('the restored database', (string) file_get_contents($livePath));
        self::assertFileDoesNotExist(SqliteFileSwap::pendingConfigPath($livePath));
        self::assertSame(
            '{"libraries":[]}',
            (string) file_get_contents(SqliteFileSwap::applicableConfigPath($livePath)),
        );
    }

    /**
     * What each connection served before the restore lands with its database, and an older
     * landed file goes even when this restore parked none, so a previous restore's connections
     * never stand in for this one's. A refused swap leaves it parked.
     */
    public function testWhatTheConnectionsServedBeforeLandsWithItsDatabase(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the old database');
        file_put_contents(SqliteFileSwap::applicableServingPath($livePath), '{"1":"from an older restore"}');
        self::assertTrue(ParkedCompanions::serving($livePath, '{"7":{"type":"plex","libraries":[1],"server":true}}'));
        self::assertNull(SqliteFileSwap::applyPending($livePath), 'no database is parked yet');
        self::assertFileExists(SqliteFileSwap::pendingServingPath($livePath));

        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'the restored database');
        self::assertTrue(self::assertNotNullResult(SqliteFileSwap::applyPending($livePath))->isSuccess());
        self::assertFileDoesNotExist(SqliteFileSwap::pendingServingPath($livePath));
        self::assertSame('{"7":{"type":"plex","libraries":[1],"server":true}}', file_get_contents(SqliteFileSwap::applicableServingPath($livePath)));

        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'a later restored database');
        self::assertTrue(ParkedCompanions::serving($livePath, ''));
        self::assertTrue(self::assertNotNullResult(SqliteFileSwap::applyPending($livePath))->isSuccess());
        self::assertFileDoesNotExist(SqliteFileSwap::applicableServingPath($livePath));
    }

    /**
     * A restore that parked no settings removes the settings an older restore left landed and
     * unapplied, so they never land on this restore's database.
     */
    public function testALandedSnapshotFromAnOlderRestoreGoesWhenThisOneParkedNone(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the old database');
        file_put_contents(SqliteFileSwap::applicableConfigPath($livePath), '{"libraries":["from an older restore"]}');
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'the restored database');
        self::assertTrue(ParkedCompanions::config($livePath, ''));

        self::assertTrue(self::assertNotNullResult(SqliteFileSwap::applyPending($livePath))->isSuccess());

        self::assertSame('the restored database', (string) file_get_contents($livePath));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableConfigPath($livePath));
    }

    /**
     * A caller that finds a parked database while another holds the swap waits for it and then
     * finds nothing to apply. The worker threads of one start boot together, and a second swap
     * would remove the files the first one promoted.
     */
    public function testACallerThatBootsBesideTheApplierWaitsAndAppliesNothing(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the old database');
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'the restored database');

        // The other applier: it holds the lock, swaps the parked file in and promotes what it
        // parked, the steps applyPending() takes under the same lock.
        $code = sprintf(
            '$l = fopen(%s, "c"); flock($l, LOCK_EX); echo "held\n"; usleep(500000);'
            . ' rename(%s, %s); file_put_contents(%s, "promoted by the first"); flock($l, LOCK_UN); fclose($l);',
            var_export(SqliteFileSwap::applyLockPath($livePath), true),
            var_export(SqliteFileSwap::pendingPath($livePath), true),
            var_export($livePath, true),
            var_export(SqliteFileSwap::applicableServingPath($livePath), true),
        );
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        try {
            self::assertSame("held\n", fgets($pipes[1]), 'the other applier took the lock');

            self::assertNull(SqliteFileSwap::applyPending($livePath));
        } finally {
            proc_close($process);
        }

        self::assertSame('the restored database', (string) file_get_contents($livePath));
        self::assertSame('promoted by the first', (string) file_get_contents(SqliteFileSwap::applicableServingPath($livePath)));
    }

    /**
     * A start that left the parked database for the next one holds the swap lock shared while it
     * runs, so no other process swaps while it opens the outgoing database. A swap meanwhile
     * moved the `-wal` aside, was refused at the main file, and lost the pages it held once the
     * opener had made a new one. A process id in the lock file does not stand for such a start,
     * because Windows gives the id to another process.
     */
    public function testADatabaseAnotherProcessIsStartingOnIsLeftForTheNextStart(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the old database');
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'the restored database');
        $process = $this->holdSwapLock($livePath, LOCK_SH);

        try {
            self::assertNull(SqliteFileSwap::applyPending($livePath));
            self::assertSame('the old database', (string) file_get_contents($livePath));
        } finally {
            touch($this->dir . '/release');
            proc_close($process);
        }

        self::assertFalse($this->takesSwapLock($livePath), 'this process now opens the outgoing database too');
        self::assertNull(SqliteFileSwap::applyPending($livePath));
        self::assertSame('the old database', (string) file_get_contents($livePath));
        self::assertFileExists(SqliteFileSwap::pendingPath($livePath));
    }

    /** The lock file of an earlier refused attempt, which holds its process id, does not stop the next start. */
    public function testALeftOverLockFileDoesNotStopTheNextStart(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the old database');
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'the restored database');
        file_put_contents(SqliteFileSwap::applyLockPath($livePath), (string) getmypid());

        self::assertTrue(self::assertNotNullResult(SqliteFileSwap::applyPending($livePath))->isSuccess());

        self::assertSame('the restored database', (string) file_get_contents($livePath));
        self::assertTrue($this->takesSwapLock($livePath), 'a landed swap holds nothing');
    }

    /**
     * A restore killed after it wrote its staging copy leaves the copy, the size of a whole
     * database, beside the live one, and the next start deletes it with its sidecars.
     */
    public function testTheNextStartDeletesAStagingCopyNoRestoreHolds(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the database');
        $abandoned = $livePath . SqliteFileSwap::STAGING_INFIX . '0123456789ab' . SqliteFileSwap::STAGING_SUFFIX;
        file_put_contents($abandoned, 'a copy of the backup');
        file_put_contents($abandoned . '-wal', 'its sidecar');

        self::assertNull(SqliteFileSwap::applyPending($livePath));

        self::assertSame([$livePath, SqliteFileSwap::stagingLockPath($livePath)], glob($livePath . '*'));
        self::assertSame('the database', (string) file_get_contents($livePath));
    }

    /** A copy a running restore holds stays, whether that restore runs in this process or in another. */
    public function testAStagingCopyARunningRestoreHoldsIsKept(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the database');
        $staging = SqliteFileSwap::stagingPath($livePath);
        file_put_contents($staging, 'a copy this process is restoring');

        self::assertNull(SqliteFileSwap::applyPending($livePath));
        self::assertFileExists($staging);

        SqliteFileSwap::releaseStaging($staging);
        $code = sprintf(
            '$l = fopen(%s, "c"); flock($l, LOCK_SH); echo "held\n"; for ($i = 0; $i < 200 && !is_file(%s); $i++) { usleep(50000); clearstatcache(); }',
            var_export(SqliteFileSwap::stagingLockPath($livePath), true),
            var_export($this->dir . '/release', true),
        );
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            self::assertSame("held\n", fgets($pipes[1]), 'the other restore took the lock');
            self::assertNull(SqliteFileSwap::applyPending($livePath));
            self::assertFileExists($staging);
        } finally {
            touch($this->dir . '/release');
            proc_close($process);
        }

        self::assertNull(SqliteFileSwap::applyPending($livePath));
        self::assertFileDoesNotExist($staging);
    }

    /** A start that leaves a swap journal unsettled keeps every staging copy, because the journal may name one as the incoming file. */
    public function testAStartThatLeavesAJournalKeepsTheStagingCopies(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the database');
        $staging = $livePath . SqliteFileSwap::STAGING_INFIX . '0123456789ab' . SqliteFileSwap::STAGING_SUFFIX;
        file_put_contents($staging, 'the incoming file of a swap that was cut');
        file_put_contents(SqliteFileSwap::journalPath($livePath), '{}');
        $process = $this->holdSwapLock($livePath, LOCK_SH);

        try {
            SqliteFileSwap::applyPending($livePath);
        } finally {
            touch($this->dir . '/release');
            proc_close($process);
        }

        self::assertFileExists(SqliteFileSwap::journalPath($livePath));
        self::assertFileExists($staging);
    }

    /** A restore that supersedes a parked one leaves nothing for the next start to put over it. */
    public function testDiscardingAParkedRestoreTakesEverythingParkedWithIt(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the old database');
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'the restored database');
        self::assertTrue(ParkedCompanions::config($livePath, '{}'));
        self::assertTrue(ParkedCompanions::serving($livePath, '[]'));
        self::assertTrue(ParkedCompanions::report($livePath, '{}'));

        self::assertTrue(SqliteFileSwap::discardPending($livePath));

        self::assertSame([$livePath], glob($livePath . '*'));
        self::assertNull(SqliteFileSwap::applyPending($livePath));
    }

    /** A report an older restore landed and nobody showed never stands in for this one's. */
    public function testALandedReportFromAnOlderRestoreGoesWhenThisOneParkedNone(): void
    {
        $livePath = $this->dir . '/live.db';
        file_put_contents($livePath, 'the old database');
        file_put_contents(SqliteFileSwap::applicableReportPath($livePath), '{"backup_name":"older"}');
        file_put_contents(SqliteFileSwap::pendingPath($livePath), 'the restored database');

        self::assertTrue(self::assertNotNullResult(SqliteFileSwap::applyPending($livePath))->isSuccess());

        self::assertFileDoesNotExist(SqliteFileSwap::applicableReportPath($livePath));
    }

    /**
     * Another process that holds the swap lock until `release` is there, for at most ten seconds,
     * so a swap that waits for it fails the test rather than waiting for good.
     *
     * @return resource
     */
    private function holdSwapLock(string $livePath, int $operation)
    {
        $code = sprintf(
            '$l = fopen(%s, "c+"); flock($l, %d); echo "held\n"; for ($i = 0; $i < 200 && !is_file(%s); $i++) { usleep(50000); clearstatcache(); }',
            var_export(SqliteFileSwap::applyLockPath($livePath), true),
            $operation,
            var_export($this->dir . '/release', true),
        );
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("held\n", fgets($pipes[1]), 'the other process took the lock');

        return $process;
    }

    private function takesSwapLock(string $livePath): bool
    {
        $lock = fopen(SqliteFileSwap::applyLockPath($livePath), 'c+');
        self::assertIsResource($lock);

        return flock($lock, LOCK_EX | LOCK_NB);
    }

    /**
     * @param Result<null>|null $result
     * @return Result<null>
     */
    private static function assertNotNullResult(?Result $result): Result
    {
        self::assertNotNull($result);

        return $result;
    }

    /**
     * The other side of the handshake, and the one that matters: a swap that could not
     * happen must leave the settings where they are.
     *
     * Applying them anyway would point config.json at libraries the live database has
     * never held. The same broken half-restore the database-only case produces, in mirror
     * image, and a restore that gets refused every boot would produce it indefinitely.
     */
    public function testARefusedSwapLeavesTheConfigSnapshotUnapplicable(): void
    {
        $livePath = $this->dir . '/live.db';
        // No pending database at all: applyPending() returns null and touches nothing.
        self::assertTrue(ParkedCompanions::config($livePath, '{"libraries":[]}'));

        self::assertNull(SqliteFileSwap::applyPending($livePath));

        self::assertFileExists(SqliteFileSwap::pendingConfigPath($livePath));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableConfigPath($livePath));
    }
}
