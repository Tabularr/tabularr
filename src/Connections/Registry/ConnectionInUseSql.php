<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Model\MetadataSource;

/**
 * The SQL condition that a connection is in use: turned on, and not deleted. A connection marked
 * missing is marked deleted, so it is not in use either.
 *
 * A second condition, that Tabularr can ask the connection, adds that it holds an API key, which
 * {@see canBeAskedRow()} gives. It is a condition of its own rather than part of "in use", because
 * the rows a connection in use stored stay true without a key, while a call to it fails, so a
 * read of stored rows asks {@see predicate()} or {@see row()} and only the work that calls the
 * service, such as a media manager's library binding, asks {@see canBeAskedRow()}. Nothing outside
 * this class and the migration steps spells either condition, which
 * `ConnectionInUseMustUseAuthorityRule` enforces.
 *
 * The merge of a title's values, a filter's suggested values, a column's population, and a title's
 * people read a source's rows only from connections in use, so a connection that is turned off
 * keeps its rows and gives a title nothing until it is turned on again. Every such read builds its
 * condition here, and a metadata provider's winning row applies it through
 * {@see \App\MetadataProvider\Support\MetadataProviderWinningRow::connectionIsOn()}.
 */
final class ConnectionInUseSql
{
    /**
     * The ids of the connections in use, as a subquery, for SQL a constant holds, where
     * {@see predicate()} cannot be called. The condition it serves is `+<expr> IN ` and this.
     */
    public const string IN_USE_IDS = '(SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL)';

    /**
     * Whether the connection `$connectionIdExpr` names is in use. The list of connections in use is
     * a subquery that names no outer column, so SQLite reads it once per statement, and the unary
     * plus keeps the index of the table the expression belongs to on its own columns.
     *
     * `$connectionIdExpr` is a code-built SQL expression, never a value.
     */
    public static function predicate(string $connectionIdExpr): string
    {
        return '+' . $connectionIdExpr . ' IN ' . self::IN_USE_IDS;
    }

    /**
     * Whether the `connections` row `$alias` names is in use, for SQL that reads the row itself,
     * such as a join of `connections`. `$alias` is the row's alias, or the table name where the
     * statement gives it none.
     */
    public static function row(string $alias): string
    {
        return '(' . $alias . '.enabled = 1 AND ' . $alias . '.deleted_at IS NULL)';
    }

    /**
     * Whether Tabularr can ask the connection the `connections` row `$alias` names: it is in use
     * and holds an API key.
     */
    public static function canBeAskedRow(string $alias): string
    {
        return '(' . self::row($alias) . ' AND ' . $alias . ".api_key <> '')";
    }

    /** A regular expression that matches {@see predicate()} over `$connectionIdExpr`, for code that finds the condition in built SQL. */
    public static function predicatePattern(string $connectionIdExpr, string $delimiter = '/'): string
    {
        return preg_quote(self::predicate($connectionIdExpr), $delimiter);
    }

    /** The setting that ranks the metadata sources, which {@see providerTypeRank()} reads the providers' order from. */
    private const string PRECEDENCE_KEY = 'metadata.source_precedence';

    /** The rank of a provider type that `metadata.source_precedence` does not name, after every one it names. */
    private const int UNLISTED_RANK = 1000000;

    /**
     * Whether a title's credit counts, for a read of one title or of one page of titles. A credit no
     * metadata provider wrote, which a media server, a music tag, or an NFO file gave, counts when no
     * media server wrote it or a server connection in use wrote it. A credit a provider connection
     * wrote counts when that connection is the title's main provider and the title holds no credit of
     * a media server in use, because a media server outranks a provider, so a title whose Plex is off
     * shows the provider's cast that is stored beside the Plex cast, and shows the Plex cast again
     * once that Plex is on. A Plex credit that names no server counts as one of a server in use.
     * `$alias` is the alias of a `media_title_people` row.
     *
     * The title's main provider is the provider connection in use that comes first in the title's
     * order: the source a person chose to go first for the title, then the providers in Metadata
     * Priority, `metadata.source_precedence`, and then the lowest connection of a provider. TheTVDB's
     * cast and TMDB's cast are stored side by side, so the title shows one of them whole rather than
     * both mixed, the cast of the provider whose name and poster the title shows. A title whose main
     * provider has no cast shows the cast of the next provider in that order that has one, because
     * TheTVDB knows no cast of many films whose cast TMDB knows, and the title would otherwise show
     * nobody while Tabularr holds a cast.
     *
     * Only a provider's credit reads the title's other credits, through two seeks on the partial
     * index `idx_media_title_people_server_credit`, one for a credit that names no server and one
     * for each server in use, and a seek of the title's credits for each provider connection in use.
     * A read over the whole library calls {@see creditCountsAcrossTitles()} instead, because a seek
     * for each provider credit there takes about three times as long as the list that form reads once.
     */
    public static function creditCounts(string $alias): string
    {
        $probe = 'SELECT 1 FROM media_title_people _ccs WHERE _ccs.media_title_id = ' . $alias . '.media_title_id'
            . ' AND _ccs.provider_connection_id IS NULL AND _ccs.server_connection_id';

        return self::providerOrServerCredit(
            $alias,
            'NOT EXISTS (' . $probe . ' IS NULL) AND NOT EXISTS (' . $probe . ' IN ' . self::IN_USE_IDS . ')',
            $alias . '.provider_connection_id = ' . self::mainProviderOf($alias . '.media_title_id'),
        );
    }

