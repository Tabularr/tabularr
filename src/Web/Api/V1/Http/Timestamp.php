<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Core\Utils\DbClock;

/**
 * A v1 timestamp: RFC 3339 in UTC with a `Z` for an instant, and `YYYY-MM-DD` for a calendar
 * date, as docs/API.md "Names and values" fixes.
 */
final class Timestamp
{
    public static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    /**
     * A stored datetime column as a v1 timestamp, or null when it is empty or unreadable. A
     * naive UTC `Y-m-d H:i:s` value keeps its milliseconds.
     */
    public static function fromDb(?string $stored): ?string
    {
        if ($stored === null || trim($stored) === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)$/', $stored, $match) === 1) {
            return $match[1] . 'T' . $match[2] . 'Z';
        }

        return self::fromUnix(DbClock::parse($stored));
    }

    /**
     * An RFC 3339 instant a caller sent, or null when it is none. PHP rolls a day or an hour
     * past its end into the next, so 31 February would read as 3 March, and such a value is none.
     */
    public static function parse(string $value): ?\DateTimeImmutable
    {
        $instant = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, $value)
            ?: \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339_EXTENDED, $value);

        return $instant !== false && $instant->format('Y-m-d\TH:i:s') === substr($value, 0, 19) ? $instant : null;
    }

    public static function fromUnix(?int $seconds): ?string
    {
        return $seconds === null ? null : gmdate('Y-m-d\TH:i:s\Z', $seconds);
    }

    /** The calendar date a stored date or datetime names, or null when it names none. */
    public static function date(?string $stored): ?string
    {
        if ($stored === null || preg_match('/^(\d{4}-\d{2}-\d{2})/', $stored, $match) !== 1) {
            return null;
        }

        return $match[1];
    }
}
