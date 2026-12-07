<?php

declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use Pdo\Sqlite;
use PDOStatement;
use WeakMap;

/**
 * A statement prepared through {@see SqliteConnection}, with the subset of the `SQLite3Stmt`
 * API the app calls.
 *
 * Each method keeps the signature, return type and failure value of its `SQLite3Stmt`
 * namesake. The class is not final, so a test can double it.
 *
 * A float bound with `SQLITE3_FLOAT`, or bound untyped, arrives as text, because PDO has no
 * float parameter type. The text is the shortest that reads back as the same double, so a
 * column with REAL, NUMERIC or INTEGER affinity and `CAST(? AS REAL)` recover the double the
 * extension bound. SQL that uses the value where no affinity applies wraps it in the cast.
 * NAN binds as null, which is what SQLite stored for it, and an infinity as `9.0e+999`,
 * SQLite's own text for one, which those conversions read back as an infinity.
 */
class SqliteStatement
{
    /** Null once closed or once its connection closed, which makes a call throw `Error`. */
    private ?PDOStatement $statement = null;

    private ?SqliteConnectionState $state = null;

    /**
     * The parameters bound so far, which `clear()` rebinds to null.
     *
     * @var array<int|string, true>
     */
    private array $bound = [];

    /**
     * Whether each `:name` bound so far appears in the SQL.
     *
     * @var array<string, bool>
     */
    private array $named = [];

    /** Counts `execute()` calls, so that only the latest result set may reset the cursor. */
    private int $runs = 0;

    /** Whether SQLite says the statement may write, which `execute()` asks once. */
    private ?bool $mayWrite = null;

    /**
     * The result sets of this statement still alive, which `close()` releases.
     *
     * @var WeakMap<SqliteResultSet, true>
     */
    private WeakMap $results;

    /**
     * Wraps a statement of the engine behind {@see SqliteConnection}.
     *
     * Only {@see SqliteConnection::prepare()} constructs it.
     */
    public function __construct(PDOStatement $statement, SqliteConnectionState $state)
    {
        $this->statement = $statement;
        $this->state = $state;
        $this->results = new WeakMap();
    }

    /**
     * Binds $value to a `:name` or a 1-based position.
     *
     * With no $type the type follows the value, as in `SQLite3Stmt`: an int or a bool binds
     * as an integer and null as null. A name absent from the SQL, or a position below 1,
     * returns false and binds nothing. A position past the last parameter, or an `@name`,
     * fails the `execute()`. `SQLite3Stmt` warned and ran with the position unbound, and
     * bound the `@name`.
     *
     * `SQLITE3_FLOAT` converts a scalar to float first, as `SQLite3Stmt` does, so `5` and
     * `'2.5'` bind as 5.0 and 2.5.
     */
    public function bindValue(string|int $param, mixed $value, int $type = SQLITE3_TEXT): bool
    {
        $statement = $this->statement ?? throw self::closed();
        if (is_int($param)) {
            if ($param < 1) {
                return false;
            }
        } else {
            if (!str_starts_with($param, ':') && !str_starts_with($param, '@')) {
                $param = ':' . $param;
            }
            if (!($this->named[$param] ??= self::mentions($statement->queryString, $param))) {
                return false;
            }
        }

        $typed = func_num_args() >= 3;
        $this->bound[$param] = true;
        if (is_scalar($value) && ($typed ? $type === SQLITE3_FLOAT : is_float($value))) {
            return self::bindReal($statement, $param, (float) $value);
        }

        return $statement->bindValue($param, $value, $typed ? self::pdoType($type) : self::typeOfValue($value));
    }

    /** Unbinds every parameter, so the next run binds null to each. */
    public function clear(): bool
    {
        $statement = $this->statement ?? throw self::closed();
        foreach ($this->bound as $param => $_) {
            $statement->bindValue($param, null, PDO::PARAM_NULL);
        }
        $this->bound = [];

        return true;
    }

    /**
     * Frees the statement and ends its read. It always returns true.
     *
     * A result set of it that is still referenced is released, so its fetch throws `Error`
     * as a `SQLite3Result` of a closed `SQLite3Stmt` does. Left on its row, it would pin the
     * WAL snapshot that {@see StaleReadSnapshot} describes.
     */
    public function close(): bool
    {
        $this->statement?->closeCursor();
        foreach ($this->results as $result => $_) {
            $result->release();
        }
        $this->results = new WeakMap();
        $this->statement = null;

        return true;
    }

