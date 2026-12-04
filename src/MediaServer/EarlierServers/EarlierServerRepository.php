<?php

declare(strict_types=1);

namespace App\MediaServer\EarlierServers;

use App\Connections\Registry\ConnectionProperty;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The rows the app keeps about the servers a media server connection reached, by the server's own
 * id: `mediaserver_field_locks`, `mediaserver_order_changes`, and the server a
 * `runtime.connection_change_cursors` row was read from.
 */
class EarlierServerRepository
{
    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The id of the server the connection answered as at its last read, '' when none is known.
     *
     * @return Result<string>
     */
    public function currentServer(int $connectionId): Result
    {
        $found = $this->runner->fetchOne(
            "SELECT COALESCE(NULLIF(json_extract(properties_json, :plex), ''), NULLIF(json_extract(properties_json, :other), ''), '') AS server_id
               FROM connections WHERE id = :id AND deleted_at IS NULL AND json_valid(properties_json)",
            [
                ':id'    => [$connectionId, SQLITE3_INTEGER],
                ':plex'  => ['$."' . ConnectionProperty::PlexMachineIdentifier->value . '"', SQLITE3_TEXT],
                ':other' => ['$."' . ConnectionProperty::MediaServerId->value . '"', SQLITE3_TEXT],
            ],
            'current server',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }

        return Result::successWithString(RowCast::string(($found->getValue() ?? [])['server_id'] ?? null), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many locks and order changes the connection keeps of each server but `$current`.
     *
     * @return Result<array<string, array{locks: int, order_changes: int}>>
     */
    public function counts(int $connectionId, string $current): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT server_id, SUM(locks) AS locks, SUM(order_changes) AS order_changes FROM (
                 SELECT server_id, 1 AS locks, 0 AS order_changes FROM mediaserver_field_locks WHERE connection_id = :id
                 UNION ALL
                 SELECT server_id, 0, 1 FROM mediaserver_order_changes WHERE connection_id = :id
             ) WHERE server_id <> '' AND server_id <> :current GROUP BY server_id ORDER BY server_id",
            [':id' => [$connectionId, SQLITE3_INTEGER], ':current' => [$current, SQLITE3_TEXT]],
            'earlier server counts',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $counts = [];
        foreach ($rows->getValue() as $row) {
            $counts[RowCast::string($row['server_id'] ?? null)] = ['locks' => RowCast::int($row['locks'] ?? null), 'order_changes' => RowCast::int($row['order_changes'] ?? null)];
        }

        return Result::successWithArray($counts, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The server the connection's Get Recent Changes from Managers and Servers cursor was read from, '' when it holds none.
     *
     * @return Result<string>
     */
    public function cursorServer(string $connectionKey): Result
    {
        $found = $this->runner->fetchOne(
            'SELECT COALESCE(json_extract(state_json, :path), \'\') AS server_id FROM "runtime"."connection_change_cursors"
              WHERE connection_config_key = :key AND json_valid(state_json)',
            [':key' => [$connectionKey, SQLITE3_TEXT], ':path' => ['$.server', SQLITE3_TEXT]],
            'cursor server',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }

        return Result::successWithString(RowCast::string(($found->getValue() ?? [])['server_id'] ?? null), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the locks, the order changes, and the cursor the connection keeps of one server, in
     * one transaction.
     *
     * @return Result<int> the rows deleted
     */
    public function forget(int $connectionId, string $connectionKey, string $serverId): Result
    {
        $statements = [
            ['DELETE FROM mediaserver_field_locks WHERE connection_id = :id AND server_id = :server', [':id' => [$connectionId, SQLITE3_INTEGER], ':server' => [$serverId, SQLITE3_TEXT]]],
            ['DELETE FROM mediaserver_order_changes WHERE connection_id = :id AND server_id = :server', [':id' => [$connectionId, SQLITE3_INTEGER], ':server' => [$serverId, SQLITE3_TEXT]]],
            [
                'DELETE FROM "runtime"."connection_change_cursors" WHERE connection_config_key = :key AND json_valid(state_json) AND json_extract(state_json, :path) = :server',
                [':key' => [$connectionKey, SQLITE3_TEXT], ':path' => ['$.server', SQLITE3_TEXT], ':server' => [$serverId, SQLITE3_TEXT]],
            ],
        ];
        $deleted = $this->transactions->runImmediate(function () use ($statements): int|false {
            $count = 0;
            foreach ($statements as [$sql, $bindings]) {
                $done = $this->runner->execute($sql, $bindings, 'forget earlier server', LogCategory::forClass(self::class));
                if ($done->isFailure()) {
                    return false;
                }
                $count += $done->getValue();
            }

            return $count;
        }, 'forget earlier server');
        if (!is_int($deleted)) {
            return Result::databaseFailure('What Tabularr keeps about the earlier server could not be deleted.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($deleted, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
