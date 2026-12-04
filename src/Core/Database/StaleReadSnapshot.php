<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * Recognizes a connection stuck on a stale WAL read snapshot, which is the one failure that
 * looks like a busy database and is not one.
 *
 * In WAL mode a connection with an unfinished read, a `SqliteResultSet` still referenced or a
 * deferred `BEGIN` whose first statement was a SELECT, holds a read transaction pinned to
 * the database as it was when that read started. Once another connection appends to the WAL
 * that snapshot cannot be upgraded to a write, and every write on it returns SQLITE_BUSY and
 * "database is locked", which is the code and the wording a contended database produces.
 *
 * The two conditions differ in every respect:
 *
 * | | contended database | stale read snapshot |
 * |---|---|---|
 * | who is blocking | another connection's write lock | this connection's own read |
 * | `busy_timeout` | waits it out | never fires, because there is no lock to wait for |
 * | retrying | eventually succeeds | fails identically, forever |
 * | another process writing | also blocked | unaffected, and writes normally |
 * | ends when | the other writer commits | the read ends, or the connection reopens |
 *
 * On a long-lived FrankenPHP worker the process never dies, so one leaked result set turns
 * every later write in that worker into a failure while the background runner beside it
 * writes and the database is free. A fresh NAS install produced 37 consecutive
 * `database is locked` lines from one worker thread, with an unrelated `BEGIN IMMEDIATE`
 * taking the write lock on the same file in 0.00 s throughout, and a server restart as the
 * only cure.
 *
 * Two questions tell them apart, asked in cost order and only on a write that has exhausted
 * its busy retry:
 *
 *  1. Is this connection in autocommit? A `BEGIN` that succeeds proves no
 *     application-owned transaction is open, and it is undone at once. A `BEGIN` that is
 *     refused means a transaction is open, the write belongs to it, its owner is about to
 *     roll back, and nothing here interferes.
 *  2. Is the database free? A second short-lived connection takes `BEGIN IMMEDIATE`, the
 *     real write lock, and releases it. When that succeeds there is no contention to blame
 *     and the obstacle is the caller's own connection.
 *
 * Both answering yes is the diagnosis. The first question measured 1.2 us on a healthy
 * connection, the second opens one file handle, and neither runs unless a write has already
 * failed.
 *
 * @see SqliteStatementRunner::execute() for the caller and the recovery it drives.
 */
final class StaleReadSnapshot
{
    /**
     * Whether the connection is in autocommit, meaning no explicit transaction of the
     * application's own is open on it.
     *
     * It starts a deferred transaction and undoes it at once. `BEGIN` takes no lock and
     * touches no data, so a connection that accepts one was in autocommit and is again by
     * the time this returns. A connection that refuses one is inside somebody's transaction,
     * and the caller leaves it alone.
     *
     * The connection's last error is the same afterwards, so a caller that asks this after a
     * failed write still reports that write's code and message.
     */
    public static function connectionIsInAutocommit(SqliteConnection $db, LoggerInterface $logger): bool
    {
        try {
            $previous = $db->enableExceptions(false);
            try {
                return $db->keepingLastError(static function () use ($db): bool {
                    if ($db->exec('BEGIN') === false) {
                        return false;
                    }

                    $db->exec('ROLLBACK');

                    return true;
                });
            } finally {
                $db->enableExceptions($previous);
            }
        } catch (\Throwable $throwable) {
            // A closed connection cannot be inside a transaction, and it is a reachable
            // state rather than a broken one. A restore on Windows releases the handle
            // before swapping the file, so the next unit-of-work boundary asks a connection
            // that is down.
            $logger->debug(
                'Autocommit could not be probed — the connection is not usable: '
                . $throwable->getMessage(),
                LogCategory::forClass(self::class),
            );

            return true;
        }
    }

    /**
     * Whether a different connection can take the write lock on $dbPath right now.
     *
     * It is the measurement that makes the diagnosis a fact rather than a guess. It opens
     * its own connection with no busy timeout, so a database that is held answers no at once
     * instead of waiting, and it takes `BEGIN IMMEDIATE`, the real write lock, rather than a
     * deferred transaction that would succeed against a fully locked file and prove nothing.
     *
     * It uses `SQLITE3_OPEN_READWRITE` without `SQLITE3_OPEN_CREATE`, so a probe never
     * creates a database file.
     */
    public static function databaseAcceptsWrites(string $dbPath, LoggerInterface $logger): bool
    {
        if ($dbPath === '' || !is_file($dbPath)) {
            return false;
        }

        try {
            $probe = new SqliteConnection($dbPath, SQLITE3_OPEN_READWRITE);
        } catch (\Throwable $throwable) {
            // The probe could not open the file, so whatever is wrong is not this
            // connection's own read snapshot and the caller does not reopen anything. A
            // database the app cannot open a second handle on is a finding of its own, and
            // it is the reason the recovery declined.
            $logger->warning(sprintf(
                'Could not open a probe connection to %s to test whether the database is '
                . 'free: %s',
                basename($dbPath),
                $throwable->getMessage(),
            ), LogCategory::forClass(self::class));

            return false;
        }

        $probe->busyTimeout(0);
        $acquired = $probe->exec('BEGIN IMMEDIATE');
        if ($acquired) {
            $probe->exec('ROLLBACK');
        }
        $probe->close();

        return (bool) $acquired;
    }

    /**
     * The full diagnosis. This connection's last operation failed busy, nothing else is
     * stopping it, and no transaction of the application's own is in flight, so it carries a
     * stale read snapshot and only ending that helps.
     *
     * The connection's last error is read first, and both questions leave it as it was.
     */
    public static function isCarriedBy(SqliteConnection $db, string $dbPath, LoggerInterface $logger): bool
    {
        if (!SqliteBusyRetry::isBusyOrLockedError($db->lastErrorCode(), $db->lastErrorMsg())) {
            return false;
        }

        return self::connectionIsInAutocommit($db, $logger) && self::databaseAcceptsWrites($dbPath, $logger);
    }
}
