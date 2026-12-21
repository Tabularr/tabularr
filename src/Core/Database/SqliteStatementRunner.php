<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PerfTrace;

/**
 * SQLite statement execution in one place, with retry on a busy or locked database.
 *
 * Its Result-returning helpers reduce a repository call site to SQL, bindings and a context
 * string, instead of a hand-rolled prepare, bind, execute and fetch loop.
 */
final class SqliteStatementRunner
{
    private readonly SqliteRetryPolicy $writeRetryPolicy;
    private readonly SqliteRetryPolicy $readRetryPolicy;

    /** The path of the main database file, resolved on demand for a read-only error message. */
    private ?string $dbPathMemo = null;

    /**
     * The prepared statements reused across calls, keyed by exact SQL text and capped at
     * {@see SettingsRegistry::SQLITE_STATEMENT_CACHE_MAX}, with the oldest entry evicted.
     * Without it a hot per-file query in a batch run re-prepares tens of thousands of times.
     *
     * It is safe because every caching helper, `fetchAll`, `fetchOne`, `execute`,
     * `executeReturning` and their wrappers, materializes its result and finalizes it before
     * returning, so no caller code runs while a cached statement is mid-iteration. The one
     * streaming API, {@see fetchUntil()}, invokes a caller callback per row and does not use
     * the cache, because the callback could re-enter the runner with the same SQL and reset
     * the statement it is being streamed from.
     *
     * That discipline carries an invariant. A `SqliteResultSet` still referenced when a
     * request ends leaves an unfinished read on the connection, which in WAL mode pins its
     * snapshot and makes every later write on that connection fail with "database is
     * locked", permanently on a process that never dies. See {@see StaleReadSnapshot}, and
     * {@see recoverFromStaleReadSnapshot()} for the net that catches it. A result set that
     * goes out of scope is fine, because its destructor resets the statement. A surviving
     * reference is what wedges the connection.
     *
     * @var array<string, SqliteStatement>
     */
    private array $stmtCache = [];

    public function __construct(
        private readonly SqliteConnection $db,
        private readonly LoggerInterface  $logger,
        ?SqliteRetryPolicy       $sqliteRetryPolicy = null,
        /**
         * How to un-wedge this connection, when it is one that knows how.
         * {@see SqliteRunnerFactory} supplies it, and it is null for a runner built by hand
         * in a test, which then fails and reports.
         */
        private readonly ?RecoverableConnection $recoverableConnection = null,
        /** The connection's file, for the probe that asks whether anything holds it. */
        private readonly string $dbPath = '',
        /**
         * A statement that took this many milliseconds or longer is logged by the runner
         * itself, as {@see self::done()} says, and null logs none. {@see SqliteRunnerFactory}
         * supplies it, and a runner built by hand in a test logs none, because a test that
         * reads its log must not gain a line whenever the machine is busy.
         */
        private readonly ?int $slowStatementMs = null,
    ) {
        $this->writeRetryPolicy = $sqliteRetryPolicy ?? SqliteRetryPolicy::defaultWrite();
        $this->readRetryPolicy = SqliteRetryPolicy::defaultRead();
    }

    /**
     * Drops every cached statement, because the connection they belong to has been closed
     * and reopened onto a different file.
     *
     * A `SqliteStatement` does not survive its connection being closed. After a `close()`
     * and a later `open()` on the same object, `reset()` and `execute()` on a statement
     * prepared before the close both throw `Error`, permanently. A reopen that did not come
     * through here leaves {@see prepareCached()} handing out dead statements for the life of
     * the process, which is the error a database restore produces on every request.
     *
     * Dropping the references is enough, because {@see SqliteConnection::close()} already
     * released every statement the connection prepared.
     */
    public function forgetCachedStatements(): void
    {
        $this->stmtCache = [];
        // Re-resolved against the reopened connection. It names the file for the read-only
        // error message, and that file may now be a different one.
        $this->dbPathMemo = null;
    }

