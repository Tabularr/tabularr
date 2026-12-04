<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Http\RequestJson;
use App\Core\ScriptTaskApi;

/**
 * Safe coercion helpers for `mixed` values (typically decoded JSON).
 *
 * They exist so no bare `(int)$mixed` or `(string)$mixed` cast is written, because a bare
 * cast mishandles arrays, objects and null and PHPStan rejects it. Each method narrows the
 * type with a runtime check first and casts only a value proven convertible, and otherwise
 * returns an explicit default.
 */
#[ScriptTaskApi('Reads a mixed option value into a type.')]
final class Cast
{
    /** @return list<string> Coerces a scalar or array to strings, preserving blanks and duplicates. */
    public static function toStringListFromScalarOrArray(mixed $value): array
    {
        return self::toStringList($value, wrapNonArray: true);
    }

    /** @return list<string> Coerces array values to trimmed strings and drops empty values, preserving duplicates. */
    public static function toTrimmedNonEmptyStringList(mixed $value): array
    {
        return self::toStringList($value, trim: true, dropEmpty: true);
    }

    /** @return list<string> Coerces array values to strings and drops empty values without trimming or deduplication. */
    public static function toNonEmptyStringList(mixed $value): array
    {
        return self::toStringList($value, dropEmpty: true);
    }

    /** @return list<string> Coerces array values to trimmed nonempty strings, keeping the first occurrence of each value. */
    public static function toUniqueTrimmedNonEmptyStringList(mixed $value): array
    {
        return self::toStringList($value, trim: true, dropEmpty: true, unique: true);
    }

    /** @return list<int> Coerces array values to positive integers, keeping the first occurrence of each value. */
    public static function toUniquePositiveIntList(mixed $value): array
    {
        return self::toPositiveIntList($value, unique: true);
    }

    /** @return list<int> Coerces a scalar or array to positive integers, keeping the first occurrence of each value. */
    public static function toUniquePositiveIntListFromScalarOrArray(mixed $value): array
    {
        return self::toPositiveIntList($value, unique: true, wrapNonArray: true);
    }

    /** @return list<string> Coerces array values to strings with optional trimming, empty removal, deduplication, wrapping, and string filtering. */
    public static function toStringList(
        mixed $value,
        bool $trim = false,
        bool $dropEmpty = false,
        bool $unique = false,
        bool $wrapNonArray = false,
        bool $stringsOnly = false,
    ): array {
        if (!is_array($value)) {
            $value = $wrapNonArray ? [$value] : [];
        }

        $list = [];
        $seen = [];
        foreach ($value as $entry) {
            if ($stringsOnly && !is_string($entry)) {
                continue;
            }
            $text = self::toString($entry);
            if ($trim) {
                $text = trim($text);
            }
            if (($dropEmpty && $text === '') || ($unique && isset($seen[$text]))) {
                continue;
            }
            if ($unique) {
                $seen[$text] = true;
            }
            $list[] = $text;
        }

        return $list;
    }

    /** @return list<int> Coerces array values to positive integers with optional deduplication, wrapping, and decimal digit validation. */
    public static function toPositiveIntList(
        mixed $value,
        bool $unique = false,
        bool $wrapNonArray = false,
        bool $digitsOnly = false,
    ): array {
        if (!is_array($value)) {
            $value = $wrapNonArray ? [$value] : [];
        }

        $list = [];
        $seen = [];
        foreach ($value as $entry) {
            if ($digitsOnly && !is_int($entry) && !(is_string($entry) && ctype_digit($entry))) {
                continue;
            }
            $id = self::toInt($entry);
            if ($id <= 0 || ($unique && isset($seen[$id]))) {
                continue;
            }
            if ($unique) {
                $seen[$id] = true;
            }
            $list[] = $id;
        }

        return $list;
    }

    /**
     * Filters string keys or retains integer keys when enabled, optionally dropping empty keys.
     * PHP stores integer-shaped string keys as integers even after a string cast.
     * @return ($castIntegerKeys is true ? array<int|string, mixed> : array<string, mixed>)
     */
    public static function toStringKeyedArray(mixed $value, bool $castIntegerKeys = false, bool $dropEmptyKeys = false): array
    {
        if (!is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $entry) {
            if ((!$castIntegerKeys && !is_string($key)) || ($dropEmptyKeys && $key === '')) {
                continue;
            }
            $map[(string) $key] = $entry;
        }

        return $map;
    }

