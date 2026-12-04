<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Connections\Registry\ConnectionInUseSql;
use App\MetadataProvider\Models\MetadataProviderAnchor;

/**
 * Whether a media server item matched another work than the title it is linked to, as SQL.
 * `mediaserver_titles.matched_another_work` stores the answer, and every reader of a server
 * title row skips a row that holds 1. See docs/MEDIA_SERVERS.md "An item that matched another
 * work".
 *
 * The references are the title's media manager rows and its metadata provider rows. A
 * provider row found by a search no person confirmed is no reference, and neither is one
 * fetched by this server's own id, because it repeats the server's answer. One fetched by an NFO
 * file's id is none either, because a file takes nothing from a server. An id kind is
 * compared when the item and at least one reference hold it. The item matched another work
 * when at least one kind is compared and no id agrees with a reference's, so one id that
 * agrees keeps the item. TMDB and TheTVDB ids are compared. An IMDb id that agrees keeps the
 * item too, and one that differs flags nothing, because a server can hold a second TMDB
 * entry for the same film while both sides name its one IMDb id.
 *
 * The fragments are static SQL text over a caller's literal alias, with no bound value.
 */
final class MediaServerAnotherWork
{
    /** The id columns compared, which `mediaserver_titles` and both reference tables share. */
    private const array ID_COLUMNS = ['tmdb_id', 'tvdb_id'];

    /** The text id column whose agreement keeps an item and whose difference flags nothing. */
    private const string AGREEING_ONLY_COLUMN = 'imdb_id';

    /**
     * The SQL boolean, 1 or 0, for the `mediaserver_titles` row under `$alias`. It reads the
     * row's `media_title_id`, `service` and id columns.
     */
    public static function predicate(string $alias): string
    {
        $compared = [];
        $agrees = [];
        foreach (self::ID_COLUMNS as $column) {
            $held = $alias . '.' . $column . ' > 0';
            $compared[] = '(' . $held . ' AND EXISTS (' . self::references($alias, 'r.' . $column . ' > 0') . '))';
            $agrees[] = '(' . $held . ' AND EXISTS (' . self::references($alias, 'r.' . $column . ' = ' . $alias . '.' . $column) . '))';
        }
        $imdb = $alias . '.' . self::AGREEING_ONLY_COLUMN;
        $agrees[] = '(' . $imdb . " <> '' AND EXISTS (" . self::references($alias, 'r.' . self::AGREEING_ONLY_COLUMN . ' = ' . $imdb) . '))';

        return '(CASE WHEN (' . implode(' OR ', $compared) . ') AND NOT (' . implode(' OR ', $agrees) . ') THEN 1 ELSE 0 END)';
    }

    /**
     * The SQL condition that a season or an episode row of a server library belongs to an item the
     * judge set aside: the title's item of that connection and library holds 1, and no other item
     * of them that feeds the title holds 0. Such a row is deleted when the judge sets the item aside,
     * and a walk writes none, so a library whose items did not change takes no row on a walk. The
     * arguments are SQL expressions for the title id, the connection id, and the server library id.
     */
    public static function setsAside(string $titleId, string $connectionId, string $libraryId): string
    {
        $item = 'SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = ' . $titleId
            . ' AND t.connection_id = ' . $connectionId . ' AND t.remote_library_id IS ' . $libraryId;

        return '(EXISTS (' . $item . ' AND t.matched_another_work = 1) AND NOT EXISTS (' . $item . ' AND t.matched_another_work = 0))';
    }

    /**
     * The reference rows of the title under `$alias` that pass `$condition`, from the media manager
     * and metadata provider connections in use, so a connection that is off is no evidence either way.
     */
    private static function references(string $alias, string $condition): string
    {
        return 'SELECT 1 FROM mediamanager_titles r'
            . ' WHERE r.media_title_id = ' . $alias . '.media_title_id AND ' . ConnectionInUseSql::predicate('r.connection_id') . ' AND ' . $condition
            . ' UNION ALL SELECT 1 FROM metadataprovider_titles r'
            . ' WHERE r.media_title_id = ' . $alias . '.media_title_id AND ' . ConnectionInUseSql::predicate('r.connection_id')
            . " AND r.match_kind <> 'search'"
            . " AND COALESCE(r.match_source, '') NOT IN ('" . MetadataProviderAnchor::NFO_SOURCE . "', " . $alias . '.service)'
            . ' AND ' . $condition;
    }
}
