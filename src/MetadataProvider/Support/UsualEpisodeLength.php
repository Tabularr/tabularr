<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

/**
 * The usual length of a series' regular episodes, which is the series' runtime: the median of their
 * lengths, with specials and episodes of no known length left out.
 *
 * Of an even count it is the longer of the two lengths in the middle rather than their mean, because
 * a series with as many episodes of 12 minutes as of 24 has none of 18. The matcher reads the files
 * of a series by the same rule, so a series is compared with its files alike. One episode, such as a
 * finale of double length, never stands for the others.
 */
final class UsualEpisodeLength
{
    /**
     * The usual one of these lengths, or null when none is known.
     *
     * @param list<float|null> $lengths
     */
    public static function of(array $lengths): ?float
    {
        $known = array_values(array_filter($lengths, static fn(?float $length): bool => $length !== null && $length > 0.0));
        sort($known);

        return $known[intdiv(count($known), 2)] ?? null;
    }

    /**
     * The usual length of the episodes stored for a title on a connection as a scalar subquery, null
     * when none has a length.
     *
     * @param string $titleId      the SQL of the title's id, never input
     * @param string $connectionId the SQL of the connection's id, never input
     */
    public static function storedSql(string $titleId, string $connectionId): string
    {
        return "(SELECT ul.duration
              FROM (SELECT ue.duration, ROW_NUMBER() OVER (ORDER BY ue.duration) - 1 AS place, COUNT(*) OVER () AS episodes
                      FROM metadataprovider_entries ue
                     WHERE ue.media_title_id = {$titleId} AND ue.connection_id = {$connectionId} AND ue.season_number > 0 AND ue.duration > 0) ul
             WHERE ul.place = ul.episodes / 2)";
    }
}
