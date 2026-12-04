<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/** Deletes one connection's rows of a table in short transactions, for a {@see ConnectionDataPurge}. */
class ConnectionRows
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, $policy);
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, $policy);
    }

    public function runner(): SqliteStatementRunner
    {
        return $this->runner;
    }

    /**
     * Deletes the connection's rows of a main database table, `$chunk` at a time in rowid order,
     * which keeps the writes of one step on neighboring pages. `$beforeDelete` runs inside each
     * step with the row ids about to go.
     *
     * @param (callable(list<int>): Result<mixed>)|null $beforeDelete
     * @return \Generator<int, Result<int>>
     */
    public function delete(string $table, int $connectionId, int $chunk, ?callable $beforeDelete = null): \Generator
    {
        $after = 0;
        do {
            $step = $this->step($table, $connectionId, $after, $chunk, $beforeDelete);
            if ($step->isFailure()) {
                yield Result::databaseFailure($step->getMessage())->withCategory(LogCategory::forClass(self::class));

                return;
            }
            ['deleted' => $deleted, 'last' => $after] = $step->getValue();
            if ($deleted > 0) {
                yield Result::successWithInt($deleted, 'Connection rows deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        } while ($deleted === $chunk);
    }

    /**
     * Runs the callback as one step, in a transaction of its own or inside the caller's.
     *
     * @template T
     * @param callable(): Result<T> $operation
     * @return Result<T>
     */
    public function inTransaction(callable $operation): Result
    {
        return $this->transactions->runSavepoint($operation, 'clear connection data');
    }

    /**
     * Runs each statement, which binds `:connection_id`, in one transaction. It is for tables
     * that hold a few thousand rows of a connection at most.
     *
     * @param list<string> $statements
     * @return Result<int> the rows deleted
     */
    public function execute(int $connectionId, array $statements): Result
    {
        return $this->transactions->runSavepoint(function () use ($connectionId, $statements): Result {
            $deleted = 0;
            foreach ($statements as $sql) {
                /* sql-identifier: each statement is a literal of the calling purge, and its values are bound */
                $result = $this->runner->execute($sql, [':connection_id' => [$connectionId, SQLITE3_INTEGER]], 'clear connection data', LogCategory::forClass(self::class));
                if ($result->isFailure()) {
                    return $result;
                }
                $deleted += $result->getValue();
            }

            return Result::successWithInt($deleted, 'Connection rows deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'clear connection data');
    }

    /**
     * @param (callable(list<int>): Result<mixed>)|null $beforeDelete
     * @return Result<array{deleted: int, last: int}>
     */
    private function step(string $table, int $connectionId, int $after, int $chunk, ?callable $beforeDelete): Result
    {
        $name = SqlIdentifier::quote($table);

        return $this->transactions->runSavepoint(function () use ($name, $connectionId, $after, $chunk, $beforeDelete): Result {
            // The unary plus keeps the walk on the rowid rather than on an index of another order.
            $found = $this->runner->fetchColumnList(
                'SELECT rowid FROM ' . $name . ' WHERE rowid > :after AND +connection_id = :connection_id ORDER BY rowid LIMIT :chunk',
                [':after' => [$after, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER], ':chunk' => [$chunk, SQLITE3_INTEGER]],
                'connection rows to clear',
                LogCategory::forClass(self::class),
            );
            if ($found->isFailure()) {
                return $found;
            }
            $ids = array_map(RowCast::int(...), $found->getValue());
            if ($ids === []) {
                return Result::successWithArray(['deleted' => 0, 'last' => $after], 'No rows left.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            if ($beforeDelete !== null) {
                $before = $beforeDelete($ids);
                if ($before->isFailure()) {
                    return Result::databaseFailure($before->getMessage())->withCategory(LogCategory::forClass(self::class));
                }
            }
            $in = SqlFragment::inList('rowid', $ids, new SqlPlaceholderAllocator());
            $deleted = $this->runner->execute('DELETE FROM ' . $name . ' WHERE ' . $in->sql, $in->bindings, 'clear connection rows', LogCategory::forClass(self::class));
            if ($deleted->isFailure()) {
                return $deleted;
            }

            return Result::successWithArray(['deleted' => count($ids), 'last' => $ids[count($ids) - 1]], 'Rows deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'clear connection rows');
    }
}
