<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlIdentifier;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;

/**
 * Builds the query behind the style builder's Suggest: the range the middle 90% of a library's
 * values fall in, for the columns one style decorates.
 *
 * It reads the whole library once, so only the builder asks for it and the table never does.
 */
final class StyleRangeQueryBuilder
{
    /** The share of values left out at each end. */
    public const float TAIL = 0.05;

    /**
     * One row: `low` and `high`, the ends of the middle values, and `total`, how many values
     * there are. Every file of the state's library scope counts once, and a column of tracks
     * counts each track.
     *
     * @param non-empty-list<array{source: string, field: string}> $columns Columns {@see \App\MediaTable\Fields\NumberColumns} knows.
     */
    public function build(MediaQueryState $state, array $columns): BuiltQuery
    {
        $scope = MediaTableWhereBuilder::libraryScopeCondition($state);
        $where = 'mf.deleted_at IS NULL' . ($scope === null ? '' : ' AND ' . $scope);
        $selects = [];
        foreach ($columns as $column) {
            $selects[] = $this->valuesSql($column['source'], $column['field'], $where);
        }
        $tail = self::TAIL;

        /* sql-identifier: the columns come from the catalog and the scope's ids are cast to int */
        return new BuiltQuery(
            'WITH counted AS MATERIALIZED (
                SELECT number, COUNT(*) AS files FROM (' . implode(' UNION ALL ', $selects) . ")
                 WHERE number IS NOT NULL GROUP BY number
             ), placed AS (
                SELECT number, SUM(files) OVER (ORDER BY number) AS upto, files FROM counted
             ), whole AS MATERIALIZED (
                SELECT COALESCE(SUM(files), 0) AS total FROM counted
             )
             SELECT MIN(CASE WHEN upto > CAST(total * {$tail} AS INTEGER) THEN number END) AS low,
                    MIN(CASE WHEN upto >= total - CAST(total * {$tail} AS INTEGER) THEN number END) AS high,
                    COALESCE(MAX(total), 0) AS total
               FROM placed, whole",
            [],
        );
    }

    /** Every value of one column in scope, as a number. An empty value is NULL. */
    private function valuesSql(string $source, string $field, string $where): string
    {
        $track = TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$source] ?? null;
        if ($track !== null) {
            $column = $track['alias'] . '.' . SqlIdentifier::quote(MediaColumnReferenceCatalog::physicalColumn($source, $field));

            return "SELECT CAST({$column} AS REAL) AS number FROM {$track['table']} {$track['alias']}"
                . " JOIN media_files mf ON mf.id = {$track['alias']}.media_file_id"
                . " WHERE {$where} AND {$column} IS NOT NULL AND {$column} <> ''" . MediaColumnReferenceCatalog::trackRowCondition($source, $track['alias']);
        }

        $key = $source . '.' . $field;
        $dependencies = MediaTableJoins::resolveTreeDependencies([$key]);
        $expression = CalculatedFieldCatalog::isCalculatedSource($source)
            ? Cast::toString(CalculatedFieldCatalog::expression($source, $field))
            : $this->projection($key);

        return "SELECT CASE WHEN value IS NULL OR value = '' THEN NULL ELSE CAST(value AS REAL) END AS number FROM (
            SELECT {$expression} AS value FROM media_files mf " . MediaTableJoins::buildJoinSql($dependencies) . " WHERE {$where})";
    }

    /** The catalog's expression of a physical column, without the alias its projection adds. */
    private function projection(string $key): string
    {
        $select = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([$key])[0] ?? 'NULL';
        $rowKey = Cast::toString(MediaColumnReferenceCatalog::columns()[$key]['row_key'] ?? '');

        return str_ends_with($select, ' AS ' . $rowKey) ? substr($select, 0, -strlen(' AS ' . $rowKey)) : $select;
    }
}
