<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Whether one stored value answers a filter operator, as the SQL that
 * {@see FilterValueConditions::buildColumnCondition()} compiles answers it.
 *
 * A style reads its cell through it, so a style marks the cells a filter with the same rule finds.
 * Equality is exact, and a number compares as SQLite compares a column with a number's affinity.
 * `contains`, `starts_with`, and `ends_with` are SQLite's LIKE, which ignores case in the letters A
 * to Z alone. A range compares the value as `CAST(value AS REAL)` reads it. A missing value and
 * empty text are empty. Date fields are compared elsewhere, because SQLite reads date text itself.
 */
final class FilterValueMatch
{
    /** The field types whose columns hold numbers, so a value that reads as a number is one. */
    private const array NUMERIC_TYPES = ['integer', 'decimal', 'bytes', 'bitrate', 'seconds', 'minutes', 'fps', 'ratio', 'boolean', 'unix_timestamp'];

    /** SQLite's spaces, which it skips around a number. */
    private const string SQLITE_SPACES = " \t\n\x0B\x0C\r";

    /** A number as SQLite reads text it gives a number's affinity: the whole text, spaces aside. */
    private const string NUMBER_PATTERN = '/^[ \t\n\x0B\x0C\r]*[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?[ \t\n\x0B\x0C\r]*$/D';

    /** The number at the start of a text, as `CAST(text AS REAL)` reads it. */
    private const string LEADING_NUMBER_PATTERN = '/^[ \t\n\x0B\x0C\r]*([+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)/';

    /**
     * Whether a stored value answers the operator and its values.
     *
     * @param list<string> $values The rule's values as the filter reads them.
     * @param array<string, mixed>|null $fieldMeta The field's catalog entry, or null for a column it has none for.
     */
    public static function matches(string $operator, array $values, string|int|float|null $value, ?array $fieldMeta): bool
    {
        if ($operator === 'is_null' || $operator === 'is_not_null') {
            return self::isEmpty($value, $fieldMeta) === ($operator === 'is_null');
        }
        $values = array_values(array_filter($values, static fn(string $v): bool => $v !== ''));
        if ($values === []) {
            return false;
        }
        $numeric = in_array($fieldMeta['type'] ?? null, self::NUMERIC_TYPES, true);

        return match ($operator) {
            'eq' => self::equalsAny($value, FilterValueParser::normalizeValuesForField($values, $fieldMeta, false), $numeric),
            'neq' => !self::equalsAny($value, FilterValueParser::normalizeValuesForField($values, $fieldMeta, false), $numeric),
            'contains' => self::likeAny($value, $values, true, true),
            'not_contains' => !self::likeAny($value, $values, true, true),
            'starts_with' => self::likeAny($value, $values, false, true),
            'ends_with' => self::likeAny($value, $values, true, false),
            'gt', 'gte', 'lt', 'lte' => self::inRange($operator, $value, $values[0], $fieldMeta),
            default => false,
        };
    }

    /**
     * Whether one name of a stored name list answers the operator, as
     * {@see FilterValueConditions::buildJsonTextArrayCondition()} reads the list: equality leaves
     * out the spaces around both and ignores case in the letters A to Z, and the other operators
     * are LIKE.
     *
     * @param list<string> $values
     */
    public static function matchesListElement(string $operator, array $values, string|int|float|null $value): bool
    {
        $name = $value === null ? '' : Cast::toString($value);
        if ($operator === 'is_null' || $operator === 'is_not_null') {
            return ($name === '' || $name === '[]') === ($operator === 'is_null');
        }
        $trimmed = array_values(array_filter(array_map(mb_trim(...), $values), static fn(string $v): bool => $v !== ''));
        if ($trimmed === []) {
            return false;
        }
        $element = strtolower(mb_trim($name));

        return match ($operator) {
            'eq' => in_array($element, array_map(strtolower(...), $trimmed), true),
            'neq' => !in_array($element, array_map(strtolower(...), $trimmed), true),
            'contains' => self::likeAny($name, $trimmed, true, true),
            'not_contains' => !self::likeAny($name, $trimmed, true, true),
            'starts_with' => self::likeAny($name, $trimmed, false, true),
            'ends_with' => self::likeAny($name, $trimmed, true, false),
            default => false,
        };
    }

    /**
     * Whether a value is empty: missing, or empty text in a field of text. A raw JSON document
     * column also reads an empty document and blank text as empty.
     *
     * @param array<string, mixed>|null $fieldMeta
     */
    public static function isEmpty(string|int|float|null $value, ?array $fieldMeta): bool
    {
        if ($value === null) {
            return true;
        }
        if ($value === '') {
            return FilterValueConditions::holdsEmptyText($fieldMeta) || ($fieldMeta['json_blob'] ?? false) === true;
        }
        if (($fieldMeta['json_blob'] ?? false) !== true || !is_string($value)) {
            return false;
        }
        $trimmed = trim($value);

        return $trimmed === '' || in_array($trimmed, MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS, true);
    }

