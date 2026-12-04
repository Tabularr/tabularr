<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\ParkedCompanions;
use Tests\Support\Database\SqliteSwapFaults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies database and WAL preservation across refused filesystem operations. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SqliteFileSwapSafetyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $live;
    private string $incoming;
    private string $wal;
    private string $shm;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Database/SqliteSwapFaults.php';
        $this->live = $this->createTemporaryDirectory('swap-safety') . '/live.db';
        $db = new SqliteConnection($this->live);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE marker (value TEXT)');
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $db->exec("INSERT INTO marker VALUES ('original committed row')");
        $holder = new SqliteConnection($this->live);
        $holder->querySingle('SELECT COUNT(*) FROM marker');
        $bytes = file_get_contents($this->live);
        $wal = file_get_contents($this->live . '-wal');
        $shm = file_get_contents($this->live . '-shm');
        self::assertIsString($bytes);
        self::assertIsString($wal);
        self::assertIsString($shm);
        $this->wal = $wal;
        $this->shm = $shm;
        $holder->close();
        $db->close();
        file_put_contents($this->live, $bytes);
        file_put_contents($this->live . '-wal', $wal);
        file_put_contents($this->live . '-shm', $shm);

        $control = dirname($this->live) . '/control.db';
        copy($this->live, $control);
        copy($this->live . '-wal', $control . '-wal');
        copy($this->live . '-shm', $control . '-shm');
        self::assertSame('original committed row', $this->value($control));

        $this->incoming = SqliteFileSwap::stagingPath($this->live);
        $db = new SqliteConnection($this->incoming);
        $db->exec('CREATE TABLE marker (value TEXT)');
        $db->exec("INSERT INTO marker VALUES ('incoming')");
        $db->close();
    }

    protected function tearDown(): void
    {
        SqliteFileSwap::resetForTests();
        SqliteSwapFaults::$renameFrom = '';
        SqliteSwapFaults::$unlinkPath = '';
        SqliteSwapFaults::$refuseLink = false;
        SqliteSwapFaults::$refuseRename = null;
        SqliteSwapFaults::$afterRename = null;
    }

    /** @return iterable<string, array{bool}> */
    public static function paths(): iterable
    {
        yield 'live swap' => [false];
        yield 'pending swap' => [true];
    }

    #[DataProvider('paths')]
    public function testARefusedIncomingRenamePreservesCommittedWalRows(bool $pending): void
    {
        $source = $this->source($pending);
        SqliteSwapFaults::$renameFrom = $source;
        $this->assertPreserved($this->swap($pending), $source);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function sidecars(): iterable
    {
        foreach ([false, true] as $pending) {
            foreach (['-wal', '-shm'] as $suffix) {
                yield ($pending ? 'pending ' : 'live ') . $suffix => [$pending, $suffix];
            }
        }
    }

    #[DataProvider('sidecars')]
    public function testARefusedSidecarMovePreservesTheDatabase(bool $pending, string $suffix): void
    {
        $source = $this->source($pending);
        SqliteSwapFaults::$renameFrom = $this->live . $suffix;
        SqliteSwapFaults::$unlinkPath = $this->live . $suffix;
        $this->assertPreserved($this->swap($pending), $source);
    }

    #[DataProvider('paths')]
    public function testARefusedOutgoingMovePreservesTheDatabase(bool $pending): void
    {
        $source = $this->source($pending);
        SqliteSwapFaults::$refuseLink = true;
        SqliteSwapFaults::$renameFrom = $this->live;
        SqliteSwapFaults::$unlinkPath = $this->live;
        $this->assertPreserved($this->swap($pending), $source);
    }

    #[DataProvider('sidecars')]
    public function testARefusedSecondSweepRollsBackTheSwap(bool $pending, string $suffix): void
    {
        $source = $this->source($pending);
        SqliteSwapFaults::$afterRename = function (string $from, string $to) use ($source, $suffix): void {
            if ($from !== $source) {
                return;
            }
            file_put_contents($to . '-wal', $this->wal);
            file_put_contents($to . '-shm', $this->shm);
            SqliteSwapFaults::$unlinkPath = $to . $suffix;
        };
        $this->assertPreserved($this->swap($pending), $source);
    }

    #[DataProvider('paths')]
    public function testARefusedRollbackNamesBothDatabasePaths(bool $pending): void
    {
        $source = $this->source($pending);
        SqliteSwapFaults::$refuseLink = true;
        SqliteSwapFaults::$renameFrom = $source;
        SqliteSwapFaults::$refuseRename = fn(string $from, string $to): bool => $to === $this->live;
        $result = $this->swap($pending);
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString($this->live, $result->getMessage());
        $saved = glob($this->live . '.swap-*') ?: [];
        $databases = array_values(array_filter($saved, fn(string $path): bool => !str_ends_with($path, '-wal') && !str_ends_with($path, '-shm') && $path !== SqliteFileSwap::journalPath($this->live)));
        self::assertCount(1, $databases);
        self::assertStringContainsString($databases[0], $result->getMessage());
        self::assertSame('original committed row', $this->value($databases[0]));
        self::assertSame('incoming', $this->value($source));
        $this->assertSnapshotsInert();
    }

    #[DataProvider('paths')]
    public function testASuccessfulSwapRemovesRecoveryFilesAndSidecars(bool $pending): void
    {
        $source = $this->source($pending);
        $result = $this->swap($pending);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('incoming', $this->value($this->live));
        self::assertFileDoesNotExist($source);
        self::assertFileDoesNotExist($this->live . '-wal');
        self::assertFileDoesNotExist($this->live . '-shm');
        self::assertSame([], glob($this->live . '.swap-*'));
    }

    #[DataProvider('paths')]
    public function testARefusedSidecarRollbackNamesBothPaths(bool $pending): void
    {
        $source = $this->source($pending);
        $saved = '';
        SqliteSwapFaults::$renameFrom = $source;
        SqliteSwapFaults::$afterRename = function (string $from, string $to) use (&$saved): void {
            if ($from === $this->live . '-wal') {
                $saved = $to;
            }
        };
        SqliteSwapFaults::$refuseRename = fn(string $from, string $to): bool => $to === $this->live . '-wal';
        $result = $this->swap($pending);
        self::assertTrue($result->isFileSystemFailure());
        self::assertNotSame('', $saved);
        self::assertStringContainsString($saved, $result->getMessage());
        self::assertStringContainsString($this->live . '-wal', $result->getMessage());
        self::assertSame($this->wal, file_get_contents($saved));
        self::assertFileExists($this->live);
        self::assertSame('incoming', $this->value($source));
        $this->assertSnapshotsInert();
    }

    #[DataProvider('paths')]
    public function testARefusedIncomingRollbackRetainsBothDatabases(bool $pending): void
    {
        $source = $this->source($pending);
        SqliteSwapFaults::$afterRename = function (string $from, string $to) use ($source): void {
            if ($from === $source) {
                file_put_contents($to . '-wal', $this->wal);
                SqliteSwapFaults::$unlinkPath = $to . '-wal';
                SqliteSwapFaults::$renameFrom = $to;
                SqliteSwapFaults::$refuseLink = true;
            }
        };
        $result = $this->swap($pending);
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString($this->live, $result->getMessage());
        self::assertStringContainsString($source, $result->getMessage());
        $saved = glob($this->live . '.swap-*-wal') ?: [];
        self::assertCount(1, $saved);
        $database = substr($saved[0], 0, -4);
        self::assertStringContainsString($database, $result->getMessage());
        self::assertSame('original committed row', $this->value($database));
        self::assertFileExists($this->live);
        $this->assertSnapshotsInert();
    }

    #[DataProvider('paths')]
    public function testTheDatabasePathStaysOccupiedThroughoutTheSwap(bool $pending): void
    {
        $source = $this->source($pending);
        $occupied = [];
        SqliteSwapFaults::$afterRename = function (string $from, string $to) use (&$occupied): void {
            $occupied[] = is_file($this->live);
        };
        $result = $this->swap($pending);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotContains(false, $occupied);
        self::assertGreaterThanOrEqual(3, count($occupied));
        self::assertSame('incoming', $this->value($this->live));
        self::assertFileDoesNotExist($source);
    }

    #[DataProvider('paths')]
    public function testAFilesystemWithoutHardLinksMovesTheDatabaseAside(bool $pending): void
    {
        $source = $this->source($pending);
        SqliteSwapFaults::$refuseLink = true;
        $result = $this->swap($pending);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('incoming', $this->value($this->live));
        self::assertFileDoesNotExist($source);
        self::assertSame([], glob($this->live . '.swap-*'));
    }

    #[DataProvider('paths')]
    public function testARefusedPendingSwapSaysTheNextBootRetries(bool $pending): void
    {
        $source = $this->source($pending);
        SqliteSwapFaults::$renameFrom = $source;
        $message = $this->swap($pending)->getMessage();
        self::assertSame($pending, str_contains($message, 'applied the next time Tabularr starts'), $message);
    }

    #[DataProvider('paths')]
    public function testASwapWithoutAnOutgoingDatabaseSucceeds(bool $pending): void
    {
        $source = $this->source($pending);
        foreach (['-wal', '-shm', ''] as $suffix) {
            self::assertTrue(\unlink($this->live . $suffix));
        }
        $result = $this->swap($pending);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('incoming', $this->value($this->live));
        self::assertFileDoesNotExist($source);
    }

    #[DataProvider('paths')]
    public function testARefusedRecoveryCleanupReportsTheRetainedPath(bool $pending): void
    {
        $this->source($pending);
        $saved = '';
        SqliteSwapFaults::$afterRename = function (string $from, string $to) use (&$saved): void {
            if ($from === $this->live . '-wal') {
                $saved = $to;
                SqliteSwapFaults::$unlinkPath = $to;
            }
        };
        $result = $this->swap($pending);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotSame('', $saved);
        self::assertStringContainsString($saved, $result->getMessage());
        self::assertFileExists($saved);
        self::assertSame('incoming', $this->value($this->live));
        self::assertFileDoesNotExist($this->live . '-wal');
    }

    /** Prepares the pending database and its promotion companions when requested. */
    private function source(bool $pending): string
    {
        if (!$pending) {
            return $this->incoming;
        }
        $source = SqliteFileSwap::pendingPath($this->live);
        self::assertTrue(\rename($this->incoming, $source));
        self::assertTrue(ParkedCompanions::config($this->live, '{}'));
        self::assertTrue(ParkedCompanions::report($this->live, '{}'));

        return $source;
    }

    /** @return Result<null> */
    private function swap(bool $pending): Result
    {
        $result = $pending ? SqliteFileSwap::applyPending($this->live) : SqliteFileSwap::swapIntoPlace($this->incoming, $this->live);
        self::assertNotNull($result);

        return $result;
    }

    /**
     * Verifies bytes before opening SQLite, which can checkpoint the restored WAL.
     *
     * @param Result<null> $result
     */
    private function assertPreserved(Result $result, string $source): void
    {
        self::assertTrue($result->isFileSystemFailure(), $result->getMessage());
        self::assertSame($this->wal, file_get_contents($this->live . '-wal'));
        self::assertSame($this->shm, file_get_contents($this->live . '-shm'));
        self::assertSame('original committed row', $this->value($this->live));
        self::assertSame('incoming', $this->value($source));
        self::assertSame([], glob($this->live . '.swap-*'));
        $this->assertSnapshotsInert();
    }

    /** Verifies that refused swaps do not promote config or report files. */
    private function assertSnapshotsInert(): void
    {
        self::assertFileDoesNotExist(SqliteFileSwap::applicableConfigPath($this->live));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableReportPath($this->live));
        if (is_file(SqliteFileSwap::pendingPath($this->live))) {
            self::assertFileExists(SqliteFileSwap::pendingConfigPath($this->live));
            self::assertFileExists(SqliteFileSwap::pendingReportPath($this->live));
        }
    }

    /** Reads the marker through SQLite without creating a missing database. */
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
