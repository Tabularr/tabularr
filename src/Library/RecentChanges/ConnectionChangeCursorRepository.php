<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;

/** `runtime.connection_change_cursors`, how far Get Recent Changes from Managers and Servers has read each connection. */
class ConnectionChangeCursorRepository
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<ConnectionChangeCursor|null> the connection's cursor, or null before its first read */
    public function find(string $connectionKey): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT since, seen_json, state_json FROM "runtime"."connection_change_cursors" WHERE connection_config_key = :key',
            [':key' => [$connectionKey, SQLITE3_TEXT]],
            'connection change cursor',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : ConnectionChangeCursor::fromRow($found), ConnectionChangeCursor::class, 'Cursor read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the connection's stored cursor back as it is, which changes nothing and succeeds only
     * when the database takes a write of it now, so a read asks this before it acts on changes
     * whose cursor it then saves. A connection with no stored cursor writes nothing and succeeds.
     *
     * @return Result<null>
     */
    public function confirmWritable(string $connectionKey): Result
    {
        $written = $this->runner->execute(
            'UPDATE "runtime"."connection_change_cursors" SET read_at = read_at WHERE connection_config_key = :key',
            [':key' => [$connectionKey, SQLITE3_TEXT]],
            'confirm the connection change cursor takes a write',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        /** @var Result<null> */
        return Result::success('Cursor takes a write.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads the connection's stored cursor and saves what `$change` makes of it, in one write
     * transaction that `BEGIN IMMEDIATE` opens, so a save of another read of the same connection
     * waits for this one and then reads what it wrote. Read and written in two steps, a save
     * between them would be lost: the record of a change whose folder a read queued, so the next
     * read queues the folder once more, or a cursor another read moved on, so the next read lists
     * the same changes again.
     *
     * `$change` is given the stored cursor, null before the connection's first read, and whether
     * the read worked, and returns the cursor to save, or null to save nothing.
     *
     * @param \Closure(ConnectionChangeCursor|null, bool): (ConnectionChangeCursor|null) $change
     * @return Result<bool> whether a cursor was saved
     */
    public function change(string $connectionKey, \Closure $change, ?string $now = null): Result
    {
        $saved = false;
        $done = $this->transactions->runSavepoint(
            function () use ($connectionKey, $change, $now, &$saved): Result {
                $found = $this->find($connectionKey);
                $next = $change($found->isSuccess() ? $found->getValue() : null, $found->isSuccess());
                if ($next === null) {
                    /** @var Result<null> */
                    return Result::success('Nothing to save.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
                $written = $this->save($connectionKey, $next, $now);
                $saved = $written->isSuccess();

                return $written;
            },
            'change connection change cursor',
        );
        if ($done->isFailure()) {
            return $done;
        }

        return Result::successWithBool($saved, $saved ? 'Cursor changed.' : 'Cursor left as it was.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    public function save(string $connectionKey, ConnectionChangeCursor $cursor, ?string $now = null): Result
    {
        $seen = Json::encodeValue(array_values(array_unique($cursor->seen)));
        $stored = $cursor->storedState();
        $state = $stored === null ? null : Json::encodeValue((object) $stored);
        if ($seen === null || $state === null) {
            return Result::invalidJsonFailure('The cursor of ' . $connectionKey . ' could not be encoded.')->withCategory(LogCategory::forClass(self::class));
        }

        $written = $this->runner->execute(
            'INSERT INTO "runtime"."connection_change_cursors" (connection_config_key, since, seen_json, state_json, read_at)
             VALUES (:key, :since, :seen, :state, :now)
             ON CONFLICT(connection_config_key) DO UPDATE SET since = excluded.since, seen_json = excluded.seen_json,
                 state_json = excluded.state_json, read_at = excluded.read_at',
            [
                ':key'   => [$connectionKey, SQLITE3_TEXT],
                ':since' => [$cursor->since, SQLITE3_INTEGER],
                ':seen'  => [$seen, SQLITE3_TEXT],
                ':state' => [$state, SQLITE3_TEXT],
                ':now'   => [$now ?? DbClock::now(), SQLITE3_TEXT],
            ],
            'save connection change cursor',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        /** @var Result<null> */
        return Result::success('Cursor saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
