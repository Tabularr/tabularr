<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Config\Model\MediaKind;

/**
 * The columns of the Media page whose value PHP works out after the page is read, because no SQL
 * can answer it: the Not Sent by Tabularr columns of the Plex groups, see {@see PlexNotSentFields},
 * and the Episode Order of the Title group, which the episode order chain resolves from a person's
 * choice, the media manager, the media servers, the NFO file, and the library path's setting in
 * config.json, see {@see \App\MetadataProvider\EpisodeOrderChain}.
 *
 * The page's statement reads for each one the keys its resolver needs, and the resolver writes the
 * cell's text over them and a tooltip under the row key with {@see WHY} after it. Such a column
 * therefore has no value to sort by, offers no operator, and stays out of the filter builders.
 */
final class PageResolvedFields
{
    /** The Title group's Episode Order, the order Tabularr uses for a series. */
    public const string EPISODE_ORDER = 'title.episode_order';

    /** What follows a column's row key in the key of the cell's tooltip. */
    public const string WHY = '_why';

    /** @return list<string> Every column key whose value is worked out after the page is read. */
    public static function keys(): array
    {
        return [...PlexNotSentFields::KEYS, self::EPISODE_ORDER];
    }

    public static function isKey(string $key): bool
    {
        return in_array($key, self::keys(), true);
    }

    /**
     * The canonical group whose rows a column's keys come from, `title`, `volume`, or `entry`, which
     * the page's statement joins in place of the column's own group, or null for any other key.
     */
    public static function canonicalGroupOf(string $key): ?string
    {
        return $key === self::EPISODE_ORDER ? 'title' : PlexNotSentFields::grainOf($key);
    }

    /** What the page's statement reads for a column worked out after the page is read, or null for any other key. */
    public static function keySql(string $key): ?string
    {
        // The chain resolves an order for a series alone, so any other title reads NULL and no cell.
        return $key === self::EPISODE_ORDER ? "CASE WHEN mt.kind = '" . MediaKind::Series->titleKind() . "' THEN mt.id END" : PlexNotSentFields::keySql($key);
    }
}
