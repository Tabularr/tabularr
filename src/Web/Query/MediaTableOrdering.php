<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\NaturalCollation;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\FieldValueNames;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\TaskResultFields;
use App\Web\Models\MediaQueryState;

/**
 * Resolves the table's sort key to the column or projected value it orders by, and builds
 * the ORDER BY with the id tiebreak the sort indexes are shaped for.
 */
final class MediaTableOrdering
{
    public static function buildOrderByForIdSubquery(MediaQueryState $state): string
    {
        [$column, $ties, $nulls] = self::sortTerms($state);
        $tiebreak = self::tiebreakSql($ties);
        $direction = ($state->dir === 'asc' ? 'ASC' : 'DESC') . $nulls;
        // A file whose value Tabularr is working out again sorts after every other file.
        $column = $state->waitingSortSql === null ? $column : "{$state->waitingSortSql} ASC, {$column}";

        if ($state->view === 'flat') {
            return " ORDER BY {$column} {$direction}, {$tiebreak}";
        }

        // No explicit COLLATE NOCASE on the folder-view group expression. mf.directory compares
        // BINARY, because the `COLLATE NOCASE` in its generating expression does not reach the
        // column, and idx_media_files_sort_group_* key it BINARY. A NOCASE term no longer
        // matches the leading key of those indexes, so SQLite falls back to a full temp
        // B-tree sort over the whole table rather than streaming off the index, which
        // measured about 200 ms against about 0.05 ms on a 386K-row library. buildWhere()'s
        // directChildrenOnly condition and buildFolderSliceQuery()'s group filter
        // carry the same note.
        //
        // Natural sorting names its collation on the folder term too, so a range of rows
        // spanning folders reads them in the order the folder view shows them. That term
        // no longer matches the sort indexes, which a natural sort cannot use anyway.
        $groupExpr = self::resolveGroupLabelExpression($state);
        $groupOrderTerm = match (true) {
            $state->naturalSort => "{$groupExpr} COLLATE " . NaturalCollation::NAME . " ASC, {$groupExpr} COLLATE NOCASE ASC, {$groupExpr}",
            $state->view === 'folder' => $groupExpr,
            default => "{$groupExpr} COLLATE NOCASE",
        };
        return " ORDER BY {$groupOrderTerm} ASC, {$column} {$direction}, {$tiebreak}";
    }

    public static function resolveGroupLabelExpression(MediaQueryState $state): string
    {
        return match ($state->view) {
            'folder' => 'mf.directory',
            default => "''",
        };
    }

    /**
     * The ORDER BY column for a sort key that reads one column directly, or null for a key
     * that sorts by its projected value. The file keys read the raw `media_files` column so
     * the sort indexes apply without a temp B-tree.
     */
    private static function directSortColumn(MediaQueryState $state): ?string
    {
        $text = ' COLLATE ' . self::textCollation($state);

        return match (self::indexedSortKey($state->sort)) {
            'filename' => self::fieldColumn('mf', 'file', 'filename') . $text,
            'size' => self::fieldColumn('mf', 'file', 'file_size'),
            'duration' => self::fieldColumn('mg', 'general', 'duration'),
            'title' => self::fieldColumn('mt', 'title', 'title') . $text,
            'created_at', 'file.created_at' => self::fieldColumn('mf', 'file', 'created_at'),
            'file.file_path' => self::fieldColumn('mf', 'file', 'file_path') . ($state->naturalSort ? $text : ''),
            'file.file_extension' => self::fieldColumn('mf', 'file', 'file_extension') . $text,
            'file.file_mtime' => self::fieldColumn('mf', 'file', 'file_mtime'),
            default => null,
        };
    }

    /**
     * The sort key whose column and index serve a sort. File Type sorts by the extension, because
     * its name is the extension in capitals and a word after a space, so compared without case
     * the names fall in the extensions' order, and the extension's index serves it. Worked out
     * for every file, the sort took about 250 ms against 1 ms on a library of about 138,000
     * files. The one difference is a file with no extension, whose type is "File" but whose
     * extension is empty, so it sorts first rather than among the names that start with F.
     */
    public static function indexedSortKey(string $sort): string
    {
        return $sort === 'file.file_type' ? 'file.file_extension' : $sort;
    }

