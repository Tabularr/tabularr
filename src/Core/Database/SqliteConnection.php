<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\SettingsRegistry;
use PDO;
use Pdo\Sqlite;
use PDOException;
use PDOStatement;
use SQLite3;

/**
 * A SQLite connection with the subset of the `SQLite3` API the app calls, backed by
 * `Pdo\Sqlite`.
 *
 * Each method keeps the signature, return type and failure value of its `SQLite3` namesake,
 * which `SqliteConnectionContractTest` pins against the extension itself. `SQLite3` runs a
 * statement twice before its first row and `Pdo\Sqlite` runs it once, which is why the engine
 * changed, as docs/DATABASE.md "The connection stack" describes.
 *
 * A failure returns false and raises no warning. The error lands on the connection wherever
 * it happened, as it does under `SQLite3`, and exception mode throws `SQLite3Exception`.
 *
 * The class is open for test doubles. A public method never calls another, so an override
 * sees exactly the calls a subclass of `SQLite3` sees. A double that routed `query()` through
 * `prepare()` would count statements the extension never prepared.
 *
 * Every distinct statement text that goes through `prepare()`, `query()` or `querySingle()`
 * runs through {@see QueryPlanAuditor} once, once an auditor is set. The memo is instance
 * state capped at {@see SettingsRegistry::QUERY_PLAN_AUDIT_MEMO_MAX}, so each FrankenPHP
 * worker thread pays the EXPLAIN once per statement. `exec()` is not audited, because it
 * carries DDL, PRAGMAs and transaction control that EXPLAIN QUERY PLAN cannot analyze.
 */
class SqliteConnection
{
    /** Null once closed, which makes every call throw `Error` as `SQLite3` does. */
    private ?Sqlite $handle = null;

    private readonly SqliteConnectionState $state;

    /**
     * A text that only begins, ends, or marks a point in a transaction, which {@see exec()} does
     * not count as a write, because the statements inside the transaction are counted themselves.
     */
    private const string TRANSACTION_CONTROL = '/^\s*(BEGIN|COMMIT|END|ROLLBACK|SAVEPOINT|RELEASE)\b[^;]*;?\s*$/i';

    /** `SELECT changes()`, prepared on first use and dropped with the handle. */
    private ?PDOStatement $changesStatement = null;

    /** The busy timeout {@see busyTimeout()} last set, or null while this object has set none. */
    private ?int $busyTimeoutMs = null;

    private ?QueryPlanAuditor $auditor = null;

    /** The re-entrancy guard, true while the auditor issues its own EXPLAIN prepare. */
    private bool $auditing = false;

    /**
     * The SQL texts already audited on this connection, oldest first.
     *
     * @var array<string, true>
     */
    private array $audited = [];

    /**
     * The SQL function that answers the part of a path after its last `/`, or the whole text
     * when it has none. SQLite has no function that finds the last slash, and the trick that
     * does it with `rtrim()` took four times as long on a large library, for a filter on the
     * Folder Name field that reads it.
     */
    public const string PATH_LAST_PART = 'PATH_LAST_PART';

    /** The part of `$path` after its last `/`, which {@see PATH_LAST_PART} answers in SQL. */
    public static function pathLastPart(mixed $path): mixed
    {
        if (!is_string($path)) {
            return $path;
        }
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }

    /**
     * The SQL function that answers the first folder of a path with what comes before it, which
     * the Root Directory field reads. A path names its first folder after a different start on
     * each system, a slash, a drive, or a server and its share, which SQL could tell apart only
     * in a long expression that repeats the path many times.
     */
    public const string PATH_ROOT = 'PATH_ROOT';

    /**
     * The first folder of `$path` with what comes before it, which {@see PATH_ROOT} answers in
     * SQL: `/Movies` for `/Movies/Alien/Alien.mkv`, `C:/Movies` for a Windows drive path, and
     * `//nas/share/Movies` for a network share. A file in the top folder of the path, the drive,
     * or the share has no first folder, so the answer is null for it, as for a path that is not
     * text.
     */
    public static function pathRoot(mixed $path): ?string
    {
        if (!is_string($path)) {
            return null;
        }
        $parts = explode('/', $path);
        // Where the first folder stands among the parts: after the two empty parts of `//`, the
        // server, and the share, after the empty part of a leading slash or after a drive, and
        // first in a path that starts with neither.
        $first = match (true) {
            str_starts_with($path, '//') => 4,
            str_starts_with($path, '/'), preg_match('~^[A-Za-z]:/~', $path) === 1 => 1,
            default => 0,
        };
        // The first folder is a root only when a file or a folder follows it.
        if (count($parts) <= $first + 1 || $parts[$first] === '') {
            return null;
        }

        return implode('/', array_slice($parts, 0, $first + 1));
    }

