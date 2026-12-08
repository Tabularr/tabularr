<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\ScriptTaskApi;

/**
 * A position in a media file as a player shows it: "0:00", "22:31", "1:02:03".
 *
 * Seconds are floored, because a cut at 22:31.9 is still inside minute 22:31 on a player's
 * scrubber. The Staged Files page and the reasons a task gives for a cut both read it, so
 * a reason and the timeline beside it name the same time.
 */
#[ScriptTaskApi('A position or duration as a player shows it.')]
final class PlaybackClock
{
    public static function format(float $seconds): string
    {
        $total = max(0, (int) floor($seconds));
        $hours = intdiv($total, 3600);
        $minutes = intdiv($total % 3600, 60);
        $secs = $total % 60;

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, $minutes, $secs)
            : sprintf('%d:%02d', $minutes, $secs);
    }

    /**
     * A position to the tenth of a second, "1:09.4", for two times that a whole-second clock
     * would show a misleading distance apart. The tenth is floored like the seconds, with a
     * hair of slack so a stored 69.4 that reads as 69.39999 still shows 1:09.4.
     */
    public static function formatTenths(float $seconds): string
    {
        $tenths = max(0, (int) floor($seconds * 10 + 1e-6));

        return sprintf('%s.%d', self::format(intdiv($tenths, 10)), $tenths % 10);
    }
}
