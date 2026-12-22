<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\Json;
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
 * providers are read in the order the Year field has in Metadata Priority: its own order, else the
 * main order, each completed as the merge completes an order that leaves a provider out, so TheTVDB
 * comes before TMDB until a person puts TMDB first. A provider the Year field does not use gives no
 * year. The order is read from the stored settings by the statement itself, so a saved change shows
 * on the next page, and a count kept of a filter by Year is dropped, because the statement that
 * counted names the settings it read. A statement that is run many times for one page, as the Folder
 * view's is for each folder, holds only the saved order instead: the page reads that order once with
 * {@see savedOrderSql()} and puts it in place with {@see inSavedOrder()}.
 * See docs/METADATA_PROVIDERS.md "The year, date, and IDs a person sees".
 *
 * Every argument is a code-built SQL expression.
 */
final class ShownTitleIdentity
{
    /** The setting that holds a field's own order in Metadata Priority, by field. */
    private const string FIELD_ORDERS = 'metadata.field_precedence';

    /** The setting that holds the main order of Metadata Priority. */
    private const string MAIN_ORDER = 'metadata.source_precedence';

    /** The key the Year field has in {@see FIELD_ORDERS}. */
    private const string YEAR_FIELD = 'release_year';

    /** Parts a field's stored order in two. The field does not read the sources after it. */
    private const string UNUSED_MARK = '-';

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
        $provided = self::inYearOrder(static fn(string $type): string => '(SELECT _sty.year FROM metadataprovider_titles _sty WHERE _sty.id = '
            . MetadataProviderWinningRow::titleIdSubquery($titleIdExpr, $type) . ')');

        return 'CAST(COALESCE(' . $storedYearExpr . ', ' . $provided . ') AS INTEGER)';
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
        $provided = self::inYearOrder(static fn(string $type): string => '(SELECT CASE WHEN _std.year IS NULL THEN NULL WHEN ' . $storedYearExpr
            . ' IS NULL OR _std.year = ' . $storedYearExpr . " THEN COALESCE(_std.release_date, '') END FROM metadataprovider_titles _std WHERE _std.id = "
            . MetadataProviderWinningRow::titleIdSubquery($titleIdExpr, $type) . ')');

