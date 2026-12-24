<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\ConnectionInUseSql;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The provider a Jellyfin or Emby library reads its episodes from, `tmdb` or `tvdb`, whose aired
 * order its series follow when they set none, kept in `mediaserver_libraries.episode_order`.
 *
 * The IDs on the episodes do not say it: Jellyfin's TMDB source gives an episode its TVDB and IMDb IDs
 * and no TMDB ID (Jellyfin 10.11.11, `TmdbEpisodeProvider`), so a series read from TMDB looks like one
 * read from TVDB. With both sources in use the episodes hold the IDs of both, whichever the library puts
 * first. Each listing of the server's libraries stores what the server itself says of them, see
 * {@see \App\MediaServer\ValueObjects\MediaServerLibraryState::fromJellyfinFamilyLibrary()}.
 */
final class LibraryEpisodeProvider
{
    /**
     * SQL that gives the provider a server reads a series' episodes from, `tmdb` or `tvdb`, or null where
     * nothing says it. `$holdsTmdb` and `$holdsTvdb` are conditions that say whether an episode of the
     * series there holds an ID of each, and `$title` and `$connection` are column references of the
     * statement they stand in.
     *
     * The library's own word counts first, where the episodes hold an ID the provider gives: one that puts
     * TVDB first gives them TVDB's, and where none holds one, TVDB did not know the series and the next
     * source answered. The IDs decide where no listing has said it, TMDB's before TVDB's.
     */
    public static function sql(string $holdsTmdb, string $holdsTvdb, string $title, string $connection): string
    {
        $tmdb = self::readsSql(ExternalIdScheme::Tmdb, $title, $connection);
        $tvdb = self::readsSql(ExternalIdScheme::Tvdb, $title, $connection);

        return "(CASE WHEN {$holdsTvdb} AND {$tvdb} AND NOT {$tmdb} THEN 'tvdb' WHEN {$holdsTmdb} THEN 'tmdb'
                      WHEN {$holdsTvdb} THEN CASE WHEN {$tmdb} THEN 'tmdb' ELSE 'tvdb' END END)";
    }

    /** SQL that is true where a library that holds the series on the connection reads its episodes from the provider. */
    private static function readsSql(ExternalIdScheme $provider, string $title, string $connection): string
    {
        return 'EXISTS (SELECT 1 FROM mediaserver_titles held JOIN mediaserver_libraries lib ON lib.connection_id = held.connection_id AND lib.remote_library_id = held.remote_library_id'
            . ' WHERE held.media_title_id = ' . $title . ' AND held.connection_id = ' . $connection . ' AND ' . ConnectionInUseSql::predicate('held.connection_id') . " AND lib.episode_order = '" . $provider->value . "')";
    }
}
