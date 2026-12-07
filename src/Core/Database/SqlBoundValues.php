<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * A comma-separated run of named placeholders, one bound value each, for the list of an
 * `IN (...)` the statement writes itself, such as `'WHERE mf.id IN (' . $ids->sql . ')'`.
 *
 * {@see \Tests\PHPStan\Rules\BulkReadMustBeBoundedRule} reads a hole of this type as a list of
 * values, so the `IN` it sits in pins the column written before it when that column is a
 * row-identifying one. A run in an {@see SqlFragment} reads as nothing, because a fragment may
 * hold any SQL. {@see SqlBoundList} is the same bound with its column inside the hole.
 */
final readonly class SqlBoundValues
{
    /**
     * @param array<string, array{0: int|float|string|null, 1: int}> $bindings
     */
    private function __construct(
        public string $sql,
        public array $bindings,
    ) {}

    /**
     * The run `:v1, :v2, ...`, bound as {@see SqlFragment::placeholders()} binds it: every value
     * as `$type` when given, else each by its PHP type.
     *
     * @param non-empty-list<int|float|string> $values
     */
    public static function of(array $values, SqlPlaceholderAllocator $allocator, ?int $type = null): self
    {
        $run = SqlFragment::placeholders($values, $allocator, $type);

        return new self($run->sql, $run->bindings);
    }
}
