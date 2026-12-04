<?php

declare(strict_types=1);

namespace App\Web\Query;

/**
 * One filter unit's matching keys, as a statement {@see FilterSetMaterializer} can run on
 * its own, tagged with the fingerprint that identifies the unit across the two passes
 * {@see FilterConditionBuilder} makes over a rule list.
 *
 * `keyColumn` identifies the outer query key: `id`, `media_item_id` or
 * `media_title_id`. The SELECT yields that key under the name `id`. A negated unit matches the
 * files outside the set, so its keys are those of its positive form. `listsEveryMatch` marks a
 * unit whose own condition is a list of every key it matches, which SQLite builds again for each
 * statement that reads it, so its set costs no more than one of those lists.
 */
final class FilterSetSource
{
    /** @param array<string, array{0: float|int|string|null, 1: int}> $bindings */
    public function __construct(
        public readonly string $fingerprint,
        public readonly string $keyColumn,
        public readonly string $keySelectSql,
        public readonly array $bindings,
        public readonly bool $negated = false,
        public readonly bool $listsEveryMatch = false,
    ) {}

    /** The same keys for a unit that matches the files outside them. */
    public function negated(): self
    {
        return new self($this->fingerprint, $this->keyColumn, $this->keySelectSql, $this->bindings, true, $this->listsEveryMatch);
    }
}
