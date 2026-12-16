<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * The air date a daily series' file is named by, as in `Show - 2020-12-04 - Title.mkv` and
 * `Show.2020.12.04.Title.mkv`. Sonarr names the files of a daily series so, and the date stands where
 * another file has its season and episode number, so the episode's title follows it.
 *
 * The date is the first one in the name that is a day of the calendar. A name that also holds a season
 * and an episode number goes by that number, which every caller looks for first.
 */
final class AirDateName
{
    private const string PATTERN = '/(?<!\d)([12]\d{3})[-._ ](\d{2})[-._ ](\d{2})(?!\d)/';

    /** The air date, such as `2020-12-04`, or '' where the name holds none. */
    public static function of(string $fileName): string
    {
        return self::read($fileName)[0];
    }

    /** What the name holds after its air date, or '' where it holds none. */
    public static function after(string $fileName): string
    {
        return self::read($fileName)[1];
    }

    /** @return array{string, string} The date, and what follows it. */
    private static function read(string $fileName): array
    {
        preg_match_all(self::PATTERN, $fileName, $dates, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($dates as $date) {
            if (checkdate((int) $date[2][0], (int) $date[3][0], (int) $date[1][0])) {
                return [$date[1][0] . '-' . $date[2][0] . '-' . $date[3][0], substr($fileName, $date[0][1] + strlen($date[0][0]))];
            }
        }

        return ['', ''];
    }
}
