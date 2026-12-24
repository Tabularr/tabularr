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
 * read from TVDB. Each listing of the server's libraries stores what the server itself says of them, see
 * {@see \App\MediaServer\ValueObjects\MediaServerLibraryState::fromJellyfinFamilyLibrary()}.
 */
final class LibraryEpisodeProvider
{
    /**
     * SQL that is true where a library that holds the series on the connection reads its episodes from
     * TMDB. `$title` and `$connection` are column references of the statement it stands in.
     */
    public static function readsTmdbSql(string $title, string $connection): string
    {
        return 'EXISTS (SELECT 1 FROM mediaserver_titles held JOIN mediaserver_libraries lib ON lib.connection_id = held.connection_id AND lib.remote_library_id = held.remote_library_id'
            . ' WHERE held.media_title_id = ' . $title . ' AND held.connection_id = ' . $connection . ' AND ' . ConnectionInUseSql::predicate('held.connection_id') . " AND lib.episode_order = '" . ExternalIdScheme::Tmdb->value . "')";
    }
}
