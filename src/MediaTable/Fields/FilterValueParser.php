<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Core\Utils\Cast;

/**
 * Parses a filter value typed by a person, such as `4GB`, `1h30m` or a date, into the
 * number its field stores, by the field's display type.
 *
 * A date value names a day, or a time by how far it is from now. PHP reads more, such as `x` as a
 * time zone and `1080p` as a year in one, and neither is a date.
 */
final class FilterValueParser
{
    /**
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     * @return string[]
     */
    public static function normalizeValuesForField(array $values, ?array $fieldMeta, bool $strictNumeric): array
    {
        if ($values === [] || $fieldMeta === null) {
            return $values;
        }

        $out = [];
        foreach ($values as $value) {
            $raw = trim((string) $value);
            if ($raw === '') {
                continue;
            }

            $relativeYear = ($fieldMeta['year'] ?? false) === true ? self::relativeYear($raw) : null;
            $parsed = $relativeYear !== null ? (string) $relativeYear : self::parseFilterValueForFieldType($raw, Cast::toString($fieldMeta['type'] ?? ''), $strictNumeric);
            if ($parsed === null) {
                if ($strictNumeric) {
                    continue;
                }
                $out[] = $raw;
                continue;
            }

            $out[] = $parsed;
        }

        return $out;
    }

    private static function parseFilterValueForFieldType(string $raw, string $type, bool $strictNumeric): ?string
    {
        return match ($type) {
            'bytes' => self::parseBytesValue($raw),
            'bitrate' => self::parseBitrateValue($raw),
            'seconds' => self::parseDurationToSeconds($raw),
            'minutes' => self::parseDurationToMinutes($raw),
            'unix_timestamp' => self::parseUnixTimestampValue($raw),
            default => ($strictNumeric && !is_numeric($raw)) ? null : $raw,
        };
    }

    private static function parseBytesValue(string $raw): ?string
    {
        $compact = strtolower(str_replace([' ', ','], '', $raw));
        if ($compact === '') {
            return null;
        }

        if (is_numeric($compact)) {
            return self::wholeNumber((float) $compact);
        }

        if (!preg_match('/^([0-9]+(?:\.[0-9]+)?)(kib|mib|gib|tib|pib|kb|mb|gb|tb|pb|k|m|g|t|p)$/', $compact, $m)) {
            return null;
        }

        $value = (float) $m[1];
        $unit = $m[2];
        $multiplier = match ($unit) {
            'k' => 1000.0,
            'm' => 1000.0 ** 2,
            'g' => 1000.0 ** 3,
            't' => 1000.0 ** 4,
            'p' => 1000.0 ** 5,
            'kb' => 1000.0,
            'mb' => 1000.0 ** 2,
            'gb' => 1000.0 ** 3,
            'tb' => 1000.0 ** 4,
            'pb' => 1000.0 ** 5,
            'kib' => 1024.0,
            'mib' => 1024.0 ** 2,
            'gib' => 1024.0 ** 3,
            'tib' => 1024.0 ** 4,
            'pib' => 1024.0 ** 5,
        };

        return self::wholeNumber($value * $multiplier);
    }

    /**
     * A number rounded to a whole one, held at the largest or smallest integer past them. A cast
     * of a larger float wraps around, so a size past 9,223 PB read as a negative one.
     */
    private static function wholeNumber(float $value): string
    {
        return match (true) {
            $value >= 9.2233720368547758E18 => (string) PHP_INT_MAX,
            $value < -9.2233720368547758E18 => (string) PHP_INT_MIN,
            default => (string) (int) round($value),
        };
    }

    private static function parseBitrateValue(string $raw): ?string
    {
        $compact = strtolower(str_replace([' ', ','], '', $raw));
        if ($compact === '') {
            return null;
        }

        if (is_numeric($compact)) {
            return self::wholeNumber((float) $compact);
        }

        if (!preg_match('/^([0-9]+(?:\.[0-9]+)?)([kmg]?)(?:bps|b\/s|bit\/s|bits\/s)?$/', $compact, $m)) {
            return null;
        }

        $value = (float) $m[1];
        $unit = $m[2];
        $multiplier = match ($unit) {
            'k' => 1000.0,
            'm' => 1000.0 ** 2,
            'g' => 1000.0 ** 3,
            default => 1.0,
        };

        return self::wholeNumber($value * $multiplier);
    }

    private static function parseDurationToSeconds(string $raw): ?string
    {
        $compact = strtolower(str_replace(' ', '', $raw));
        if ($compact === '') {
            return null;
        }

        if (is_numeric($compact)) {
            return (string) (float) $compact;
        }

        if (!preg_match_all('/([0-9]+(?:\.[0-9]+)?)(days|day|d|hours|hour|hrs|hr|h|minutes|minute|mins|min|m|seconds|second|secs|sec|s)/', $compact, $matches, PREG_SET_ORDER)) {
            return null;
        }

        $consumed = '';
        $seconds = 0.0;
        foreach ($matches as $match) {
            $consumed .= $match[0];
            $value = (float) $match[1];
            $unit = $match[2];
            $seconds += match ($unit) {
                'd', 'day', 'days' => $value * 86400.0,
                'h', 'hr', 'hrs', 'hour', 'hours' => $value * 3600.0,
                'm', 'min', 'mins', 'minute', 'minutes' => $value * 60.0,
                default => $value,
            };
        }

        if ($consumed !== $compact) {
            return null;
        }

        return (string) $seconds;
    }

