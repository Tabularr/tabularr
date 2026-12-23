<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Connections\Registry\ConnectionInUseSql;
use App\MediaServer\MediaServerService;

/**
 * Builds the deterministic ORDER BY fragment that selects the single winning
 * `mediaserver_*` satellite row for a canonical row when several exist.
 *
 * `mediaserver_titles` is one-to-many by design, because a file can live in several
 * libraries, so `ORDER BY connection_id LIMIT 1` alone is non-deterministic within one
 * connection and SQLite may return a different row per query. The tiebreak is the lowest
 * `connection_id`, then a library whose `library_type` equals the canonical
 * `media_titles.kind`, then the lowest `remote_library_id`, then the lowest `id`.
 *
 * Every fragment is scoped to one service. The lowest `connection_id` alone would favor
 * whichever connection was created first once Plex and Jellyfin rows coexist for the same
 * title. Winner determinism is therefore per service, and the precedence between services
 * belongs to the merge through `metadata.source_precedence`.
 *
 * `remote_library_id` is TEXT, holding both Plex's integer section ids and GUID-keyed services'
 * ids, so the ORDER BY casts it to INTEGER first: a bare text sort orders `'10' < '9'` and
 * changes which Plex row wins. For a GUID the CAST yields 0 and the text tiebreak that
 * follows keeps the ordering deterministic.
 *
 * A row whose item matched another work, see {@see MediaServerAnotherWork}, never wins and
 * never counts as linked, so the title takes nothing from it.
 *
 * Every fragment here reads only the rows of connections that are on and not deleted, through
 * {@see inUsePredicate()}, so a media server connection that is turned off gives the merge, the Media
 * Table, the statistics, the episode guards, and matching nothing while its rows stay. A read that
 * shows a connection's own rows, as the Sources tab does for a source that is off, passes
 * `$everyConnection`, and a query that orders rows by {@see titleOrderBy()} itself adds
 * {@see inUsePredicate()}. See docs/METADATA_SOURCES.md "A connection that is off".
 *
 * A season, episode or file row follows its title. {@see subRowOrderBy()} ranks the sub-rows
 * by the title row of their connection and library, so a title Plex holds in two sections
 * takes every grain from the one item that wins the title, see docs/MEDIA_SERVERS.md "A title
 * in several libraries".
 *
 * The fragments are static SQL text, with the service name an enum case inlined through
 * {@see MediaServerService::sqlLiteral()} rather than user input, reused at every
 * winning-row site so the ordering cannot drift between the merge, the catalog joins and
 * the artwork proxy.
 */
final class MediaServerWinningRow
{
    /**
     * `0` when the satellite row's `library_type` matches the canonical `kind`, else `1`.
     *
     * @param string $alias    alias of the `mediaserver_titles` row in scope, such as `p` or `pt`
     * @param string $kindExpr SQL expression yielding the canonical kind, such as `mt.kind`
     */
    public static function kindMatchCase(string $alias, string $kindExpr): string
    {
        // A satellite row stores its kind's title kind as library_type, so the two columns
        // match by equality. A NULL on either side is no match.
        return "(CASE WHEN {$alias}.library_type = {$kindExpr} THEN 0 ELSE 1 END)";
    }

    /**
     * ORDER BY body for picking the winning `mediaserver_titles` row, by connection, then
     * kind match, then remote_library_id, then id. `remote_library_id` is compared numerically first, so
     * Plex's integer section ids keep the order they had as an INTEGER column.
     */
    public static function titleOrderBy(string $alias, string $kindExpr): string
    {
        return "{$alias}.connection_id, "
            . self::kindMatchCase($alias, $kindExpr)
            . ", CAST({$alias}.remote_library_id AS INTEGER), {$alias}.remote_library_id, {$alias}.id";
    }

