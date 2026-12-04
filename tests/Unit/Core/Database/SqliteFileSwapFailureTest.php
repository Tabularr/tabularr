<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\ParkedCompanions;
use Tests\Support\Database\SqliteSwapFaults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins refused swaps and the database, config and report promotion handshake. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SqliteFileSwapFailureTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $live;
    private string $incoming;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Database/SqliteSwapFaults.php';
        $this->live = $this->createTemporaryDirectory('swap-failures') . '/live.db';
        $this->incoming = SqliteFileSwap::stagingPath($this->live);
        foreach ([$this->live => 'original', $this->incoming => 'incoming'] as $path => $value) {
            $db = new SqliteConnection($path);
            $db->exec('CREATE TABLE marker (value TEXT)');
            $stmt = $db->prepare('INSERT INTO marker VALUES (:value)');
            if ($stmt !== false) {
                $stmt->bindValue(':value', $value, SQLITE3_TEXT);
                $stmt->execute();
                $stmt->close();
            }
            $db->close();
        }
    }

    protected function tearDown(): void
    {
        SqliteSwapFaults::$renameFrom = '';
        SqliteSwapFaults::$unlinkPath = '';
        SqliteSwapFaults::$refuseLink = false;
        SqliteSwapFaults::$refuseRename = null;
        SqliteFileSwap::resetForTests();
    }

    public function testARefusedLiveRenameKeepsBothDatabases(): void
    {
        SqliteSwapFaults::$renameFrom = $this->incoming;
        $result = SqliteFileSwap::swapIntoPlace($this->incoming, $this->live);
        self::assertSame([true, 'original', 'incoming'], [
            $result->isFileSystemFailure(), $this->value($this->live), $this->value($this->incoming),
        ]);
    }

    public function testARefusedOutgoingMoveLeavesPendingDatabaseAndSnapshotsInert(): void
    {
        \rename($this->incoming, SqliteFileSwap::pendingPath($this->live));
        ParkedCompanions::config($this->live, '{"libraries":[]}');
        ParkedCompanions::report($this->live, '{"rows":7}');
        SqliteSwapFaults::$refuseLink = true;
        SqliteSwapFaults::$renameFrom = $this->live;
        $result = SqliteFileSwap::applyPending($this->live);
        self::assertSame([true, 'original', 'incoming', true, true, false, false], [
            $result?->isFileSystemFailure(), $this->value($this->live),
            $this->value(SqliteFileSwap::pendingPath($this->live)),
            is_file(SqliteFileSwap::pendingConfigPath($this->live)),
            is_file(SqliteFileSwap::pendingReportPath($this->live)),
            is_file(SqliteFileSwap::applicableConfigPath($this->live)),
            is_file(SqliteFileSwap::applicableReportPath($this->live)),
        ]);
    }

    /**
     * A second call from the process whose attempt was refused leaves the parked database alone
     * instead of swapping again, and another process is kept from it by the held lock.
     */
    public function testARefusedAttemptIsNotRetriedByTheSameProcess(): void
    {
        \rename($this->incoming, SqliteFileSwap::pendingPath($this->live));
        SqliteSwapFaults::$refuseLink = true;
        SqliteSwapFaults::$renameFrom = $this->live;

        $first = SqliteFileSwap::applyPending($this->live);
        SqliteSwapFaults::$refuseLink = false;
        SqliteSwapFaults::$renameFrom = '';
        $second = SqliteFileSwap::applyPending($this->live);

        $lock = fopen(SqliteFileSwap::applyLockPath($this->live), 'c+');
        self::assertIsResource($lock);
        self::assertSame([true, false, null, 'original', 'incoming'], [
            $first?->isFileSystemFailure(),
            flock($lock, LOCK_EX | LOCK_NB),
            $second,
            $this->value($this->live),
            $this->value(SqliteFileSwap::pendingPath($this->live)),
        ]);
    }

    public function testPendingRestoreSupersedesTheOldOneAndPromotesItsReport(): void
    {
        file_put_contents(SqliteFileSwap::pendingPath($this->live), 'older pending restore');
        $staged = SqliteFileSwap::park($this->incoming, $this->live, []);
        $report = ParkedCompanions::report($this->live, '{"rows":9}');
        $applied = SqliteFileSwap::applyPending($this->live);
        self::assertSame([true, true, true, 'incoming', '{"rows":9}', false], [
            $staged->isSuccess(), $report, $applied?->isSuccess(), $this->value($this->live),
            file_get_contents(SqliteFileSwap::applicableReportPath($this->live)),
            is_file(SqliteFileSwap::pendingReportPath($this->live)),
        ]);
    }

    /** @return iterable<string, array{int, bool, bool}> */
    public static function deathsBeforeTheLanding(): iterable
    {
        foreach (self::deaths() as $case => $death) {
            if (!$death[2]) {
                yield $case => $death;
            }
        }
    }

    /** @return iterable<string, array{int, bool, bool}> */
    public static function deaths(): iterable
    {
        foreach ([true, false] as $links) {
            $with = $links ? '' : ', with no hard links';
            $landing = $links ? 3 : 4;
            yield 'after the journal was written' . $with => [1, $links, false];
            yield 'after the outgoing -wal moved' . $with => [2, $links, false];
            if (!$links) {
                yield 'after the outgoing database moved' . $with => [3, $links, false];
            }
            yield 'after the restored database landed' . $with => [$landing, $links, true];
            yield 'after the settings were promoted' . $with => [$landing + 1, $links, true];
            yield 'after the connections were promoted' . $with => [$landing + 2, $links, true];
            yield 'after the report was promoted' . $with => [$landing + 3, $links, true];
        }
    }

    /**
     * A start that dies at any rename of the swap leaves the next one the whole restore: the
     * restored database, everything parked with it, and no file of the swap.
     */
    #[DataProvider('deaths')]
    public function testAStartAfterOneThatDiedInTheSwapLandsTheWholeRestore(int $renames, bool $links, bool $landed): void
    {
        $this->parkEverythingOverACommittedWal();
        $this->dieInTheSwap($renames, $links);

        $applied = SqliteFileSwap::applyPending($this->live);

        self::assertTrue($applied?->isSuccess());
        self::assertSame([
            'incoming', 'settings', 'serving', 'report', [basename(SqliteFileSwap::applyLockPath($this->live))],
        ], [
            $this->value($this->live),
            file_get_contents(SqliteFileSwap::applicableConfigPath($this->live)),
            file_get_contents(SqliteFileSwap::applicableServingPath($this->live)),
            file_get_contents(SqliteFileSwap::applicableReportPath($this->live)),
            $this->leftovers(),
        ], $landed ? 'the swap had landed' : 'the swap had not landed');
        self::assertNull(SqliteFileSwap::applyPending($this->live), 'it is applied once');
    }

    /**
     * A start after one that died before the swap landed may be refused too, and then opens the
     * outgoing database. Its committed pages are in the `-wal`, which the dead start had moved.
     */
    #[DataProvider('deathsBeforeTheLanding')]
    public function testARefusedStartAfterOneThatDiedInTheSwapLosesNoCommittedRow(int $renames, bool $links, bool $landed): void
    {
        self::assertFalse($landed);
        $this->parkEverythingOverACommittedWal();
        $this->dieInTheSwap($renames, $links);

        SqliteSwapFaults::$renameFrom = SqliteFileSwap::pendingPath($this->live);
        SqliteSwapFaults::$refuseLink = !$links;
        $refused = SqliteFileSwap::applyPending($this->live);

        self::assertTrue($refused?->isFailure());
        self::assertSame(['committed in the wal', 'settings', []], [
            $this->value($this->live),
            file_get_contents(SqliteFileSwap::pendingConfigPath($this->live)),
            array_values(array_filter($this->leftovers(), static fn(string $name): bool => str_contains($name, '.swap-'))),
        ]);
    }

    /** A `-wal` moved aside from a database that has changed since is kept aside, and the restore still lands. */
    public function testAWalFromAChangedDatabaseIsNotReplayedIntoIt(): void
    {
        $this->parkEverythingOverACommittedWal();
        $this->dieInTheSwap(2, true);
        $opened = new SqliteConnection($this->live);
        $opened->exec("UPDATE marker SET value = 'written since'");
        $opened->exec('CREATE TABLE since AS SELECT zeroblob(200000) AS filler');
        $opened->close();
        SqliteSwapFaults::$renameFrom = SqliteFileSwap::pendingPath($this->live);

        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isFailure());

        self::assertSame('written since', $this->value($this->live));
    }

    /**
     * A parked file that is gone by another way than the swap landed nothing, so the outgoing
     * database comes back whole and no setting is promoted onto it.
     */
    #[DataProvider('deathsBeforeTheLanding')]
    public function testAParkedFileRemovedAfterADeathInTheSwapLandsNothing(int $renames, bool $links, bool $landed): void
    {
        self::assertFalse($landed);
        $this->parkEverythingOverACommittedWal();
        $this->dieInTheSwap($renames, $links);
        \unlink(SqliteFileSwap::pendingPath($this->live));

        self::assertNull(SqliteFileSwap::applyPending($this->live));

        self::assertSame(['committed in the wal', false, []], [
            $this->value($this->live),
            is_file(SqliteFileSwap::applicableConfigPath($this->live)),
            array_values(array_filter($this->leftovers(), static fn(string $name): bool => str_contains($name, '.swap-'))),
        ]);
    }

    /** A swap that cannot record itself does not begin. */
    public function testASwapWithNoJournalDoesNotBegin(): void
    {
        $this->parkEverythingOverACommittedWal();
        SqliteSwapFaults::$renameFrom = SqliteFileSwap::journalPath($this->live) . '.tmp';

        $refused = SqliteFileSwap::applyPending($this->live);

        self::assertTrue($refused?->isFileSystemFailure());
        self::assertSame(['committed in the wal', 'incoming', [basename(SqliteFileSwap::applyLockPath($this->live))]], [
            $this->value($this->live),
            $this->value(SqliteFileSwap::pendingPath($this->live)),
            array_values(array_filter($this->leftovers(), static fn(string $name): bool => str_contains($name, '.swap'))),
        ]);
    }

    /** A journal nobody can remove costs a boot one swap, and the next one opens what it landed. */
    public function testAJournalThatCannotBeRemovedStopsNoBoot(): void
    {
        $this->parkEverythingOverACommittedWal();
        SqliteSwapFaults::$unlinkPath = SqliteFileSwap::journalPath($this->live);
        $started = hrtime(true);

        $applied = SqliteFileSwap::applyPending($this->live);
        $again = SqliteFileSwap::applyPending($this->live);

        self::assertSame([true, null, 'incoming', 'settings'], [
            $applied?->isSuccess(), $again, $this->value($this->live),
            file_get_contents(SqliteFileSwap::applicableConfigPath($this->live)),
        ]);
        self::assertLessThan(60.0, (hrtime(true) - $started) / 1e9);

        $written = new SqliteConnection($this->live);
        $written->exec("UPDATE marker SET value = 'written since'");
        $written->exec('CREATE TABLE since AS SELECT zeroblob(200000) AS filler');
        $written->close();
        SqliteFileSwap::resetForTests();
        SqliteSwapFaults::$unlinkPath = '';

        self::assertNull(SqliteFileSwap::applyPending($this->live));
        self::assertSame(['written since', false], [$this->value($this->live), is_file(SqliteFileSwap::journalPath($this->live))]);
    }

    /** A caller beside one that holds the lock over a journal it could not settle goes on as well. */
    public function testAJournalAnotherCallerCouldNotSettleStopsNoBoot(): void
    {
        $this->parkEverythingOverACommittedWal();
        $this->dieInTheSwap(2, true);
        $held = fopen(SqliteFileSwap::applyLockPath($this->live), 'c+');
        self::assertIsResource($held);
        self::assertTrue(flock($held, LOCK_SH));

        self::assertNull(SqliteFileSwap::applyPending($this->live));

        self::assertFileExists(SqliteFileSwap::journalPath($this->live));
        self::assertSame('incoming', $this->value(SqliteFileSwap::pendingPath($this->live)));
    }

    /**
     * A rollback that is refused keeps the journal, and the next start puts the `-wal` back
     * before anything else.
     */
    public function testTheNextStartPutsBackAWalARefusedRollbackLeft(): void
    {
        $this->parkEverythingOverACommittedWal();
        SqliteSwapFaults::$renameFrom = SqliteFileSwap::pendingPath($this->live);
        $wal = $this->live . '-wal';
        SqliteSwapFaults::$refuseRename = static fn(string $from, string $to): bool => $to === $wal;
        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isFailure());
        self::assertFileDoesNotExist($wal);

        SqliteFileSwap::resetForTests();
        SqliteSwapFaults::$refuseRename = null;
        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isFailure());

        self::assertSame(['committed in the wal', false], [$this->value($this->live), is_file(SqliteFileSwap::journalPath($this->live))]);
    }

    /** A parked database that cannot be removed keeps what belongs with it. */
    public function testAParkedRestoreThatCannotBeRemovedStaysWhole(): void
    {
        $this->parkEverythingOverACommittedWal();
        SqliteSwapFaults::$unlinkPath = SqliteFileSwap::pendingPath($this->live);

        self::assertFalse(SqliteFileSwap::discardPending($this->live));

        self::assertSame(['incoming', 'settings', 'serving', 'report'], [
            $this->value(SqliteFileSwap::pendingPath($this->live)),
            file_get_contents(SqliteFileSwap::pendingConfigPath($this->live)),
            file_get_contents(SqliteFileSwap::pendingServingPath($this->live)),
            file_get_contents(SqliteFileSwap::pendingReportPath($this->live)),
        ]);
    }

    /** A live database whose last committed row is in its `-wal`, and a restore parked whole. */
    private function parkEverythingOverACommittedWal(): void
    {
        $source = $this->live . '.source';
        $writer = new SqliteConnection($source);
        $writer->exec('PRAGMA journal_mode = WAL');
        $writer->exec('PRAGMA wal_autocheckpoint = 0');
        $writer->exec('CREATE TABLE marker (value TEXT)');
        $writer->exec("INSERT INTO marker VALUES ('original')");
        $writer->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $writer->exec("UPDATE marker SET value = 'committed in the wal'");
        copy($source, $this->live);
        copy($source . '-wal', $this->live . '-wal');
        $writer->close();
        \unlink($source);

        \rename($this->incoming, SqliteFileSwap::pendingPath($this->live));
        ParkedCompanions::config($this->live, 'settings');
        ParkedCompanions::serving($this->live, 'serving');
        ParkedCompanions::report($this->live, 'report');
    }

    /** Runs the swap in a process that ends, as a killed one does, after `$renames` renames. */
    private function dieInTheSwap(int $renames, bool $links): void
    {
        $root = dirname(__DIR__, 4);
        $code = sprintf(
            'require %s; require %s; $left = %d; \Tests\Support\Database\SqliteSwapFaults::$refuseLink = %s;'
            . ' \Tests\Support\Database\SqliteSwapFaults::$afterRename = static function () use (&$left): void { if (--$left === 0) { exit(9); } };'
            . ' \App\Core\Database\SqliteFileSwap::applyPending(%s);',
            var_export($root . '/vendor/autoload.php', true),
            var_export($root . '/tests/Support/Database/SqliteSwapFaults.php', true),
            $renames,
            var_export(!$links, true),
            var_export($this->live, true),
        );
        $process = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
        self::assertIsResource($process);
        self::assertSame(9, proc_close($process), 'the swap had fewer renames than the case expects');
    }

    /**
     * The files beside the live database that are neither it nor a landed companion.
     *
     * @return list<string>
     */
    private function leftovers(): array
    {
        $expected = [
            $this->live,
            SqliteFileSwap::applicableConfigPath($this->live),
            SqliteFileSwap::applicableServingPath($this->live),
            SqliteFileSwap::applicableReportPath($this->live),
            // The lock the staged file's restore holds, which stays for the next restore as the swap lock does.
            SqliteFileSwap::stagingLockPath($this->live),
        ];

        return array_values(array_map(basename(...), array_diff(glob($this->live . '*') ?: [], $expected)));
    }

    /** Reads the marker through SQLite so file existence alone cannot pass a preservation check. */
    private function value(string $path): mixed
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        try {
            return $db->querySingle('SELECT value FROM marker');
        } finally {
            $db->close();
        }
    }
}
