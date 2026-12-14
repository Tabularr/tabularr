<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The one place that makes a value safe to match with SQL `LIKE`, so `%` and `_` in what a
 * person types match those characters rather than any run of characters or any one character.
 *
 * Every pattern it builds pairs with the clause `ESCAPE '\'`, because SQLite has no default
 * escape character for `LIKE`. The backslash itself is escaped first, or it would escape the
 * escapes. The value is bound rather than interpolated, so nothing here quotes SQL.
 */
final class LikePattern
{
    private function __construct() {}

    /** `$value` with the `LIKE` wildcards and the escape character escaped, to match literally. */
    public static function escape(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** A pattern that matches any text containing `$value` as it is written. */
    public static function contains(string $value): string
    {
        return '%' . self::escape($value) . '%';
    }
}
