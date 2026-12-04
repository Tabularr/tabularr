<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The record of which media server rows a pass saw, for the stale sweep, the incremental
 * baseline check and the owed read's title check.
 *
 * Invariants:
 * - A pass sees a row when it writes it, which stamps `updated_at` with the pass's run marker,
 *   or when its upsert finds every value unchanged, which writes nothing to the row. Either way
 *   the row's key is recorded here under the run marker. {@see seenBy()} reads both, so a sweep
 *   never deletes a row the server still lists because nothing in it changed.
 * - A written row is recorded as well as stamped, because two passes on one connection can run
 *   at the same time, and when the second writes a row the first wrote, the row carries the
 *   second pass's marker, so only this record tells the first pass that it saw the row. A row
 *   stamped after a pass began counts as seen by that pass, because a later pass wrote it.
 * - The record is a TEMP table on the main connection. It costs no write to the database file,
 *   its WAL or a backup, and it lives as long as the connection.
 * - A reopened connection loses the record, so a pass opens with a marker row
 *   ({@see openPass()}) and every reader that would delete or vouch for rows checks the marker
 *   first ({@see passIntact()}). A pass whose marker is gone sweeps nothing.
 * - A record that cannot be written fails the upsert that needed it, which the writer counts
 *   as a failed page, so the pass sweeps nothing.
 */
final class MediaServerSeenRows
{
    /** The TEMP table holding the record. */
    public const string TABLE = 'temp.mediaserver_seen_rows';

    /** The `row_table` of a pass's marker row. */
    private const string PASS_MARKER = 'pass';

    /**
     * The runners whose connection holds the table, so a record skips the create.
     *
     * @var \WeakMap<SqliteStatementRunner, true>|null
     */
    private static ?\WeakMap $ready = null;

    /** Each satellite table the record covers, with the column that holds the row's key. */
    private const array KEYS = [
        'mediaserver_titles'  => 'remote_id',
        'mediaserver_volumes' => 'remote_id',
        'mediaserver_entries' => 'remote_id',
        'mediaserver_files'   => 'remote_file_id',
    ];

