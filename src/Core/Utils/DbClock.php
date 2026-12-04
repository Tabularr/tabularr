<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Single source of truth for the on-disk format of SQLite datetime columns
 * (`created_at`, `deleted_at`, `updated_at`, …).
 *
 * The canonical format is naive UTC `Y-m-d H:i:s`, byte for byte what SQLite's
 * `CURRENT_TIMESTAMP` default produces. Writing every timestamp through {@see now()} and
 * {@see fromTimestamp()} keeps column values sorting chronologically as plain strings and
 * comparing correctly against default-stamped rows. A column holding a mix of `Y-m-d
 * H:i:s`, ISO-8601 `…Z` and ISO-8601 `…+00:00` breaks `ORDER BY created_at`, because a
 * space sorts before `T`, so a naive row and a `…Z` row for the same instant order
 * wrongly.
 *
 * {@see parse()} is the read-side counterpart. It turns any stored value back into a Unix
 * timestamp, tolerating the historical format variance so existing rows keep working until
 * the normalization migration rewrites them.
 */
final class DbClock
{
    /** Canonical datetime column format: naive UTC, matches CURRENT_TIMESTAMP. */
    public const string FORMAT = 'Y-m-d H:i:s';

    /**
     * Canonical "now" for a datetime column (naive UTC).
     */
    public static function now(): string
    {
        return gmdate(self::FORMAT);
    }

    /**
     * Canonical string for a given Unix timestamp (naive UTC).
     */
    public static function fromTimestamp(int $timestamp): string
    {
        return gmdate(self::FORMAT, $timestamp);
    }

    /**
     * Parses a stored datetime string into a Unix timestamp.
     *
     * Tolerates the formats these columns have historically held: canonical
     * naive UTC (`2026-07-07 03:07:02`), ISO-8601 with a `Z` suffix
     * (`2026-07-07T03:07:02Z`), ISO-8601 with an explicit offset
     * (`2026-07-07T03:07:02+00:00`), and a raw integer epoch string. A bare
     * naive string carries no zone, so it is interpreted as UTC and never as the
     * process's local timezone, which is what keeps diffs against `time()`
     * stable. It returns null when the value is empty or unparseable.
     */
    public static function parse(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        // A trailing Z or ±HH:MM already pins the zone. Anything else is a naive string,
        // and appending the marker before parsing reads it as UTC.
        $hasZone = preg_match('/[zZ]$|[+-]\d{2}:?\d{2}$/', $value) === 1;
        $timestamp = strtotime($hasZone ? $value : $value . ' UTC');

        return $timestamp === false ? null : $timestamp;
    }

    /**
     * Re-emits any accepted datetime string in the canonical format. It returns the input
     * unchanged when it cannot be parsed, and never fabricates a value.
     */
    public static function normalize(string $value): string
    {
        $timestamp = self::parse($value);

        return $timestamp === null ? $value : self::fromTimestamp($timestamp);
    }
}
