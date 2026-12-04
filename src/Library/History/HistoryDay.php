<?php

declare(strict_types=1);

namespace App\Library\History;

/**
 * A chosen day of the library history, which counts in full.
 *
 * The day ends on its last second, so a file indexed at the next midnight is not present on it
 * and a removal at that second happened after it. The export and List Library File History both read
 * a day through here.
 */
final class HistoryDay
{
    private function __construct() {}

    /**
     * The last second of a `Y-m-d` day in `$zone`, as a Unix timestamp, or null for a value that
     * is no such day.
     */
    public static function endOf(string $day, \DateTimeZone $zone): ?int
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);
        if ($start === false || $start->format('Y-m-d') !== $day) {
            return null;
        }

        return $start->modify('+1 day')->getTimestamp() - 1;
    }
}
