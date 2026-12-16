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
 * A float bound with `SQLITE3_FLOAT`, or bound untyped, reaches SQLite as a real number, as
 * the extension bound it, although PDO has no float parameter type. PDO binds it as the
 * shortest text that reads back as the same double, and the statement is prepared again with
 * each place that parameter stands wrapped in `CAST(... AS REAL)`, so an expression compared
 * with it, such as `abs(min(delay)) >= :far`, compares two numbers. Without the cast the text
 * would compare above every number wherever no column affinity converts it. A parameter leaves
 * the cast when a value other than a float or null is bound to it. NAN binds as null, which is
 * what SQLite stored for it, and an infinity as `9.0e+999`, SQLite's own text for one, which
 * the cast reads back as an infinity.
 */
class SqliteStatement
{
    /** Null once closed or once its connection closed, which makes a call throw `Error`. */
    private ?PDOStatement $statement = null;

    private ?SqliteConnectionState $state = null;

    /** The connection that prepared the statement, which prepares it again when its casts change. */
    private ?PDO $handle = null;

    /** The SQL as the caller wrote it, before any parameter is wrapped in a cast. */
    private readonly string $sql;

    /**
     * The parameters bound so far, with the value and PDO type of each, which `clear()` rebinds
     * to null and a statement prepared again binds anew.
     *
     * @var array<int|string, array{mixed, int}>
     */
    private array $bound = [];