    /** Opens $filename, and throws as `SQLite3::__construct()` does when it cannot. */
    public function __construct(string $filename, int $flags = SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE, string $encryptionKey = '')
    {
        $this->state = new SqliteConnectionState($filename);
        $this->handle = self::connect($filename, $flags, $encryptionKey);
    }

    /**
     * Opens $filename on this object after a {@see close()}.
     *
     * Every holder of this object sees the new connection, which is what
     * `MainDatabase::reopen()` relies on. A statement or result from before the close stays
     * dead, and opening a connection that is still open throws.
     */
    public function open(string $filename, int $flags = SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE, string $encryptionKey = ''): void
    {
        if ($this->handle !== null) {
            throw new \Exception('The SQLite connection is already open');
        }

        $this->handle = self::connect($filename, $flags, $encryptionKey);
        $this->state->filename = $filename;
        $this->state->attached = [];
        $this->state->writes++;
        $this->state->succeeded();
    }

    /**
     * Closes the file, and detaches every statement and result set so that none keeps it
     * open. A closed connection returns true again.
     */
    /**
     * Records that the file at `$path` is attached as `$schema`, so damage reported on this
     * connection names it beside the main file. The code that runs the ATTACH calls it.
     */
    public function recordAttached(string $schema, string $path): void
    {
        $this->state->attached[$schema] = $path;
        unset($this->state->refusedAttachments[$schema]);
    }

    /**
     * Records that the ATTACH of `$schema` failed and why, so a statement that then fails because
     * the schema is not there carries the reason in its error message. The code that runs the
     * ATTACH calls it, and {@see recordAttached()} clears it.
     */
    public function recordAttachRefused(string $schema, string $reason): void
    {
        $this->state->refusedAttachments[$schema] = $reason;
    }

    /** Records that the schema `$schema` was detached. */
    public function recordDetached(string $schema): void
    {
        unset($this->state->attached[$schema]);
    }

    public function close(): bool
    {
        $this->state->releaseDependents();
        $this->changesStatement = null;
        $this->handle = null;

        return true;
    }

    /**
     * Attaches the auditor.
     *
     * Until it is set every statement passes unaudited, so the configuration PRAGMAs a
     * caller runs first are never explained.
     */
    public function setAuditor(QueryPlanAuditor $auditor): void
    {
        $this->auditor = $auditor;
    }

    public function exec(string $query): bool
    {
        $handle = $this->handle();
        if ($this->state->isStopped()) {
            return false;
        }
        // No statement is prepared here to ask SQLite whether the text writes, so every text but
        // the control of a transaction counts as one that may, a text that fails partway included.
        if ($query !== '' && preg_match(self::TRANSACTION_CONTROL, $query) !== 1) {
            $this->state->writes++;
        }
        // PDO refuses an empty statement with a ValueError, and SQLite runs it as nothing.
        /* sql-identifier: the caller's statement, which the rule reads at the caller */
        if ($query !== '' && $handle->exec($query) === false) {
            $this->state->failed($handle->errorInfo(), '');

            return false;
        }

        $this->state->succeeded();
        if ($this->state->recorded !== null) {
            $this->state->recorded[$query] = ($this->state->recorded[$query] ?? 0) + 1;
        }

        return true;
    }

    /**
     * Runs `$work` and returns what it returned with the text of each statement it ran on this
     * connection, through {@see exec()}, {@see query()}, {@see querySingle()} or a prepared
     * statement, each text once, so a caller learns which tables the work read whether or not a
     * runner had the statement prepared before. A recording inside another adds what it saw to
     * the outer one.
     *
     * @template T
     * @param callable(): T $work
     * @return array{0: T, 1: list<string>}
     */
    public function recordingStatements(callable $work): array
    {
        [$value, $runs] = $this->countingStatements($work);

        return [$value, array_map(strval(...), array_keys($runs))];
    }

