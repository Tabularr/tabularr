<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

/**
 * The calendar day a media server's release date names, the same for every reader.
 *
 * Plex answers the day itself. Jellyfin and Emby answer midnight of the day where the server
 * runs, which is stored in UTC, so `2006-10-06 07:00:00` is 6 October on a server in California
 * and `2006-10-05 22:00:00` is the same day on one in Berlin. A time that stands on an hour or a
 * half hour from 11:00 on is therefore midnight of the next day. Any other time is a moment of
 * its own day, as a date Jellyfin reads from the file is.
 */
final class MediaServerCalendarDay
{
    /** The first UTC time that is midnight east of UTC, in New Zealand. Hawaii's is 10:00. */
    private const string FIRST_EASTERN_MIDNIGHT = '11:00:00';

    private function __construct() {}

    /** The day as an SQL expression over a stored date. */
    public static function sql(string $dateSql): string
    {
        return "(CASE WHEN substr({$dateSql}, 12) >= '" . self::FIRST_EASTERN_MIDNIGHT . "'"
            . " AND substr({$dateSql}, 15) IN ('00:00', '30:00')"
            . " THEN date({$dateSql}, '+1 day') ELSE substr({$dateSql}, 1, 10) END)";
    }

    /** The day of one stored date, or the value itself when it holds none. */
    public static function of(string $date): string
    {
        $date = trim($date);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:(?:00|30):00)$)?/', $date, $match) !== 1) {
            return $date;
        }
        $next = ($match[2] ?? '') >= self::FIRST_EASTERN_MIDNIGHT ? date_create_immutable($match[1] . ' 12:00:00 UTC') : false;

        return $next === false ? $match[1] : $next->modify('+1 day')->format('Y-m-d');
    }
}
