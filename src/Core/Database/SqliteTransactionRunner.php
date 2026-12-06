<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use SQLite3Exception;

final class SqliteTransactionRunner
{
    public function __construct(
        private readonly SqliteConnection  $db,
        private readonly LoggerInterface   $logger,
        private readonly SqliteRetryPolicy $writeRetryPolicy = new SqliteRetryPolicy(5, 100000),
    ) {}

    /**
     * Runs a callback inside a `BEGIN IMMEDIATE` transaction, with bounded retry on a busy
     * or locked database.
     *
     * The callback signals a logical failure by returning `false`, and the transaction is
     * then rolled back and `false` returned to the caller, so a mid-batch failure never
     * commits the partial writes before it. Any other return value is committed and passed
     * back unchanged, and a thrown `Throwable` also rolls back. `false` is the failure
     * sentinel and is not a success payload.
     *
     * After `false` the connection's last error is the failure's, because every `ROLLBACK`
     * here runs through {@see SqliteConnection::keepingLastError()}. A caller reads it to
     * tell a contended database from a hard failure.
     *
     * @return mixed
     */
    public function runImmediate(callable $operation, string $context = 'transaction')
    {
        return $this->runWithWriteLock($operation, $context);
    }

    /**
     * {@see runImmediate()} for a callback that writes only `$schema`, taking that schema's
     * write lock and no other.
     *
     * `BEGIN IMMEDIATE` locks every attached database, so a batch that writes only runtime.db
     * would hold the main database's lock too. This begins deferred and runs a no-row UPDATE
     * on `$table`, a rowid table in `$schema`. The UPDATE takes the schema's write lock before
     * the callback reads anything, so a busy lock retries the whole transaction and never
     * meets the stale snapshot {@see runSavepoint()} describes.
     *
     * @return mixed
     */
    public function runImmediateOn(string $schema, string $table, callable $operation, string $context = 'transaction'): mixed
    {
        return $this->runWithWriteLock(
            $operation,
            $context,
            'UPDATE ' . SqlIdentifier::quote($schema) . '.' . SqlIdentifier::quote($table) . ' SET rowid = rowid WHERE 0',
        );
    }

    /**
     * {@see runImmediateOn()} for a `WITHOUT ROWID` table, which has no rowid to name.
     *
     * The no-row UPDATE sets `$key` to itself, so it takes `$schema`'s write lock before the
     * callback reads anything, as the rowid form does.
     *
     * @return mixed
     */
    public function runImmediateOnKey(string $schema, string $table, string $key, callable $operation, string $context = 'transaction'): mixed
    {
        $column = SqlIdentifier::quote($key);
        return $this->runWithWriteLock(
            $operation,
            $context,
            'UPDATE ' . SqlIdentifier::quote($schema) . '.' . SqlIdentifier::quote($table) . ' SET ' . $column . ' = ' . $column . ' WHERE 0',
        );
    }

    /** Runs the transaction, after `BEGIN IMMEDIATE`, or after `BEGIN DEFERRED` and `$lockSql`. */
    private function runWithWriteLock(callable $operation, string $context, ?string $lockSql = null): mixed
    {
        $attempts = $this->writeRetryPolicy->attempts();
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $began = false;
            try {
                $stepStarted = hrtime(true);
                if ($this->db->exec($lockSql === null ? 'BEGIN IMMEDIATE' : 'BEGIN DEFERRED') === false) {
                    $code = $this->db->lastErrorCode();
                    $message = sprintf('%s begin failed (%d): %s', $context, $code, $this->db->lastErrorMsg());
                    if (!$this->isRetryable($code, $message, $attempt, $attempts, $context, $stepStarted)) {
                        return false;
                    }
                    continue;
                }
                $began = true;

                $stepStarted = hrtime(true);
                /* sql-identifier: runImmediateOn() and runImmediateOnKey() build the lock statement from quoted identifiers */
                if ($lockSql !== null && $this->db->exec($lockSql) === false) {
                    $code = $this->db->lastErrorCode();
                    $message = sprintf('%s write lock failed (%d): %s', $context, $code, $this->db->lastErrorMsg());
                    $this->rollBack();
                    if (!$this->isRetryable($code, $message, $attempt, $attempts, $context, $stepStarted)) {
                        return false;
                    }
                    continue;
                }

                $result = $operation();

                // The callback aborted, so the transaction rolls back rather than
                // committing partial writes, and the failure sentinel is returned.
                if ($result === false) {
                    $this->rollBack();
                    $this->logger->debug(sprintf(
                        '%s aborted by callback; rolled back.',
                        $context,
                    ), LogCategory::forClass(self::class));
                    return false;
                }

                $stepStarted = hrtime(true);
                if ($this->db->exec('COMMIT') === false) {
                    $code = $this->db->lastErrorCode();
                    $message = sprintf('%s commit failed (%d): %s', $context, $code, $this->db->lastErrorMsg());
                    $this->rollBack();
                    if (!$this->isRetryable($code, $message, $attempt, $attempts, $context, $stepStarted)) {
                        return false;
                    }
                    continue;
                }

                return $result;
            } catch (\Throwable $throwable) {
                $this->logger->error(sprintf('%s threw: %s', $context, $throwable->getMessage()), LogCategory::forClass(self::class));
                if ($began) {
                    $this->rollBack();
                }

                // The throwable decides, and not the connection's last error, which may
                // belong to a statement the callback ran and handled before it threw.
                $code = $throwable instanceof SQLite3Exception ? $throwable->getCode() : 0;
                if (!$this->isRetryable($code, $throwable->getMessage(), $attempt, $attempts, $context)) {
                    return false;
                }
            }
        }

