<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Connections\Registry\ConnectionRole;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The one rule for the year a person sees on a title and for the IDs a search finds it by, as
 * scalar SQL every page, filter, sort, chart, and search reads.
 *
 * A title's own year and IDs, the `media_titles` columns the merge writes, come from an app, a
 * media server, an NFO file, the folder name, or a provider match a person confirmed. A match
 * TMDB or TheTVDB found by searching the title's name gives the title none of them, so that an
 * unconfirmed guess never reaches a rename, a `.plexmatch` file, an NFO file, a tag sync, or a
 * send to an app. Those keep reading the title's own columns. What a person sees still shows the
 * provider's year where the title has none of its own, and a search by a TMDB, TheTVDB, or IMDb ID
 * finds the title by its provider's IDs too, because the year and the IDs are what the provider
 * holds even before a person confirms the match.
 *
 * A provider's row of a title is the one {@see MetadataProviderWinningRow} picks, and the
 * providers are read in their catalog order, TheTVDB before TMDB, as the merge completes an order
 * that leaves them out. See docs/METADATA_PROVIDERS.md "The year and IDs a person sees".
 *
 * Every argument is a code-built SQL expression.
 */
final class ShownTitleIdentity
{
    private function __construct() {}

    /**
     * The year a person sees on the title `$titleIdExpr` names: `$storedYearExpr`, the title's own
     * year, else the year of the first provider's winning row that holds one, or NULL. The
     * provider rows are read only for a title with no year of its own, because COALESCE stops at
     * the first value. The CAST gives the value the integer affinity of the column, so a filter
     * that binds the year as text, such as `'2023'`, compares it as the number the column would.
     */
    public static function yearSql(string $titleIdExpr, string $storedYearExpr): string
    {
        $values = [$storedYearExpr];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $values[] = '(SELECT _sty.year FROM metadataprovider_titles _sty WHERE _sty.id = '
                . MetadataProviderWinningRow::titleIdSubquery($titleIdExpr, $type) . ')';
        }

        return 'CAST(COALESCE(' . implode(', ', $values) . ') AS INTEGER)';
    }

    /**
     * The year a person sees on the title the table alias `$alias` names, a row of `media_titles`.
     */
    public static function titleYearSql(string $alias = 'mt'): string
    {
        return self::yearSql($alias . '.id', $alias . '.release_year');
    }

    /**
     * The ids of the titles whose winning provider row holds `$valueExpr` as its id in `$scheme`,
     * a set that names no outer column, so SQLite reads it once a statement through the provider
     * table's index on that id. `$valueExpr` is a bound value of the column's type: an integer for
     * TMDB and TheTVDB, the `tt` form for IMDb.
     */
    public static function providerTitleIdsSql(ExternalIdScheme $scheme, string $valueExpr): string
    {
        $column = '_sti.' . $scheme->value . '_id';

        return 'SELECT _sti.media_title_id FROM metadataprovider_titles _sti WHERE ' . $column . ' = ' . $valueExpr
            . ' AND _sti.id = ' . MetadataProviderWinningRow::rowIdSql('_sti.media_title_id', '_sti.service');
    }

    /**
     * Whether the title the table alias `$alias` names, a row of `media_titles`, has `$valueExpr`
     * as its id in `$scheme`: its own id, or its winning provider row's.
     */
    public static function idMatchSql(ExternalIdScheme $scheme, string $valueExpr, string $alias = 'mt'): string
    {
        return '(' . $alias . '.' . $scheme->value . '_id = ' . $valueExpr
            . ' OR ' . $alias . '.id IN (' . self::providerTitleIdsSql($scheme, $valueExpr) . '))';
    }
}
