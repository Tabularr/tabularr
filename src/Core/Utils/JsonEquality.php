<?php

declare(strict_types=1);

namespace App\Core\Utils;

/** Whether two decoded JSON values hold the same data. */
final class JsonEquality
{
    /**
     * A map's key order does not count and a list's does. An integer equals the float of its
     * value, because JSON writes a whole float without its fraction. Every other pair of types
     * differs.
     */
    public static function same(mixed $left, mixed $right): bool
    {
        if (is_array($left) && is_array($right)) {
            if (count($left) !== count($right) || array_is_list($left) !== array_is_list($right)) {
                return false;
            }
            foreach ($left as $key => $value) {
                if (!array_key_exists($key, $right) || !self::same($value, $right[$key])) {
                    return false;
                }
            }

            return true;
        }
        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return (float) $left === (float) $right;
        }

        return $left === $right;
    }
}