        return false;
    }

    /**
     * Runs a Result callback atomically, as a savepoint inside an enclosing transaction or
     * as its own `BEGIN IMMEDIATE` transaction when there is none.
     *
     * A failed callback rolls back only what it wrote. With no enclosing transaction the
     * write lock is taken up front and a busy database retries the whole transaction,
     * because in WAL mode a deferred transaction that meets a busy writer cannot recover by
     * retrying one statement: its read snapshot is already stale, so every retry fails.
     *
     * @template T
     * @param callable(): Result<T> $operation
     * @return Result<T>
     */
    public function runSavepoint(callable $operation, string $context): Result
    {
        if (StaleReadSnapshot::connectionIsInAutocommit($this->db, $this->logger)) {
            return $this->runImmediateResult($operation, $context);
        }

        return $this->runNestedSavepoint($operation, $context);
    }

    /**
     * {@see runSavepoint()} whose top-level transaction locks only the named schema, through
     * {@see runImmediateOn()}. Inside an enclosing transaction it is the same savepoint, and
     * the enclosing transaction keeps the locks it already holds.
     *
     * @template T
     * @param callable(): Result<T> $operation
     * @return Result<T>
     */
    public function runSavepointOn(string $schema, string $table, callable $operation, string $context): Result
    {
        if (StaleReadSnapshot::connectionIsInAutocommit($this->db, $this->logger)) {
            return $this->runImmediateResult($operation, $context, $schema, $table);
        }

        return $this->runNestedSavepoint($operation, $context);
    }

    /**
     * {@see runSavepointOn()} for a `WITHOUT ROWID` table, whose top-level transaction takes the
     * schema's write lock through {@see runImmediateOnKey()}.
     *
     * @template T
     * @param callable(): Result<T> $operation
     * @return Result<T>
     */
    public function runSavepointOnKey(string $schema, string $table, string $key, callable $operation, string $context): Result
    {
        if (StaleReadSnapshot::connectionIsInAutocommit($this->db, $this->logger)) {
            return $this->runImmediateResult($operation, $context, $schema, $table, $key);
        }

        return $this->runNestedSavepoint($operation, $context);
    }

    /**
     * {@see runSavepoint()} for a writer that has other work to do while another connection
     * writes: it takes the write lock only when the lock is free now, and otherwise writes
     * nothing and answers a no-op, so the caller can keep what it holds and try again later.
     * Inside an enclosing transaction it is the same savepoint, because the lock is held already.
     *
     * The lock is asked for once, with no busy wait, and the connection's busy timeout is back
     * before the callback runs, so the statements of the transaction wait as every write does.
     * SQLite gives a waiting writer no turn, so a caller that tries this again and again bounds
     * what it holds and then waits with {@see runSavepoint()}.
     *
     * @template T
     * @param callable(): Result<T> $operation
     * @return Result<T>
     */
    public function runSavepointUnlessBusy(callable $operation, string $context): Result
    {
        if (!StaleReadSnapshot::connectionIsInAutocommit($this->db, $this->logger)) {
            return $this->runNestedSavepoint($operation, $context);
        }

        $timeout = $this->db->querySingle('PRAGMA busy_timeout');
        $this->db->busyTimeout(0);
        $began = $this->db->exec('BEGIN IMMEDIATE');
        $this->db->keepingLastError(fn(): bool => $this->db->busyTimeout(is_int($timeout) ? $timeout : SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS));
        if (!$began) {
            $code = $this->db->lastErrorCode();
            $message = $this->db->lastErrorMsg();
            if (SqliteBusyRetry::isBusyOrLockedError($code, $message)) {
                return Result::noOp($context . ' waits, because another connection is writing.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }

            return Result::databaseFailure(sprintf('%s begin failed (%d): %s', $context, $code, $message));
        }

        try {
            $result = $operation();
        } catch (\Throwable $throwable) {
            $this->rollBack();

            return Result::databaseFailure($context . ' threw: ' . $throwable->getMessage());
        }
        if ($result->isFailure()) {
            $this->rollBack();

            return $result;
        }
        if ($this->db->exec('COMMIT') === false) {
            $code = $this->db->lastErrorCode();
            $message = $this->db->lastErrorMsg();
            $this->rollBack();
            if (SqliteBusyRetry::isBusyOrLockedError($code, $message)) {
                return Result::noOp($context . ' waits, because its commit found the database busy.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }

            return Result::databaseFailure(sprintf('%s commit failed (%d): %s', $context, $code, $message));
        }

        return $result;
    }

    /**
     * Runs the callback in a savepoint, so a failure rolls back only its own writes and the
     * enclosing transaction's writes stay uncommitted until it commits.
     *
     * @template T
     * @param callable(): Result<T> $operation
     * @return Result<T>
     */
    private function runNestedSavepoint(callable $operation, string $context): Result
    {
        $opened = false;
        try {
            if ($this->db->exec('SAVEPOINT repository_write') === false) {
                return Result::databaseFailure($context . ': ' . $this->db->lastErrorMsg());
            }
            $opened = true;
            $result = $operation();
            if ($result->isFailure()) {
                $this->rollbackSavepoint();
                return $result;
            }
            if ($this->db->exec('RELEASE repository_write') === false) {
                $failure = Result::databaseFailure($context . ': ' . $this->db->lastErrorMsg());
                $this->rollbackSavepoint();
                return $failure;
            }

            return $result;
        } catch (\Throwable $error) {
            $failure = Result::databaseFailure($context . ': ' . $error->getMessage());
            if ($opened) {
                $this->rollbackSavepoint();
            }
            return $failure;
        }
    }

    /**
     * {@see runImmediate()} for a Result callback. A failure Result rolls the transaction
     * back and is returned as it is.
     *
     * @template T
     * @param callable(): Result<T> $operation
     * @return Result<T>
     */
    private function runImmediateResult(callable $operation, string $context, ?string $schema = null, ?string $table = null, ?string $key = null): Result
    {
        /** @var Result<T>|null $failure */
        $failure = null;
        $callback = function () use ($operation, &$failure): mixed {
            $result = $operation();
            if ($result->isFailure()) {
                $failure = $result;
                return false;
            }

            return $result;
        };
        $committed = match (true) {
            $schema !== null && $table !== null && $key !== null => $this->runImmediateOnKey($schema, $table, $key, $callback, $context),
            $schema !== null && $table !== null                  => $this->runImmediateOn($schema, $table, $callback, $context),
            default                                              => $this->runImmediate($callback, $context),
        };
        if ($failure !== null) {
            return $failure;
        }
        if (!$committed instanceof Result) {
            return Result::databaseFailure($context . ': ' . $this->db->lastErrorMsg());
        }

        return $committed;
    }

    /** Restores the enclosing transaction while preserving the failed statement's error. */
    private function rollbackSavepoint(): void
    {
        $db = $this->db;
        $previous = $db->enableExceptions(false);
        try {
            $db->keepingLastError(function () use ($db): void {
                if ($db->exec('ROLLBACK TO repository_write') === false) {
                    $this->logger->error('Savepoint rollback failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
                }
                if ($db->exec('RELEASE repository_write') === false) {
                    $this->logger->error('Savepoint cleanup failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
                }
            });
        } finally {
            $db->enableExceptions($previous);
        }
    }

    private function rollBack(): void
    {
        $db = $this->db;
        $db->keepingLastError(static fn(): bool => $db->exec('ROLLBACK'));
    }

    /**
     * Whether a step that failed with $code is tried again. A step that began at $stepStarted and
     * already waited the whole busy timeout is not, as {@see SqliteBusyRetry::waitedOutTheBusyTimeout()}
     * describes, and an exception from the callback, which passes no start, never counts as one.
     */
    private function isRetryable(int $code, string $message, int $attempt, int $attempts, string $context, int|float|null $stepStarted = null): bool
    {
        if (
            !SqliteBusyRetry::isBusyOrLockedError($code, $message)
            || $attempt >= $attempts
            || ($stepStarted !== null && SqliteBusyRetry::waitedOutTheBusyTimeout($this->db, $stepStarted, $this->writeRetryPolicy))
        ) {
            $this->logger->error(sprintf('%s failed: %s', $context, $message), LogCategory::forClass(self::class));
            return false;
        }

        $delayUs = $this->writeRetryPolicy->baseDelayUs() * $attempt;
        $this->logger->debug(sprintf(
            '%s busy/locked (attempt %d/%d). Retrying in %dms. Error: %s',
            $context,
            $attempt,
            $attempts,
            (int) ($delayUs / 1000),
            $message,
        ), LogCategory::forClass(self::class));
        usleep($delayUs);
        return true;
    }
}
