<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Stateless casting helpers for trusted SQLite row columns.
 *
 * SQLite stores booleans as INTEGER 0 and 1, strings as TEXT, and numbers as INTEGER or
 * REAL, and the SDK returns every column as `mixed`. These methods convert a column value
 * to a typed PHP scalar:
 *
 *  - null and the empty string become null in the nullable variants, and 0, '', 0.0 or
 *    false in the others;
 *  - INTEGER 0 becomes false and 1 becomes true;
 *  - an is_numeric() check runs before any int or float cast.
 *
 * {@see Cast} is the counterpart for untrusted request and JSON input, and validates
 * fully. RowCast encodes the SQLite row conventions and coerces only as far as a trusted
 * row expects.
 */
final class RowCast
{
    /**
     * Cast a row value to int.
     *
     * Returns 0 for null, empty string, or non-numeric values.
     */
    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Cast a row value to int, returning null when the column is null or empty.
     */
    public static function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Cast a row value to string.
     *
     * Returns '' for null or non-scalar values.
     */
    public static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Cast a row value to string, returning null when the column is null or
     * the trimmed result is empty.
     */
    public static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim(is_scalar($value) ? (string) $value : '');
        return $string === '' ? null : $string;
    }

    /**
     * Cast a row value to float.
     *
     * Returns 0.0 for null, empty string, or non-numeric values.
     */
    public static function float(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * Cast a row value to float, returning null when the column is null or empty.
     */
    public static function nullableFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Cast a row value to bool.
     *
     * SQLite stores booleans as INTEGER 0/1. Returns false for null, empty
     * string, or non-numeric values.
     */
    public static function bool(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        return is_numeric($value) && (int) $value === 1;
    }

    /**
     * Cast a row value to bool, returning null when the column is null or empty.
     */
    public static function nullableBool(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value === 1 : null;
    }

    /**
     * Decode a JSON TEXT column into an array.
     *
     * Returns an empty array when the value is not a non-empty string or
     * when json_decode fails to produce an array.
     *
     * @return array<string, mixed>
     */
    public static function jsonToMap(mixed $value, ?string &$problem): array
    {
        $problem = null;
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = Json::decodeStored($value, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Encode an array as a JSON string for storage in a TEXT column.
     *
     * It returns null when PHP cannot encode the array, so the writer refuses the row.
     *
     * @param array<string, mixed> $value
     */
    public static function mapToJson(array $value): ?string
    {
        return Json::encodeStored($value);
    }
}