    /**
     * Builds a failure Result from the connection's last error, separating a permanent
     * read-only or permission condition from any other statement error.
     *
     * The first becomes a {@see Result::databaseReadOnlyFailure()} carrying the -wal and
     * -shm hint. It is the one place the runner path turns a SQLITE_READONLY into the
     * message {@see SqliteBusyRetry::formatUserError()} produces.
     *
     * @return Result<never>
     */
    private function failureResult(string $context, string $stage, ?string $category = null): Result
    {
        $code = $this->db->lastErrorCode();
        $message = $this->db->lastErrorMsg();

        if (SqliteBusyRetry::isReadOnlyError($code, $message)) {
            $userMessage = SqliteBusyRetry::formatUserError($code, $message, $this->resolveDbPath(), $context);
            $this->logger->warning(sprintf('%s read-only (%d): %s', $stage, $code, $userMessage), $this->logIdentity($category));
            return $this->categorize(Result::databaseReadOnlyFailure($userMessage), $category);
        }

        $this->logger->error(sprintf('%s: %s failed (%d): %s', $context, $stage, $code, $message), $this->logIdentity($category));
        return $this->categorize(
            Result::databaseFailure(sprintf('%s failed (%d): %s', $stage, $code, $message)),
            $category,
        );
    }

    private function logIdentity(?string $category): string
    {
        return ($category !== null && $category !== '') ? $category : LogCategory::forClass(self::class);
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return Result<T>
     */
    private function categorize(Result $result, ?string $category): Result
    {
        if ($category === null || $category === '') {
            return $result;
        }

        return $result->withCategory($category);
    }

    /**
     * Resolves the main database file path once, through PRAGMA database_list, so the
     * read-only message can name the file whose permissions to check.
     */
    private function resolveDbPath(): string
    {
        if ($this->dbPathMemo !== null) {
            return $this->dbPathMemo;
        }

        $this->dbPathMemo = '';
        $result = $this->db->query('PRAGMA database_list');
        if ($result !== false) {
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $file = is_scalar($row['file'] ?? null) ? (string) $row['file'] : '';
                if (($row['name'] ?? '') === 'main' && $file !== '') {
                    $this->dbPathMemo = $file;
                    break;
                }
            }
            $result->finalize();
        }

        return $this->dbPathMemo;
    }

    /**
     * Executes a prepared statement under the write-retry policy, retrying a busy or locked
     * database.
     *
     * It is the low-level write path. {@see self::execute()} is the Result-returning
     * equivalent that also returns the affected-row count.
     */
    public function executeWrite(SqliteStatement $stmt, string $context, ?string $category = null): SqliteResultSet|false
    {
        return SqliteBusyRetry::executeStatementWithPolicy(
            $this->db,
            $stmt,
            $this->writeRetryPolicy,
            function (int $attempt, int $maxAttempts, int $delayUs, int $errorCode, string $errorMessage) use ($context, $category): void {
                $this->logger->debug(sprintf(
                    '%s busy/locked (attempt %d/%d). Retrying in %dms. Error: (%d) %s',
                    $context,
                    $attempt,
                    $maxAttempts,
                    (int) ($delayUs / 1000),
                    $errorCode,
                    $errorMessage,
                ), $this->logIdentity($category));
            },
        );
    }

    /**
     * Executes a bound write and releases its statement before returning the affected count.
     * Callers check the Result before reading `lastInsertRowID()`.
     * @return Result<int>
     */
    public function executePreparedWrite(SqliteStatement $stmt, string $context, ?string $category = null): Result
    {
        $previous = $this->db->enableExceptions(false);
        try {
            $result = $this->executeWrite($stmt, $context, $category);
        } finally {
            $this->db->enableExceptions($previous);
        }
        if ($result === false) {
            $failure = $this->failureResult($context, 'executeWrite', $category);
            $stmt->close();
            return $failure;
        }

        $changes = $this->db->changes();
        $result->finalize();
        $stmt->close();
        return Result::successWithInt($changes);
    }

