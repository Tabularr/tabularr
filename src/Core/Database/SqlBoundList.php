<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * An `IN (...)` test on a row-identifying column whose values PHP binds, one placeholder each,
 * so the rows it matches are at most the rows those values name.
 *
 * It is the bound a read carries in a runtime hole of its SQL, such as `'WHERE ' . $ids->sql`.
 * {@see \Tests\PHPStan\Rules\BulkReadMustBeBoundedRule} reads a hole of this type as a pin on a
 * row-identifying column, which it never assumes of an {@see SqlFragment}, because a fragment
 * may test any column or hold a path range over a third of the library. The same rule checks
 * at each call of {@see self::in()} that the column is one of
 * {@see \App\Config\SettingsRegistry::ROW_IDENTIFYING_COLUMNS}, so a list on a column such as
 * `library_id`, whose one value selects a whole library, cannot pass for a bound.
 * {@see SqlBoundValues} is the same bound for an `IN (...)` the statement writes itself.
 */
final readonly class SqlBoundList
{
    /**
     * @param array<string, array{0: int|float|string|null, 1: int}> $bindings
     */
    private function __construct(
        public string $sql,
        public array $bindings,
    ) {}

    /**
     * The test `$column IN (:v1, :v2, ...)`, or `1 = 0` when `$values` is empty, which matches
     * no row, as {@see SqlFragment::inList()} writes it.
     *
     * `$column` is interpolated, so it is a row-identifying column of the statement, qualified
     * or not, such as `mf.file_path`, and never user input.
     *
     * @param list<int|float|string> $values
     */
    public static function in(string $column, array $values, SqlPlaceholderAllocator $allocator): self
    {
        $fragment = SqlFragment::inList($column, $values, $allocator);

        return new self($fragment->sql, $fragment->bindings);
    }
}
