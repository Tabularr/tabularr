<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\ScriptTaskApi;

/**
 * A finished executable query: the SQL plus the bindings its placeholders need.
 *
 * A caller hands its `->sql` and `->bindings` to {@see SqliteStatementRunner} instead of a
 * bare string with its values escaped in. It differs from {@see SqlFragment} by role: a
 * `BuiltQuery` is a complete statement and a `SqlFragment` is part of one being assembled.
 *
 * It lives in Core rather than beside one builder because two unrelated subsystems produce
 * one: the `build*Query` methods of {@see \App\Web\Query\MediaTableQueryBuilder}, and the
 * query-mode tasks' `getSearchQuery()`.
 */
#[ScriptTaskApi('What getSearchQuery() answers.')]
final readonly class BuiltQuery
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
}