    /**
     * ORDER BY body for a `mediaserver_volumes`, `mediaserver_entries` or `mediaserver_files`
     * row, which carries no `library_type`. It ranks each row by the title row of its
     * connection and library in the order {@see titleOrderBy()} gives the title rows, so the
     * row picked lies in the winning title row's library whenever that library holds one.
     *
     * A row of a library with no used title row ranks last. The title comes from the row's own
     * canonical row, because SQLite does not resolve an outer alias in a nested ORDER BY.
     *
     * @param 'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files' $table
     */
    public static function subRowOrderBy(string $alias, string $table): string
    {
        $rank = '(SELECT MIN(' . self::kindMatchCase('t', 'k.kind') . ')'
            . ' FROM mediaserver_titles t JOIN media_titles k ON k.id = t.media_title_id'
            . ' WHERE t.media_title_id = ' . self::subRowTitleId($alias, $table)
            . " AND t.connection_id = {$alias}.connection_id"
            . " AND t.remote_library_id IS {$alias}.remote_library_id"
            . self::usedPredicate('t')
            . self::inUsePredicate('t') . ')';

        return "({$rank} IS NULL), {$alias}.connection_id, {$rank},"
            . " CAST({$alias}.remote_library_id AS INTEGER), {$alias}.remote_library_id, {$alias}.id";
    }

    /**
     * The id of the winning `$table` row among those `$where` selects under the alias `p` whose
     * connection is in use, ranked by {@see subRowOrderBy()}. A lone row wins without the ranking, which is the
     * common case and costs one index range, so a scan of every file pays the ranking only
     * where a file has two rows.
     *
     * @param 'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files' $table
     */
    public static function subRowWinningIdSubquery(string $table, string $where): string
    {
        $where .= self::inUsePredicate('p');

        return "(SELECT CASE WHEN COUNT(*) < 2 THEN MAX(p.id) ELSE"
            . " (SELECT p.id FROM {$table} p WHERE {$where} ORDER BY " . self::subRowOrderBy('p', $table) . ' LIMIT 1)'
            . " END FROM {$table} p WHERE {$where})";
    }

    /**
     * The title id of the sub-row under `$alias`, read through its canonical row.
     *
     * @param 'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files' $table
     */
    private static function subRowTitleId(string $alias, string $table): string
    {
        return match ($table) {
            'mediaserver_volumes' => "(SELECT v.media_title_id FROM media_volumes v WHERE v.id = {$alias}.media_volume_id)",
            'mediaserver_entries' => "(SELECT e.media_title_id FROM media_entries e WHERE e.id = {$alias}.media_entry_id)",
            'mediaserver_files'   => "(SELECT i.media_title_id FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.id = {$alias}.media_file_id)",
        };
    }

    /**
     * The `library_title` of every used title row of a connection in use, of the title under
     * `$idExpr` for one service, as one value: the library names joined by ", " in connection and library id
     * order, each library once. A title one library holds reads as that library alone. A read that
     * shows a connection's own rows passes `$everyConnection` to list the libraries of a connection
     * that is off too.
     */
    public static function titleLibrariesSubquery(string $idExpr, MediaServerService $service, bool $everyConnection = false): string
    {
        return "(SELECT group_concat(library_title, ', ') FROM ("
            . 'SELECT l.title AS library_title FROM mediaserver_titles p'
            . ' JOIN mediaserver_libraries l ON l.connection_id = p.connection_id AND l.remote_library_id = p.remote_library_id'
            . ' WHERE p.media_title_id = ' . $idExpr
            . self::servicePredicate('p', $service)
            . self::usedPredicate('p')
            . ($everyConnection ? '' : self::inUsePredicate('p'))
            . " AND TRIM(COALESCE(l.title, '')) <> ''"
            . ' GROUP BY p.connection_id, p.remote_library_id'
            . ' ORDER BY p.connection_id, CAST(p.remote_library_id AS INTEGER), p.remote_library_id))';
    }

    /**
     * The library names of every row of a connection in use, of the file under `$idExpr` for one service, joined as
     * {@see titleLibrariesSubquery()} joins a title's.
     */
    public static function fileLibrariesSubquery(string $idExpr, MediaServerService $service): string
    {
        return "(SELECT group_concat(library_title, ', ') FROM ("
            . 'SELECT l.title AS library_title FROM mediaserver_files p'
            . ' JOIN mediaserver_libraries l ON l.connection_id = p.connection_id AND l.remote_library_id = p.remote_library_id'
            . ' WHERE p.media_file_id = ' . $idExpr
            . self::servicePredicate('p', $service)
            . self::inUsePredicate('p')
            . " AND TRIM(COALESCE(l.title, '')) <> ''"
            . ' GROUP BY p.connection_id, p.remote_library_id'
            . ' ORDER BY p.connection_id, CAST(p.remote_library_id AS INTEGER), p.remote_library_id))';
    }