    /**
     * The rule of {@see creditCounts()}, for a read over many titles, such as a filter's suggested
     * values, a column's population, or a filter of the whole library. The titles that hold a credit
     * no provider wrote and that counts are read once for the statement, from the partial index
     * `idx_media_title_people_server_credit` alone, and each provider credit looks its title up in
     * that list. The list reads every such credit, which costs about a tenth of a second on a large
     * library, so a read of one title calls {@see creditCounts()}.
     */
    public static function creditCountsAcrossTitles(string $alias): string
    {
        return self::providerOrServerCredit(
            $alias,
            $alias . '.media_title_id NOT IN (SELECT _cct.media_title_id FROM media_title_people _cct WHERE ' . self::serverCreditCounts('_cct') . ')',
            '(' . $alias . '.media_title_id, ' . $alias . '.provider_connection_id) IN ' . self::mainProvidersOfAllTitles(),
        );
    }

    /**
     * Stands for the rule of {@see creditCounts()} in SQL a constant holds, where it cannot be called.
     * {@see withCreditRule()} puts the rule in its place before the statement runs.
     */
    public const string CREDIT_COUNTS = '{{CREDIT_COUNTS}}';

    /**
     * The statement with the rule at each {@see CREDIT_COUNTS}, for credits of the alias `$alias`, in the
     * form for a read over many titles or in the one for a page of titles.
     */
    public static function withCreditRule(string $sql, string $alias, bool $acrossTitles): string
    {
        return str_contains($sql, self::CREDIT_COUNTS)
            ? str_replace(self::CREDIT_COUNTS, $acrossTitles ? self::creditCountsAcrossTitles($alias) : self::creditCounts($alias), $sql)
            : $sql;
    }

    /**
     * A provider's credit counts when its connection is in use and `$noServerCredit` and
     * `$mainProvider` hold, and any other credit when it names no media server or one in use.
     */
    private static function providerOrServerCredit(string $alias, string $noServerCredit, string $mainProvider): string
    {
        $provider = $alias . '.provider_connection_id';

        return '(CASE WHEN ' . $provider . ' > 0 THEN ' . self::predicate($provider) . ' AND ' . $noServerCredit . ' AND ' . $mainProvider
            . ' ELSE (' . $alias . '.server_connection_id IS NULL OR ' . self::predicate($alias . '.server_connection_id') . ') END)';
    }

    /**
     * The id of the first provider connection in the title's order, as {@see creditCounts()} defines
     * it, that credits the title, or NULL when no provider connection in use credits it. It visits each connection in use and
     * seeks the title's credits for one of that connection's, and the `+` keeps the seek on the
     * title rather than on the index of every credit the connection wrote.
     *
     * The first connection is the least of one number per connection, its place in the order times
     * {@see RANK_SCALE} plus its id, and the id is that number's remainder. It is a `MIN()` rather than
     * an `ORDER BY` with `LIMIT 1`, because SQLite 3.50 and earlier refuse an `ORDER BY` of a subquery
     * that names a column of the statement around it, and the title is such a column. The place is
     * shifted up by one, so a title's first source, which ranks -1, still gives a number of at least
     * zero, whose remainder is the id.
     */
    private static function mainProviderOf(string $titleIdExpr): string
    {
        $place = '(CASE WHEN EXISTS (SELECT 1 FROM media_title_metadata_choices _cpf WHERE _cpf.media_title_id = ' . $titleIdExpr
            . ' AND _cpf.first_source = _cpm.type) THEN -1 ELSE _cpm.type_rank END)';

        return '(SELECT MIN((' . $place . ' + 1) * ' . self::RANK_SCALE . ' + _cpm.connection_id) % ' . self::RANK_SCALE
            . ' FROM ' . self::rankedConnections() . ' _cpm'
            . ' WHERE EXISTS (SELECT 1 FROM media_title_people _cpc WHERE _cpc.media_title_id = ' . $titleIdExpr . ' AND +_cpc.provider_connection_id = _cpm.connection_id))';
    }

    /**
     * The scale that puts a connection's place in a title's order above its id in one number, so
     * the least number is of the first connection, and the lower id breaks a tie. It holds while
     * every connection id is under it, which holds because `connections` issues its ids one at a
     * time from 1 through AUTOINCREMENT, and IdSequenceFloor raises the sequence only to an id
     * already given out, so a billion connections would have to be made first.
     */
    private const int RANK_SCALE = 1000000000;

