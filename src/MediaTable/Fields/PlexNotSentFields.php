<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\MediaServer\Support\MediaServerColumnGroups;

/**
 * The Not Sent by Tabularr columns of the Plex Title, Plex Season, and Plex Episode groups, which
 * name the fields Tabularr shows of a show or a movie, a season, and an episode and does not send
 * to Plex through its metadata provider. They stand in the Plex groups because only Plex has
 * Tabularr's metadata provider, and the group already says Plex.
 *
 * Which fields those are follows from the metadata merge's winner of each field and the rule that
 * decides what may be handed on, which only PHP knows, so no SQL can answer it. The statement of a
 * page reads the keys of the page's titles, seasons, and episodes in these columns, from the
 * canonical rows rather than from Plex's, because a field is left out whether or not Plex has the
 * item yet, and {@see \App\Web\Services\PlexNotSentColumnResolver} turns them into the fields' names
 * after the page is read, in the same few reads however many rows the page has. The columns
 * therefore sort by nothing and stay out of the filter builders, which read SQL. See
 * {@see PageResolvedFields}.
 */
final class PlexNotSentFields
{
    /** The field of each of the three groups. */
    public const string FIELD = 'not_sent';

    /** The column keys, a show's or a movie's first, then a season's, then an episode's. */
    public const array KEYS = ['plex_title.' . self::FIELD, 'plex_volume.' . self::FIELD, 'plex_entry.' . self::FIELD];

    /** What joins a title's id to a season's number or to an episode's id in the key a cell reads. */
    public const string JOIN = ':';

    public static function isKey(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }

    /** The canonical grain a column's key names, `title`, `volume`, or `entry`, or null for any other key. */
    public static function grainOf(string $key): ?string
    {
        if (!self::isKey($key)) {
            return null;
        }
        return MediaServerColumnGroups::parse(explode('.', $key)[0])['grain'] ?? null;
    }

    /**
     * What the page's statement reads for the column of this key: the title's id, the title's id
     * and the season's number, or the title's id and the episode's id. NULL where the file has no
     * such row. The season's number is read through {@see MediaFieldColumns}, which names its
     * column, and each grain's alias is the one the canonical group joins under.
     */
    public static function keySql(string $key): ?string
    {
        $grain = self::grainOf($key);
        $alias = $grain === null ? '' : MediaColumnReferenceCatalog::groupAliases()[$grain] ?? '';

        return match ($grain) {
            'title'  => 'mt.id',
            'volume' => "CASE WHEN {$alias}.id IS NULL THEN NULL ELSE mt.id || '" . self::JOIN . "' || " . MediaFieldColumns::valueSql('media_volumes', 'number', $alias) . ' END',
            'entry'  => "CASE WHEN {$alias}.id IS NULL THEN NULL ELSE mt.id || '" . self::JOIN . "' || {$alias}.id END",
            default  => null,
        };
    }
}