    /** The collation a text sort key compares with: natural when the setting is on, else NOCASE. */
    private static function textCollation(MediaQueryState $state): string
    {
        return $state->naturalSort ? NaturalCollation::NAME : 'NOCASE';
    }

    /**
     * Whether the ORDER BY compares with the natural collation, which no index can serve.
     * A sort index hint or a flat sort plan built for such a statement reads rows in an
     * order the statement then discards.
     */
    public static function usesNaturalOrder(MediaQueryState $state): bool
    {
        return $state->naturalSort
            && str_contains(self::buildOrderByForIdSubquery($state), 'COLLATE ' . NaturalCollation::NAME);
    }

    /** The value of `$group.$field` from `$alias.<column>`, its physical column. */
    private static function fieldColumn(string $alias, string $group, string $field): string
    {
        return MediaColumnReferenceCatalog::fieldValueSql($group, $field, $alias . '.' . MediaColumnReferenceCatalog::physicalColumn($group, $field));
    }

    /**
     * The table's order. A statement over several folders names the folder byte for byte after
     * its collation, so two folders that differ only in capital letters follow one another, as
     * the folder view shows them. `$oneFolder` says the statement reads one folder alone.
     */
    public static function buildOrderBy(MediaQueryState $state, bool $oneFolder = false): string
    {
        [$column, $ties, $nulls] = self::sortTerms($state);
        $tiebreak = self::tiebreakSql($ties);
        $direction = ($state->dir === 'asc' ? 'ASC' : 'DESC') . $nulls;
        // A file whose value Tabularr is working out again sorts after every other file.
        $column = $state->waitingSortSql === null ? $column : "{$state->waitingSortSql} ASC, {$column}";

        if ($state->view === 'flat') {
            return " ORDER BY {$column} {$direction}, {$tiebreak}";
        }

        $groupCollation = self::textCollation($state);
        $exactFolder = match (true) {
            $oneFolder => '',
            $state->naturalSort => ' group_label COLLATE NOCASE ASC, group_label ASC,',
            default => ' group_label ASC,',
        };
        return " ORDER BY group_label COLLATE {$groupCollation} ASC,{$exactFolder} {$column} {$direction}, {$tiebreak}";
    }

    /**
     * The table's order as terms, for a list that stores each file's sort values before it sorts
     * them. `group_label` names the folder view's group, and `mf.id` the file. The natural
     * collation reads two folder names that differ only in their spaces as one, and the folder
     * view shows those folders one after the other, so the list orders them by name next. Two
     * folders that differ only in capital letters follow in byte order.
     *
     * @return list<array{expression: string, collation: string, direction: string}>
     */
    public static function listTerms(MediaQueryState $state): array
    {
        [$column, $ties, $nulls] = self::sortTerms($state);
        $terms = [];
        if ($state->view !== 'flat') {
            $terms[] = ['group_label COLLATE ' . self::textCollation($state), 'ASC'];
            if ($state->naturalSort) {
                $terms[] = ['group_label COLLATE NOCASE', 'ASC'];
            }
            $terms[] = ['group_label', 'ASC'];
        }
        if ($state->waitingSortSql !== null) {
            $terms[] = [$state->waitingSortSql, 'ASC'];
        }
        $terms[] = [$column, ($state->dir === 'asc' ? 'ASC' : 'DESC') . $nulls];

        return array_map(static function (array $term): array {
            [$expression, $direction] = $term;
            $named = preg_match('/^(.+) COLLATE (NOCASE|' . NaturalCollation::NAME . ')$/sD', $expression, $parts) === 1;

            return [
                'expression' => $named ? $parts[1] : $expression,
                'collation' => $named ? ' COLLATE ' . $parts[2] : '',
                'direction' => $direction,
            ];
        }, [...$terms, ...$ties]);
    }

    /**
     * Whether the table sorts by a column of `media_files` alone, whose indexes hold the order
     * or its values, so the whole list is one quick statement.
     */
    public static function sortsByFileColumn(MediaQueryState $state): bool
    {
        if (self::usesNaturalOrder($state) || self::isTaskResultSort($state->sort) || self::isMultiTrackSort($state->sort) || $state->waitingSortSql !== null) {
            return false;
        }

        return !in_array($state->sort, ['duration', 'title'], true)
            && (self::directSortColumn($state) !== null || !self::sortsByProjectedValue($state));
    }

