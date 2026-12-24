<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * `connection_data_clears`, the connections whose stored data is still being deleted.
 *
 * A deleted connection's row is written in the transaction that deletes it, so a stopped process
 * owes the rest. A connection added again while its data is still going keeps its row, so it is
 * shown as clearing until the last of the old data is gone.
 */
class ConnectionDataClearRepository
{
    /** The properties a clear resets. A deleted connection loses every property. */
    private const array CLEARED_PROPERTIES = ['change_feed_through', 'change_feed_asked', 'recheck_stopped_after', 'recheck_of_some_stopped_after', 'get_latest_stopped_after', 'get_latest_of_some_stopped_after', ConnectionProperty::ServerChangedFrom->value];

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, $policy);
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, $policy);
    }

    /**
     * Records that the connection's data is owed a clear. It runs inside the caller's
     * transaction, or on its own. A clear someone asked for keeps its reason through a
     * deletion, so taking the deletion back leaves it owed. It is the answer a connection marked
     * missing waits for, so that connection's mark goes.
     *
     * @return Result<null>
     */
    public function owe(int $connectionId, ConnectionDataClearReason $reason): Result
    {
        $written = $this->runner->execute(
            'INSERT INTO connection_data_clears (connection_id, service, reason_kind, rows_total, rows_done, requested_at)
             VALUES (:connection_id, COALESCE((SELECT type FROM connections WHERE id = :connection_id), \'\'), :reason, 0, 0, :now)
             ON CONFLICT(connection_id) DO UPDATE SET reason_kind = excluded.reason_kind WHERE reason_kind <> \'cleared\'',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':reason' => [$reason->value, SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'owe connection data clear',
            LogCategory::forClass(self::class),
        );

        if ($written->isFailure()) {
            return $written;
        }
        /* sql-identifier: MissingConnectionSql returns literals */
        $answered = $this->runner->execute(
            "UPDATE connections SET properties_json = json_remove(properties_json, '" . MissingConnectionSql::PATH . "')
              WHERE id = :connection_id AND " . MissingConnectionSql::isMissing('connections'),
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'answer for a missing connection',
            LogCategory::forClass(self::class),
        );

        return $answered->isFailure() ? $answered : self::done('Connection data clear owed.');
    }

    /**
     * Keeps the owed clears of connections that were added again, as ones of live connections.
     *
     * @param list<int> $connectionIds the live connections
     * @return Result<null>
     */
    public function revived(array $connectionIds): Result
    {
        if ($connectionIds === []) {
            return self::done('No connection is live.');
        }
        $in = SqlFragment::inList('connection_id', $connectionIds, new SqlPlaceholderAllocator());
        $written = $this->runner->execute(
            'UPDATE connection_data_clears SET reason_kind = :cleared WHERE reason_kind = :deleted AND ' . $in->sql,
            [
                ':cleared' => [ConnectionDataClearReason::Cleared->value, SQLITE3_TEXT],
                ':deleted' => [ConnectionDataClearReason::Deleted->value, SQLITE3_TEXT],
                ...$in->bindings,
            ],
            'connections revived while clearing',
            LogCategory::forClass(self::class),
        );

        return $written->isFailure() ? $written : self::done('Connection data clears kept.');
    }

    /**
     * Takes back the clears a save owed that did not happen, which no task has started.
     *
     * @param list<int> $connectionIds
     * @return Result<null>
     */
    public function withdraw(array $connectionIds): Result
    {
        foreach ($connectionIds as $connectionId) {
            $deleted = $this->runner->execute(
                'DELETE FROM connection_data_clears WHERE connection_id = :connection_id AND reason_kind = :deleted AND rows_done = 0',
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':deleted' => [ConnectionDataClearReason::Deleted->value, SQLITE3_TEXT]],
                'withdraw connection data clear',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        return self::done('Connection data clears withdrawn.');
    }

    /**
     * Every owed clear, oldest first.
     *
     * @return Result<list<ConnectionDataClear>>
     */
    public function owed(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT d.connection_id, d.reason_kind, d.rows_total, d.rows_done, d.requested_at, c.config_key, c.name, c.type, c.deleted_at
               FROM connection_data_clears d JOIN connections c ON c.id = d.connection_id
              ORDER BY d.requested_at, d.connection_id',
            [],
            'owed connection data clears',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(ConnectionDataClear::fromRow(...), $rows->getValue()), 'Owed clears read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records how many rows the clear is about to delete, which {@see ConnectionDataClear::percent()}
     * measures against.
     *
     * @return Result<bool> whether the clear is still owed
     */
    public function begin(int $connectionId, int $rows): Result
    {
        $written = $this->runner->execute(
            'UPDATE connection_data_clears SET rows_total = rows_done + :rows WHERE connection_id = :connection_id',
            [':rows' => [$rows, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'begin connection data clear',
            LogCategory::forClass(self::class),
        );

        return $written->isFailure() ? $written : Result::successWithBool($written->getValue() > 0, 'Connection data clear begun.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<bool> whether the clear is still owed */
    public function advance(int $connectionId, int $rows): Result
    {
        $written = $this->runner->execute(
            'UPDATE connection_data_clears SET rows_done = rows_done + :rows WHERE connection_id = :connection_id',
            [':rows' => [$rows, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'advance connection data clear',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::successWithBool($written->getValue() > 0, 'Clear advanced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Resets the connection's stored properties and removes the owed row, in one transaction.
     *
     * @return Result<null>
     */
    public function finish(int $connectionId): Result
    {
        return $this->transactions->runSavepoint(function () use ($connectionId): Result {
            $live = $this->runner->fetchOne(
                'SELECT properties_json, deleted_at FROM connections WHERE id = :connection_id',
                [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                'cleared connection',
                LogCategory::forClass(self::class),
            );
            if ($live->isFailure()) {
                return $live;
            }
            $row = $live->getValue();
            if ($row !== null) {
                $deleted = RowCast::nullableString($row['deleted_at'] ?? null) !== null;
                $patch = Json::encodeValue(array_fill_keys(self::CLEARED_PROPERTIES, null)) ?? '{}';
                $reset = $this->runner->execute(
                    "UPDATE connections SET properties_json = CASE WHEN :deleted = 1 OR NOT json_valid(properties_json) THEN '{}'
                            ELSE json_patch(properties_json, :patch) END WHERE id = :connection_id",
                    [':deleted' => [(int) $deleted, SQLITE3_INTEGER], ':patch' => [$patch, SQLITE3_TEXT], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                    'reset connection properties',
                    LogCategory::forClass(self::class),
                );
                if ($reset->isFailure()) {
                    return $reset;
                }
            }
            $removed = $this->runner->execute(
                'DELETE FROM connection_data_clears WHERE connection_id = :connection_id',
                [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                'finish connection data clear',
                LogCategory::forClass(self::class),
            );

            return $removed->isFailure() ? $removed : self::done('Connection data clear finished.');
        }, 'finish connection data clear');
    }

    /** @return Result<null> */
    private static function done(string $message): Result
    {
        /** @var Result<null> */
        return Result::success($message, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
