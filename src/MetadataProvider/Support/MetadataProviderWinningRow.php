<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Connections\Registry\ConnectionInUseSql;
use App\MediaManager\MediaManagerWinningRow;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The one rule that picks a metadata provider's row of a title, and the scalar subqueries that apply
 * it, so the merge, the media table, its filters, the field comparisons, and every other read take
 * the same row.
 *
 * A provider's row of a title comes from its lowest connection that is on and not deleted, so a
 * lower connection that is turned off, deleted, or missing from config.json leaves the title to the
 * next connection of that provider. When no connection of the provider is on, the provider gives
 * the title nothing. A season or an episode is read from the lowest such connection that holds
 * episodes, as the merge joins them. An episode joins through the episode map, where `joined` is 1,
 * and a season by number where the map marked it. Each form is an indexed lookup, and the list of
 * connections that are on is read once per statement, so a filter over the library costs a few
 * seeks per row.
 *
 * A read that picks a provider's row another way, such as by the lowest `connection_id` in its own
 * SQL or the first row of a list in PHP, names {@see connectionIsOn()} in the same statement, which
 * `ProviderRowPicksFollowOneRuleTest` checks over the whole of `src/`.
 * See docs/METADATA_PROVIDERS.md "Which connection's row counts".
 *
 * Every argument is a code-built SQL expression, and a provider type is inlined through
 * {@see MetadataProviderColumnGroups::sqlLiteral()}.
 */
final class MetadataProviderWinningRow
{
    /**
     * Whether the connection `$connectionIdExpr` names is on and not deleted, the condition every
     * pick of a provider's row applies. The list of such connections is a subquery that names no
     * outer column, so SQLite reads it once per statement, and the unary plus keeps the index of
     * the table the expression belongs to on its own columns.
     */
    public static function connectionIsOn(string $connectionIdExpr): string
    {
        return ConnectionInUseSql::predicate($connectionIdExpr);
    }

    /**
     * The id of the title's row of the provider type `$serviceExpr` names, from its lowest connection
     * that is on, or NULL when no such connection holds one.
     */
    public static function rowIdSql(string $titleIdExpr, string $serviceExpr): string
    {
        return '(SELECT _mpw.id FROM metadataprovider_titles _mpw WHERE _mpw.media_title_id = ' . $titleIdExpr
            . ' AND _mpw.service = ' . $serviceExpr . ' AND ' . self::connectionIsOn('_mpw.connection_id')
            . ' ORDER BY _mpw.connection_id, _mpw.id LIMIT 1)';
    }

    /**
     * The id of the title's row of the provider type `$serviceExpr` names that its seasons and
     * episodes are read from: the lowest connection that is on and holds episodes, or NULL.
     */
    public static function episodesRowIdSql(string $titleIdExpr, string $serviceExpr): string
    {
        return '(SELECT _mpw.id FROM metadataprovider_titles _mpw WHERE _mpw.media_title_id = ' . $titleIdExpr
            . ' AND _mpw.service = ' . $serviceExpr . ' AND _mpw.episodes_fetched = 1 AND ' . self::connectionIsOn('_mpw.connection_id')
            . ' ORDER BY _mpw.connection_id, _mpw.id LIMIT 1)';
    }

    /**
     * The id of the row that holds episodes, as {@see episodesRowIdSql()} picks it, or where no
     * connection that is on holds episodes, the row {@see rowIdSql()} picks. A page that says why a
     * series has no episodes reads this one.
     */
    public static function episodesFirstRowIdSql(string $titleIdExpr, string $serviceExpr): string
    {
        return '(SELECT _mpw.id FROM metadataprovider_titles _mpw WHERE _mpw.media_title_id = ' . $titleIdExpr
            . ' AND _mpw.service = ' . $serviceExpr . ' AND ' . self::connectionIsOn('_mpw.connection_id')
            . ' ORDER BY _mpw.episodes_fetched = 0, _mpw.connection_id, _mpw.id LIMIT 1)';
    }

    /** The id of the title's winning row of `$type`. */
    public static function titleIdSubquery(string $titleIdExpr, string $type): string
    {
        return self::rowIdSql($titleIdExpr, MetadataProviderColumnGroups::sqlLiteral($type));
    }

    /** One column of the title's winning row of `$type`. `$column` is a catalog column name. */
    public static function titleColumnSubquery(string $column, string $titleIdExpr, string $type): string
    {
        return '(SELECT _mpc."' . $column . '" FROM metadataprovider_titles _mpc WHERE _mpc.id = '
            . self::titleIdSubquery($titleIdExpr, $type) . ')';
    }

    /**
     * The title's id in `$scheme` as the ID columns and links show it. A provider row that stands
     * on an id of that scheme wins when a person confirmed it or its links confirm the media
     * manager's ids, and `$storedExpr`, the manager's id the merge stored, answers otherwise.
     * See docs/METADATA_PROVIDERS.md "Which ID wins".
     */
    public static function shownIdSql(ExternalIdScheme $scheme, string $titleIdExpr, string $storedExpr): string
    {
        $column = '_mps."' . $scheme->value . '_id"';

        return 'COALESCE((SELECT ' . $column . ' FROM metadataprovider_titles _mps WHERE _mps.media_title_id = ' . $titleIdExpr
            . ' AND CAST(' . $column . ' AS TEXT) = _mps.provider_id AND _mps.fetched = 1 AND _mps.failed_at IS NULL'
            . " AND (_mps.match_kind = 'user' OR EXISTS (SELECT 1 FROM mediamanager_titles _mpm WHERE _mpm.id = " . MediaManagerWinningRow::titleWinningIdSubquery($titleIdExpr)
            . ' AND (_mpm.tvdb_id = _mps.tvdb_id OR _mpm.tmdb_id = _mps.tmdb_id OR lower(_mpm.imdb_id) = lower(_mps.imdb_id))))'
            . ' AND ' . self::connectionIsOn('_mps.connection_id') . ' ORDER BY _mps.connection_id LIMIT 1), ' . $storedExpr . ')';
    }