    /** Whether the sort key orders by a projected value under its row key, as {@see buildDynamicSortExpression()} names it. */
    public static function sortsByProjectedValue(MediaQueryState $state): bool
    {
        return !self::isTaskResultSort($state->sort)
            && self::directSortColumn($state) === null
            && str_contains(self::buildDynamicSortExpression($state), '"');
    }

    /**
     * The sort column and the tiebreak that follows it.
     *
     * The partial sort indexes are defined as (col ASC, id DESC). A forward scan satisfies
     * ORDER BY col ASC, id DESC, and a backward scan yields col DESC with id ASC, so the id
     * tiebreak runs against the direction to allow early LIMIT termination. Without it,
     * SQLite loads every row in the dominant extension group, such as all 80K .mkv files,
     * into a temp B-tree to re-sort by id DESC, which caused 3 to 5 second DESC loads.
     *
     * A multi-track sort has no index to match, and many files in a folder share one track
     * layout, so its ties keep filename order in both directions.
     *
     * A result column sorts by the run's value, with the files that have none last in both
     * directions, because a missing deviation read as 0 would sort into the middle of the
     * negative and positive ones. Its ties, such as every match under the Result column,
     * keep path order, so a season stays together. Every other column that sorts by its
     * projected value puts the files that have none last in both directions for the same
     * reason, as the Posters view does.
     *
     * @return array{string, list<array{string, string}>, string} the column, the tiebreak's
     *         terms with their directions, and what follows the column's direction
     */
    private static function sortTerms(MediaQueryState $state): array
    {
        $resultField = TaskResultFields::fieldOfKey($state->sort);
        if ($resultField !== null) {
            $resultColumn = $state->taskResultColumns?->sortExpression($resultField, self::textCollation($state));
            $path = self::fieldColumn('mf', 'file', 'file_path') . ($state->naturalSort ? ' COLLATE ' . NaturalCollation::NAME : '');

            return $resultColumn === null
                ? [$path, [['mf.id', 'ASC']], '']
                : [$resultColumn, [[$path, 'ASC'], ['mf.id', 'ASC']], ' NULLS LAST'];
        }

        $trackColumn = self::multiTrackSortColumn($state->sort);
        if ($trackColumn !== null) {
            return [$trackColumn, [['mf.filename COLLATE ' . self::textCollation($state), 'ASC'], ['mf.id', 'ASC']], ''];
        }

        $direct = self::directSortColumn($state);
        $idTiebreak = $state->dir === 'desc' ? 'ASC' : 'DESC';

        return $direct !== null
            ? [$direct, [['mf.id', $idTiebreak]], '']
            : [self::buildDynamicSortExpression($state), [['mf.id', $idTiebreak]], ' NULLS LAST'];
    }

    /** @param list<array{string, string}> $ties */
    private static function tiebreakSql(array $ties): string
    {
        return implode(', ', array_map(static fn(array $tie): string => $tie[0] . ' ' . $tie[1], $ties));
    }

    /** Whether the sort key names a result column, which orders by its run's recorded value. */
    public static function isTaskResultSort(string $sortKey): bool
    {
        return TaskResultFields::fieldOfKey($sortKey) !== null;
    }

    /** Whether the sort key names a video, audio or text track column. */
    public static function isMultiTrackSort(string $sortKey): bool
    {
        return self::multiTrackSortColumn($sortKey) !== null;
    }

    /** The ORDER BY expression for a video, audio or text track column's sort key, or null. */
    private static function multiTrackSortColumn(string $sortKey): ?string
    {
        $normalizedSortKey = strtolower(trim($sortKey));
        if ($normalizedSortKey === '') {
            return null;
        }

        foreach (MediaColumnReferenceCatalog::columns() as $columnMeta) {
            if (Cast::toString($columnMeta['sort_key'] ?? '') === $normalizedSortKey) {
                return MediaColumnReferenceCatalog::multiTrackSortExpression(Cast::toString($columnMeta['key'] ?? ''));
            }
        }

        return null;
    }

