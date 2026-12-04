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

    /**
     * Whether a title's credit counts, for a read of one title or of one page of titles. A credit no
     * metadata provider wrote, which a media server, a music tag, or an NFO file gave, counts when no
     * media server wrote it or a server connection in use wrote it. A credit a provider connection
     * wrote counts when that connection is in use and the title holds no credit of a media server in
     * use, because a media server outranks a provider, so a title whose Plex is off shows the
     * provider's cast that is stored beside the Plex cast, and shows the Plex cast again once that
     * Plex is on. A Plex credit that names no server counts as one of a server in use. `$alias` is
     * the alias of a `media_title_people` row.
     *
     * Only a provider's credit reads the title's other credits, through two seeks on the partial
     * index `idx_media_title_people_server_credit`, one for a credit that names no server and one
     * for each server in use. A read over the whole library calls {@see creditCountsAcrossTitles()}
     * instead, because a seek for each provider credit there takes about three times as long as the
     * list that form reads once.
     */
    public static function creditCounts(string $alias): string
    {
        $probe = 'SELECT 1 FROM media_title_people _ccs WHERE _ccs.media_title_id = ' . $alias . '.media_title_id'
            . ' AND _ccs.provider_connection_id IS NULL AND _ccs.server_connection_id';

        return self::providerOrServerCredit($alias, 'NOT EXISTS (' . $probe . ' IS NULL) AND NOT EXISTS (' . $probe . ' IN ' . self::IN_USE_IDS . ')');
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
        return self::providerOrServerCredit($alias, $alias . '.media_title_id NOT IN (SELECT _cct.media_title_id FROM media_title_people _cct WHERE '
            . self::serverCreditCounts('_cct') . ')');
    }

    /**
     * A provider's credit counts when its connection is in use and `$noServerCredit` holds, and
     * any other credit when it names no media server or one in use.
     */
    private static function providerOrServerCredit(string $alias, string $noServerCredit): string
    {
        $provider = $alias . '.provider_connection_id';

        return '(CASE WHEN ' . $provider . ' > 0 THEN ' . self::predicate($provider) . ' AND ' . $noServerCredit
            . ' ELSE (' . $alias . '.server_connection_id IS NULL OR ' . self::predicate($alias . '.server_connection_id') . ') END)';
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
