<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * The disc and track number a song's file name starts with, read as Plex, Jellyfin and Emby
 * read it.
 *
 * `07 - Song` is track 7. `2-07 - Song`, `207 - Song` and `0207 - Song` are disc 2, track 7. A
 * name that starts with neither one to three digits nor a zero and three digits, then a
 * separator, states no number, so `1984 - Song`, a year, and `Song 07` state none. The disc is
 * null when the name states only the track.
 */
final readonly class TrackFileNameNumber
{
    private function __construct(
        public ?int $disc,
        public int  $track,
    ) {}

    public static function parse(string $fileName): ?self
    {
        $stem = pathinfo($fileName, PATHINFO_FILENAME);

        if (preg_match('/^(\d{1,2})-(\d{1,3})(?=[\s._)\]-]|$)/', $stem, $match) === 1) {
            return self::numbered((int) $match[1], (int) $match[2]);
        }
        if (preg_match('/^0([1-9])(\d{2})(?=[\s._)\]-]|$)/', $stem, $match) === 1) {
            return self::numbered((int) $match[1], (int) $match[2]);
        }
        if (preg_match('/^([1-9])(\d{2})(?=[\s._)\]-]|$)/', $stem, $match) === 1 && (int) $match[2] > 0) {
            return self::numbered((int) $match[1], (int) $match[2]);
        }
        if (preg_match('/^(\d{1,3})(?=[\s._)\]-]|$)/', $stem, $match) === 1) {
            return self::numbered(null, (int) $match[1]);
        }

        return null;
    }

    private static function numbered(?int $disc, int $track): ?self
    {
        if ($track < 1 || ($disc !== null && $disc < 1)) {
            return null;
        }

        return new self($disc, $track);
    }
}