    public function execute(): SqliteResultSet|false
    {
        $statement = $this->statement ?? throw self::closed();
        $state = $this->state ?? throw self::closed();
        // A run that fails is counted too, so a caller reads afresh what a partial write may have moved.
        if ($this->mayWrite ??= $statement->getAttribute(Sqlite::ATTR_READONLY_STATEMENT) !== true) {
            $state->writes++;
        }
        if (!$statement->execute()) {
            $errorInfo = $statement->errorInfo();
            // PDO leaves a statement that failed with SQLITE_BUSY unreset, and its next
            // execute() rebinds every parameter, which SQLite refuses with SQLITE_MISUSE.
            // Resetting keeps it retryable, as SQLite3Stmt left it.
            $statement->closeCursor();
            $state->failed($errorInfo, 'Unable to execute statement: ');

            return false;
        }

        $state->succeeded();
        if ($state->recorded !== null) {
            $state->recorded[$statement->queryString] = ($state->recorded[$statement->queryString] ?? 0) + 1;
        }
        $result = new SqliteResultSet($statement, $state, $this, ++$this->runs);
        $state->dependents[$result] = true;
        $this->results[$result] = true;

        return $result;
    }

    /** Rewinds the statement for another run and keeps its bindings. */
    public function reset(): bool
    {
        ($this->statement ?? throw self::closed())->closeCursor();

        return true;
    }

    /**
     * Resets the cursor for the result set of run $run, unless a later run replaced it.
     *
     * A `SQLite3Result` resets its statement when it is freed. Doing that unconditionally
     * here would end the cursor of `$result = $stmt->execute()` in a loop, because the old
     * result is freed after the new one exists.
     *
     * @internal Only {@see SqliteResultSet} calls it.
     */
    public function releaseCursor(int $run): void
    {
        if ($run === $this->runs) {
            $this->statement?->closeCursor();
        }
    }

    /** @internal Only {@see SqliteConnection::close()} calls it, through the shared state. */
    public function release(): void
    {
        $this->statement = null;
        $this->state = null;
    }

    /**
     * Whether $name occurs in $sql followed by a character that ends a parameter name.
     *
     * An occurrence inside a string literal or a comment also counts. The bind then fails
     * the `execute()` loudly instead of binding nothing where the SQL does use the name.
     */
    private static function mentions(string $sql, string $name): bool
    {
        $length = strlen($name);
        $offset = 0;
        while (($at = strpos($sql, $name, $offset)) !== false) {
            $next = $sql[$at + $length] ?? '';
            if ($next === '' || !(ctype_alnum($next) || $next === '_' || $next === '$' || ord($next) >= 0x80)) {
                return true;
            }
            $offset = $at + 1;
        }

        return false;
    }

    /** Binds $value as its {@see realText()}, or NAN as null. */
    private static function bindReal(PDOStatement $statement, string|int $param, float $value): bool
    {
        if (is_nan($value)) {
            return $statement->bindValue($param, null, PDO::PARAM_NULL);
        }

        return $statement->bindValue($param, self::realText($value), PDO::PARAM_STR);
    }

    /**
     * The shortest decimal text that reads back as $value, or SQLite's text for an infinity.
     *
     * `var_export()` gives the shortest under the default `serialize_precision` of -1, and
     * 17 significant digits are the fallback when an ini setting shortens it. SQLite 3.51.3
     * converted it back to the same double for 200,000 random doubles from 1e-80 to 1e110.
     */
    private static function realText(float $value): string
    {
        if (is_infinite($value)) {
            return $value > 0 ? '9.0e+999' : '-9.0e+999';
        }

        $text = var_export($value, true);

        return (float) $text === $value ? $text : sprintf('%.17G', $value);
    }

    private static function typeOfValue(mixed $value): int
    {
        return match (true) {
            is_int($value), is_bool($value) => PDO::PARAM_INT,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
    }

    private static function pdoType(int $type): int
    {
        return match ($type) {
            SQLITE3_INTEGER => PDO::PARAM_INT,
            SQLITE3_TEXT, SQLITE3_FLOAT => PDO::PARAM_STR,
            SQLITE3_BLOB => PDO::PARAM_LOB,
            SQLITE3_NULL => PDO::PARAM_NULL,
            default => throw new \ValueError(sprintf('Unknown SQLite parameter type %d', $type)),
        };
    }

    private static function closed(): \Error
    {
        return new \Error('The SQLite statement is closed');
    }
}