    /**
     * A value as SQLite gives it a number's affinity: an integer when it is a whole number in
     * range, a real when it is any other number, or null when it is not a number.
     */
    public static function numberOf(string $text): int|float|null
    {
        if (preg_match(self::NUMBER_PATTERN, $text) !== 1) {
            return null;
        }
        $number = trim($text, self::SQLITE_SPACES);
        if (preg_match('/^[+-]?[0-9]+$/D', $number) === 1) {
            $digits = ltrim(ltrim($number, '+-'), '0');
            $negative = str_starts_with($number, '-');
            $limit = $negative ? '9223372036854775808' : '9223372036854775807';
            if (strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, $limit) <= 0)) {
                return (int) $number;
            }
        }
        $real = (float) $number;
        if (is_finite($real) && floor($real) === $real && abs($real) < 9.2233720368547758e18) {
            return (int) $real;
        }

        return $real;
    }

    /** The value `CAST(text AS REAL)` gives: the number the text starts with, or zero. */
    public static function realOf(string|int|float $value): float
    {
        if (!is_string($value)) {
            return (float) $value;
        }
        if (preg_match(self::LEADING_NUMBER_PATTERN, $value, $match) !== 1) {
            return 0.0;
        }

        return (float) $match[1];
    }

    /**
     * The order of two numbers as SQLite orders them, exactly, an integer against a real included.
     */
    public static function compareNumbers(int|float $left, int|float $right): int
    {
        if (is_int($left) && is_float($right)) {
            return self::compareIntegerWithReal($left, $right);
        }
        if (is_float($left) && is_int($right)) {
            return -self::compareIntegerWithReal($right, $left);
        }

        return $left <=> $right;
    }

    /** SQLite's `sqlite3IntFloatCompare()`, which never rounds the integer. */
    private static function compareIntegerWithReal(int $integer, float $real): int
    {
        if ($real < -9.2233720368547758e18) {
            return 1;
        }
        if ($real >= 9.2233720368547758e18) {
            return -1;
        }
        $whole = (int) $real;
        if ($integer !== $whole) {
            return $integer <=> $whole;
        }

        return ((float) $integer) <=> $real;
    }

    /**
     * Whether the value equals one of the values, as `column IN (values)` with the values bound
     * as text answers it.
     *
     * @param array<string> $values
     */
    private static function equalsAny(string|int|float|null $value, array $values, bool $numericType): bool
    {
        if ($value === null) {
            return false;
        }
        $number = is_string($value) ? ($numericType ? self::numberOf($value) : null) : $value;
        foreach ($values as $target) {
            if ($number === null) {
                if ($target === $value) {
                    return true;
                }
                continue;
            }
            $targetNumber = self::numberOf($target);
            if ($targetNumber !== null && self::compareNumbers($number, $targetNumber) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the value is like one of the values, as LIKE with the wildcards escaped answers it.
     *
     * @param list<string> $values
     */
    private static function likeAny(string|int|float|null $value, array $values, bool $anyStart, bool $anyEnd): bool
    {
        if ($value === null) {
            return false;
        }
        $text = strtolower(self::textOf($value));
        foreach ($values as $target) {
            $needle = strtolower($target);
            $found = match (true) {
                $anyStart && $anyEnd => str_contains($text, $needle),
                $anyEnd => str_starts_with($text, $needle),
                default => str_ends_with($text, $needle),
            };
            if ($found) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the value is in the range, as `CAST(value AS REAL) op value` answers it with the
     * first value parsed for the field.
     *
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function inRange(string $operator, string|int|float|null $value, string $first, ?array $fieldMeta): bool
    {
        if ($value === null) {
            return false;
        }
        $normalized = FilterValueParser::normalizeValuesForField([trim($first)], $fieldMeta, true);
        $bound = $normalized[0] ?? null;
        if ($bound === null || !is_numeric($bound)) {
            return false;
        }
        $target = ctype_digit(ltrim($bound, '-')) ? (int) $bound : (float) $bound;
        $order = self::compareNumbers(self::realOf($value), $target);

        return match ($operator) {
            'gt' => $order > 0,
            'gte' => $order >= 0,
            'lt' => $order < 0,
            default => $order <= 0,
        };
    }

    /** The text SQLite gives a stored value, a real written as SQLite writes one. */
    private static function textOf(string|int|float $value): string
    {
        if (!is_float($value)) {
            return Cast::toString($value);
        }
        if (!is_finite($value)) {
            return $value > 0 ? 'Inf' : '-Inf';
        }
        $text = strtolower(var_export($value, true));
        if (preg_match('/^(-?[0-9.]+)e([+-])([0-9]+)$/', $text, $parts) === 1) {
            $mantissa = str_contains($parts[1], '.') ? $parts[1] : $parts[1] . '.0';

            return $mantissa . 'e' . $parts[2] . str_pad($parts[3], 2, '0', STR_PAD_LEFT);
        }

        return $text;
    }
}