    /**
     * Runs `$work` and returns what it returned with the text of each statement it ran on this
     * connection and the number of times it ran, so a test can hold a page to the statements it
     * reads now and see a statement that runs once for each row. A count inside another adds what
     * it saw to the outer one.
     *
     * @template T
     * @param callable(): T $work
     * @return array{0: T, 1: array<string, int>}
     */
    public function countingStatements(callable $work): array
    {
        $outer = $this->state->recorded;
        $this->state->recorded = [];
        $mine = [];
        try {
            $value = $work();
            $mine = $this->recorded();
        } finally {
            if ($outer === null) {
                $this->state->recorded = null;
            } else {
                foreach ($this->recorded() as $text => $runs) {
                    $outer[$text] = ($outer[$text] ?? 0) + $runs;
                }
                $this->state->recorded = $outer;
            }
        }

        $counted = [];
        foreach ($mine as $text => $runs) {
            $counted[(string) $text] = $runs;
        }

        return [$value, $counted];
    }

    /**
     * The statements recorded so far, read through a call because `$work` fills them while
     * {@see countingStatements()} waits on it.
     *
     * @return array<string, int>
     */
    private function recorded(): array
    {
        return $this->state->recorded ?? [];
    }

    /**
     * Adds statement texts to the recording that runs, as if they ran now, so a caller that
     * answers from what it kept still tells the recording which statements its answer read.
     *
     * @param list<string> $texts
     */
    public function noteStatements(array $texts): void
    {
        if ($this->state->recorded === null) {
            return;
        }
        foreach ($texts as $text) {
            $this->state->recorded[$text] = ($this->state->recorded[$text] ?? 0) + 1;
        }
    }

    public function prepare(string $query): SqliteStatement|false
    {
        $handle = $this->handle();
        if ($this->state->isStopped()) {
            return false;
        }
        $this->maybeAudit($query);
        if ($query === '') {
            return false;
        }

        // A failure is recorded on the connection and returned as false, as SQLite3 does.
        // The caller logs it, which is where SqlitePrepareErrorMustBeLoggedRule looks.
        /* sql-identifier: the caller's statement, which the rule reads at the caller */
        $statement = $handle->prepare($query);
        if ($statement instanceof PDOStatement) {
            $this->state->succeeded();
            $wrapped = new SqliteStatement($statement, $this->state, $handle);
            $this->state->dependents[$wrapped] = true;

            return $wrapped;
        }

        $this->state->failed($handle->errorInfo(), 'Unable to prepare statement: ');

        return false;
    }

    public function query(string $query): SqliteResultSet|false
    {
        $statement = $this->run($query);
        if ($statement === false) {
            return false;
        }

        $result = new SqliteResultSet($statement, $this->state, null, 0);
        $this->state->dependents[$result] = true;

        return $result;
    }

    /**
     * Returns the first column of the first row, or the whole row when $entireRow is true.
     *
     * No row is null, or an empty array for a whole row, and a failure is false.
     *
     * @return array<mixed, mixed>|int|string|bool|float|null
     * @phpstan-impure
     */
    public function querySingle(string $query, bool $entireRow = false): mixed
    {
        $statement = $this->run($query);
        if ($statement === false) {
            return false;
        }

        $row = $statement->fetch($entireRow ? PDO::FETCH_ASSOC : PDO::FETCH_NUM);
        if ($row === false && $statement->errorCode() !== '00000') {
            $this->state->failed($statement->errorInfo(), 'Unable to execute statement: ');

            return false;
        }
        if (!is_array($row)) {
            return $entireRow ? [] : null;
        }
        if ($entireRow) {
            return $row;
        }

        // SQLite hands back an int, a float, a string or null.
        $value = $row[0] ?? null;

        return is_scalar($value) ? $value : null;
    }

    /** The result code of the most recent failed call, or 0. */
    public function lastErrorCode(): int
    {
        $this->handle();

        return $this->state->errorCode;
    }

    public function lastErrorMsg(): string
    {
        $this->handle();

        return $this->state->errorMessage;
    }

