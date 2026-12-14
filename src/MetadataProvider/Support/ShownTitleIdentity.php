<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Connections\Registry\ConnectionRole;
use App\MediaTable\Fields\TitleDetailFields;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The one rule for the year and the release date a person sees on a title and for the IDs a
 * search finds it by, as scalar SQL every page, filter, sort, chart, and search reads.
 *
 * A title's own year, release date, and IDs, the columns the merge writes, come from an app, a
 * media server, an NFO file, the folder name, or a provider match a person confirmed. A match
 * TMDB or TheTVDB found by searching the title's name gives the title none of them, so that an
 * unconfirmed guess never reaches a rename, a `.plexmatch` file, an NFO file, a tag sync, or a
 * send to an app. Those keep reading the title's own columns. What a person sees still shows the
 * provider's year and date where the title has none of its own, and a search by a TMDB, TheTVDB,
 * or IMDb ID finds the title by its provider's IDs too, because the year, the date, and the IDs
 * are what the provider holds even before a person confirms the match.
 *
 * A provider's row of a title is the one {@see MetadataProviderWinningRow} picks, and the
 * providers are read in their catalog order, TheTVDB before TMDB, as the merge completes an order
 * that leaves them out. See docs/METADATA_PROVIDERS.md "The year, date, and IDs a person sees".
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
     * The release date a person sees on the title `$titleIdExpr` names: `$storedDateExpr`, the
     * title's own date, else a provider's, {@see providerDateSql()}, or NULL. `$storedYearExpr` is
     * the title's own year.
     *
     * IFNULL reads the title's own date first and asks no provider for a title that has one, so a
     * library whose titles hold their own dates pays what a read of the stored date costs, which is
     * what a sort or a filter over every file is. The merge stores no empty date, so an empty string
     * needs no test of its own, and a test for it made a sort of every file on a large library slower.
     */
    public static function dateSql(string $titleIdExpr, string $storedDateExpr, string $storedYearExpr): string
    {
        return 'IFNULL(' . $storedDateExpr . ', ' . self::providerDateSql($titleIdExpr, $storedYearExpr) . ')';
    }

    /**
     * The release date a provider gives the title `$titleIdExpr` names, which has no date of its own,
     * or NULL. `$storedYearExpr` is the title's own year.
     *
     * The providers are read in the order {@see yearSql()} reads them, and a provider gives its date
     * only beside a year that is the year the title shows, so the date and the year a person sees
     * never come from two providers and never disagree. A title with no year of its own shows the
     * year of the first provider whose row holds one, and that provider alone answers for the date:
     * its subquery gives its date, or an empty string where it holds none, which COALESCE stops at
     * and the outer NULLIF turns back into NULL. A title with a year of its own takes the date of
     * the first provider whose year is that year. A provider with no year, or another year, gives
     * NULL, so the next one answers.
     */
    public static function providerDateSql(string $titleIdExpr, string $storedYearExpr): string
    {
        $values = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $values[] = '(SELECT CASE WHEN _std.year IS NULL THEN NULL WHEN ' . $storedYearExpr . ' IS NULL OR _std.year = ' . $storedYearExpr
                . " THEN COALESCE(_std.release_date, '') END FROM metadataprovider_titles _std WHERE _std.id = "
                . MetadataProviderWinningRow::titleIdSubquery($titleIdExpr, $type) . ')';
        }

        return "NULLIF(COALESCE(" . implode(', ', $values) . "), '')";
    }

    /**
     * The release date a person sees on the title the table alias `$alias` names, a row of
     * `media_titles`, read from `$storedDateExpr`, its details row's date, which defaults to the
     * alias {@see TitleDetailFields::sideAlias()} gives the details row beside `$alias`. The statement
     * joins that row.
     */
    public static function titleDateSql(string $alias = 'mt', ?string $storedDateExpr = null): string
    {
        return self::dateSql($alias . '.id', $storedDateExpr ?? TitleDetailFields::sideAlias($alias) . '.release_date', $alias . '.release_year');
    }

    /**
     * The release date a person sees on the title whose details row `$detailsExpr` names, a table
     * alias or the quoted name of `media_title_details`, in a statement that reads that table with no
     * `media_titles` beside it, such as a filter's list of values.
     */
    public static function detailsDateSql(string $detailsExpr): string
    {
        return 'IFNULL(' . $detailsExpr . '.release_date, ' . self::detailsProviderDateSql($detailsExpr) . ')';
    }

    /**
     * {@see providerDateSql()} of the title whose details row `$detailsExpr` names, for a test that
     * reads the title's own date apart, such as a filter that compares the stored date first.
     */
    public static function detailsProviderDateSql(string $detailsExpr): string
    {
        $titleId = $detailsExpr . '.media_title_id';

        return self::providerDateSql($titleId, '(SELECT _sdy.release_year FROM media_titles _sdy WHERE _sdy.id = ' . $titleId . ')');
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
