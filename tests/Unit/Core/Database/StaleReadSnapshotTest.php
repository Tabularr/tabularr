<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteStatement;
use App\Core\Database\StaleReadSnapshot;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The two questions that tell a busy database apart from a connection blocking itself.
 *
 * Both failures answer `(5) database is locked`, which is why a retry loop cannot choose
 * between them and why this class exists. Everything below is built on the measured
 * behavior a fresh NAS install ran into: a worker whose writes all failed while an
 * unrelated connection took the write lock on the same file instantly.
 */
final class StaleReadSnapshotTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $dbPath;

    /** Held for the life of a test that wants the connection wedged. */
    private ?SqliteStatement $wedgeStmt = null;
    private ?SqliteResultSet $wedgeResult = null;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('snapshot');
        $this->dbPath = $this->dir . '/probe.db';
    }

    protected function tearDown(): void
    {
        $this->wedgeResult = null;
        $this->wedgeStmt = null;

    }

    public function testAHealthyConnectionIsInAutocommitAndTheDatabaseAcceptsWrites(): void
    {
        $db = $this->openSeeded();

        self::assertTrue(StaleReadSnapshot::connectionIsInAutocommit($db, $this->logger()));
        self::assertTrue(StaleReadSnapshot::databaseAcceptsWrites($this->dbPath, $this->logger()));
        self::assertFalse(
            StaleReadSnapshot::isCarriedBy($db, $this->dbPath, $this->logger()),
            'a healthy connection is not carrying a stale snapshot',
        );

        $db->close();
    }

    /** The probe must not leave behind the transaction it used to ask the question. */
    public function testTheAutocommitProbeLeavesTheConnectionAbleToWrite(): void
    {
        $db = $this->openSeeded();

        StaleReadSnapshot::connectionIsInAutocommit($db, $this->logger());

        self::assertNotFalse(@$db->exec("INSERT INTO t (v) VALUES ('after-probe')"));

        $db->close();
    }

    public function testAConnectionInsideATransactionIsNotInAutocommit(): void
    {
        $db = $this->openSeeded();
        $db->exec('BEGIN IMMEDIATE');

        self::assertFalse(StaleReadSnapshot::connectionIsInAutocommit($db, $this->logger()));
        self::assertFalse(
            StaleReadSnapshot::isCarriedBy($db, $this->dbPath, $this->logger()),
            'a transaction of the application\'s own must never be diagnosed as a leak',
        );

        $db->exec('ROLLBACK');
        $db->close();
    }

    /**
     *  The defect, reproduced: an unfinished read pins the snapshot, another connection
     * appends to the WAL, and from then on this connection cannot write. While the
     * database itself is free the whole time.
     */
    public function testAnUnfinishedReadWedgesTheConnectionWhileTheDatabaseStaysFree(): void
    {
        $db = $this->openSeeded();
        $this->wedgeConnection($db);

        self::assertFalse(
            @$db->exec("INSERT INTO t (v) VALUES ('wedged')"),
            'the wedged connection must not be able to write',
        );
        self::assertSame(5, $db->lastErrorCode());
        self::assertSame('database is locked', $db->lastErrorMsg());

        self::assertTrue(
            StaleReadSnapshot::databaseAcceptsWrites($this->dbPath, $this->logger()),
            'nothing is holding the database — that is the whole point',
        );
        self::assertTrue(StaleReadSnapshot::isCarriedBy($db, $this->dbPath, $this->logger()));

        $db->close();
    }

    /**
     * Both probes leave the failed write's error on the connection, so the caller that
     * reports the write after asking them reports code 5 and not the probe's own result.
     */
    public function testTheProbesLeaveTheFailedWritesErrorOnTheConnection(): void
    {
        $db = $this->openSeeded();
        $this->wedgeConnection($db);
        self::assertFalse(@$db->exec("INSERT INTO t (v) VALUES ('wedged')"));

        self::assertTrue(StaleReadSnapshot::connectionIsInAutocommit($db, $this->logger()));
        self::assertSame([5, 'database is locked'], [$db->lastErrorCode(), $db->lastErrorMsg()]);
        self::assertTrue(StaleReadSnapshot::isCarriedBy($db, $this->dbPath, $this->logger()));
        self::assertSame([5, 'database is locked'], [$db->lastErrorCode(), $db->lastErrorMsg()]);

        self::assertNotFalse($db->exec('BEGIN'));
        self::assertFalse(@$db->exec('INSERT INTO absent VALUES (1)'));
        self::assertFalse(StaleReadSnapshot::connectionIsInAutocommit($db, $this->logger()));
        self::assertSame([1, 'no such table: absent'], [$db->lastErrorCode(), $db->lastErrorMsg()]);
        $db->exec('ROLLBACK');

        $db->close();
    }

    /** A genuinely held database must not be blamed on the caller's own connection. */
    public function testAHeldWriteLockIsNotDiagnosedAsAStaleSnapshot(): void
    {
        $db = $this->openSeeded();

        $holder = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READWRITE);
        $holder->busyTimeout(0);
        self::assertNotFalse($holder->exec('BEGIN IMMEDIATE'));
        self::assertNotFalse($holder->exec("INSERT INTO t (v) VALUES ('holder')"));

        self::assertFalse(StaleReadSnapshot::databaseAcceptsWrites($this->dbPath, $this->logger()));
        self::assertFalse(StaleReadSnapshot::isCarriedBy($db, $this->dbPath, $this->logger()));

        $holder->exec('ROLLBACK');
        $holder->close();
        $db->close();
    }

    /** A path that is not a database must never be created by a probe. */
    public function testTheProbeDoesNotCreateAMissingDatabaseFile(): void
    {
        $missing = $this->dir . '/not-here.db';

        self::assertFalse(StaleReadSnapshot::databaseAcceptsWrites($missing, $this->logger()));
        self::assertFileDoesNotExist($missing);
    }

    /**
     *  Why every transaction that writes must say IMMEDIATE.
     *
     * A deferred `BEGIN` takes no lock; the transaction's kind is decided by its first
     * statement. Start with a SELECT and it is a READ transaction, and the write that
     * follows has to be *upgraded*, which WAL refuses the moment anything else has
     * appended to the log, with the same SQLITE_BUSY and the same "database is locked" a
     * contended database gives. No busy timeout covers it: there is no lock to wait for.
     *
     * `BEGIN IMMEDIATE` takes the write lock up front, so there is nothing to upgrade and
     * the same sequence goes through. This is the difference the event flush was losing
     * whole batches to.
     */
    public function testADeferredTransactionThatReadsFirstCannotUpgradeToAWriter(): void
    {
        $db = $this->openSeeded();
        $other = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READWRITE);
        $other->busyTimeout(2000);

        // Deferred: the SELECT makes it a read transaction, pinned to now.
        self::assertNotFalse($db->exec('BEGIN'));
        $db->querySingle('SELECT count(*) FROM t');

        self::assertNotFalse(
            $other->exec("INSERT INTO t (v) VALUES ('from-another-connection')"),
            'the other connection is never blocked by a reader',
        );

        self::assertFalse(
            @$db->exec("INSERT INTO t (v) VALUES ('upgrade')"),
            'a deferred read transaction cannot become a writer once the log has moved',
        );
        self::assertSame(5, $db->lastErrorCode());
        self::assertSame('database is locked', $db->lastErrorMsg());
        self::assertNotFalse(@$db->exec('ROLLBACK'));

        // The same sequence, with the write lock taken up front.
        self::assertNotFalse($db->exec('BEGIN IMMEDIATE'));
        $db->querySingle('SELECT count(*) FROM t');
        self::assertNotFalse(
            @$db->exec("INSERT INTO t (v) VALUES ('immediate')"),
            'BEGIN IMMEDIATE has nothing to upgrade, so there is nothing to refuse',
        );
        self::assertNotFalse($db->exec('COMMIT'));

        $other->close();
        $db->close();
    }

    /**
     * Wedge $db exactly the way the defect does: start a read, leave it unfinished with
     * the result still referenced, then let a different connection append to the WAL.
     */
    private function wedgeConnection(SqliteConnection $db): void
    {
        $stmt = $db->prepare('SELECT id, v FROM t');
        self::assertNotFalse($stmt);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->fetchArray(SQLITE3_ASSOC);

        // Held as properties: the snapshot lives exactly as long as the reference does,
        // which is the reason a leaked result set wedges a worker for its whole life.
        $this->wedgeStmt = $stmt;
        $this->wedgeResult = $result;
        // Read back deliberately: holding these references IS the wedge, so a
        // future edit that stops holding them would silently stop reproducing it.
        self::assertNotNull($this->wedgeStmt);
        self::assertNotNull($this->wedgeResult);

        $other = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READWRITE);
        $other->busyTimeout(1000);
        self::assertNotFalse($other->exec("INSERT INTO t (v) VALUES ('from-another-connection')"));
        $other->close();
    }

    private function openSeeded(): SqliteConnection
    {
        $db = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $db->busyTimeout(1000);
        @$db->exec('PRAGMA journal_mode=WAL');
        $db->exec('CREATE TABLE IF NOT EXISTS t (id INTEGER PRIMARY KEY, v TEXT)');
        for ($i = 0; $i < 20; $i++) {
            $db->exec("INSERT INTO t (v) VALUES ('seed$i')");
        }

        return $db;
    }

    private function logger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }

    /** The probe preserves the exception mode and last error in every connection state. */
    #[\PHPUnit\Framework\Attributes\DataProvider('autocommitStates')]
    public function testAutocommitInBothExceptionModes(bool $exceptions, string $state, bool $expected): void
    {
        $db = new SqliteConnection(':memory:');
        if ($state === 'inside') {
            self::assertTrue($db->exec('BEGIN'));
        }
        self::assertFalse($db->exec('INSERT INTO absent VALUES (1)'));
        $error = [$db->lastErrorCode(), $db->lastErrorMsg()];
        $db->enableExceptions($exceptions);
        $logger = $this->logger();
        if ($state === 'closed') {
            $db->close();
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())->method('debug')->with(
                $this->stringStartsWith('Autocommit could not be probed'),
                $this->anything(),
            );
        }

        self::assertSame($expected, StaleReadSnapshot::connectionIsInAutocommit($db, $logger));
        if ($state === 'closed') {
            return;
        }
        self::assertSame($error, [$db->lastErrorCode(), $db->lastErrorMsg()]);
        self::assertSame($exceptions, $db->enableExceptions(!$exceptions));
        if ($state === 'inside') {
            self::assertTrue($db->exec('ROLLBACK'));
        }
        $db->close();
    }

    /** @return iterable<string, array{bool, string, bool}> */
    public static function autocommitStates(): iterable
    {
        foreach ([false, true] as $exceptions) {
            foreach (['outside', 'inside', 'closed'] as $state) {
                yield ($exceptions ? 'exceptions on ' : 'exceptions off ') . $state => [$exceptions, $state, $state !== 'inside'];
            }
        }
    }

    /** An explicit stale read transaction remains owned by its caller in exception mode. */
    public function testExceptionModeTransactionIsNotDiagnosedAsAnImplicitSnapshot(): void
    {
        $db = $this->openSeeded();
        $db->enableExceptions(true);
        self::assertTrue($db->exec('BEGIN'));
        self::assertSame(20, $db->querySingle('SELECT COUNT(*) FROM t'));
        $other = new SqliteConnection($this->dbPath);
        self::assertTrue($other->exec("INSERT INTO t (v) VALUES ('other')"));
        $other->close();
        $db->enableExceptions(false);
        self::assertFalse($db->exec("INSERT INTO t (v) VALUES ('stale')"));
        $error = [$db->lastErrorCode(), $db->lastErrorMsg()];
        $db->enableExceptions(true);
        self::assertTrue(StaleReadSnapshot::databaseAcceptsWrites($this->dbPath, $this->logger()));
        self::assertFalse(StaleReadSnapshot::isCarriedBy($db, $this->dbPath, $this->logger()));
        self::assertSame($error, [$db->lastErrorCode(), $db->lastErrorMsg()]);
        self::assertTrue($db->enableExceptions(true));
        self::assertTrue($db->exec('ROLLBACK'));
        $db->close();
    }

    /** An unexpected probe exception preserves the caller's mode and failed write's error. */
    public function testProbeExceptionRestoresTheConnectionState(): void
    {
        $db = $this->getMockBuilder(SqliteConnection::class)
            ->setConstructorArgs([':memory:'])
            ->onlyMethods(['exec'])
            ->getMock();
        $db->expects($this->once())->method('exec')->with('BEGIN')
            ->willThrowException(new \RuntimeException('probe unavailable'));
        self::assertFalse($db->prepare('INSERT INTO absent VALUES (1)'));
        $error = [$db->lastErrorCode(), $db->lastErrorMsg()];
        $db->enableExceptions(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')->with($this->stringContains('probe unavailable'), $this->anything());
        self::assertTrue(StaleReadSnapshot::connectionIsInAutocommit($db, $logger));
        self::assertSame($error, [$db->lastErrorCode(), $db->lastErrorMsg()]);
        self::assertTrue($db->enableExceptions(false));
        $db->close();
    }
}