    private static function parseDurationToMinutes(string $raw): ?string
    {
        $compact = strtolower(str_replace(' ', '', $raw));
        if ($compact === '') {
            return null;
        }

        if (is_numeric($compact)) {
            return (string) (float) $compact;
        }

        $seconds = self::parseDurationToSeconds($compact);
        if ($seconds === null || !is_numeric($seconds)) {
            return null;
        }

        return (string) (((float) $seconds) / 60.0);
    }

    /** The instant a date value names, which for a span of days is its first second. */
    private static function parseUnixTimestampValue(string $raw): ?string
    {
        $span = self::span($raw);
        if ($span !== null) {
            return (string) $span->from;
        }
        if (is_numeric($raw)) {
            return self::wholeNumber((float) $raw);
        }

        $instant = self::dateInstant($raw);

        return $instant === null ? null : (string) $instant->getTimestamp();
    }

    /**
     * A date value with the time zone it is read in, as `2025-08-31[Europe/Paris]`. A Unix time
     * and a value that names its own zone stay as they are, and so does text that is no date.
     */
    public static function dateInZone(string $raw, \DateTimeZone $zone): string
    {
        $text = trim($raw);
        $inZone = $text . '[' . $zone->getName() . ']';
        $yearOrMonth = self::yearOrMonth($text);
        if ($yearOrMonth !== null) {
            return $yearOrMonth['zone'] === null && self::dateInstant($yearOrMonth['first']) !== null ? $inZone : $raw;
        }
        if ($text === '' || is_numeric($text) || str_ends_with($text, ']')) {
            return $raw;
        }
        $parts = date_parse($text);

        return $parts['error_count'] > 0 || $parts['is_localtime'] ? $raw : $inZone;
    }

    /**
     * The year a value of a year field names by counting back from this one: `this year`, `last year`,
     * or a whole number of years before this one, as `5 years ago`, in any case. This year is the year
     * at `$now`, or the present moment, in the zone {@see dateInZone()} wrote onto the value, or else
     * the process's own zone. Null for any other text, a year such as `2020` included.
     */
    public static function relativeYear(string $raw, ?int $now = null): ?int
    {
        [$text, $zone] = self::splitZone(trim($raw));
        $words = strtolower((string) preg_replace('/\s+/', ' ', trim($text)));
        $back = match (true) {
            $words === 'this year' => 0,
            $words === 'last year', $words === '1 year ago' => 1,
            preg_match('/^([1-9][0-9]{0,3}) years ago$/D', $words, $found) === 1 && $found[1] !== '1' => (int) $found[1],
            default => null,
        };
        if ($back === null || ($zone !== null && !self::isTimeZone($zone))) {
            return null;
        }
        $at = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone($zone ?? date_default_timezone_get()));