    public static function buildDynamicSortExpression(MediaQueryState $state): string
    {
        $sortMeta = self::resolveSortColumnMeta($state->sort);
        if ($sortMeta === null) {
            return 'mf.file_path';
        }

        $rowKey = Cast::toString($sortMeta['row_key'] ?? '');
        if ($rowKey === '') {
            return 'mf.file_path';
        }

        $quotedRowKey = '"' . str_replace('"', '""', $rowKey) . '"';
        $display = (array) ($sortMeta['display'] ?? []);
        $displayType = Cast::toString($display['type'] ?? 'text');
        // An empty value is NULL, which the ORDER BY puts after every value in both directions,
        // so a 0 is a value of its own rather than a stand-in for none.
        $value = "NULLIF({$quotedRowKey}, '')";
        $text = "NULLIF(CAST({$quotedRowKey} AS TEXT), '')";
        // An object whose keys are codes, such as the sources of a title's details, sorts by its first
        // key, the source that gave the most, which the cell shows first.
        if (MediaColumnReferenceCatalog::holdsJsonNameKeys(Cast::toString($sortMeta['group'] ?? ''), Cast::toString($sortMeta['field'] ?? ''))) {
            $text = "(SELECT _sk.key FROM json_each(CASE WHEN json_valid({$quotedRowKey}) THEN {$quotedRowKey} END) _sk LIMIT 1)";
        }
        // A coded column, such as Series Type, sorts by the names its cells show.
        $named = FieldValueNames::sortSql(Cast::toString($sortMeta['key'] ?? ''), $text);
        if ($named !== null) {
            return $named . ' COLLATE ' . self::textCollation($state);
        }

        return match ($displayType) {
            // `volume_plus_entry` is the packed ordinal of EpisodeOrdinal. It is a number and
            // must sort as one: as text, 1002 (S01E02) sorts before 201 (S00E201) and 10001
            // (S10E01) before 2001 (S02E01). An integer would put every episode past 999 on
            // one number.
            'bytes', 'seconds', 'fps', 'unix_timestamp', 'ratio', 'bitrate', 'decimal', 'volume_plus_entry' => "CAST({$value} AS REAL)",
            'boolean', 'integer' => "CAST({$value} AS INTEGER)",
            default => $text . ' COLLATE ' . self::textCollation($state),
        };
    }

    /**
     * @param string[] $visibleColumnKeys
     * @param MediaQueryState $state
     * @return string[]
     */
    public static function expandVisibleColumnKeysForSort(array $visibleColumnKeys, MediaQueryState $state): array
    {
        $keys = MediaColumnReferenceCatalog::sanitizeColumnKeys($visibleColumnKeys);
        $sortMeta = self::resolveSortColumnMeta($state->sort);
        if ($sortMeta === null) {
            return $keys;
        }

        $sortColumnKey = Cast::toString($sortMeta['key'] ?? '');
        if ($sortColumnKey !== '' && !in_array($sortColumnKey, $keys, true)) {
            $keys[] = $sortColumnKey;
        }

        return $keys;
    }

    /**
     * The column key a sort key sorts by, as `video.bit_rate`, or null for a sort key no column has.
     */
    public static function sortedColumnKey(string $sortKey): ?string
    {
        $normalizedSortKey = strtolower(trim($sortKey));
        if (self::indexedSortKey($normalizedSortKey) === 'duration') {
            return 'general.duration';
        }
        foreach (MediaColumnReferenceCatalog::columns() as $columnMeta) {
            if (Cast::toString($columnMeta['sort_key'] ?? '') === $normalizedSortKey) {
                return Cast::toString($columnMeta['key'] ?? '');
            }
        }

        return null;
    }

    /**
     * @param string $sortKey
     * @return array<string, mixed>|null
     */
    public static function resolveSortColumnMeta(string $sortKey): ?array
    {
        $normalizedSortKey = strtolower(trim($sortKey));
        if ($normalizedSortKey === '') {
            return null;
        }

        foreach (MediaColumnReferenceCatalog::columns() as $columnMeta) {
            if (Cast::toString($columnMeta['sort_key'] ?? '') !== $normalizedSortKey) {
                continue;
            }

            // Multi-track video, audio and text columns are excluded from the main SELECT
            // (see baseSelectSql()), so there is no alias to order by. They sort through
            // multiTrackSortColumn() instead, and here they report no meta, so no caller
            // builds an ORDER BY or a flat sort plan on a missing alias.
            $key = Cast::toString($columnMeta['key'] ?? '');
            if (MediaColumnReferenceCatalog::partitionMultiTrackKeys([$key])['other'] === []) {
                return null;
            }

            return $columnMeta;
        }

        return null;
    }
}