    /**
     * Runs $call and then restores the last error it found, so statements run between a
     * failure and its report leave the failure readable.
     *
     * `SQLite3` has no equivalent, and a successful call clears the last error on both
     * engines. A `ROLLBACK` after a failed `COMMIT` is the usual $call.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    public function keepingLastError(callable $call): mixed
    {
        $code = $this->state->errorCode;
        $message = $this->state->errorMessage;
        try {
            return $call();
        } finally {
            $this->state->errorCode = $code;
            $this->state->errorMessage = $message;
        }
    }

    /**
     * How many statements that may write ran on this connection, by any way to run one, with
     * each time it was opened again, so a caller that keeps what it read learns without running a
     * statement that this connection may have written since. A statement counts when SQLite does
     * not call it read only, so a write to a TEMP table counts too, and a statement that fails
     * counts as well.
     */
    public function writesRun(): int
    {
        return $this->state->writes;
    }

    /** Whether a transaction is open on this connection. */
    public function inTransaction(): bool
    {
        return $this->handle()->inTransaction();
    }

    /**
     * Runs $work with each commit it makes synced to disk, as `synchronous = FULL` does, and puts
     * the level back after. The app writes at NORMAL, where a power cut can lose the last
     * commits, so a record that must be on disk before something else happens is written here.
     * Inside an open transaction the level cannot change, and that transaction's commit decides.
     *
     * @template T
     * @param callable(): T $work
     * @param string $schema The database the commits write to, `main` or an attached one.
     * @return T
     */
    public function withSyncedCommits(callable $work, string $schema = 'main'): mixed
    {
        $schema = SqlIdentifier::quote($schema);
        $level = $this->inTransaction() ? null : $this->keepingLastError(fn(): mixed => $this->querySingle("PRAGMA {$schema}.synchronous"));
        $raised = is_int($level) && $level < 2 && $this->keepingLastError(fn(): bool => $this->exec("PRAGMA {$schema}.synchronous = FULL"));
        try {
            return $work();
        } finally {
            if ($raised) {
                $this->keepingLastError(fn(): bool => $this->exec("PRAGMA {$schema}.synchronous = " . $level));
            }
        }
    }

    /**
     * Runs $work, and refuses every statement in it after the first that fails.
     *
     * SQLite ends a transaction on a full disk by itself, and a statement after that commits
     * alone, so a schema build that went on would leave a database with some of its tables.
     *
     * @param callable(): void $work
     * @return array{code: int, message: string}|null The failure, or null when there was none.
     */
    public function stoppingAtFirstFailure(callable $work): ?array
    {
        $this->state->stopsAtFailure = true;
        try {
            $work();

            return $this->state->stoppedBy;
        } finally {
            $this->state->stopsAtFailure = false;
            $this->state->stoppedBy = null;
        }
    }

    public function lastInsertRowID(): int
    {
        return (int) $this->handle()->lastInsertId();
    }

    /**
     * The rows changed by the most recent write, which a read or DDL leaves as it was.
     *
     * It asks SQLite's `changes()`, the function `SQLite3::changes()` wraps, so a failed write
     * reads 0 and a failed prepare leaves the count as it was, exactly as there.
     */
    public function changes(): int
    {
        $handle = $this->handle();
        $statement = $this->changesStatement ??= $handle->prepare('SELECT changes()');
        if ($statement === false || !$statement->execute()) {
            $this->changesStatement = null;

            return 0;
        }
        $changes = $statement->fetchColumn();
        $statement->closeCursor();

        return is_int($changes) ? $changes : 0;
    }

    /** Sets how long a statement waits for a lock, in milliseconds, through the PRAGMA. */
    public function busyTimeout(int $milliseconds): bool
    {
        if ($this->handle()->exec('PRAGMA busy_timeout = ' . $milliseconds) === false) {
            return false;
        }
        $this->busyTimeoutMs = $milliseconds;

        return true;
    }

    /**
     * How long a statement waits for a lock, in milliseconds: the value {@see busyTimeout()} last
     * set, which a caller that shortens the wait for a while puts back without a statement, or
     * the PRAGMA's answer while this object has set none.
     */
    public function currentBusyTimeout(): ?int
    {
        if ($this->busyTimeoutMs !== null) {
            return $this->busyTimeoutMs;
        }
        $timeout = $this->querySingle('PRAGMA busy_timeout');

        return is_int($timeout) ? $timeout : null;
    }