        return (int) $at->format('Y') - $back;
    }

    /**
     * The time a date value names at `$now`, as a Unix time, when the value names a time by how far
     * it is from now, such as `90 minutes ago`, `today`, or `monday`, so a result kept for a filter
     * on it holds only while that time does. It is null for a value that names the same time
     * whatever now is, such as `2025-01-01` or the year `2025`, and for a value that is no date.
     */
    public static function timeFromNow(string $raw, int $now): ?int
    {
        [$text] = self::splitZone(trim($raw));
        if ($text === '' || is_numeric($text) || self::yearOrMonth($text) !== null || !self::namesDate($text)) {
            return null;
        }
        $then = strtotime(trim($raw), $now);
        // A base a little over a year earlier, so a weekday, a day of the month, and a time of day
        // all name another time when the value depends on now, and a fixed date names the same.
        $earlier = strtotime(trim($raw), $now - 400 * 86_400 - 3_661);

        return $then === false || $then === $earlier ? null : $then;
    }

    /**
     * The whole days a date value with no time names, a day, a month as `2025-01`, or a year as
     * `2025`, or null for a value with a time and for no date.
     */
    public static function span(string $raw): ?FilterDate
    {
        [$text, $zone] = self::splitZone(trim($raw));
        $yearOrMonth = self::yearOrMonth($text);
        if ($yearOrMonth !== null) {
            $first = self::instantIn($yearOrMonth['first'], $yearOrMonth['zone'] ?? $zone);

            return $first === null ? null : FilterDate::from($first, $yearOrMonth['unit']);
        }
        if (is_numeric($text) || !self::namesWholeDay($text)) {
            return null;
        }
        $instant = self::dateInstant($raw);

        return $instant === null ? null : FilterDate::from($instant, 'day');
    }

    /**
     * A date value that names whole days, as it was written: without the zone {@see dateInZone()}
     * adds, and with a relative day, such as `today`, as its date. Null for any other value.
     */
    public static function spanText(string $raw): ?string
    {
        $span = self::span($raw);
        if ($span === null) {
            return null;
        }
        [$text] = self::splitZone(trim($raw));
        $yearOrMonth = self::yearOrMonth($text);
        if ($yearOrMonth !== null) {
            $written = substr($span->day, 0, $yearOrMonth['unit'] === 'year' ? 4 : 7);

            return $yearOrMonth['zone'] === null ? $written : $written . ' ' . $yearOrMonth['zone'];
        }
        $instant = date_parse($text)['is_localtime'] ? date_create_immutable($text) : false;

        return $instant === false ? $span->day : $span->day . ' ' . $instant->format('e');
    }

    /**
     * The first day, the unit, and the zone named by a year from 1000 to 9999 or a month of one,
     * each as `2025-01` or `2025 UTC`, or null for any other text. A month that is none has a
     * first day that is no date.
     *
     * @return array{first: string, unit: 'month'|'year', zone: string|null}|null
     */
    private static function yearOrMonth(string $text): ?array
    {
        if (preg_match('/^([1-9][0-9]{3})(?:-([0-9]{1,2}))?(?: ([A-Za-z][A-Za-z0-9_\/+-]*|[+-][0-9]{2}:[0-9]{2}))?$/D', $text, $found) !== 1) {
            return null;
        }
        $month = $found[2] ?? '';
        $zone = $found[3] ?? '';
        if ($zone !== '' && !self::isTimeZone($zone)) {
            return null;
        }

        return [
            'first' => $month === '' || ((int) $month >= 1 && (int) $month <= 12)
                ? sprintf('%s-%02d-01', $found[1], $month === '' ? 1 : (int) $month)
                : 'no month',
            'unit'  => $month === '' ? 'year' : 'month',
            'zone'  => $zone === '' ? null : $zone,
        ];
    }

    /**
     * Whether date text leaves out the time of day: an absolute date, a weekday, or today and its
     * neighbors. A time before now, such as `7 days ago`, is an instant.
     */
    private static function namesWholeDay(string $text): bool
    {
        $parts = date_parse($text);
        if ($parts['error_count'] > 0) {
            return false;
        }
        $relative = is_array($parts['relative'] ?? null) ? $parts['relative'] : [];
        if (($relative['hour'] ?? 0) !== 0 || ($relative['minute'] ?? 0) !== 0 || ($relative['second'] ?? 0) !== 0) {
            return false;
        }
        if ($parts['hour'] === false) {
            return $parts['day'] !== false;
        }

        // PHP reads a day's name as its midnight, so a name counts where the text has no clock.
        return preg_match('/\d|midnight|noon/i', $text) !== 1
            && (isset($relative['weekday']) || preg_match('/\b(?:today|yesterday|tomorrow)\b/i', $text) === 1);
    }

    private static function dateInstant(string $raw): ?\DateTimeImmutable
    {
        [$text, $zone] = self::splitZone(trim($raw));

        // A month that is none, such as 2025-13, is a time of day to PHP.
        return self::yearOrMonth($text) === null && self::namesDate($text) ? self::instantIn($text, $zone) : null;
    }

    /**
     * Whether text PHP can read names a day, or a time by how far it is from now. A time of day, a
     * zone, or a month alone is no date, and neither is a day its month does not have.
     */
    private static function namesDate(string $text): bool
    {
        $parts = date_parse($text);
        $relative = is_array($parts['relative'] ?? null) ? $parts['relative'] : null;
        $isMonthsEnd = isset($relative['first_day_of_month']) || isset($relative['last_day_of_month']);
        if ($parts['error_count'] > 0 || ($parts['warning_count'] > 0 && !$isMonthsEnd)) {
            return false;
        }

        return $relative !== null || ($parts['month'] !== false && $parts['day'] !== false)
            || preg_match('/\b(?:now|today|midnight|noon)\b/i', $text) === 1;
    }

    private static function instantIn(string $text, ?string $zone): ?\DateTimeImmutable
    {
        if ($zone !== null && !self::isTimeZone($zone)) {
            return null;
        }

        return date_create_immutable($text, $zone === null ? null : new \DateTimeZone($zone)) ?: null;
    }

    private static function isTimeZone(string $name): bool
    {
        return @timezone_open($name) !== false;
    }

    /** @return array{0: string, 1: string|null} The date text and the zone {@see dateInZone()} added. */
    private static function splitZone(string $text): array
    {
        return preg_match('/^(.+)\[([^\[\]]+)\]$/D', $text, $found) === 1 ? [$found[1], $found[2]] : [$text, null];
    }
}
