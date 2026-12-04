<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\ScriptTaskApi;

/** Formats bitrates for MediaInfo panels and file reports. */
#[ScriptTaskApi('The one way the app words a bitrate.')]
final class BitrateFormatter
{
    /** `2.41 Mb/s` from a megabit up, `640 kb/s` below it, '' for no value. */
    public static function format(?int $bitsPerSecond): string
    {
        $bitsPerSecond = (int) $bitsPerSecond;
        if ($bitsPerSecond <= 0) {
            return '';
        }

        return $bitsPerSecond >= 1_000_000
            ? rtrim(rtrim(number_format($bitsPerSecond / 1_000_000, 2, '.', ''), '0'), '.') . ' Mb/s'
            : (string) round($bitsPerSecond / 1000) . ' kb/s';
    }

    /**
     * Always whole kilobits, as "129 kb/s", "5000 kb/s" and "0 kb/s", so a fixed-width column
     * of bitrates reads in one unit.
     */
    public static function formatKilobits(int $bitsPerSecond): string
    {
        return sprintf('%.0f kb/s', $bitsPerSecond / 1000);
    }
}
