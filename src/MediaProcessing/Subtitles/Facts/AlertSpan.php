<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/**
 * A span of time as an alert label of New Subtitles writes it, such as "41 s", "4 min 4 s", or
 * "41 min", which is short enough for the 20 characters CODING_STANDARDS "Alert labels" gives a
 * label. The label's tooltip writes the same span in whole words.
 */
final class AlertSpan
{
    /**
     * @param bool $tenths whether a span under a minute keeps a tenth of a second, as an offset between two subtitles does
     */
    public static function of(int $ms, bool $tenths = false): string
    {
        $ms = abs($ms);
        if ($tenths && $ms < 59_950) {
            $value = (int) round($ms / 100);

            return ($value % 10 === 0 ? (string) intdiv($value, 10) : number_format($value / 10, 1)) . ' s';
        }
        $seconds = (int) round($ms / 1000);
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds >= 600) {
            return (int) round($seconds / 60) . ' min';
        }

        return intdiv($seconds, 60) . ' min' . ($seconds % 60 === 0 ? '' : ' ' . ($seconds % 60) . ' s');
    }

    /** A span in whole minutes from one minute up, for a label that has no room for the seconds. */
    public static function coarse(int $ms, bool $tenths = false): string
    {
        $ms = abs($ms);

        return $ms < ($tenths ? 59_950 : 59_500) ? self::of($ms, $tenths) : max(1, (int) round($ms / 60_000)) . ' min';
    }
}