    /**
     * The parameters whose latest value is a float, which the prepared SQL wraps in
     * `CAST(... AS REAL)`.
     *
     * @var array<int|string, true>
     */
    private array $reals = [];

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
     * Only {@see SqliteConnection::prepare()} constructs it. Without $handle a float binds as
     * text, because nothing can prepare the statement again with its cast.
     */
    public function __construct(PDOStatement $statement, SqliteConnectionState $state, ?PDO $handle = null)
    {
        $this->statement = $statement;
        $this->state = $state;
        $this->handle = $handle;
        $this->sql = $statement->queryString;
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
     * `'2.5'` bind as 5.0 and 2.5. A float is a real number in SQLite, by the cast the class
     * comment describes, and the bind answers false when the statement with that cast does not
     * prepare.
     */
    public function bindValue(string|int $param, mixed $value, int $type = SQLITE3_TEXT): bool
    {
        $this->statement ?? throw self::closed();
        if (is_int($param)) {
            if ($param < 1) {
                return false;
            }
        } else {
            if (!str_starts_with($param, ':') && !str_starts_with($param, '@')) {
                $param = ':' . $param;
            }
            if (!($this->named[$param] ??= self::mentions($this->sql, $param))) {
                return false;
            }
        }

        $typed = func_num_args() >= 3;
        if (is_scalar($value) && ($typed ? $type === SQLITE3_FLOAT : is_float($value))) {
            $real = (float) $value;
            [$value, $pdoType] = is_nan($real) ? [null, PDO::PARAM_NULL] : [self::realText($real), PDO::PARAM_STR];
            if (!$this->castsAsReal($param, true)) {
                return false;
            }
        } else {
            $pdoType = $typed ? self::pdoType($type) : self::typeOfValue($value);
            if ($value !== null && !$this->castsAsReal($param, false)) {
                return false;
            }
        }
        $this->bound[$param] = [$value, $pdoType];

        return ($this->statement ?? throw self::closed())->bindValue($param, $value, $pdoType);
    }

    /** Unbinds every parameter, so the next run binds null to each. */
    public function clear(): bool
    {
        $statement = $this->statement ?? throw self::closed();
        foreach ($this->bound as $param => $_) {
            $statement->bindValue($param, null, PDO::PARAM_NULL);
        }
        $this->bound = [];
        // A null stays null under a cast, so the casts stay until a value of another type comes.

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
        $this->handle = null;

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
            $state->recorded[$this->sql] = ($state->recorded[$this->sql] ?? 0) + 1;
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
        $this->handle = null;
    }

    /**
     * Puts $param in the cast to REAL when $real, or takes it out, and prepares the statement
     * again when that changes the SQL, with every value bound so far bound anew.
     *
     * A result set of an earlier run keeps reading the statement it came from. It answers
     * false, with the failure recorded on the connection, when the new SQL does not prepare.
     */
    private function castsAsReal(string|int $param, bool $real): bool
    {
        if (($this->reals[$param] ?? false) === $real || $this->handle === null) {
            return true;
        }
        $reals = $this->reals;
        if ($real) {
            $reals[$param] = true;
        } else {
            unset($reals[$param]);
        }

        /* sql-identifier: the caller's statement with its float parameters wrapped in a cast */
        $statement = $this->handle->prepare(self::withRealCasts($this->sql, $reals));
        if (!$statement instanceof PDOStatement) {
            $this->state?->failed($this->handle->errorInfo(), 'Unable to prepare statement: ');

            return false;
        }
        foreach ($this->bound as $bound => [$value, $pdoType]) {
            $statement->bindValue($bound, $value, $pdoType);
        }
        $this->reals = $reals;
        $this->statement = $statement;
        $this->mayWrite = null;

        return true;
    }

    /**
     * $sql with each parameter in $reals wrapped in `CAST(... AS REAL)`, by its `:name` or by
     * its position, which SQLite counts as it does: `?` takes the next number, `?NNN` takes
     * NNN, and a name takes the next number where it first stands.
     *
     * A parameter written inside a string literal, a quoted identifier, or a comment is no
     * parameter, and a `$` or `:` inside a word is part of the word. Wrapping a parameter in
     * place keeps the number SQLite gives every parameter.
     *
     * @param array<int|string, true> $reals
     */
    private static function withRealCasts(string $sql, array $reals): string
    {
        $length = strlen($sql);
        $out = '';
        $copied = 0;
        $last = 0;
        $names = [];
        $at = 0;
        while ($at < $length) {
            $char = $sql[$at];
            $end = match (true) {
                $char === "'", $char === '"', $char === '`' => self::quotedEnd($sql, $at, $char),
                $char === '[' => (($close = strpos($sql, ']', $at + 1)) === false ? $length : $close + 1),
                $char === '-' && ($sql[$at + 1] ?? '') === '-' => (($close = strpos($sql, "\n", $at)) === false ? $length : $close + 1),
                $char === '/' && ($sql[$at + 1] ?? '') === '*' => (($close = strpos($sql, '*/', $at + 2)) === false ? $length : $close + 2),
                self::isWordByte($char) => self::wordEnd($sql, $at + 1),
                default => null,
            };
            if ($end !== null) {
                $at = $end;
                continue;
            }

            $position = null;
            if ($char === '?') {
                $digits = strspn($sql, '0123456789', $at + 1);
                $end = $at + 1 + $digits;
                $position = $digits > 0 ? (int) substr($sql, $at + 1, $digits) : $last + 1;
                $last = max($last, $position);
            } elseif (($char === ':' || $char === '@' || $char === '$') && self::isWordByte($sql[$at + 1] ?? '')) {
                $end = self::wordEnd($sql, $at + 1);
                $position = $names[substr($sql, $at, $end - $at)] ??= ++$last;
            }
            if ($position === null || $end === null) {
                $at++;
                continue;
            }

            $token = substr($sql, $at, $end - $at);
            if (isset($reals[$position]) || isset($reals[$token])) {
                $out .= substr($sql, $copied, $at - $copied) . 'CAST(' . $token . ' AS REAL)';
                $copied = $end;
            }
            $at = $end;
        }

        return $out . substr($sql, $copied);
    }

    /** The offset after the literal or quoted identifier that starts at $at with $quote, where a doubled quote stands for one. */
    private static function quotedEnd(string $sql, int $at, string $quote): int
    {
        $length = strlen($sql);
        $at++;
        while (($close = strpos($sql, $quote, $at)) !== false) {
            if (($sql[$close + 1] ?? '') !== $quote) {
                return $close + 1;
            }
            $at = $close + 2;
        }

        return $length;
    }

    /** The offset after the word whose next byte is at $at. */
    private static function wordEnd(string $sql, int $at): int
    {
        $length = strlen($sql);
        while ($at < $length && (self::isWordByte($sql[$at]) || $sql[$at] === '$')) {
            $at++;
        }

        return $at;
    }

    /** Whether $byte may start a word or a parameter name: a letter, a digit, `_`, or a byte of a UTF-8 character. */
    private static function isWordByte(string $byte): bool
    {
        return $byte !== '' && (ctype_alnum($byte) || $byte === '_' || ord($byte) >= 0x80);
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