    /**
     * Whether the title has an answered row of `$type` from a connection that is on, the
     * provider's "linked". A row whose fetch never answered names an id the provider does not
     * hold, and a row of a connection that is off gives the title nothing.
     */
    public static function linkedExists(string $titleIdExpr, string $type): string
    {
        return 'EXISTS (SELECT 1 FROM metadataprovider_titles _mpl WHERE _mpl.media_title_id = ' . $titleIdExpr
            . ' AND _mpl.service = ' . MetadataProviderColumnGroups::sqlLiteral($type) . ' AND _mpl.fetched = 1 AND '
            . self::connectionIsOn('_mpl.connection_id') . ')';
    }

    /**
     * Whether a title is in one match state of a provider type, a value of
     * {@see MetadataProviderColumnGroups::matchStateLabels()}, or false for any other value.
     * Review and Not Found read the matcher's last attempt, and only a title with no row. Not on
     * Provider reads a person's mark, and only a title with no row too, because the mark and every
     * pass drop the title's row, so a title that holds one again was marked under a folder name it
     * no longer has, which ends the mark.
     */
    public static function matchStateSql(string $titleIdExpr, string $type, string $state): string
    {
        $literal = MetadataProviderColumnGroups::sqlLiteral($type);
        $attempt = static fn(string $value): string => 'NOT ' . self::linkedExists($titleIdExpr, $type)
            . ' AND EXISTS (SELECT 1 FROM "runtime"."metadataprovider_match_attempts" _mpa'
            . ' JOIN connections _mpc ON _mpc.id = _mpa.connection_id AND _mpc.type = ' . $literal
            . ' WHERE _mpa.media_title_id = ' . $titleIdExpr . " AND _mpa.state = '" . $value . "')";

        return match ($state) {
            'matched'         => self::linkedExists($titleIdExpr, $type),
            'review'          => '(' . $attempt('review') . ')',
            'not_found'       => '(' . $attempt('not_found') . ')',
            'not_on_provider' => '(NOT ' . self::linkedExists($titleIdExpr, $type)
                . ' AND EXISTS (SELECT 1 FROM metadataprovider_title_choices _mpn WHERE _mpn.media_title_id = ' . $titleIdExpr
                . ' AND _mpn.service = ' . $literal . ' AND _mpn.not_on_provider_at IS NOT NULL))',
            default           => '0',
        };
    }

    /** The id of the title's season of `$type` numbered `$seasonExpr` whose episodes the files are, or NULL. */
    public static function volumeIdSubquery(string $titleIdExpr, string $seasonExpr, string $type): string
    {
        return '(SELECT _mpx.id FROM metadataprovider_volumes _mpx WHERE _mpx.media_title_id = ' . $titleIdExpr
            . ' AND _mpx.connection_id = ' . self::episodesConnection($titleIdExpr, $type)
            . ' AND _mpx.season_number = ' . $seasonExpr . ' AND _mpx.joined = 1)';
    }

    /** The id of the episode of `$type` the map joins to the entry, the first of several, or NULL. */
    public static function entryIdSubquery(string $titleIdExpr, string $entryIdExpr, string $type): string
    {
        return '(SELECT _mpx.id FROM metadataprovider_entry_matches _mpj CROSS JOIN metadataprovider_entries _mpx'
            . ' ON _mpx.media_title_id = ' . $titleIdExpr . ' AND _mpx.connection_id = ' . self::episodesConnection($titleIdExpr, $type)
            . ' AND _mpx.provider_id = _mpj.provider_id'
            . ' WHERE _mpj.media_entry_id = ' . $entryIdExpr . ' AND _mpj.service = ' . MetadataProviderColumnGroups::sqlLiteral($type)
            . ' AND _mpj.joined = 1 ORDER BY _mpx.season_number, _mpx.episode_number, _mpx.position LIMIT 1)';
    }

    /** The id of the entry's row of the episode map for `$type`, or NULL. */
    public static function matchIdSubquery(string $entryIdExpr, string $type): string
    {
        return '(SELECT _mpm.id FROM metadataprovider_entry_matches _mpm WHERE _mpm.media_entry_id = ' . $entryIdExpr
            . ' AND _mpm.service = ' . MetadataProviderColumnGroups::sqlLiteral($type) . ')';
    }

    /** The connection of the title's winning row of `$type` that holds episodes. */
    private static function episodesConnection(string $titleIdExpr, string $type): string
    {
        return '(SELECT _mpe.connection_id FROM metadataprovider_titles _mpe WHERE _mpe.media_title_id = ' . $titleIdExpr
            . ' AND _mpe.service = ' . MetadataProviderColumnGroups::sqlLiteral($type)
            . ' AND _mpe.episodes_fetched = 1 AND ' . self::connectionIsOn('_mpe.connection_id') . ' ORDER BY _mpe.connection_id, _mpe.id LIMIT 1)';
    }
}
