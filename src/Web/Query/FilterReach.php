<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SqlFragment;

/**
 * Tells {@see FilterConditionBuilder} how much of the library the statement tests against the
 * rules, which decides how an `is_null` rule on rows of a child table is asked.
 */
final readonly class FilterReach
{
    /**
     * @param bool $everyFile Whether the statement tests every file of the library and stops at
     *                        none, as a count does. One pass over the child table then beats a
     *                        probe per file.
     * @param SqlFragment|null $first A condition the statement also holds, such as its search. SQLite
     *                                tests it after the joins it reads and a probe before them, so
     *                                the probe is made to wait for it.
     */
    public function __construct(public bool $everyFile = false, public ?SqlFragment $first = null) {}

    /**
     * The reach of a rule that also waits for the conditions beside it. A condition that reads a
     * table of its own is left out, because asking it twice can cost what the wait saves. The
     * search's set of titles known by another name reads a table but names no column of the
     * statement's rows, so SQLite builds it once and a rule may wait for it.
     *
     * @param list<SqlFragment> $conditions
     */
    public function after(array $conditions): self
    {
        $cheap = array_values(array_filter(
            [$this->first, ...$conditions],
            static fn(?SqlFragment $condition): bool => $condition !== null
                && preg_match('/\bFROM (?!json_each)/', (string) preg_replace(MediaTableSearchCondition::OTHER_NAME_SET_PATTERN, '', $condition->sql)) !== 1,
        ));

        return new self($this->everyFile && $conditions === [], $cheap === [] ? null : SqlFragment::merge(' AND ', ...$cheap));
    }
}
