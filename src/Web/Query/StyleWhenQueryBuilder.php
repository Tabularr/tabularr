<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Builds the query that answers a style's Only When group for one page of files. The rules
 * compile as a filter's do, so a style and a filter with the same rules match the same files.
 */
final class StyleWhenQueryBuilder
{
    /**
     * The rows of `mediaserver_titles` one page of files can reach. A rule on it ranks the
     * whole table, so the query declares this under the table's own name, which the rule's
     * SQL then reads in its place.
     */
    private const string PAGE_MEDIASERVER_TITLES = 'SELECT * FROM main.mediaserver_titles WHERE media_title_id IN (
        SELECT i.media_title_id FROM main.media_items i WHERE i.id IN (
            SELECT f.media_item_id FROM main.media_files f WHERE f.id IN (%s)))';

    public function __construct(private readonly FilterConditionBuilder $filterConditionBuilder) {}

    /**
     * One row per matching file, or per matching track of `$cellSource`, whose Same rules then
     * test that track. Null when no rule compiles, so the group matches nothing.
     *
     * @param array<int, array<string, mixed>> $rules Rules {@see \App\Web\Services\MediaFilterRuleResolver} resolved.
     * @param list<int> $mediaFileIds
     */
    public function build(array $rules, ?string $cellSource, array $mediaFileIds): ?BuiltQuery
    {
        $track = $cellSource === null ? null : (TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$cellSource] ?? null);
        $alloc = new SqlPlaceholderAllocator();
        $conditions = $this->filterConditionBuilder->buildFilterConditions($rules, $alloc, page: new BoundedPage($track === null ? null : $cellSource));
        if ($conditions === [] || $mediaFileIds === []) {
            return null;
        }

        $dependencies = MediaTableJoins::composeDependencies(
            [],
            MediaTableJoins::extractFilterRuleGroups($rules),
            MediaTableJoins::calculatedKeysFromFilterRules($rules),
            false,
            readsTitleDetails: MediaTableJoins::readsTitleDetails([], $rules),
        );
        $ids = implode(',', array_map(intval(...), $mediaFileIds));
        $rollups = CalculatedFieldCatalog::pageJoins(
            Cast::toStringList($dependencies['calc_derived']),
            'SELECT id FROM media_files WHERE id IN (' . $ids . ')',
        );
        $dependencies['calc_derived'] = [];
        $joinSql = MediaTableJoins::buildJoinSql($dependencies) . ' ' . implode(' ', $rollups['joins']);
        $trackJoin = '';
        $trackColumn = 'NULL';
        if ($track !== null) {
            $trackJoin = "JOIN {$track['table']} {$track['alias']} ON {$track['alias']}.media_file_id = mf.id" . MediaColumnReferenceCatalog::trackRowCondition((string) $cellSource, $track['alias']);
            $trackColumn = "{$track['alias']}.stream_kind_order";
        }
        $where = SqlFragment::merge(
            ' AND ',
            SqlFragment::raw('mf.id IN (' . $ids . ')'),
            ...$conditions,
        );

        /* sql-identifier: the track table and alias come from a compile-time map and the ids are cast to int */
        return new BuiltQuery(
            self::withSql($joinSql . $where->sql, $ids, $rollups['with'])
            . "SELECT DISTINCT mf.id AS media_file_id, {$trackColumn} AS track
               FROM media_files mf {$trackJoin}
               {$joinSql}
              WHERE {$where->sql}",
            $where->bindings,
        );
    }

    /**
     * The WITH clause that declares the page's rollups, and {@see PAGE_MEDIASERVER_TITLES} for a
     * query that reads the table, or ''.
     *
     * @param list<string> $tables
     */
    private static function withSql(string $sql, string $ids, array $tables): string
    {
        if (preg_match('/\bmediaserver_titles\b/', $sql) === 1) {
            $tables[] = 'mediaserver_titles AS (' . sprintf(self::PAGE_MEDIASERVER_TITLES, $ids) . ')';
        }

        return $tables === [] ? '' : 'WITH ' . implode(', ', $tables) . ' ';
    }
}