    /**
     * Every title a provider connection in use credits, with its main provider connection, as a
     * list a row value is looked up in. It reads each provider credit once for the statement, and
     * the bare connection of a `MIN()` is the one of the row that holds the least rank.
     */
    private static function mainProvidersOfAllTitles(): string
    {
        return '(SELECT _cpw.media_title_id, _cpw.connection_id FROM (SELECT _cpt.media_title_id, _cpm.connection_id,'
            . ' MIN((CASE WHEN _cpf.first_source = _cpm.type THEN -1 ELSE _cpm.type_rank END) * ' . self::RANK_SCALE . ' + _cpm.connection_id) AS _cp_rank'
            . ' FROM (SELECT DISTINCT media_title_id, provider_connection_id FROM media_title_people WHERE provider_connection_id > 0) _cpt'
            . ' JOIN ' . self::rankedConnections() . ' _cpm ON _cpm.connection_id = _cpt.provider_connection_id'
            . ' LEFT JOIN media_title_metadata_choices _cpf ON _cpf.media_title_id = _cpt.media_title_id'
            . ' GROUP BY _cpt.media_title_id) _cpw)';
    }

    /**
     * The connections in use, each with its type and the rank of that type among the providers.
     * The saved Metadata Priority is read once, as the one row of `_cpl`, and every lookup of a
     * provider's place reads `_cpl.v`. A read inside each lookup made a statement that holds the
     * rule in several subqueries, such as a person filter, deeper than SQLite 3.45 parses, which
     * refuses it with "parser stack overflow".
     */
    private static function rankedConnections(): string
    {
        return '(SELECT _cpr.id AS connection_id, _cpr.type AS type, ' . self::providerTypeRank('_cpr.type', '_cpl.v') . ' AS type_rank'
            . " FROM connections _cpr CROSS JOIN (SELECT IFNULL((SELECT _cps.setting_value FROM app_settings _cps WHERE _cps.setting_key = '"
            . self::PRECEDENCE_KEY . "' AND _cps.deleted_at IS NULL), '') AS v) _cpl WHERE " . self::row('_cpr') . ')';
    }

    /**
     * The rank of the provider type `$typeExpr` names, lowest first, which is the type's place in
     * the stored Metadata Priority as `MetadataSourcePrecedence::complete()` completes it. A listed
     * type ranks by its place. A type the list lacks, as a list saved before the type was added
     * does, goes right after the last listed source the catalog ranks ahead of it, and last when
     * the list names none of those, and types that land in one place keep the catalog's order. An
     * absent setting names no source, so the provider types rank in the catalog's order, as the
     * shipped order completes them. Another type ranks after every provider type.
     *
     * The place is where the source's quoted name starts in the stored JSON list, which grows with
     * its place in the list, and a quoted name matches only that whole value. It is scaled by 100,
     * so a type the list lacks fits between the source it follows and the next listed one, with its
     * place in the catalog after it. It is read with `instr()` rather than `json_each()`, so the
     * statement reads no virtual table. `$stored` is the stored list, or an empty string when the
     * setting is absent, which {@see rankedConnections()} reads once. A field's own order in
     * Metadata Priority ranks the providers by the same rule, so the year a person sees reads it too,
     * see {@see \App\MetadataProvider\Support\ShownTitleIdentity}.
     */
    public static function providerTypeRank(string $typeExpr, string $stored): string
    {
        $placeOf = static fn(string $source): string => 'instr(' . $stored . ", '\"" . $source . "\"')";
        $catalog = array_map(static fn(MetadataSource $source): string => $source->value, MetadataSource::cases());
        $rank = 'CASE ' . $typeExpr;
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $index = array_search($type, $catalog, true);
            if ($index === false) {
                continue;
            }
            // max() with 0 among its arguments is the scalar maximum, also when one source is ahead.
            $ahead = array_map($placeOf, array_slice($catalog, 0, $index));
            $after = 'COALESCE(NULLIF(max(0, ' . implode(', ', $ahead) . '), 0), length(' . $stored . ') + 1)';
            $rank .= " WHEN '" . $type . "' THEN (CASE WHEN " . $placeOf($type) . ' > 0 THEN 100 * ' . $placeOf($type)
                . ' ELSE 100 * ' . $after . ' + ' . ($index + 1) . ' END)';
        }

        return '(' . $rank . ' ELSE ' . self::UNLISTED_RANK . ' END)';
    }

    /**
     * Whether a credit no metadata provider wrote outranks a provider's cast of its title: it names
     * no media server, or a media server connection in use wrote it. `$alias` is the alias of a
     * `media_title_people` row.
     */
    public static function serverCreditCounts(string $alias): string
    {
        return '(' . $alias . '.provider_connection_id IS NULL AND (' . $alias . '.server_connection_id IS NULL OR '
            . self::predicate($alias . '.server_connection_id') . '))';
    }
}
