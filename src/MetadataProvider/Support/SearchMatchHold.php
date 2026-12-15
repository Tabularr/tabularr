<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Connections\Registry\ConnectionInUseSql;
use App\MetadataProvider\Models\MetadataProviderMatchKind;

/**
 * The one rule that keeps a guess out of the files Tabularr writes: a title whose only match is one
 * TMDB or TheTVDB found by searching the title's name is held back from every task that writes a
 * file from a title's data, until a person confirms the match.
 *
 * Such a match fills what a person sees, the episode titles and air dates, the plot, the genres, the
 * cast, and the rest, because that is what the provider holds. But a wrong guess written into a file
 * name, an NFO file, or an image beside the video would reach Plex, Jellyfin, Emby, and Kodi, and
 * stay there after the guess is corrected. So Rename from Template, Bulk Rename, Rename Title Folders
 * from Template, Rename Files to Episode Order, Write NFO Files, and Write Artwork Files skip such a
 * title, and say that the match must be confirmed first.
 *
 * A title is held back when an enabled TMDB or TheTVDB connection holds a search match of it that
 * no person confirmed, and nothing else identifies it: no other provider row (a confirmed match, an id a source gave, an id
 * converted from another scheme, or the id in the folder name), no media manager or media server
 * row of an enabled connection, and no TMDB, TheTVDB, or IMDb id of the title's own, which an NFO
 * file, the folder name, an app, a media server, or a confirmed match gives. A title nothing matched
 * at all is written as before, from its folder and its files.
 *
 * A person confirms a search match by confirming the same provider ID in the Metadata Matches
 * dialog or in Search Match, which records it in `metadataprovider_title_choices`. That choice lifts
 * the hold of that provider at the click, so the Files on Disk panel and the dialog agree at once,
 * and a Get Latest that is queued, fails, or never runs holds nothing back again. The search row
 * stays a search row until that fetch writes it as the person's match, so until then it identifies
 * the title to no other provider: a title another provider still holds by an unconfirmed search
 * match stays held by that provider. A confirmed choice of another ID lifts nothing, because the
 * row then holds a record the person did not confirm, and Clear Decision brings the hold back.
 *
 * A file writer that takes a provider's data row by row, such as a provider's image, reads only the
 * rows {@see rowFeedsFilesSql()} allows, so a title identified by one provider never writes the
 * image another provider gives through a search match. See docs/METADATA_PROVIDERS.md "What a
 * search match may give".
 *
 * Every argument is a code-built SQL expression.
 */
final class SearchMatchHold
{
    private function __construct() {}

    /**
     * The provider types, `metadataprovider_titles.service`, whose search match holds the title
     * `$titleIdExpr` names back, one row each, or no row when the title's files may be written.
     */
    public static function heldServicesSql(string $titleIdExpr): string
    {
        $search = "'" . MetadataProviderMatchKind::Search->value . "'";

        return 'SELECT DISTINCT _shp.service FROM metadataprovider_titles _shp'
            . ' WHERE _shp.media_title_id = ' . $titleIdExpr . ' AND _shp.match_kind = ' . $search
            . ' AND NOT ' . self::confirmedSql('_shp')
            . ' AND ' . ConnectionInUseSql::predicate('_shp.connection_id')
            . ' AND ' . self::nothingElseIdentifiesSql($titleIdExpr, $search);
    }

    /**
     * Whether the title `$titleIdExpr` names is held back, as a condition.
     */
    public static function isHeldSql(string $titleIdExpr): string
    {
        return 'EXISTS (' . self::heldServicesSql($titleIdExpr) . ')';
    }

    /**
     * Whether the `metadataprovider_titles` row `$alias` names may give a file its data: it is no
     * search match, or a person confirmed its provider ID. A provider's image, episode title, or
     * other value a file writer reads row by row passes this test.
     */
    public static function rowFeedsFilesSql(string $alias): string
    {
        return '(' . $alias . ".match_kind <> '" . MetadataProviderMatchKind::Search->value . "' OR " . self::confirmedSql($alias) . ')';
    }

    /**
     * Whether a person confirmed the provider ID the `metadataprovider_titles` row `$alias` holds,
     * for its title and provider, as a condition.
     */
    private static function confirmedSql(string $alias): string
    {
        return 'EXISTS (SELECT 1 FROM metadataprovider_title_choices _shc WHERE _shc.media_title_id = ' . $alias . '.media_title_id'
            . ' AND _shc.service = ' . $alias . '.service AND _shc.provider_id = ' . $alias . '.provider_id AND _shc.confirmed_at IS NOT NULL)';
    }

    private static function nothingElseIdentifiesSql(string $titleIdExpr, string $search): string
    {
        return 'NOT EXISTS (SELECT 1 FROM metadataprovider_titles _shk WHERE _shk.media_title_id = ' . $titleIdExpr
            . ' AND _shk.match_kind <> ' . $search . ' AND ' . ConnectionInUseSql::predicate('_shk.connection_id') . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM mediamanager_titles _shm WHERE _shm.media_title_id = ' . $titleIdExpr
            . ' AND ' . ConnectionInUseSql::predicate('_shm.connection_id') . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM mediaserver_titles _shs WHERE _shs.media_title_id = ' . $titleIdExpr
            . ' AND ' . ConnectionInUseSql::predicate('_shs.connection_id') . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM media_titles _sht WHERE _sht.id = ' . $titleIdExpr
            . ' AND (_sht.tmdb_id IS NOT NULL OR _sht.tvdb_id IS NOT NULL OR _sht.imdb_id IS NOT NULL))';
    }
}