    /** @return list<mixed> Reindexes array values without changing their contents or order. */
    public static function toList(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /** @return list<mixed> A list posted as an array, as JSON, or as a comma-separated string. */
    public static function toListFromJsonOrCsv(mixed $value): array
    {
        if (is_array($value)) {
            return self::toList($value);
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = RequestJson::decodeValue($value, $jsonError);
        if (is_array($decoded)) {
            return self::toList($decoded);
        }

        return explode(',', $value);
    }

    /**
     * Coerce a mixed value to int.
     *
     * Accepts ints and numeric strings/floats. Arrays, objects, booleans, null, non-numeric
     * strings, and a number no whole number holds yield the default.
     */
    public static function toInt(mixed $value, int $default = 0): int
    {
        return self::toIntOrNull($value) ?? $default;
    }

    /**
     * Coerce a mixed value to int, returning null when not convertible, which a number past
     * the range of a whole number is.
     */
    public static function toIntOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return self::holdsWholeNumber($value) ? (int) $value : null;
        }

        if (is_string($value) && is_numeric($value)) {
            // The largest whole number rounds up as a float, so plain digits are read exactly first.
            $exact = filter_var(trim($value), FILTER_VALIDATE_INT);
            if ($exact !== false) {
                return $exact;
            }

            return self::holdsWholeNumber((float) $value) ? (int) $value : null;
        }

        return null;
    }

    /**
     * The whole number a string of hexadecimal digits spells, or null for a string that holds
     * anything else or a number past the largest whole number.
     *
     * hexdec() answers such a number with a float, and from PHP 8.6 on it also raises a notice,
     * so the bounds are checked on the digits before it runs.
     */
    public static function hexToIntOrNull(string $hex): ?int
    {
        if (preg_match('/^[0-9a-f]+$/i', $hex) !== 1) {
            return null;
        }
        $digits = ltrim($hex, '0');
        if (strlen($digits) > 16 || (strlen($digits) === 16 && $digits[0] > '7')) {
            return null;
        }

        return $digits === '' ? 0 : (int) hexdec($digits);
    }

    /**
     * Whether a float lies within the 64 bits of a whole number. A float past them, such as the
     * one a JSON number of thirty digits decodes to, casts to an arbitrary whole number, and so
     * do NAN and INF, so none of them is read as a number. 2 to the power of 63 is the first
     * float past the top, and the bottom, its negative, is itself a whole number.
     */
    private static function holdsWholeNumber(float $value): bool
    {
        return $value >= -9223372036854775808.0 && $value < 9223372036854775808.0;
    }

    /**
     * Coerce a mixed value to a positive int (> 0), or null otherwise.
     *
     * It suits IDs and runtimes, where 0 means absent.
     */
    public static function toPositiveIntOrNull(mixed $value): ?int
    {
        $int = self::toIntOrNull($value);

        return ($int !== null && $int > 0) ? $int : null;
    }

    /**
     * Coerce a mixed value to float.
     *
     * Accepts ints and numeric strings and floats. Everything else yields the default.
     */
    public static function toFloat(mixed $value, float $default = 0.0): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return $default;
    }

    /**
     * Coerce a mixed value to float, returning null when not convertible.
     */
    public static function toFloatOrNull(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }

    /**
     * Coerce a mixed value to string.
     *
     * Accepts scalars and objects implementing __toString. Arrays, plain
     * objects and null yield the default.
     */
    public static function toString(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return $default;
    }

    /**
     * Coerce a mixed value to a non-empty string, or null when empty/invalid.
     */
    public static function toStringOrNull(mixed $value): ?string
    {
        $string = self::toString($value);

        return $string !== '' ? $string : null;
    }

    /**
     * Coerce a mixed value to bool.
     *
     * Real booleans pass through, and numeric and string values are read loosely, so 1,
     * "1", "true", "yes" and "on" are true. Anything else yields the default.
     */
    public static function toBool(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return $default;
    }

    /**
     * Coerce a mixed value to bool, returning null when the value is absent or
     * not a recognizable boolean.
     *
     * {@see self::toBool()} collapses every unrecognized value to false, and this
     * distinguishes an explicit false from an unknown. It accepts the loose truthy set of
     * 1, "1", "true", "yes" and "on", and the matching falsy set of 0, "0", "false", "no"
     * and "off". Null, empty strings, arrays, objects and any other string yield null. It
     * is the right helper for external tool output such as MediaInfo, whose flags arrive as
     * the JSON strings "Yes" and "No".
     */
    public static function toBoolOrNull(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        return null;
    }
}
