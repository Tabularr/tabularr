<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Writes a duration in whole words, as "1 minute 10 seconds", which is the one form every
 * duration a scan shows or logs takes, so a person never reads "70 s" in one line and
 * "2 min" in the next.
 */
final class DurationWords
{
    public static function format(int $seconds): string
    {
        $parts = [];
        foreach ([[3600, 'hour', 'hours'], [60, 'minute', 'minutes'], [1, 'second', 'seconds']] as [$size, $singular, $plural]) {
            $count = intdiv(max(0, $seconds), $size);
            $seconds %= $size;
            if ($count > 0) {
                $parts[] = CountFormatter::withNoun($count, $singular, $plural);
            }
        }
        return $parts === [] ? '0 seconds' : implode(' ', $parts);
    }

    /**
     * A measured time, which keeps a tenth of a second under 10 seconds, because a step that
     * took 0.4 seconds would otherwise read as having taken none.
     */
    public static function measured(float $seconds): string
    {
        $tenths = round(max(0.0, $seconds), 1);
        if ($tenths >= 10.0 || $tenths === floor($tenths)) {
            return self::format((int) round($seconds));
        }

        return number_format($tenths, 1) . ' seconds';
    }

    /**
     * A wait that a line shows while it lasts: in seconds for its first minute and in whole
     * minutes after, so the line reads differently once a minute rather than at every check.
     */
    public static function whileWaiting(float $seconds): string
    {
        $whole = max(0, (int) $seconds);

        return self::format($whole < 60 ? $whole : $whole - $whole % 60);
    }
}
