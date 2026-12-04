<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * Says whether a number can be an id TheTVDB issued, for a series, a season, or an episode.
 *
 * TheTVDB numbers each of them from 1 upward, and in 2026 its series ids stayed below half a
 * million while its largest ids, its episodes', were near twelve million. A Sonarr that serves another source's data fills the
 * TheTVDB id field with stand-ins of its own for what TheTVDB does not list, so a number of
 * 100,000,000 or more, like zero and a negative number, is no TheTVDB id. A proxy in front of
 * Sonarr gives such a series 1,000,000,000 plus its TMDB id and its episodes ids from
 * 180,000,000 upward, and a fork of Sonarr gives such a series a negative id. See
 * docs/MEDIA_MANAGERS.md "A Sonarr that serves another source's data".
 */
final class TvdbId
{
    /** The first number that is no TheTVDB id. */
    public const int LIMIT = 100_000_000;

    /** The id when the value is a whole number TheTVDB can have issued, and null otherwise. */
    public static function of(mixed $value): ?int
    {
        if (is_int($value)) {
            $id = $value;
        } elseif (is_string($value) && preg_match('/^\s*\+?0*(\d{1,9})\s*$/D', $value, $match) === 1) {
            $id = (int) $match[1];
        } elseif (is_float($value) && $value === floor($value) && abs($value) < self::LIMIT) {
            $id = (int) $value;
        } else {
            return null;
        }

        return $id > 0 && $id < self::LIMIT ? $id : null;
    }
}
