<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * The SQL condition that a connection is in use: turned on, and not deleted. A connection missing
 * from config.json is marked deleted, so it is not in use either.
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
     */
    private static function mainProviderOf(string $titleIdExpr): string
    {
        return '(SELECT _cpm.connection_id FROM ' . self::rankedConnections() . ' _cpm'
            . ' WHERE EXISTS (SELECT 1 FROM media_title_people _cpc WHERE _cpc.media_title_id = ' . $titleIdExpr . ' AND +_cpc.provider_connection_id = _cpm.connection_id)'
            . ' ORDER BY (CASE WHEN EXISTS (SELECT 1 FROM media_title_metadata_choices _cpf WHERE _cpf.media_title_id = ' . $titleIdExpr
            . ' AND _cpf.first_source = _cpm.type) THEN -1 ELSE _cpm.type_rank END), _cpm.connection_id LIMIT 1)';
    }

    /**
     * Every title a provider connection in use credits, with its main provider connection, as a
     * list a row value is looked up in. It reads each provider credit once for the statement, and
     * the bare connection of a `MIN()` is the one of the row that holds the least rank.
     */
    private static function mainProvidersOfAllTitles(): string
    {
        return '(SELECT _cpw.media_title_id, _cpw.connection_id FROM (SELECT _cpt.media_title_id, _cpm.connection_id,'
            . ' MIN((CASE WHEN _cpf.first_source = _cpm.type THEN -1 ELSE _cpm.type_rank END) * 1000000000 + _cpm.connection_id) AS _cp_rank'
            . ' FROM (SELECT DISTINCT media_title_id, provider_connection_id FROM media_title_people WHERE provider_connection_id > 0) _cpt'
            . ' JOIN ' . self::rankedConnections() . ' _cpm ON _cpm.connection_id = _cpt.provider_connection_id'
            . ' LEFT JOIN media_title_metadata_choices _cpf ON _cpf.media_title_id = _cpt.media_title_id'
            . ' GROUP BY _cpt.media_title_id) _cpw)';
    }

    /** The connections in use, each with its type and the rank of that type among the providers. */
    private static function rankedConnections(): string
    {
        return '(SELECT _cpr.id AS connection_id, _cpr.type AS type, ' . self::providerTypeRank('_cpr.type') . ' AS type_rank'
            . ' FROM connections _cpr WHERE _cpr.enabled = 1 AND _cpr.deleted_at IS NULL)';
    }

    /**
     * The rank of the provider type `$typeExpr` names, lowest first. It is the type's place in the
     * stored Metadata Priority when that names every provider type, as a saved order does, and the
     * catalog's order of the provider types otherwise, which is the shipped order and the one
     * `MetadataSourcePrecedence` completes a stored list with. Another type ranks after every provider
     * type.
     *
     * The place is where the type's quoted name starts in the stored JSON list, which grows with its
     * place in the list, and a quoted name matches only that whole value. It is read with `instr()`
     * rather than `json_each()`, so the statement reads no virtual table, and the setting is one seek
     * of its key that names no outer column, which SQLite reads once per statement.
     */
    private static function providerTypeRank(string $typeExpr): string
    {
        $types = ConnectionRole::MetadataProvider->types();
        $catalog = 'CASE ' . $typeExpr;
        $everyListed = [];
        $stored = "IFNULL((SELECT _cps.setting_value FROM app_settings _cps WHERE _cps.setting_key = '" . self::PRECEDENCE_KEY . "'), '')";
        foreach ($types as $index => $type) {
            $catalog .= " WHEN '" . $type . "' THEN " . $index;
            $everyListed[] = 'instr(' . $stored . ", '\"" . $type . "\"') > 0";
        }
        $catalog .= ' ELSE ' . self::UNLISTED_RANK . ' END';

        return '(CASE WHEN ' . implode(' AND ', $everyListed)
            . ' THEN COALESCE(NULLIF(instr(' . $stored . ", '\"' || " . $typeExpr . " || '\"'), 0), " . self::UNLISTED_RANK . ')'
            . ' ELSE ' . $catalog . ' END)';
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
