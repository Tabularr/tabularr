<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Drives {@see SqliteTransactionRunner::runImmediate} against a real in-memory SQLite3
 * connection, because the whole point of the class is the transaction semantics the SQLite
 * engine actually enforces. A mock cannot tell you whether a ROLLBACK really discarded the
 * rows written before the callback aborted.
 *
 * The load-bearing contract (from the class docblock): the callback signals logical failure by
 * returning `false`; on `false` the transaction is ROLLED BACK and `false` is returned, so a
 * mid-batch failure never commits the partial writes that preceded it. Any other return value is
 * COMMITTED and passed back unchanged. A thrown Throwable also rolls back and yields `false`.
 */
#[AllowMockObjectsWithoutExpectations]
final class SqliteTransactionRunnerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;

    /** @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject */
    private LoggerInterface $logger;

    private SqliteTransactionRunner $runner;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->logger = $this->createMock(LoggerInterface::class);
        // A single attempt with no sleep keeps the non-busy paths fast and deterministic; the
        // busy/locked retry loop is exercised separately with a real second connection.
        $this->runner = new SqliteTransactionRunner($this->db, $this->logger, new SqliteRetryPolicy(1, 0));

        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }


    /** A failed savepoint preserves the enclosing transaction and its earlier writes. */
    public function testFailedSavepointKeepsTheOuterTransactionOpen(): void
    {
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        $this->insert('outer');
        $failure = \App\Core\Models\Result::databaseFailure('write refused');
        $result = $this->runner->runSavepoint(function () use ($failure): \App\Core\Models\Result {
            $this->insert('inner');
            return $failure;
        }, 'nested write');
        self::assertSame($failure, $result);
        self::assertSame(1, $this->rowCount());
        self::assertTrue($this->db->exec('COMMIT'));
        self::assertSame('outer', $this->db->querySingle('SELECT name FROM t'));
    }

    /** A successful nested savepoint remains subject to the enclosing transaction's rollback. */
    public function testSuccessfulSavepointDoesNotCommitTheOuterTransaction(): void
    {
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        $result = $this->runner->runSavepoint(function (): \App\Core\Models\Result {
            $this->insert('inner');
            return \App\Core\Models\Result::successWithInt(1);
        }, 'nested write');
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $this->rowCount());
        self::assertTrue($this->db->exec('ROLLBACK'));
        self::assertSame(0, $this->rowCount());
    }

    /** A standalone savepoint rolls back earlier rows when SQLite refuses a later write. */
    public function testRefusedSavepointWriteRollsBackAndPreservesTheError(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE INSERT ON t WHEN NEW.name = 'refused' BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->runner->runSavepoint(function (): \App\Core\Models\Result {
            $this->insert('first');
            self::assertFalse($this->db->exec("INSERT INTO t (name) VALUES ('refused')"));
            return \App\Core\Models\Result::databaseFailure($this->db->lastErrorMsg());
        }, 'standalone write');
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('write refused', $result->getMessage());
        self::assertSame('write refused', $this->db->lastErrorMsg());
        self::assertSame(0, $this->rowCount());
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        self::assertTrue($this->db->exec('ROLLBACK'));
    }


    /** Refused savepoint control inside a transaction returns a failure in either exception mode. */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedSavepointControls')]
    public function testRefusedSavepointControlNeverCommits(bool $exceptions, string $control): void
    {
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        $this->insert('outer');
        $this->db->enableExceptions($exceptions);
        $denied = false;
        $this->db->setAuthorizer(static function (int $action, ?string $operation) use ($control, &$denied): int {
            if ($action === SQLite3::SAVEPOINT && $operation === $control && !$denied) {
                $denied = true;
                return SQLite3::DENY;
            }
            return SQLite3::OK;
        });
        $result = $this->runner->runSavepoint(function (): \App\Core\Models\Result {
            $this->insert('inner');
            return \App\Core\Models\Result::success();
        }, 'refused control');
        $this->db->setAuthorizer(null);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(1, $this->rowCount());
        self::assertTrue($this->db->exec('ROLLBACK'));
        self::assertSame(0, $this->rowCount());
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        self::assertTrue($this->db->exec('ROLLBACK'));
        self::assertSame($exceptions, $this->db->enableExceptions(false));
    }

    /**
     * With no enclosing transaction the write lock is held before the callback's first write.
     *
     * A deferred transaction would leave it free until then, and in WAL mode a writer that
     * commits in between leaves the deferred one unable to write at all.
     */
    public function testATopLevelSavepointHoldsTheWriteLockFromTheStart(): void
    {
        $path = $this->createTemporaryDirectory('txn-top') . '/top.sqlite';
        $subject = new SqliteConnection($path);
        $subject->exec('PRAGMA journal_mode=WAL');
        $subject->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $other = new SqliteConnection($path);
        $other->busyTimeout(0);
        $runner = new SqliteTransactionRunner($subject, $this->logger, new SqliteRetryPolicy(1, 0));

        try {
            $result = $this->withoutSqliteWarnings(fn() => $runner->runSavepoint(static function () use ($other): \App\Core\Models\Result {
                $otherCouldWrite = $other->exec('BEGIN IMMEDIATE');
                if ($otherCouldWrite) {
                    $other->exec('ROLLBACK');
                }
                return \App\Core\Models\Result::successWithBool($otherCouldWrite);
            }, 'top level'));

            self::assertTrue($result->isSuccess());
            self::assertFalse($result->getValue(), 'another connection took the write lock inside the transaction');
        } finally {
            $other->close();
            $subject->close();
        }
    }

    /**
     * A write that does not wait answers a no-op and writes nothing while another connection holds
     * the write lock, does not run its callback, and leaves the connection's busy timeout as it
     * was, so the caller can keep what it holds and try again.
     */
    public function testAWriteThatDoesNotWaitKeepsItsWorkWhileAnotherConnectionWrites(): void
    {
        $path = $this->createTemporaryDirectory('txn-unless-busy') . '/unless-busy.sqlite';
        $subject = new SqliteConnection($path);
        $subject->exec('PRAGMA journal_mode=WAL');
        $subject->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $subject->busyTimeout(5000);
        $other = new SqliteConnection($path);
        $runner = new SqliteTransactionRunner($subject, $this->logger, new SqliteRetryPolicy(1, 0));
        $ran = 0;
        $write = static function () use ($subject, &$ran): \App\Core\Models\Result {
            $ran++;
            $subject->exec('INSERT INTO t (id) VALUES (' . $ran . ')');

            return \App\Core\Models\Result::success();
        };

        try {
            $other->exec('BEGIN IMMEDIATE');
            $startedAt = microtime(true);
            $kept = $this->withoutSqliteWarnings(fn() => $runner->runSavepointUnlessBusy($write, 'unless busy'));
            $waited = microtime(true) - $startedAt;
            $whileHeld = [$kept->isNoOp(), $ran, $subject->querySingle('PRAGMA busy_timeout')];
            $other->exec('COMMIT');
            $written = $runner->runSavepointUnlessBusy($write, 'unless busy');

            self::assertSame([true, 0, 5000], $whileHeld);
            self::assertLessThan(1.0, $waited, 'The write does not wait for the lock.');
            self::assertTrue($written->isSuccess());
            self::assertSame([1, 1], [$ran, (int) $subject->querySingle('SELECT COUNT(*) FROM t')]);
        } finally {
            $other->close();
            $subject->close();
        }
    }

    /**
     * A cache write of one attached database waits at most its short wait while another connection
     * holds that database, then answers false without running its callback, and leaves the
     * connection's busy timeout and no transaction behind. Another connection holding the main
     * database does not stop it, because it locks only the database it writes.
     */
    public function testAWriteOfOneDatabaseUnlessBusyWaitsOnlyItsShortWaitForThatDatabase(): void
    {
        $dir = $this->createTemporaryDirectory('txn-on-unless-busy');
        $subject = new SqliteConnection($dir . '/main.sqlite');
        $subject->exec('PRAGMA journal_mode=WAL');
        $subject->exec('CREATE TABLE m (id INTEGER PRIMARY KEY)');
        $subject->exec("ATTACH DATABASE '" . $dir . "/runtime.sqlite' AS runtime");
        $subject->exec('PRAGMA runtime.journal_mode=WAL');
        $subject->exec('CREATE TABLE runtime.r (id INTEGER PRIMARY KEY)');
        $subject->busyTimeout(5000);
        $runner = new SqliteTransactionRunner($subject, $this->logger, new SqliteRetryPolicy(1, 0));
        $ran = 0;
        $write = static function () use ($subject, &$ran): bool {
            $ran++;

            return $subject->exec('INSERT INTO runtime.r (id) VALUES (' . $ran . ')');
        };
        $holder = new SqliteConnection($dir . '/runtime.sqlite');
        $mainHolder = new SqliteConnection($dir . '/main.sqlite');

        try {
            $holder->exec('BEGIN IMMEDIATE');
            $startedAt = microtime(true);
            $skipped = $this->withoutSqliteWarnings(fn() => $runner->runImmediateOnUnlessBusy('runtime', 'r', $write, 'cache write', 200));
            $waited = microtime(true) - $startedAt;
            $whileHeld = [$skipped, $ran, $subject->querySingle('PRAGMA busy_timeout'), $subject->inTransaction()];
            $holder->exec('COMMIT');
            $mainHolder->exec('BEGIN IMMEDIATE');
            $written = $runner->runImmediateOnUnlessBusy('runtime', 'r', $write, 'cache write', 200);
            $mainHolder->exec('ROLLBACK');

            self::assertSame([false, 0, 5000, false], $whileHeld);
            self::assertGreaterThanOrEqual(0.15, $waited, 'The write waits its short wait for the lock.');
            self::assertLessThan(2.0, $waited, 'The write does not wait out the busy timeout.');
            self::assertTrue($written, 'A held main database does not stop a write of runtime alone.');
            self::assertSame(1, (int) $subject->querySingle('SELECT COUNT(*) FROM runtime.r'));
        } finally {
            $holder->close();
            $mainHolder->close();
            $subject->close();
        }
    }

    /** A cache write's false answer rolls it back, and inside a transaction it is a savepoint. */
    public function testAWriteOfOneDatabaseUnlessBusyRollsBackAFalseAnswerAndNestsInATransaction(): void
    {
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->db->exec('CREATE TABLE runtime.r (id INTEGER PRIMARY KEY)');
        $failed = $this->runner->runImmediateOnUnlessBusy('runtime', 'r', function (): bool {
            $this->db->exec('INSERT INTO runtime.r (id) VALUES (1)');

            return false;
        }, 'cache write', 100);
        $this->db->exec('BEGIN IMMEDIATE');
        $this->insert('outer');
        $nested = $this->runner->runImmediateOnUnlessBusy('runtime', 'r', fn(): string => $this->db->exec('INSERT INTO runtime.r (id) VALUES (2)') ? 'kept' : 'lost', 'cache write', 100);
        $stillOpen = $this->db->inTransaction();
        $this->db->exec('COMMIT');

        self::assertFalse($failed);
        self::assertSame(['kept', true], [$nested, $stillOpen]);
        self::assertSame([2], array_map('intval', [$this->db->querySingle('SELECT group_concat(id) FROM runtime.r')]));
        self::assertSame(1, $this->rowCount());
    }

    /** Inside an enclosing transaction the write is a savepoint, because the lock is held already. */
    public function testAWriteThatDoesNotWaitIsASavepointInsideATransaction(): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        $this->insert('outer');
        $result = $this->runner->runSavepointUnlessBusy(function (): \App\Core\Models\Result {
            $this->insert('inner');

            return \App\Core\Models\Result::success();
        }, 'nested');

        self::assertTrue($this->db->inTransaction(), 'The enclosing transaction stays open.');
        self::assertTrue($result->isSuccess());
        $this->db->exec('ROLLBACK');
        self::assertSame(0, $this->rowCount());
    }

    /** @return array<string, array{bool, string}> */
    public static function refusedSavepointControls(): array
    {
        return [
            'begin normal' => [false, 'BEGIN'],
            'begin exceptions' => [true, 'BEGIN'],
            'release normal' => [false, 'RELEASE'],
            'release exceptions' => [true, 'RELEASE'],
        ];
    }

    private function rowCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM t');
    }

    private function insert(string $name): void
    {
        $this->db->exec("INSERT INTO t (name) VALUES ('" . SQLite3::escapeString($name) . "')");
    }

    //  Commit path

    public function testCommitsAndReturnsANonFalseResultUnchanged(): void
    {
        $result = $this->runner->runImmediate(function () {
            $this->insert('a');
            $this->insert('b');
            return 'payload';
        });

        // The exact callback return value is passed back untouched…
        self::assertSame('payload', $result);
        // …and because it committed, both rows survive after the transaction closes.
        self::assertSame(2, $this->rowCount());
    }

    public function testCommittedWritesAreDurableOutsideTheTransaction(): void
    {
        $this->runner->runImmediate(function () {
            $this->insert('kept');
            return true;
        });

        // Reading with a fresh statement (no open transaction) proves the COMMIT reached the DB,
        // not just the in-transaction view.
        self::assertSame('kept', $this->db->querySingle('SELECT name FROM t WHERE id = 1'));
    }

    public function testPassesBackNonBooleanTruthyPayloads(): void
    {
        $payload = ['rows' => 7];
        $result = $this->runner->runImmediate(fn() => $payload);

        self::assertSame($payload, $result);
    }

    public function testCommitsAndReturnsAZeroResult(): void
    {
        // 0 is falsy but is NOT the `false` sentinel, so it must commit and be returned as 0.
        // the guard is `=== false`, not a loose truthiness check.
        $result = $this->runner->runImmediate(function () {
            $this->insert('zero');
            return 0;
        });

        self::assertSame(0, $result);
        self::assertSame(1, $this->rowCount());
    }

    //  Abort-by-callback (the partial-write contract)

    public function testCallbackReturningFalseRollsBackPartialWrites(): void
    {
        $result = $this->runner->runImmediate(function () {
            // These writes happen INSIDE the transaction and must not survive the abort.
            $this->insert('partial-1');
            $this->insert('partial-2');
            return false;
        });

        self::assertFalse($result);
        // The abort discarded every row the callback wrote before returning false.
        self::assertSame(0, $this->rowCount());
    }

    public function testReturnsFalseSentinelToTheCaller(): void
    {
        $result = $this->runner->runImmediate(fn() => false);

        self::assertFalse($result);
    }

    //  Throw path

    public function testThrownExceptionRollsBackAndReturnsFalse(): void
    {
        $this->logger->expects(self::atLeastOnce())->method('error');

        $result = $this->runner->runImmediate($this->operationThatWritesThenThrows('doomed'));

        // A throw is a failure: the sentinel comes back and the row is gone.
        self::assertFalse($result);
        self::assertSame(0, $this->rowCount());
    }

    public function testDoesNotSwallowTheThrowAsACommit(): void
    {
        // Guards against a regression where a caught throwable falls through to COMMIT: the row
        // written before the throw must not be persisted.
        $this->runner->runImmediate($this->operationThatWritesThenThrows('should-vanish'));

        self::assertSame(0, $this->rowCount());
    }

    /**
     * A transaction body that inserts a row and then fails partway through with a Throwable.
     * the realistic "a repository call blew up mid-write" scenario. The throw is produced by a
     * stubbed collaborator via willThrowException (house rule NoThrowOutsideBootstrapRule forbids
     * a literal `throw`, even in tests), and the exception propagates out of the callback into the
     * runner's `catch (\Throwable)`.
     */
    private function operationThatWritesThenThrows(string $rowName): callable
    {
        $failingCollaborator = self::createStub(LoggerInterface::class);
        $failingCollaborator->method('info')
            ->willThrowException(new \RuntimeException('operation failed mid-transaction'));

        return function () use ($rowName, $failingCollaborator) {
            $this->insert($rowName);
            $failingCollaborator->info('trigger'); // stubbed to throw
            return true;
        };
    }

    //  Begin-failure path (non-retryable)

    public function testReturnsFalseWhenBeginCannotStart(): void
    {
        // Opening an outer transaction on the same connection makes the runner's own
        // `BEGIN IMMEDIATE` fail ("cannot start a transaction within a transaction"). That error
        // is not busy/locked, so it is non-retryable and must surface as the `false` sentinel
        // rather than run the callback.
        $this->db->exec('BEGIN IMMEDIATE');

        /** @var bool $ran a by-ref closure flag; annotated so PHPStan doesn't pin it to literal false */
        $ran = false;
        // SQLite3::exec() also emits an E_WARNING for the failed BEGIN; that warning is the
        // expected side channel of the path under test, so swallow it while keeping the return
        // value (which is what the production code actually branches on).
        $result = $this->withoutSqliteWarnings(fn() => $this->runner->runImmediate(function () use (&$ran) {
            $ran = true;
            return true;
        }));

        self::assertFalse($result);
        self::assertFalse($ran, 'callback must not run when BEGIN fails');

        $this->db->exec('ROLLBACK');
    }

    /**
     * @template TReturn
     * @param callable():TReturn $fn
     * @return TReturn
     */
    private function withoutSqliteWarnings(callable $fn): mixed
    {
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    //  Busy/locked retry (real contention)

    public function testRetriesThenGivesUpUnderRealWriteContention(): void
    {
        // A file-backed DB lets a SECOND connection hold a write lock so the runner's
        // BEGIN IMMEDIATE genuinely returns SQLITE_BUSY. The only honest way to exercise the
        // bounded-retry loop. With attempts=2 and a tiny delay it retries once, then gives up.
        $path = $this->createTemporaryDirectory('txn') . '/txn.sqlite';

        $holder = new SqliteConnection($path);
        $holder->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $holder->busyTimeout(0);

        $subject = new SqliteConnection($path);
        $subject->busyTimeout(0);
        $runner = new SqliteTransactionRunner($subject, $this->logger, new SqliteRetryPolicy(2, 1000));

        // Hold an exclusive write lock for the duration of the run.
        $holder->exec('BEGIN IMMEDIATE');
        $holder->exec('INSERT INTO t (id) VALUES (1)');

        /** @var bool $ran a by-ref closure flag; annotated so PHPStan doesn't pin it to literal false */
        $ran = false;
        // The contended BEGIN emits an E_WARNING ("database is locked") on each attempt; that is
        // the expected engine signal for this path, so silence it and assert on the return value.
        $result = $this->withoutSqliteWarnings(fn() => $runner->runImmediate(function () use (&$ran) {
            $ran = true;
            return true;
        }));

        self::assertFalse($result, 'contended write must exhaust retries and return the sentinel');
        self::assertFalse($ran, 'callback never runs because BEGIN never succeeds');
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError($subject->lastErrorCode(), $subject->lastErrorMsg()));

        $holder->exec('ROLLBACK');
        $subject->close();
        $holder->close();
        @unlink($path);
    }

    /**
     * A `COMMIT` that stays busy leaves its own error on the connection after the runner's
     * `ROLLBACK`, which is what a caller reads to call the run contended.
     *
     * In rollback-journal mode a `COMMIT` needs the exclusive lock, which a reader holding
     * a shared lock on another connection refuses.
     */
    public function testACommitThatStaysBusyLeavesItsErrorOnTheConnection(): void
    {
        $path = $this->createTemporaryDirectory('txn-commit') . '/commit.sqlite';
        $subject = new SqliteConnection($path);
        $subject->exec('PRAGMA journal_mode = DELETE');
        $subject->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $subject->busyTimeout(0);

        $reader = new SqliteConnection($path);
        $reader->exec('BEGIN');
        $reader->querySingle('SELECT count(*) FROM t');

        $runner = new SqliteTransactionRunner($subject, $this->logger, new SqliteRetryPolicy(2, 1000));
        $result = $runner->runImmediate(function () use ($subject): bool {
            return $subject->exec('INSERT INTO t (id) VALUES (1)');
        });
        $error = [$subject->lastErrorCode(), $subject->lastErrorMsg()];
        $rows = $reader->querySingle('SELECT count(*) FROM t');

        $reader->exec('ROLLBACK');
        $reader->close();
        $afterRollback = $subject->querySingle('SELECT count(*) FROM t');
        $subject->close();

        self::assertFalse($result, 'a commit that stays busy exhausts its retries');
        self::assertSame([5, 'database is locked'], $error);
        self::assertSame(0, $rows);
        self::assertSame(0, $afterRollback, 'the runner rolled the write back');
    }

    /** A callback that returns false after a failed write leaves that write's error. */
    public function testACallbackFailureLeavesItsErrorAfterTheRollback(): void
    {
        $result = $this->runner->runImmediate(function (): bool {
            $this->insert('kept');

            return $this->db->exec('INSERT INTO missing VALUES (1)');
        });

        self::assertFalse($result);
        self::assertSame([1, 'no such table: missing'], [$this->db->lastErrorCode(), $this->db->lastErrorMsg()]);
        self::assertSame(0, $this->rowCount());
    }

    /**
     * A callback that throws something other than `SQLite3Exception` is not retried, even when
     * the connection's last error reads busy, because that error may belong to a statement
     * the callback handled before it threw.
     */
    public function testAThrowOtherThanASqliteExceptionIsNotRetried(): void
    {
        $db = new BusyReportingConnection(':memory:');
        $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $runner = new SqliteTransactionRunner($db, $this->logger, new SqliteRetryPolicy(3, 0));
        $failingCollaborator = self::createStub(LoggerInterface::class);
        $failingCollaborator->method('info')->willThrowException(new \RuntimeException('database is gone'));
        $runs = 0;

        $result = $runner->runImmediate(function () use ($failingCollaborator, &$runs): bool {
            $runs++;
            $failingCollaborator->info('trigger');

            return true;
        });
        $db->close();

        self::assertFalse($result);
        self::assertSame(1, $runs);
    }

    /** Exception mode keeps a nested write subject to the enclosing transaction's rollback. */
    public function testExceptionModeSavepointDoesNotCommitTheOuterTransaction(): void
    {
        $this->db->enableExceptions(true);
        self::assertTrue($this->db->exec('BEGIN'));
        $result = $this->runner->runSavepoint(function (): \App\Core\Models\Result {
            $this->insert('inner');
            return \App\Core\Models\Result::successWithInt(1);
        }, 'exception mode nested write');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $this->rowCount());
        self::assertTrue($this->db->enableExceptions(true));
        self::assertTrue($this->db->exec('ROLLBACK'));
        self::assertSame(0, $this->rowCount());
    }
}

/** A connection whose last error always reads as a lock, whatever ran last. */
final class BusyReportingConnection extends SqliteConnection
{
    public function lastErrorCode(): int
    {
        return 5;
    }

    public function lastErrorMsg(): string
    {
        return 'database is locked';
    }
}
