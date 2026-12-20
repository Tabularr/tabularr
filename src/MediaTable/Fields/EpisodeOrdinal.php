<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Core\Utils\Cast;

/**
 * The one number `entry.volume_plus_entry` holds for a season or disc and an episode or track.
 *
 * | File | Number |
 * |---|---|
 * | S01E05 | 1005 |
 * | S01E999 | 1999 |
 * | S01E1001 | 1999.001001 |
 * | S02E01 | 2001 |
 *
 * It is `volume * 1000 + entry`, which a saved filter or style holds. An episode past 999 has no
 * whole number of its own between its season's last and the next season's first, so its number
 * is a fraction past the 999th, which sorts it there. An episode past 999,999 is not numbered.
 *
 * `web/assets/js/app/episode-ordinal.js` reads and writes the same number in the builders.
 */
final class EpisodeOrdinal
{
    /** The filter field and display type that hold the number. */
    public const string FIELD = 'volume_plus_entry';

    /**
     * What follows the column's row key in the key of every episode of a file that holds several,
     * which the cell shows. The number is the first one's, by which the column sorts and filters.
     */
    public const string EPISODES = '_episodes';

    private const int VOLUME_STEP = 1000;
    private const int LAST_WHOLE_ENTRY = 999;
    private const int ENTRY_FRACTION = 1_000_000;

    private function __construct() {}

    /**
     * The number as an SQL expression over a volume's and an entry's number, either of which may
     * be NULL. `ROUND` gives the double the same decimal number is bound as.
     */
    public static function sql(string $volumeSql, string $entrySql): string
    {
        $volume = "COALESCE({$volumeSql}, 0) * " . self::VOLUME_STEP;

        return "(CASE WHEN {$entrySql} > " . self::LAST_WHOLE_ENTRY
            . " THEN ROUND({$volume} + " . self::LAST_WHOLE_ENTRY . " + {$entrySql} / " . self::ENTRY_FRACTION . '.0, 6)'
            . " ELSE {$volume} + COALESCE({$entrySql}, 0) END)";
    }

    /** @return array{volume: int, entry: int} */
    public static function unpack(mixed $number): array
    {
        $value = Cast::toFloat($number);
        $whole = (int) floor($value);
        $past = (int) round(($value - $whole) * self::ENTRY_FRACTION);

        return [
            'volume' => intdiv($whole, self::VOLUME_STEP),
            'entry'  => $past > 0 ? $past : $whole % self::VOLUME_STEP,
        ];
    }
}