        return "NULLIF(" . $provided . ", '')";
    }

    /**
     * The first value `$valueOf` gives of the providers in the Year field's order, leaving out a
     * provider the field does not use, or NULL.
     *
     * One subquery that names no outer column reads the order once for the statement and says which
     * providers the field uses and in what order, as the number of one of {@see sequences()}. Each
     * row then reads only the values of that sequence, first to last, as COALESCE stops at the first
     * value.
     *
     * @param \Closure(string): string $valueOf The value of one provider type, a scalar SQL expression.
     */
    private static function inYearOrder(\Closure $valueOf): string
    {
        $reads = '';
        foreach (self::sequences(ConnectionRole::MetadataProvider->types()) as $number => $sequence) {
            $reads .= self::armStart($number) . match (count($sequence)) {
                0 => 'NULL',
                1 => $valueOf($sequence[0]),
                default => 'COALESCE(' . implode(', ', array_map($valueOf, $sequence)) . ')',
            };
        }

        return '(CASE ' . self::orderNumberSql() . $reads . ' END)';
    }

    /**
     * The saved order, as the number of one of {@see sequences()}, for a page that reads it once
     * before it builds a statement for {@see inSavedOrder()}. It gives one row, whose column is
     * `year_order`. It is the expression every other statement reads the order through, so the two
     * never disagree.
     */
    public static function savedOrderSql(): string
    {
        return 'SELECT ' . self::orderNumberSql() . ' AS year_order';
    }

    /** Whether `$sql` holds a year or a date that reads the providers' order from the settings. */
    public static function readsYearOrder(string $sql): bool
    {
        return str_contains($sql, '(CASE ' . self::orderNumberSql());
    }

    /**
     * `$sql` with each year and date of this class reading the providers in the order numbered
     * `$order` alone, which is what {@see savedOrderSql()} just gave. The statement then holds
     * neither the other orders nor a read of the settings, so nothing may keep it, or a count of
     * it, past the request that read the order.
     */
    public static function inSavedOrder(string $sql, int $order): string
    {
        $head = '(CASE ' . self::orderNumberSql();
        $last = count(self::sequences(ConnectionRole::MetadataProvider->types())) - 1;
        // The last sequence is the empty one, so its arm is NULL and ends every such expression.
        $tail = self::armStart($last) . 'NULL END)';
        $offset = 0;
        while (($start = strpos($sql, $head, $offset)) !== false) {
            $end = strpos($sql, $tail, $start);
            if ($end === false) {
                break;
            }
            $value = 'NULL';
            if ($order >= 0 && $order < $last) {
                $from = (int) strpos($sql, self::armStart($order), $start) + strlen(self::armStart($order));
                $value = substr($sql, $from, (int) strpos($sql, self::armStart($order + 1), $from) - $from);
            }
            $sql = substr($sql, 0, $start) . '(' . $value . ')' . substr($sql, $end + strlen($tail));
            $offset = $start + strlen($value) + 2;
        }

        return $sql;
    }

    /** What stands before the value of the sequence numbered `$number` in {@see inYearOrder()}. */
    private static function armStart(int $number): string
    {
        return ' WHEN ' . $number . ' THEN ';
    }

    /**
     * The number of the sequence of {@see sequences()} the Year field reads now, as a subquery that
     * names no outer column.
     */
    private static function orderNumberSql(): string
    {
        $types = ConnectionRole::MetadataProvider->types();
        $rank = static fn(string $type): string => ConnectionInUseSql::providerTypeRank("'" . $type . "'", '_syo.o');
        $mark = "instr(_syo.o, '\"" . self::UNUSED_MARK . "\"')";
        $used = static fn(string $type): string => '(' . $mark . ' = 0 OR ' . $rank($type) . ' < 100 * ' . $mark . ')';
        $choices = [];
        foreach (self::sequences($types) as $number => $sequence) {
            $conditions = [];
            foreach ($types as $type) {
                $conditions[] = in_array($type, $sequence, true) ? $used($type) : 'NOT ' . $used($type);
            }
            for ($at = 1; $at < count($sequence); $at++) {
                $conditions[] = $rank($sequence[$at - 1]) . ' < ' . $rank($sequence[$at]);
            }
            $choices[] = 'WHEN ' . implode(' AND ', $conditions) . ' THEN ' . $number;
        }

        // A setting no rule reads, which no saved order holds, reads the providers in the catalog's order.
        return '(SELECT CASE ' . implode(' ', $choices) . ' ELSE 0 END FROM (SELECT ' . self::yearOrderSql() . ' AS o) _syo)';
    }

    /**
     * Every sequence of distinct provider types, the catalog's whole order first and the empty one
     * last, which are the orders the Year field can read the providers in.
     *
     * @param list<string> $types
     * @return list<list<string>>
     */
    private static function sequences(array $types): array
    {
        $sequences = self::orderings($types);
        usort($sequences, static fn(array $a, array $b): int => count($b) <=> count($a));

        return [...$sequences, []];
    }

    /**
     * Every sequence of one or more distinct types of `$types`, each led by a type in the order of
     * `$types`, a shorter one before the longer ones it starts.
     *
     * @param list<string> $types
     * @return list<list<string>>
     */
    private static function orderings(array $types): array
    {
        $orderings = [];
        foreach ($types as $index => $type) {
            $rest = $types;
            unset($rest[$index]);
            $orderings[] = [$type];
            foreach (self::orderings(array_values($rest)) as $after) {
                $orderings[] = [$type, ...$after];
            }
        }

        return $orderings;
    }

    /**
     * The Year field's stored order as the text of a JSON list: its own order in Metadata Priority,
     * else the main order, else the main order the app ships, or an empty string. A field's own order
     * lives in a map of every field that has one, and the field follows the main order while the map
     * names it nothing. Both settings are read by subqueries that name no outer column.
     */
    private static function yearOrderSql(): string
    {
        $setting = static fn(string $key, string $alias): string => '(SELECT ' . $alias . '.setting_value FROM app_settings ' . $alias
            . ' WHERE ' . $alias . ".setting_key = '" . $key . "' AND " . $alias . '.deleted_at IS NULL)';
        $fields = $setting(self::FIELD_ORDERS, '_syf');
        $own = 'CASE WHEN json_valid(' . $fields . ") THEN json_extract(" . $fields . ", '$." . self::YEAR_FIELD . "') END";
        $shippedFields = Json::decodeArrayOrEmpty(SettingsRegistry::defaultFor(self::FIELD_ORDERS));
        $shippedOwn = isset($shippedFields[self::YEAR_FIELD]) ? (Json::encodeValue($shippedFields[self::YEAR_FIELD]) ?? '') : '';
        $fieldOrder = 'CASE WHEN ' . $fields . ' IS NULL THEN ' . self::literal($shippedOwn === '' ? null : $shippedOwn) . ' ELSE ' . $own . ' END';

        return 'COALESCE(' . $fieldOrder . ', ' . $setting(self::MAIN_ORDER, '_sym') . ', ' . self::literal(SettingsRegistry::defaultFor(self::MAIN_ORDER)) . ", '')";
    }

    /** A setting's shipped text as an SQL text value written in hexadecimal, so no character of it needs escaping, or NULL. */
    private static function literal(?string $text): string
    {
        return $text === null ? 'NULL' : "CAST(X'" . bin2hex($text) . "' AS TEXT)";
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
     * The id in `$scheme` a person sees on the title `$titleIdExpr` names: the id a confirmed provider
     * row stands on, else `$storedExpr`, the title's own id, as
     * {@see MetadataProviderWinningRow::shownIdSql()} reads them, else the id of the provider row a
     * search found that stands on an id of `$scheme`, so a title TheTVDB found by its name shows that
     * TheTVDB ID, as it shows that provider's year. The search match's id stays out of the title's own
     * columns, so nothing a person did not confirm reaches a rename or an app.
     */
    public static function idSql(ExternalIdScheme $scheme, string $titleIdExpr, string $storedExpr): string
    {
        $column = '_smi."' . $scheme->value . '_id"';

        return 'COALESCE(' . MetadataProviderWinningRow::shownIdSql($scheme, $titleIdExpr, $storedExpr)
            . ', (SELECT ' . $column . ' FROM metadataprovider_titles _smi WHERE _smi.media_title_id = ' . $titleIdExpr
            . ' AND CAST(' . $column . ' AS TEXT) = _smi.provider_id AND _smi.fetched = 1 AND _smi.failed_at IS NULL AND '
            . MetadataProviderWinningRow::connectionIsOn('_smi.connection_id') . ' ORDER BY _smi.connection_id LIMIT 1))';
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