    /**
     * Makes a failed call throw `SQLite3Exception` instead of returning false, and returns the
     * previous mode.
     *
     * Turning it off raises no deprecation. `SQLite3` deprecates its warnings on PHP 8.5, and
     * this engine raises none.
     */
    public function enableExceptions(bool $enable = false): bool
    {
        $this->handle();
        $previous = $this->state->exceptions;
        $this->state->exceptions = $enable;

        return $previous;
    }

    public function createFunction(string $name, callable $callback, int $argCount = -1, int $flags = 0): bool
    {
        return $this->handle()->createFunction($name, $callback, $argCount, $flags);
    }

    public function createCollation(string $name, callable $callback): bool
    {
        return $this->handle()->createCollation($name, $callback);
    }

    public function setAuthorizer(?callable $callback): bool
    {
        $this->handle()->setAuthorizer($callback);

        return true;
    }

    public static function escapeString(string $string): string
    {
        return SQLite3::escapeString($string);
    }

    /**
     * Opens the engine with the settings `SQLite3` has: no busy timeout, the caller's open
     * flags, and a failure that raises nothing.
     *
     * The encryption key is ignored, as `SQLite3` ignores it on a SQLite built without
     * encryption, which every runtime the app ships is.
     */
    private static function connect(string $filename, int $flags, string $encryptionKey): Sqlite
    {
        try {
            $handle = new Sqlite('sqlite:' . $filename, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
                PDO::ATTR_TIMEOUT => 0,
                Sqlite::ATTR_OPEN_FLAGS => $flags,
            ]);
            // Every connection names the last part and the root of a path the same way, a test's
            // included.
            $handle->createFunction(self::PATH_LAST_PART, self::pathLastPart(...), 1, Sqlite::DETERMINISTIC);
            $handle->createFunction(self::PATH_ROOT, self::pathRoot(...), 1, Sqlite::DETERMINISTIC);

            return $handle;
        } catch (PDOException $e) {
            // The adapter boundary. SQLite3 throws a plain Exception with SQLite's message.
            $message = is_string($e->errorInfo[2] ?? null) ? $e->errorInfo[2] : $e->getMessage();
            throw new \Exception('Unable to open database: ' . $message, 0, $e);
        }
    }

    private function handle(): Sqlite
    {
        return $this->handle ?? throw new \Error('The SQLite connection is closed');
    }

    /**
     * Prepares and executes $query for `query()` and `querySingle()`, recording a failure
     * as `SQLite3` does: a prepare error bare, an execute error behind its prefix.
     */
    private function run(string $query): PDOStatement|false
    {
        $handle = $this->handle();
        if ($this->state->isStopped()) {
            return false;
        }
        $this->maybeAudit($query);
        if ($query === '') {
            return false;
        }

        if ($this->state->recorded !== null) {
            $this->state->recorded[$query] = ($this->state->recorded[$query] ?? 0) + 1;
        }
        /* sql-identifier: the caller's statement, which the rule reads at the caller */
        $statement = $handle->prepare($query);
        if (!$statement instanceof PDOStatement) {
            // Recorded on the connection for the caller to log, as prepare() explains.
            $this->state->failed($handle->errorInfo(), '');

            return false;
        }
        if ($statement->getAttribute(Sqlite::ATTR_READONLY_STATEMENT) !== true) {
            $this->state->writes++;
        }
        if (!$statement->execute()) {
            $this->state->failed($statement->errorInfo(), 'Unable to execute statement: ');

            return false;
        }

        $this->state->succeeded();

        return $statement;
    }

    private function maybeAudit(string $sql): void
    {
        $auditor = $this->auditor;
        if ($this->auditing || $auditor === null || isset($this->audited[$sql])) {
            return;
        }

        $this->rememberAudited($sql);

        // The auditor prepares EXPLAIN QUERY PLAN back through this connection, and the guard
        // lets that prepare pass unaudited. audit() never throws.
        $this->auditing = true;
        try {
            $auditor->audit($this, $sql);
        } finally {
            $this->auditing = false;
        }
    }

    private function rememberAudited(string $sql): void
    {
        if (count($this->audited) >= SettingsRegistry::QUERY_PLAN_AUDIT_MEMO_MAX) {
            $oldest = array_key_first($this->audited);
            if ($oldest !== null) {
                unset($this->audited[$oldest]);
            }
        }
        $this->audited[$sql] = true;
    }
}
