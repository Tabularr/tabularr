<?php

declare(strict_types=1);

namespace App\Core\Database;

final class SqliteBusyRetry
{
    /**
     * Executes a prepared statement with bounded retry on SQLITE_BUSY and SQLITE_LOCKED.
     *
     * A try that already waited the connection's whole busy timeout is not run again, as
     * {@see self::waitedOutTheBusyTimeout()} describes, unless Optimize Databases compacts the
     * database, which {@see self::waitsForCompaction()} waits out.
     *
     * @param callable(int, int, int, int, string):void|null $onRetry
     */
    public static function executeStatement(
        SqliteConnection $db,
        SqliteStatement  $stmt,
        int              $attempts = 5,
        int              $baseDelayUs = 100000,
        ?callable        $onRetry = null,
    ): SqliteResultSet|false {
        $maxAttempts = max(1, $attempts);

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $tryStarted = hrtime(true);
            $result = $stmt->execute();
            if ($result !== false) {
                return $result;
            }

            $errorCode = $db->lastErrorCode();
            $errorMessage = $db->lastErrorMsg();

            // A read-only error is permanent and is never retried.
            if (self::isReadOnlyError($errorCode, $errorMessage)) {
                return false;
            }

            if (!self::isBusyOrLockedError($errorCode, $errorMessage)) {
                return false;
            }
            if (self::waitsForCompaction()) {
                $attempt--;
                continue;
            }
            if ($attempt >= $maxAttempts) {
                return false;
            }
            if (self::waitedOutTheBusyTimeout($db, $tryStarted, new SqliteRetryPolicy($maxAttempts, $baseDelayUs))) {
                return false;
            }

            $delayUs = max(1, $baseDelayUs) * $attempt;
            if ($onRetry !== null) {
                $onRetry($attempt, $maxAttempts, $delayUs, $errorCode, $errorMessage);
            }
            usleep($delayUs);
        }

        return false;
    }

    /**
     * @param callable(int, int, int, int, string):void|null $onRetry
     */
    public static function executeStatementWithPolicy(
        SqliteConnection  $db,
        SqliteStatement   $stmt,
        SqliteRetryPolicy $policy,
        ?callable         $onRetry = null,
    ): SqliteResultSet|false {
        return self::executeStatement(
            $db,
            $stmt,
            $policy->attempts(),
            $policy->baseDelayUs(),
            $onRetry,
        );
    }

    /**
     * Waits until Optimize Databases has compacted the database, when that is what keeps it busy,
     * and says whether it waited. The try is then made again and counts as none.
     *
     * Only a process on the command line waits, such as a task worker or the background runner,
     * because a web request that waited for minutes would hold one of the server's few threads.
     *
     * @param ?DatabaseCompaction $compaction The compaction of this data root by default.
     * @param string $sapi How PHP runs here, `PHP_SAPI` outside a test.
     */
    public static function waitsForCompaction(?DatabaseCompaction $compaction = null, string $sapi = PHP_SAPI): bool
    {
        $compaction ??= new DatabaseCompaction();
        if ($sapi !== 'cli' || !$compaction->isUnderWay()) {
            return false;
        }

        return $compaction->waitUntilOver();
    }

    /**
     * Whether a try that SQLite refused as busy, which began at $tryStarted on the hrtime clock,
     * already waited the connection's whole busy timeout.
     *
     * The busy handler waits that long inside each try before SQLite gives up, so a lock that
     * outlasted it would make each further try wait it again, and production's 30 seconds then
     * kept a read waiting about 90 seconds and a write about 150. Such a try is not repeated when
     * the busy timeout is at least as long as the waits between $policy's tries, because a shorter
     * one gains from the retries, which give the lock more time than the busy handler alone. A try
     * that SQLite refused at once, which it does when waiting cannot help, is always tried again.
     */
    public static function waitedOutTheBusyTimeout(SqliteConnection $db, int|float $tryStarted, SqliteRetryPolicy $policy): bool
    {
        $waitedMs = intdiv((int) (hrtime(true) - $tryStarted), 1_000_000);
        // The caller reads the busy error after this, so the PRAGMA leaves it in place.
        $busyTimeoutMs = $db->keepingLastError(static fn(): mixed => $db->querySingle('PRAGMA busy_timeout'));

        return is_int($busyTimeoutMs)
            && $busyTimeoutMs > 0
            && $busyTimeoutMs >= $policy->retryWaitMs()
            && $waitedMs >= $busyTimeoutMs;
    }

    /**
     * Detects a lock that clears on its own: SQLITE_BUSY (5), SQLITE_LOCKED (6), and
     * SQLITE_PROTOCOL (15), which is how a reader in WAL mode reports that it could not take a
     * read-mark of the -shm file while other connections kept moving them. SQLite's own
     * documentation says to try a statement that failed with 15 again, as with busy.
     */
    public static function isBusyOrLockedError(int $errorCode, string $errorMessage): bool
    {
        if (in_array($errorCode & 0xFF, [5, 6, 15], true)) {
            return true;
        }

        $normalized = strtolower($errorMessage);
        return str_contains($normalized, 'database is locked')
            || str_contains($normalized, 'database table is locked')
            || str_contains($normalized, 'database is busy')
            || str_contains($normalized, 'locking protocol');
    }

    /** Detects SQLITE_FULL, error code 13, which says a write found no room on its disk. */
    public static function isDiskFullError(int $errorCode, string $errorMessage): bool
    {
        return $errorCode === 13 || str_contains(strtolower($errorMessage), 'database or disk is full');
    }

    /**
     * Detects SQLITE_CORRUPT, error code 11, and SQLITE_NOTADB, error code 26, which say the
     * bytes of a database file are wrong, the same two codes {@see DatabaseDamageWatch} records.
     */
    public static function isDamageError(int $errorCode, string $errorMessage): bool
    {
        if (in_array($errorCode & 0xFF, [11, 26], true)) {
            return true;
        }

        $normalized = strtolower($errorMessage);
        return str_contains($normalized, 'database disk image is malformed')
            || str_contains($normalized, 'is not a database');
    }

    /**
     * Detects SQLITE_READONLY, error code 8, and the file-permission errors that never
     * succeed on retry.
     *
     * They usually mean the process user lacks write permission on the database file, its
     * directory, or the -wal and -shm companion files in WAL mode.
     */
    public static function isReadOnlyError(int $errorCode, string $errorMessage): bool
    {
        // SQLITE_READONLY.
        if ($errorCode === 8) {
            return true;
        }

        $normalized = strtolower($errorMessage);
        return str_contains($normalized, 'readonly')
            || str_contains($normalized, 'read-only')
            || str_contains($normalized, 'permission denied');
    }

    /**
     * Produces an error message for the UI.
     *
     * A read-only or permission error gets a message naming the database path. Any other
     * error carries the raw SQLite message and the database filename.
     */
    public static function formatUserError(int $errorCode, string $rawMessage, string $dbPath, string $operation): string
    {
        if (self::isReadOnlyError($errorCode, $rawMessage)) {
            return sprintf(
                'Database is read-only. Check permissions on %s and its -wal/-shm files.',
                $dbPath,
            );
        }

        return sprintf(
            'Database error during %s: %s (DB: %s)',
            $operation,
            $rawMessage,
            basename($dbPath),
        );
    }
}