    /**
     * The `AND +<alias>.service = '<service>'` predicate every winning-row site scopes with.
     * The leading space is included, so it appends straight onto a WHERE body.
     *
     * Every caller also names the row's title, season, episode, or file, whose index finds a
     * handful of rows, where a service matches about a third of the table. The `+` keeps the
     * planner from reading the rows by an index that leads with the service, as the indexes of
     * the date added do, which it chose for an index that had no statistics and which made one
     * episode's lookup read every row of its service: a series episode's detail took 62 s on a
     * library of more than 500,000 files.
     */
    public static function servicePredicate(string $alias, MediaServerService $service): string
    {
        return ' AND +' . $alias . '.service = ' . $service->sqlLiteral();
    }

    /**
     * The `AND <alias>.matched_another_work = 0` predicate every title-grain winning-row site
     * adds, so a row whose item matched another work feeds nothing. The leading space is
     * included, as in {@see servicePredicate()}.
     */
    public static function usedPredicate(string $alias): string
    {
        return ' AND ' . $alias . '.matched_another_work = 0';
    }

    /**
     * The body of the EXISTS that says this title is linked to `$service` through a connection in use. The
     * library-health tooltip in {@see \App\Library\Statistics\LibraryStatisticsCalculator} and
     * the `<service>_title.linked` filter pseudo-column in
     * {@see \App\Web\Query\FilterConditionBuilder} both use it, so a clicked library-health
     * row cannot show a different set of files from the one the tooltip counted.
     *
     * `remote_id` is TEXT, so the numeric test `COALESCE(rating_key, 0) > 0` is spelled as
     * present and not the zero placeholder. That is identical for Plex's positive integer
     * rating keys and correct for GUID-keyed services, where a numeric cast collapses every
     * id to 0.
     */
    public static function linkedPredicate(string $alias, MediaServerService $service): string
    {
        return $alias . '.service = ' . $service->sqlLiteral()
            . ' AND COALESCE(' . $alias . ".remote_id, '') NOT IN ('', '0')"
            . self::usedPredicate($alias)
            . self::inUsePredicate($alias);
    }

    /**
     * A full correlated scalar subquery returning column `$column` of the winning
     * `mediaserver_titles` row for the title `$idExpr` identifies, such as `mt.id`,
     * `media_titles.id` or `:id`, scoped to one service.
     *
     * The kind for the tiebreak comes from joining `media_titles` inside the subquery under
     * the alias `mtk`. SQLite does not resolve an outer table's column inside a nested
     * subquery's `ORDER BY`, so the alias correlated through WHERE cannot be used there and
     * the inner join can.
     */
    public static function titleWinningColumnSubquery(string $column, string $idExpr, MediaServerService $service, bool $withEchoes = true, bool $everyConnection = false): string
    {
        return '(SELECT p.' . $column . ' FROM mediaserver_titles p'
            . ' JOIN media_titles mtk ON mtk.id = p.media_title_id'
            . ' WHERE p.media_title_id = ' . $idExpr
            . self::servicePredicate('p', $service)
            . self::usedPredicate('p')
            . ($withEchoes ? '' : MediaServerNfoEcho::usedPredicate('p', 'mediaserver_titles'))
            . ($everyConnection ? '' : self::inUsePredicate('p'))
            . ' ORDER BY ' . self::titleOrderBy('p', 'mtk.kind') . ' LIMIT 1)';
    }

    /**
     * The winning `mediaserver_titles.id` for a title, for a `LEFT JOIN … ON pt.id = …`. A row that
     * repeats an NFO file Tabularr wrote wins only where `$withEchoes` lets it, because what reads the
     * row to fill the merge would give the file back to itself, and a row of a connection that is off
     * wins only where `$everyConnection` lets it.
     */
    public static function titleWinningIdSubquery(string $idExpr, MediaServerService $service, bool $withEchoes = true, bool $everyConnection = false): string
    {
        return self::titleWinningColumnSubquery('id', $idExpr, $service, $withEchoes, $everyConnection);
    }

    /**
     * The `AND <alias>.connection_id` is in use predicate, so a row of a connection that is off or
     * deleted feeds nothing. The leading space is included, as in {@see servicePredicate()}.
     */
    public static function inUsePredicate(string $alias): string
    {
        return ' AND ' . ConnectionInUseSql::predicate($alias . '.connection_id');
    }
}
