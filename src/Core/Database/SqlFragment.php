<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\ScriptTaskApi;

/**
 * A piece of SQL plus the parameter bindings its placeholders reference.
 *
 * It is the building block a caller assembles instead of escaping values into a finished SQL
 * string. Every value-carrying condition returns a fragment whose `sql` holds named
 * placeholders, allocated by {@see SqlPlaceholderAllocator}, and whose `bindings` map those
 * names to a value and an SQLITE3_* type, which is the shape
 * {@see SqliteStatementRunner} binds.
 *
 * An identifier such as a table or column alias, a sanitized field name or an ORDER BY
 * column cannot be bound, so identifier-only SQL is wrapped with {@see self::raw()}.
 *
 * {@see \App\Web\Query\MediaTableQueryBuilder} and the query-mode tasks' `getSearchQuery()`
 * both use it, which is why it lives in Core rather than in either namespace.
 */
#[ScriptTaskApi('A search query condition with its bound values.')]
final readonly class SqlFragment
{
    /**
     * @param array<string, array{0: int|float|string|null, 1: int}> $bindings
     *        Maps a placeholder name such as `:v1` to a value and an SQLITE3_* type
     *        constant.
     */
    public function __construct(
        public string $sql,
        public array $bindings = [],
    ) {}

    /**
     * A fragment carrying no bindings, for identifier-only SQL such as an alias, a sanitized
     * column name or a keyword clause, which has no value to bind.
     */
    public static function raw(string $sql): self
    {
        return new self($sql, []);
    }

    /**
     * An `IN (...)` test whose values are bound, one placeholder each.
     *
     * `$expression` is interpolated, because it is an identifier or a function over one such
     * as `LOWER(mf.file_extension)`, and only the values are bound. User input is never
     * passed as the expression.
     *
     * An empty `$values` yields `1 = 0` rather than an empty `IN ()`, which is a syntax error
     * in SQLite, and matching one of nothing is false. A caller that means no filter does not
     * call this.
     *
     * @param list<int|float|string> $values
     */
    public static function inList(string $expression, array $values, SqlPlaceholderAllocator $allocator): self
    {
        if ($values === []) {
            return self::raw('1 = 0');
        }

        $run = self::placeholders($values, $allocator);

        return new self(sprintf('%s IN (%s)', $expression, $run->sql), $run->bindings);
    }

    /**
     * A comma-separated run of named placeholders, one bound value each, for an `IN (...)`
     * list or a `VALUES` row.
     *
     * `$type` binds every value as that SQLITE3_* type. Without it each value binds by its
     * PHP type, and a float is wrapped in `CAST(... AS REAL)`, because a float binds as text
     * and the expression it meets may carry no affinity to convert it.
     *
     * @param non-empty-list<int|float|string> $values
     */
    public static function placeholders(array $values, SqlPlaceholderAllocator $allocator, ?int $type = null): self
    {
        $names = [];
        $bindings = [];
        foreach ($values as $value) {
            $name = $allocator->next();
            if ($type !== null) {
                $names[] = $name;
                $bindings[$name] = [$value, $type];
                continue;
            }
            $names[] = is_float($value) ? "CAST({$name} AS REAL)" : $name;
            $bindings[$name] = [$value, is_int($value) ? SQLITE3_INTEGER : (is_float($value) ? SQLITE3_FLOAT : SQLITE3_TEXT)];
        }

        return new self(implode(', ', $names), $bindings);
    }

    /**
     * A run of `$count` positional placeholders, `?, ?, ?`, whose values the caller binds by
     * position.
     *
     * @param positive-int $count
     */
    public static function positional(int $count): self
    {
        return new self(implode(', ', array_fill(0, $count, '?')));
    }

    /**
     * Joins several fragments' SQL with `$glue` and unions their bindings.
     *
     * A placeholder name is allocated once per build, as {@see SqlPlaceholderAllocator}
     * guarantees, so a name that two parts share comes from one fragment used twice and carries
     * the same value.
     */
    public static function merge(string $glue, self ...$parts): self
    {
        $sqlParts = [];
        $bindings = [];
        foreach ($parts as $part) {
            $sqlParts[] = $part->sql;
            foreach ($part->bindings as $name => $binding) {
                $bindings[$name] = $binding;
            }
        }

        return new self(implode($glue, $sqlParts), $bindings);
    }
}