    /**
     * Fetches or prepares a cached statement for $sql.
     *
     * A cache hit is rewound with `reset()` before the caller re-binds. A miss prepares,
     * evicts the oldest entry at the cap, and caches. A prepare failure is logged here and
     * comes back as a ready-to-return {@see Result::databaseFailure()}, and is never cached.
     *
     * @return SqliteStatement|Result<never>
     */
    private function prepareCached(string $sql, string $context, ?string $category = null, int $bindings = 0): SqliteStatement|Result
    {
        $cached = $this->stmtCache[$sql] ?? null;
        if ($cached !== null) {
            // reset() rewinds execution and keeps the prior bindings. That is safe because
            // the SQL text is the cache key, so every caller of this text binds the same
            // placeholder set and overwrites each one before execute.
            $cached->reset();
            return $cached;
        }

        /* sql-identifier: the SQL a caller hands the runner, which this rule checks at that call site */
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            $this->logger->error(sprintf(
                '%s: prepare failed (%d): %s | SQL: %s',
                $context,
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
                $sql,
            ), $this->logIdentity($category));
            return $this->categorize(Result::databaseFailure(sprintf(
                'prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            )), $category);
        }

        // A statement of many values, such as a write of a few hundred rows or a read of a list
        // of IDs, is not kept, because a kept statement holds its last values until it runs again,
        // and such statements come in as many texts as there are lengths of list.
        if ($bindings > SettingsRegistry::SQLITE_STATEMENT_CACHE_MAX_BINDINGS) {
            return $stmt;
        }
        if (count($this->stmtCache) >= SettingsRegistry::SQLITE_STATEMENT_CACHE_MAX) {
            $oldestKey = array_key_first($this->stmtCache);
            if ($oldestKey !== null) {
                $this->stmtCache[$oldestKey]->close();
                unset($this->stmtCache[$oldestKey]);
            }
        }
        $this->stmtCache[$sql] = $stmt;

        return $stmt;
    }

    /**
     * The end of a statement's debug line, which says how long the statement took from the
     * mark its helper read when it was called, such as ` in 0.4 ms.`, so a log shows which
     * statement of a slow request was the slow one. The time covers the prepare, the wait for
     * a busy database, and the fetch of the rows, as the helper's caller waited for all three.
     */
    private static function took(int $mark): string
    {
        return sprintf(' in %.1f ms.', (hrtime(true) - $mark) / 1_000_000);
    }

    /**
     * Ends a statement: adds its time to the batch breakdown, and logs a debug line of its own
     * for a statement that took the slow time or longer, when the runner was given one. A
     * caller logs the statement's Result or leaves it unlogged as it sees fit, so without this
     * line a slow statement of a caller that logs nothing shows in the log only as a gap between
     * two other lines. A quick statement pays one clock read and one comparison for it.
     */
    private function done(string $segment, int $mark, string $context, ?string $category): void
    {
        PerfTrace::add($segment, $mark);
        if ($this->slowStatementMs === null) {
            return;
        }
        $tookMs = (hrtime(true) - $mark) / 1_000_000;
        if ($tookMs >= $this->slowStatementMs) {
            $this->logger->debug(sprintf('Slow statement: %s took %.1f ms.', $context, $tookMs), $this->logIdentity($category));
        }
    }

    // Read helpers.

    /**
     * Prepares, binds and executes a read query, and returns every row.
     *
     * It runs under the default-read retry policy, so a transient busy or locked error is
     * retried.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<array<string, mixed>>>
     */
    public function fetchAll(string $sql, array $bindings, string $context, ?string $category = null): Result
    {
        $perfMark = PerfTrace::mark();
        try {
            return $this->fetchAllInner($sql, $bindings, $context, $category, $perfMark);
        } finally {
            $this->done('db_read', $perfMark, $context, $category);
        }
    }

    /**
     * Prepares a cached statement, binds and executes a read under the default-read retry
     * policy, and hands back the live result handle for the caller to step.
     *
     * The caller owns the handle and finalizes it once drained. Only a fully internal,
     * non-re-entrant row loop uses it, as the $stmtCache docblock says. Streaming to a
     * caller-supplied callback goes through {@see fetchUntil()}, which prepares uncached.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return SqliteResultSet|Result<never> The handle, or a ready-to-return failure.
     */
    private function executeCachedRead(string $sql, array $bindings, string $context, ?string $category = null): SqliteResultSet|Result
    {
        $stmt = $this->prepareCached($sql, $context, $category, count($bindings));
        if ($stmt instanceof Result) {
            return $stmt;
        }

        foreach ($bindings as $key => [$value, $type]) {
            $stmt->bindValue($key, $value, $type);
        }

        $result = SqliteBusyRetry::executeStatementWithPolicy(
            $this->db,
            $stmt,
            $this->readRetryPolicy,
            function (int $attempt, int $maxAttempts, int $delayUs, int $errorCode, string $errorMessage) use ($context, $category): void {
                $this->logger->debug(sprintf(
                    '%s read busy/locked (attempt %d/%d). Retrying in %dms. Error: (%d) %s',
                    $context,
                    $attempt,
                    $maxAttempts,
                    (int) ($delayUs / 1000),
                    $errorCode,
                    $errorMessage,
                ), $this->logIdentity($category));
            },
        );

        if ($result === false) {
            return $this->failureResult($context, 'execute', $category);
        }

        return $result;
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<array<string, mixed>>>
     */
    private function fetchAllInner(string $sql, array $bindings, string $context, ?string $category, int $mark): Result
    {
        $result = $this->executeCachedRead($sql, $bindings, $context, $category);
        if ($result instanceof Result) {
            return $result;
        }

        // One fetchAll() rather than a fetchArray() per row, which on the PDO engine costs
        // a method call a row. A failure partway through fails the read instead of
        // returning the rows before it.
        $rows = $result->fetchAll(SQLITE3_ASSOC);
        $result->finalize();
        if ($rows === false) {
            return $this->failureResult($context, 'fetch', $category);
        }

        return $this->categorize(Result::successWithArray($rows, "$context: loaded" . self::took($mark), LogLevel::Debug), $category);
    }

    /**
     * Prepares, binds and executes a read query, and streams each row to a callback,
     * stopping as soon as the callback returns `false`.
     *
     * It is for a caller that needs a prefix of a potentially large result set, such as a
     * sorted cursor whose window of interest falls within the first few rows. The statement
     * is stepped only as far as needed, rather than enumerating and copying every remaining
     * row as {@see self::fetchAll()} does.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @param callable(array<string, mixed>): bool $onRow Called once per row; return `false` to stop.
     * @return Result<int> Number of rows delivered to the callback.
     */
    public function fetchUntil(string $sql, array $bindings, string $context, callable $onRow, ?string $category = null): Result
    {
        $perfMark = PerfTrace::mark();
        try {
            return $this->fetchUntilInner($sql, $bindings, $context, $onRow, $category, $perfMark);
        } finally {
            $this->done('db_read', $perfMark, $context, $category);
        }
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @param callable(array<string, mixed>): bool $onRow Called once per row; return `false` to stop.
     * @return Result<int> Number of rows delivered to the callback.
     */
    private function fetchUntilInner(string $sql, array $bindings, string $context, callable $onRow, ?string $category, int $mark): Result
    {
        // Not prepareCached(). $onRow runs while this statement is mid-iteration and could
        // re-enter the runner with the same SQL, which would reset the statement being
        // streamed, as the $stmtCache docblock says.
        /* sql-identifier: the SQL a caller hands the runner, which this rule checks at that call site */
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            $this->logger->error(sprintf(
                '%s: prepare failed (%d): %s | SQL: %s',
                $context,
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
                $sql,
            ), $this->logIdentity($category));
            return $this->categorize(Result::databaseFailure(sprintf(
                'prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            )), $category);
        }

        foreach ($bindings as $key => [$value, $type]) {
            $stmt->bindValue($key, $value, $type);
        }

        $result = SqliteBusyRetry::executeStatementWithPolicy(
            $this->db,
            $stmt,
            $this->readRetryPolicy,
            function (int $attempt, int $maxAttempts, int $delayUs, int $errorCode, string $errorMessage) use ($context, $category): void {
                $this->logger->debug(sprintf(
                    '%s read busy/locked (attempt %d/%d). Retrying in %dms. Error: (%d) %s',
                    $context,
                    $attempt,
                    $maxAttempts,
                    (int) ($delayUs / 1000),
                    $errorCode,
                    $errorMessage,
                ), $this->logIdentity($category));
            },
        );

        if ($result === false) {
            return $this->failureResult($context, 'execute', $category);
        }

        $rowsRead = 0;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rowsRead++;
            if ($onRow($row) === false) {
                break;
            }
        }
        // A read that fails partway is a failure, because the rows before it are not the answer.
        $failed = $result->failedPartway();
        $result->finalize();
        if ($failed) {
            return $this->failureResult($context, 'fetch', $category);
        }

        return $this->categorize(Result::successWithInt($rowsRead, $context . ': streamed (' . CountFormatter::withNoun($rowsRead, 'row', 'rows') . ')' . self::took($mark), LogLevel::Debug), $category);
    }

    /**
     * Prepares, binds and executes a read query, and returns the first row or null.
     *
     * The method owns the `LIMIT` on the statement it runs. It appends ` LIMIT 1`, and SQL
     * already carrying a top-level `LIMIT` is refused with a {@see Result::databaseFailure()}
     * before anything is prepared. Two of them make `LIMIT 1 LIMIT 1`, which SQLite reports
     * only at prepare time, and a caller that answers a read failure by declining to act
     * then holds a rule that never fires. A `LIMIT` inside a subquery is untouched. See
     * {@see SqlLimitClause}.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<array<string, mixed>|null>
     */
    public function fetchOne(string $sql, array $bindings, string $context, ?string $category = null): Result
    {
        $perfMark = PerfTrace::mark();
        try {
            return $this->fetchOneInner($sql, $bindings, $context, $category, $perfMark);
        } finally {
            $this->done('db_read', $perfMark, $context, $category);
        }
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<array<string, mixed>|null>
     */
    private function fetchOneInner(string $sql, array $bindings, string $context, ?string $category, int $mark): Result
    {
        // Wrap the caller's SQL so at most one row comes back.
        $wrappedSql = $sql . ' LIMIT 1';

        // A statement already in the cache prepared once, which proves it carries no second
        // LIMIT. The scan therefore runs once per distinct statement text rather than once
        // per read, and 20,000 repeated reads show no measurable difference.
        if (!isset($this->stmtCache[$wrappedSql]) && SqlLimitClause::hasTopLevel($sql)) {
            return $this->callerSuppliedLimitFailure($sql, $context, $category);
        }

        $stmt = $this->prepareCached($wrappedSql, $context, $category, count($bindings));
        if ($stmt instanceof Result) {
            return $stmt;
        }

        foreach ($bindings as $key => [$value, $type]) {
            $stmt->bindValue($key, $value, $type);
        }

        $result = SqliteBusyRetry::executeStatementWithPolicy(
            $this->db,
            $stmt,
            $this->readRetryPolicy,
            function (int $attempt, int $maxAttempts, int $delayUs, int $errorCode, string $errorMessage) use ($context, $category): void {
                $this->logger->debug(sprintf(
                    '%s read busy/locked (attempt %d/%d). Retrying in %dms. Error: (%d) %s',
                    $context,
                    $attempt,
                    $maxAttempts,
                    (int) ($delayUs / 1000),
                    $errorCode,
                    $errorMessage,
                ), $this->logIdentity($category));
            },
        );

        if ($result === false) {
            return $this->failureResult($context, 'execute', $category);
        }

        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();

        /** @var array<string, mixed>|false $row */
        if ($row === false) {
            /** @var Result<array<string, mixed>|null> */
            return $this->categorize(Result::success("$context: no match" . self::took($mark), LogLevel::Debug), $category);
        }

        /** @var Result<array<string, mixed>|null> */
        return $this->categorize(Result::successWithArray($row, "$context: loaded" . self::took($mark), LogLevel::Debug), $category);
    }

    /**
     * The refusal for SQL that already carries a top-level `LIMIT`.
     *
     * It reports rather than degrading. The alternative is a prepare error that a fail-open
     * caller turns into silence, which is how the empty-root scan rule ran for weeks without
     * firing.
     *
     * @return Result<never>
     */
    private function callerSuppliedLimitFailure(string $sql, string $context, ?string $category): Result
    {
        $message = sprintf(
            '%s: fetchOne() owns the LIMIT and the SQL passed to it already has a top-level '
            . 'one. Remove it; fetchOne() returns at most one row. A LIMIT inside a subquery '
            . 'is fine. SQL: %s',
            $context,
            $sql,
        );

        $this->logger->error($message, $this->logIdentity($category));

        return $this->categorize(Result::databaseFailure($message), $category);
    }

    // Write helpers.

    /**
     * Executes an INSERT, UPDATE or DELETE with retry on a busy or locked database, and
     * returns the affected-row count.
     *
     * It delegates the retry to {@see executeWrite()}, finalizes the result and then reads
     * `$db->changes()` for the row count. A `RETURNING` write counts only once its statement
     * is reset, because the engine leaves it on its first returned row. A caller that needs
     * the returned rows uses {@see executeReturning()}.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<int>
     */
    public function execute(string $sql, array $bindings, string $context, ?string $category = null): Result
    {
        $perfMark = PerfTrace::mark();
        try {
            return $this->executeInner($sql, $bindings, $context, $category, $perfMark);
        } finally {
            $this->done('db_write', $perfMark, $context, $category);
        }
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<int>
     */
    private function executeInner(string $sql, array $bindings, string $context, ?string $category, int $mark): Result
    {
        $result = $this->runWrite($sql, $bindings, $context, $category);
        if ($result instanceof Result) {
            return $result;
        }

        $result->finalize();
        $changes = $this->db->changes();

        return $this->categorize(Result::successWithInt($changes, $context . ': executed (' . CountFormatter::withNoun($changes, 'row', 'rows') . ' affected)' . self::took($mark), LogLevel::Debug), $category);
    }

    /**
     * Executes a write carrying a `RETURNING` clause with retry on a busy or locked
     * database, and returns every row it produced.
     *
     * The statement runs once. SQLite applies the whole write on its first step, and the rows
     * are fetched and the result finalized before this returns.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<array<string, mixed>>>
     */
    public function executeReturning(string $sql, array $bindings, string $context, ?string $category = null): Result
    {
        $perfMark = PerfTrace::mark();
        try {
            $result = $this->runWrite($sql, $bindings, $context, $category);
            if ($result instanceof Result) {
                return $result;
            }

            $rows = $result->fetchAll(SQLITE3_ASSOC);
            $result->finalize();
            if ($rows === false) {
                return $this->failureResult($context, 'fetch', $category);
            }

            return $this->categorize(Result::successWithArray($rows, "$context: executed (" . CountFormatter::withNoun(count($rows), 'row', 'rows') . ' returned)' . self::took($perfMark), LogLevel::Debug), $category);
        } finally {
            $this->done('db_write', $perfMark, $context, $category);
        }
    }

    /**
     * Prepares, binds and executes a write under the write-retry policy, and hands back the
     * live result for the caller to read and finalize.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return SqliteResultSet|Result<never> The result, or a ready-to-return failure.
     */
    private function runWrite(string $sql, array $bindings, string $context, ?string $category): SqliteResultSet|Result
    {
        $stmt = $this->prepareCached($sql, $context, $category, count($bindings));
        if ($stmt instanceof Result) {
            return $stmt;
        }

        foreach ($bindings as $key => [$value, $type]) {
            $stmt->bindValue($key, $value, $type);
        }

        $result = $this->executeWrite($stmt, $context, $category);
        if ($result === false) {
            // The write is out of retries. Before it is reported, the question the retry
            // loop cannot ask is whether this connection is the obstacle. When it is, the
            // connection recovers and the write is tried once more, so the caller gets a
            // successful write rather than the first of an unbounded run of failures.
            if (!$this->recoverFromStaleReadSnapshot($context, $category, $sql)) {
                return $this->failureResult($context, 'executeWrite', $category);
            }

            // The recovery closed the connection, so $stmt is dead and the cache it came
            // from is empty. The statement is prepared and bound again against the reopened
            // connection.
            $stmt = $this->prepareCached($sql, $context, $category, count($bindings));
            if ($stmt instanceof Result) {
                return $stmt;
            }
            foreach ($bindings as $key => [$value, $type]) {
                $stmt->bindValue($key, $value, $type);
            }

            $result = $this->executeWrite($stmt, $context, $category);
            if ($result === false) {
                return $this->failureResult($context, 'executeWrite', $category);
            }

            $this->logger->debug(sprintf(
                '%s succeeded after reopening the connection — the failure was a stale '
                . 'read snapshot, not a busy database.',
                $context,
            ), $this->logIdentity($category));
        }

        return $result;
    }

    /**
     * Decides whether this connection is what is blocking a write that has run out of
     * retries, and reopens it when it is.
     *
     * A retry loop cannot resolve this. SQLITE_BUSY has two causes sharing one error code
     * and one message. One is a contended database, which `busy_timeout` and the retry loop
     * handle. The other is this connection carrying an unfinished read, which in WAL mode
     * pins a snapshot that cannot be upgraded to a write once anything else has appended to
     * the log. Waiting does not help, because nothing is holding the database and the
     * obstacle is the caller. On a long-lived FrankenPHP worker it is permanent: a fresh NAS
     * install produced 37 consecutive `database is locked` failures from one worker thread
     * while the background runner beside it wrote normally, and only a server restart
     * cleared it.
     *
     * {@see StaleReadSnapshot} tells the two apart, and it is asked only here, on a path
     * that has already failed, so a healthy app never pays for it.
     *
     * The retry is bounded to one, because the reopen is a state reset rather than a retry
     * strategy. Either the connection was the obstacle and the next attempt succeeds, or it
     * was not and repeating would add a close and open storm to whatever is wrong. The
     * implementation also throttles, through
     * {@see SettingsRegistry::SQLITE_WEDGE_RECOVERY_MIN_INTERVAL_SECONDS}.
     *
     * @return bool True when the connection was reopened and the caller retries once.
     */
    private function recoverFromStaleReadSnapshot(string $context, ?string $category, string $sql): bool
    {
        if ($this->recoverableConnection === null || $this->dbPath === '') {
            return false;
        }

        if (!StaleReadSnapshot::isCarriedBy($this->db, $this->dbPath, $this->logger, $sql)) {
            return false;
        }

        $this->logger->warning(sprintf(
            '%s could not write, but another connection takes the write lock on the database '
            . 'it writes (%s) immediately and no transaction of ours is open. This connection is '
            . 'holding a stale WAL read snapshot. Reopening it.',
            $context,
            implode(', ', StaleReadSnapshot::schemasTheWriteNames($sql)),
        ), $this->logIdentity($category));

        return $this->recoverableConnection->recoverWedgedConnection(
            'a write failed with "database is locked" while the database itself was free '
            . '(' . $context . ')',
        );
    }

    // Thin wrappers for lightweight reads.

    /**
     * Fetches a single scalar integer from the first column of the first row.
     *
     * The SQL is handed to {@see fetchOne()} unwrapped, so a top-level `LIMIT` is refused
     * here too.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<int>
     */
    public function fetchScalarInt(string $sql, array $bindings, string $context, ?string $category = null): Result
    {
        $mark = PerfTrace::mark();
        /* sql-identifier: the SQL a caller hands the runner, which this rule checks at that call site */
        $oneResult = $this->fetchOne($sql, $bindings, $context, $category);
        if ($oneResult->isFailure()) {
            return $oneResult;
        }

        $row = $oneResult->getValue();
        if ($row === null || $row === []) {
            return $this->categorize(Result::successWithInt(0, "$context: no scalar value" . self::took($mark), LogLevel::Debug), $category);
        }

        $firstValue = reset($row);
        $value = is_int($firstValue) ? $firstValue : (is_numeric($firstValue) ? (int) $firstValue : 0);
        return $this->categorize(Result::successWithInt($value, "$context: scalar loaded" . self::took($mark), LogLevel::Debug), $category);
    }

    /**
     * Fetches a flat list of integers from a single column.
     *
     * Rows are converted as they are stepped rather than through {@see fetchAll()}. An id
     * list over a library-sized table is about 30 MB as ints and about 290 MB when the
     * intermediate row arrays are materialized first, at roughly 600 bytes of array overhead
     * per row against the int it carries. Nothing here can re-enter the runner, so the
     * cached statement path stays safe.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<int>>
     */
    public function fetchColumnList(string $sql, array $bindings, string $context, ?string $category = null): Result
    {
        $perfMark = PerfTrace::mark();
        try {
            $result = $this->executeCachedRead($sql, $bindings, $context, $category);
            if ($result instanceof Result) {
                return $result;
            }

            // Row by row, unlike fetchAllInner(). One fetchAll() is no faster here and holds
            // every one-column row at once, 53 MB for 200,000 ids where the list is 6 MB.
            // The loop condition excludes an empty row, because an empty array is falsy and
            // ends the iteration.
            $list = [];
            while ($row = $result->fetchArray(SQLITE3_NUM)) {
                $firstValue = $row[0];
                $list[] = is_int($firstValue) ? $firstValue : (is_numeric($firstValue) ? (int) $firstValue : 0);
            }
            $failed = $result->failedPartway();
            $result->finalize();
            if ($failed) {
                return $this->failureResult($context, 'fetch', $category);
            }

            return $this->categorize(Result::successWithArray($list, "$context: column list loaded (" . count($list) . ' values)' . self::took($perfMark), LogLevel::Debug), $category);
        } finally {
            $this->done('db_read', $perfMark, $context, $category);
        }
    }

    /**
     * Whether at least one row matches the query.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<bool>
     */
    public function exists(string $sql, array $bindings, string $context, ?string $category = null): Result
    {
        // The caller's query is wrapped as a subquery, so only existence is checked.
        // fetchOne() appends its own LIMIT 1.
        $wrappedSql = 'SELECT 1 FROM (' . $sql . ')';
        $mark = PerfTrace::mark();

        /* sql-identifier: the caller's statement wrapped as a subquery, checked at that call site */
        $oneResult = $this->fetchOne($wrappedSql, $bindings, $context, $category);
        if ($oneResult->isFailure()) {
            return $oneResult;
        }

        $row = $oneResult->getValue();
        return $this->categorize(Result::successWithBool($row !== null && $row !== [], "$context: existence check completed" . self::took($mark), LogLevel::Debug), $category);
    }

}