    /**
     * Creates the record's table on this connection when it is missing. A table created
     * inside a transaction that rolls back is gone again, so every reader calls this first.
     *
     * @return Result<int>
     */
    public static function ensure(SqliteStatementRunner $runner): Result
    {
        /* sql-identifier: TABLE is a literal constant of this class */
        return $runner->execute(
            'CREATE TEMP TABLE IF NOT EXISTS mediaserver_seen_rows (
                connection_id INTEGER NOT NULL,
                row_table TEXT NOT NULL,
                remote_key TEXT NOT NULL,
                seen_at TEXT NOT NULL,
                PRIMARY KEY (connection_id, row_table, remote_key, seen_at)
             ) WITHOUT ROWID',
            [],
            'create the media server seen rows',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Opens a pass's record with its marker row, which {@see passIntact()} reads.
     *
     * @return Result<int>
     */
    public static function openPass(SqliteStatementRunner $runner, int $connectionId, string $runNow): Result
    {
        return self::record($runner, self::PASS_MARKER, $connectionId, '', $runNow);
    }

    /**
     * Whether the record of the pass stamped `$runNow` is whole, which its marker row shows.
     * A failed read answers false, the direction in which nothing is deleted.
     */
    public static function passIntact(SqliteStatementRunner $runner, int $connectionId, string $runNow): bool
    {
        if (self::ensure($runner)->isFailure()) {
            return false;
        }
        /* sql-identifier: TABLE is a literal constant of this class */
        $found = $runner->exists(
            'SELECT 1 FROM ' . self::TABLE . " WHERE connection_id = :cid AND row_table = '" . self::PASS_MARKER . "' AND remote_key = '' AND seen_at = :seen",
            [':cid' => [$connectionId, SQLITE3_INTEGER], ':seen' => [$runNow, SQLITE3_TEXT]],
            'media server pass record intact',
            LogCategory::forClass(self::class),
        );

        return $found->isSuccess() && $found->getValue();
    }

    /**
     * Records that the pass stamped `$runNow` saw a row it left unchanged.
     *
     * @return Result<int>
     */
    public static function record(SqliteStatementRunner $runner, string $table, int $connectionId, string $remoteKey, string $runNow): Result
    {
        $bindings = [
            ':cid'   => [$connectionId, SQLITE3_INTEGER],
            ':table' => [$table, SQLITE3_TEXT],
            ':key'   => [$remoteKey, SQLITE3_TEXT],
            ':seen'  => [$runNow, SQLITE3_TEXT],
        ];
        $insert = static fn(): Result => $runner->execute(
            /* sql-identifier: TABLE is a literal constant of this class */
            'INSERT OR IGNORE INTO ' . self::TABLE . ' (connection_id, row_table, remote_key, seen_at)
             VALUES (:cid, :table, :key, :seen)',
            $bindings,
            'record a seen media server row',
            LogCategory::forClass(self::class),
        );
        self::$ready ??= new \WeakMap();
        if (!isset(self::$ready[$runner])) {
            $created = self::ensure($runner);
            if ($created->isFailure()) {
                return $created;
            }
            self::$ready[$runner] = true;
        }
        $recorded = $insert();
        if ($recorded->isSuccess()) {
            return $recorded;
        }
        // A reopened connection or a rolled-back transaction took the table with it.
        $created = self::ensure($runner);

        return $created->isFailure() ? $created : $insert();
    }

    /**
     * The condition that the row `$alias` of `$table` was seen by the pass whose run marker
     * is bound to `$runParam`, or was written after that pass began. Its connection is the
     * row's own.
     *
     * A row stamped at or after the marker counts as seen, because another pass on the same
     * connection that began later wrote it, and such a row is not left over from before this
     * pass, though this pass may have read that part of the listing before the item was there.
     */
    public static function seenBy(string $table, string $alias, string $runParam): string
    {
        return '(' . $alias . '.updated_at >= ' . $runParam . ' OR ' . self::recorded($table, $alias, 's.seen_at = ' . $runParam) . ')';
    }

    /**
     * The condition that the row `$alias` of `$table` was seen by a pass that started at or
     * after the instant bound to `$sinceParam`.
     */
    public static function seenSince(string $table, string $alias, string $sinceParam): string
    {
        return '(' . $alias . '.updated_at >= ' . $sinceParam . ' OR ' . self::recorded($table, $alias, 's.seen_at >= ' . $sinceParam) . ')';
    }

    /**
     * Forgets the marker and the volume, entry and file rows one pass recorded, which only
     * its own sweep and baseline check read. Its title rows stay for the owed read's title check, which
     * runs once every pass of a scan has ended.
     *
     * @return Result<int>
     */
    public static function forgetPass(SqliteStatementRunner $runner, int $connectionId, string $runNow): Result
    {
        $ready = self::ensure($runner);
        if ($ready->isFailure()) {
            return $ready;
        }

        /* sql-identifier: TABLE is a literal constant of this class */
        return $runner->execute(
            'DELETE FROM ' . self::TABLE . " WHERE connection_id = :cid AND seen_at = :seen AND row_table <> 'mediaserver_titles'",
            [':cid' => [$connectionId, SQLITE3_INTEGER], ':seen' => [$runNow, SQLITE3_TEXT]],
            'forget a pass of seen media server rows',
            LogCategory::forClass(self::class),
        )->withLogLevel(LogLevel::Debug);
    }

    /** The EXISTS test of a recorded row, with the condition on its `seen_at`. */
    private static function recorded(string $table, string $alias, string $seenCondition): string
    {
        $key = self::KEYS[$table] ?? 'remote_id';

        return 'EXISTS (SELECT 1 FROM ' . self::TABLE . ' s WHERE s.connection_id = ' . $alias . '.connection_id'
            . " AND s.row_table = '" . $table . "' AND s.remote_key = " . $alias . '.' . $key . ' AND ' . $seenCondition . ')';
    }
}
