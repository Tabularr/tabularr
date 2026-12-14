<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\ScriptTaskApi;

/**
 * A position in a media file as a player shows it: "0:00", "22:31", "1:02:03".
 *
 * It is the name script tasks call, and it writes through {@see DurationFormatter::position()},
 * which every class of Tabularr's own calls.
 */
#[ScriptTaskApi('A position or duration as a player shows it.')]
final class PlaybackClock
{
    public static function format(float $seconds): string
    {
        return DurationFormatter::position($seconds);
    }

    /** {@see DurationFormatter::positionTenths()}, as "1:09.4". */
    public static function formatTenths(float $seconds): string
    {
        return DurationFormatter::positionTenths($seconds);
    }
}
