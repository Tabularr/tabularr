<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * A connection that can discard whatever state it is carrying and come back on the same
 * file, which is the in-process equivalent of restarting the server.
 *
 * {@see ReplaceableDatabase} follows a swapped file, and this resets a wedged connection.
 * They share an implementation in {@see \App\Core\Database\MainDatabase} and the
 * same close and reopen machinery, and they share no caller or moment. A replacement is
 * noticed at the top of a unit of work, by code that is not doing anything yet, while a
 * wedge is discovered by a write that has just failed inside one.
 *
 * That is why the interface is narrow. The statement runner is handed the ability to
 * un-wedge a connection and nothing else: no database, no schema, and no reopen at a moment
 * of its choosing.
 *
 * The implementation owes five things:
 *
 *  - reopen the same connection object, so every repository holding it is healed at once, as
 *    {@see \App\Core\Database\MainDatabase::reopen()} does;
 *  - sweep every cached prepared statement first, because a statement does not survive the
 *    close;
 *  - restore everything the connection carried that is per-connection rather than per-file,
 *    ATTACHed schemas above all;
 *  - refuse when a transaction is open, because a reopen rolls it back under the code that
 *    started it, which is worse than the failure being recovered from;
 *  - throttle, so a database wedged for a reason this cannot fix does not become a close and
 *    open storm.
 */
interface RecoverableConnection
{
    /**
     * Reopens the connection in place, discarding any read snapshot or cached statement it
     * is carrying.
     *
     * @param string $reason Logged verbatim as the cause, so the log names what was wrong.
     * @return bool True when the connection was reopened, and false when the implementation
     *              declined because it is throttled or a transaction is open.
     */
    public function recoverWedgedConnection(string $reason): bool;
}
