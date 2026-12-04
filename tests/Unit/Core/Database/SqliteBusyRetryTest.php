<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SqliteBusyRetryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    // ---------------------------------------------------------------
    //  isBusyOrLockedError. Happy path
    // ---------------------------------------------------------------

    public function testIsBusyOrLockedErrorWithCodeSqliteBusy(): void
    {
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(5, ''));
    }

    public function testIsBusyOrLockedErrorWithCodeSqliteLocked(): void
    {
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(6, ''));
    }

    public function testIsBusyOrLockedErrorWithDatabaseIsLockedMessage(): void
    {
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(0, 'database is locked'));
    }

    public function testIsBusyOrLockedErrorWithDatabaseIsBusyMessage(): void
    {
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(0, 'database is busy'));
    }

    public function testIsBusyOrLockedErrorMessageCaseInsensitive(): void
    {
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(0, 'DATABASE IS LOCKED'));
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(0, 'Database Is Busy'));
    }

    /**
     * SQLITE_PROTOCOL, error code 15, is how a WAL reader reports that it could not take a
     * read-mark of the -shm file while other connections kept moving them, so it is a lock that
     * clears like busy, and SQLite's own documentation says to try again.
     */
    public function testALockingProtocolFailureIsALock(): void
    {
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(15, ''));
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(0, 'locking protocol'));
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(0, 'execute failed (15): Locking Protocol'));
    }

    /** A read that fails with error 15 is tried again, as a busy read is. */
    public function testALockingProtocolFailureIsTriedAgain(): void
    {
        $path = $this->createTemporaryFile('sbr-protocol', 'sbr-protocol.tmp');
        self::assertNotFalse($path);
        $holder = new SqliteConnection($path);
        $holder->exec('PRAGMA journal_mode=DELETE');
        $holder->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');

        // The engine cannot be made to answer 15 from inside one process, so this connection
        // reports a lock failure as 15 with SQLite's words for it, as a WAL reader would.
        $blocked = new class ($path) extends SqliteConnection {
            public function lastErrorCode(): int
            {
                return parent::lastErrorCode() === 5 ? 15 : parent::lastErrorCode();
            }

            public function lastErrorMsg(): string
            {
                return parent::lastErrorCode() === 5 ? 'locking protocol' : parent::lastErrorMsg();
            }
        };
        $blocked->busyTimeout(0);
        $stmt = $blocked->prepare("INSERT INTO t (v) VALUES ('blocked')");
        self::assertNotFalse($stmt);
        $holder->exec('BEGIN EXCLUSIVE');

        $codes = [];
        try {
            $result = SqliteBusyRetry::executeStatement(
                $blocked,
                $stmt,
                attempts: 3,
                baseDelayUs: 1000,
                onRetry: static function (int $attempt, int $max, int $delayUs, int $code) use (&$codes, $holder): void {
                    $codes[] = $code;
                    $holder->exec('ROLLBACK');
                },
            );

            self::assertNotFalse($result, 'the lock cleared before the second try, so the write went through');
            self::assertSame([15], $codes);
        } finally {
            $holder->close();
            $blocked->close();
            @unlink($path);
        }
    }

    public function testIsBusyOrLockedErrorWithUnrelatedCodeAndMessage(): void
    {
        self::assertFalse(SqliteBusyRetry::isBusyOrLockedError(1, 'no such table'));
        self::assertFalse(SqliteBusyRetry::isBusyOrLockedError(0, 'something else'));
    }

    // ---------------------------------------------------------------
    //  isReadOnlyError
    // ---------------------------------------------------------------

    public function testIsReadOnlyErrorWithCodeSqliteReadonly(): void
    {
        self::assertTrue(SqliteBusyRetry::isReadOnlyError(8, ''));
    }

    public function testIsReadOnlyErrorWithReadonlyMessage(): void
    {
        self::assertTrue(SqliteBusyRetry::isReadOnlyError(0, 'attempt to write a readonly database'));
    }

    public function testIsReadOnlyErrorWithHyphenatedReadOnlyMessage(): void
    {
        self::assertTrue(SqliteBusyRetry::isReadOnlyError(0, 'read-only file system'));
    }

    public function testIsReadOnlyErrorWithPermissionDeniedMessage(): void
    {
        self::assertTrue(SqliteBusyRetry::isReadOnlyError(0, 'permission denied'));
    }

    public function testIsReadOnlyErrorMessageCaseInsensitive(): void
    {
        self::assertTrue(SqliteBusyRetry::isReadOnlyError(0, 'READONLY'));
        self::assertTrue(SqliteBusyRetry::isReadOnlyError(0, 'Permission Denied'));
    }

    public function testIsReadOnlyErrorWithUnrelatedCodeAndMessage(): void
    {
        self::assertFalse(SqliteBusyRetry::isReadOnlyError(1, 'no such table'));
        self::assertFalse(SqliteBusyRetry::isReadOnlyError(0, 'something else'));
    }

    /** SQLITE_CORRUPT and SQLITE_NOTADB, by code, by an extended code, and by SQLite's own words. */
    public function testIsDamageErrorKnowsTheTwoDamageCodesAndTheirWords(): void
    {
        self::assertTrue(SqliteBusyRetry::isDamageError(11, ''));
        self::assertTrue(SqliteBusyRetry::isDamageError(26, ''));
        self::assertTrue(SqliteBusyRetry::isDamageError(267, ''));
        self::assertTrue(SqliteBusyRetry::isDamageError(0, 'step failed (11): Database disk image is malformed'));
        self::assertTrue(SqliteBusyRetry::isDamageError(0, 'file is not a database'));
        self::assertTrue(SqliteBusyRetry::isDamageError(0, 'file is encrypted or is not a database'));
    }

    public function testIsDamageErrorWithBusyFullReadOnlyOrUnrelatedFailures(): void
    {
        self::assertFalse(SqliteBusyRetry::isDamageError(5, 'database is locked'));
        self::assertFalse(SqliteBusyRetry::isDamageError(13, 'database or disk is full'));
        self::assertFalse(SqliteBusyRetry::isDamageError(8, 'attempt to write a readonly database'));
        self::assertFalse(SqliteBusyRetry::isDamageError(1, 'no such table: events'));
    }

    // ---------------------------------------------------------------
    //  isBusyOrLockedError ≠ isReadOnlyError (mutual exclusion)
    // ---------------------------------------------------------------

    public function testBusyErrorIsNotReadOnly(): void
    {
        self::assertTrue(SqliteBusyRetry::isBusyOrLockedError(5, ''));
        self::assertFalse(SqliteBusyRetry::isReadOnlyError(5, ''));
    }

    public function testReadOnlyErrorIsNotBusy(): void
    {
        self::assertTrue(SqliteBusyRetry::isReadOnlyError(8, ''));
        self::assertFalse(SqliteBusyRetry::isBusyOrLockedError(8, ''));
    }

    // ---------------------------------------------------------------
    //  formatUserError
    // ---------------------------------------------------------------

    public function testFormatUserErrorForReadOnly(): void
    {
        $result = SqliteBusyRetry::formatUserError(8, 'readonly', '/data/media.db', 'write');
        self::assertStringContainsString('read-only', $result);
        self::assertStringContainsString('/data/media.db', $result);
        self::assertStringContainsString('-wal/-shm', $result);
    }

    public function testFormatUserErrorForPermissionDenied(): void
    {
        $result = SqliteBusyRetry::formatUserError(0, 'permission denied', '/data/media.db', 'write');
        self::assertStringContainsString('read-only', $result);
        self::assertStringContainsString('/data/media.db', $result);
    }

    public function testFormatUserErrorForOtherError(): void
    {
        $result = SqliteBusyRetry::formatUserError(1, 'no such table: xyz', '/data/media.db', 'read');
        self::assertStringContainsString('Database error during read', $result);
        self::assertStringContainsString('no such table: xyz', $result);
        self::assertStringContainsString('media.db', $result);
    }

    // ---------------------------------------------------------------
    //  executeStatement. Readonly database must degrade gracefully
    // ---------------------------------------------------------------

    /**
     * A write against a read-only database must return false (so callers can
     * translate it into a Result::databaseFailure), NOT let SQLite3Stmt::execute()
     * emit an escalating PHP warning. The warning is suppressed inside
     * executeStatement(); if it were not, PHPUnit's error handler. Like the CLI
     * bootstrap's. Would surface it and fail this test, mirroring the production
     * crash it guards against.
     */
    public function testExecuteStatementOnReadonlyDatabaseReturnsFalseWithoutEscalatingWarning(): void
    {
        $path = $this->createTemporaryFile('sbr-ro', 'sbr-ro.tmp');
        self::assertNotFalse($path);

        // Create the schema with a writable connection, then close it.
        $writable = new SqliteConnection($path);
        $writable->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
        $writable->close();

        // Reopen strictly read-only and attempt a write. This yields SQLITE_READONLY.
        $readonly = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        $stmt = $readonly->prepare('INSERT INTO t (v) VALUES (:v)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':v', 'x', SQLITE3_TEXT);

        $result = SqliteBusyRetry::executeStatement($readonly, $stmt, attempts: 1);

        self::assertFalse($result, 'A write to a read-only database must return false, not throw/escalate.');
        self::assertTrue(
            SqliteBusyRetry::isReadOnlyError($readonly->lastErrorCode(), $readonly->lastErrorMsg()),
            'The failure must be classified as a read-only error.',
        );

        $readonly->close();
        @unlink($path);
    }

    // ---------------------------------------------------------------
    //  executeStatement. The retry loop itself
    //
    //  Round 8-b. Everything above tests the two *classifiers* and the read-only
    //  degradation. Nothing drove the loop they exist to steer, so its attempt
    //  count, its backoff and its shipped defaults were all unheld. Eight mutants,
    //  including one that turns "never retry a read-only error" into "never retry
    //  anything".
    //
    //  A genuine SQLITE_BUSY is produced rather than simulated: a second connection
    //  holds a BEGIN EXCLUSIVE while this one writes, with busyTimeout(0) so SQLite
    //  reports the contention instead of waiting it out. Both statements are prepared
    //  BEFORE the lock is taken. An exclusive lock blocks prepare() too, which is not
    //  the failure under test.
    // ---------------------------------------------------------------

    /**
     * @param callable(SqliteConnection, SqliteStatement): void $exercise
     */
    private function underAnExclusiveLock(callable $exercise): void
    {
        $path = $this->createTemporaryFile('sbr-busy', 'sbr-busy.tmp');
        self::assertNotFalse($path);

        $holder = new SqliteConnection($path);
        $holder->exec('PRAGMA journal_mode=DELETE');
        $holder->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');

        $blocked = new SqliteConnection($path);
        $blocked->busyTimeout(0);
        $stmt = $blocked->prepare("INSERT INTO t (v) VALUES ('blocked')");
        self::assertNotFalse($stmt, 'the statement must be prepared before the lock exists');

        $holder->exec('BEGIN EXCLUSIVE');
        $holder->exec("INSERT INTO t (v) VALUES ('held')");

        try {
            $exercise($blocked, $stmt);
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
            $blocked->close();
            @unlink($path);
        }
    }

    /**
     * A busy database IS retried, and the backoff grows linearly with the attempt.
     *
     * Kills `43:IfNegation`. Inverting the read-only guard makes every failure return
     * immediately, so contention that would have cleared on the second try becomes a
     * hard error. Also kills `21:IncrementInteger`/`21:DecrementInteger` indirectly by
     * pinning that the delay handed to the callback is `baseDelayUs * attempt`.
     */
    public function testABusyDatabaseIsRetriedWithALinearBackoff(): void
    {
        $this->underAnExclusiveLock(function (SqliteConnection $db, SqliteStatement $stmt): void {
            $calls = [];
            $result = SqliteBusyRetry::executeStatement(
                $db,
                $stmt,
                attempts: 3,
                baseDelayUs: 1000,
                onRetry: static function (int $attempt, int $max, int $delayUs, int $code) use (&$calls): void {
                    $calls[] = ['attempt' => $attempt, 'max' => $max, 'delayUs' => $delayUs, 'code' => $code];
                },
            );

            self::assertFalse($result, 'the lock never clears, so the call still fails');
            self::assertTrue(SqliteBusyRetry::isBusyOrLockedError($db->lastErrorCode(), $db->lastErrorMsg()));

            // Three attempts means two waits. The last failure is not retried.
            self::assertSame([
                ['attempt' => 1, 'max' => 3, 'delayUs' => 1000, 'code' => 5],
                ['attempt' => 2, 'max' => 3, 'delayUs' => 2000, 'code' => 5],
            ], $calls);
        });
    }

    /**
     * The shipped defaults are five attempts and a 100 ms base delay. The numbers every
     * caller that passes neither argument inherits. Kills
     * `20:IncrementInteger`/`20:DecrementInteger` and
     * `21:IncrementInteger`/`21:DecrementInteger`.
     */
    public function testTheShippedDefaultsAreFiveAttemptsAndAHundredMillisecondBase(): void
    {
        $this->underAnExclusiveLock(function (SqliteConnection $db, SqliteStatement $stmt): void {
            $calls = [];
            SqliteBusyRetry::executeStatement(
                $db,
                $stmt,
                onRetry: static function (int $attempt, int $max, int $delayUs) use (&$calls): void {
                    $calls[] = [$attempt, $max, $delayUs];
                },
            );

            self::assertCount(4, $calls, 'five attempts means four waits');
            self::assertSame([1, 5, 100000], $calls[0]);
            self::assertSame([4, 5, 400000], $calls[3]);
        });
    }

    /**
     * `attempts: 1` means one try and no wait. Kills `25:IncrementInteger`. A floor of
     * 2 in `max(1, $attempts)` gives every caller one retry they did not ask for, which
     * on a contended database doubles the time a "no retry" call takes to fail.
     */
    public function testAskingForASingleAttemptRetriesNothing(): void
    {
        $this->underAnExclusiveLock(function (SqliteConnection $db, SqliteStatement $stmt): void {
            $calls = 0;
            $result = SqliteBusyRetry::executeStatement(
                $db,
                $stmt,
                attempts: 1,
                baseDelayUs: 1000,
                onRetry: static function () use (&$calls): void {
                    $calls++;
                },
            );

            self::assertFalse($result);
            self::assertSame(0, $calls);
        });
    }

    /**
     * A nonsensical attempt count is floored to one *attempt*, not to none: the
     * statement still runs. Kills `25:DecrementInteger`. `max(0, $attempts)` makes the
     * loop body unreachable, so a caller passing 0 silently performs no write at all and
     * is told `false` as though the database had refused it.
     */
    public function testZeroAttemptsStillExecutesTheStatementOnce(): void
    {
        $path = $this->createTemporaryFile('sbr-zero', 'sbr-zero.tmp');
        self::assertNotFalse($path);

        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
        $stmt = $db->prepare("INSERT INTO t (v) VALUES ('written')");
        self::assertNotFalse($stmt);

        $result = SqliteBusyRetry::executeStatement($db, $stmt, attempts: 0);

        self::assertNotFalse($result, 'the floor is one attempt, so the write happens');
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM t'));

        $db->close();
        @unlink($path);
    }

    /**
     * The backoff has a floor of one microsecond, so a caller that asks for no delay
     * still yields the CPU between attempts rather than spinning. Kills
     * `51:IncrementInteger`/`51:DecrementInteger` on `max(1, $baseDelayUs)`. Revealed
     * by the tests above, which first reached this line.
     */
    public function testTheBackoffHasAFloorOfOneMicrosecond(): void
    {
        $this->underAnExclusiveLock(function (SqliteConnection $db, SqliteStatement $stmt): void {
            $delays = [];
            SqliteBusyRetry::executeStatement(
                $db,
                $stmt,
                attempts: 3,
                baseDelayUs: 0,
                onRetry: static function (int $attempt, int $max, int $delayUs) use (&$delays): void {
                    $delays[] = $delayUs;
                },
            );

            self::assertSame([1, 2], $delays, 'the floor is 1us, still multiplied by the attempt');
        });
    }

    /**
     * The policy overload forwards both knobs rather than re-deriving them.
     */
    public function testThePolicyOverloadForwardsItsAttemptsAndDelay(): void
    {
        $this->underAnExclusiveLock(function (SqliteConnection $db, SqliteStatement $stmt): void {
            $calls = [];
            SqliteBusyRetry::executeStatementWithPolicy(
                $db,
                $stmt,
                new \App\Core\Database\SqliteRetryPolicy(2, 1500),
                static function (int $attempt, int $max, int $delayUs) use (&$calls): void {
                    $calls[] = [$attempt, $max, $delayUs];
                },
            );

            self::assertSame([[1, 2, 1500]], $calls);
        });
    }
}
