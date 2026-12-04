<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Core\Utils\Cast;

/**
 * Brings stored rows and the bindings that would write them to one form, so a recheck can tell
 * whether a write would change anything. SQLite hands a stored value back as it holds it, and a
 * binding carries its value with the type it is bound as, so each value is cast to its column's
 * bound type before the two are compared.
 *
 * A column's type is the type of the first binding that holds a value in it, because a binding
 * of NULL says nothing of the column. Rows whose first row leaves a column empty, such as a
 * special with no absolute number before the numbered episodes, would otherwise compare every
 * later value of that column as text against a number and never match.
 */
final class BoundRowCompare
{
    /**
     * The bound type of each column of `$rows`, by binding name, from the first row that binds a
     * value in it. A column no row gives a value is left out, and {@see typed()} compares it as text.
     *
     * @param list<array<string, array{0: mixed, 1: int}>> $rows
     * @return array<string, int>
     */
    public static function columnTypes(array $rows): array
    {
        $types = [];
        foreach ($rows as $row) {
            foreach ($row as $name => $binding) {
                if (!isset($types[$name]) && $binding[0] !== null && $binding[1] !== SQLITE3_NULL) {
                    $types[$name] = $binding[1];
                }
            }
        }

        return $types;
    }

    /** A value as its bound type stores it, so a stored row and a bound one compare equal. */
    public static function typed(mixed $value, int $type): float|int|string|null
    {
        return match (true) {
            $value === null           => null,
            $type === SQLITE3_INTEGER => Cast::toInt($value),
            $type === SQLITE3_FLOAT   => Cast::toFloat($value),
            default                   => Cast::toString($value),
        };
    }
}
