<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SharedStrings;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Library\Merge\MetadataSourceCounts;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\EpisodeOrdinal;
use App\MediaTable\Fields\FilterDate;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;

/**
 * Compiles one filter operator and its values against a column or an expression: the
 * equality, LIKE, numeric, null and JSON-list comparisons every per-source condition ends
 * in. Every value is bound through the SqlPlaceholderAllocator.
 *
 * A negative operator is the complement of its positive form, so it matches a missing value.
 * Every compiler of one keeps that rule, which {@see complement()} spells for a condition
 * that can be NULL. `NegativeOperatorTest` holds every field and operator to it.
 */
final class FilterValueConditions
{
    /** The characters `mb_trim()` strips, for SQLite's TRIM. The NUL is left out, because it ends SQLite's text. */
    private const string SPACES_SQL = 'char(9, 10, 11, 12, 13, 32, 133, 160, 5760, 6158, 8192, 8193, 8194, 8195, 8196, 8197,'
        . ' 8198, 8199, 8200, 8201, 8202, 8232, 8233, 8239, 8287, 12288)';

    /**
     * Builds the condition for a calculated field ({@see CalculatedFieldCatalog}).
     *
     * Every comparison by a numeric field goes through the numeric path, `eq` and `neq`
     * included, which for a physical column would take the IN-list route. That route binds values as
     * SQLITE3_TEXT and relies on the column's INTEGER or REAL affinity to coerce them. A
     * calculated field is an expression and an expression has no affinity, so
     * `(SELECT COUNT(…)) = '2'` compares an integer to a string and is false for every row.
     * Casting the expression and binding a real number keeps `eq` correct.
     *
     * A count of a file's own rows reads those rows once, grouped by file, for a statement that
     * tests many files, as a count does. A page of known files, `$onePage`, asks each file's own
     * count instead, because the grouped pass reads the whole table for a handful of files: a
     * folder of the Folder view took about 525 ms for a count of audio languages that way.
     *
     * @param string[] $values
     */
    public static function buildCalculatedFieldCondition(string $source, string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc, bool $onePage = false): ?SqlFragment
    {
        $expression = CalculatedFieldCatalog::expression($source, $field);
        if ($expression === null) {
            return null;
        }
        if (($operator === 'is_null' || $operator === 'is_not_null') && CalculatedFieldCatalog::neverEmpty($source, $field)) {
            return SqlFragment::raw($operator === 'is_null' ? 'mf.id IS NULL' : 'mf.id IS NOT NULL');
        }
        // Only a count of the file's own track rows, whose expression reads nothing but the file,
        // because a page of known files need not join the title that a count of people reads.
        if ($onePage && in_array($operator, ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'], true)
            && CalculatedFieldCatalog::perFileRows($source, $field) !== null
        ) {
            return self::buildExpressionCondition($expression, $operator, $values, self::resolveFilterFieldMeta($source, $field), $alloc);
        }
        $valueRows = CalculatedFieldCatalog::valueRows($source, $field);
        if ($valueRows !== null && in_array($operator, ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'], true)) {
            $compared = self::buildNumericComparison('value', $operator, $values, self::resolveFilterFieldMeta($source, $field), $alloc);
            $comparison = $compared === null ? '' : substr($compared->sql, strlen('CAST(value AS REAL) '));
            $items = $compared === null || self::zeroPasses($compared) ? null : CalculatedFieldCatalog::peopleItemsSql($source, $field, $comparison);
            if ($compared !== null && $items !== null) {
                // 0 does not pass, so only an item with a count can, and the items are read once.
                return self::negatedWhen($operator, new SqlFragment('mf.media_item_id IN (' . $items . ')', $compared->bindings));
            }

            return $compared === null ? null : self::negatedWhen($operator, new SqlFragment(
                'mf.id IN (SELECT media_file_id FROM (' . $valueRows . ') WHERE ' . $compared->sql . ')',
                $compared->bindings,
            ));
        }
        $rows = CalculatedFieldCatalog::perFileRows($source, $field);
        if ($rows !== null && in_array($operator, ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'], true)) {
            return self::buildPerFileCountCondition($rows, $operator, $values, self::resolveFilterFieldMeta($source, $field), $alloc);
        }

        return self::buildExpressionCondition(
            $expression,
            $operator,
            $values,
            self::resolveFilterFieldMeta($source, $field),
            $alloc,
        );
    }

    /**
     * `CAST(expression AS REAL)` against a rule's numbers, as a calculated field's expression is
     * compared: the values of `eq` and `neq` as a list, the first value of a range. Null when no
     * value is a number.
     *
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildNumericComparison(string $expression, string $operator, array $values, ?array $fieldMeta, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $positive = self::positiveOperator($operator);

        return $positive === 'eq'
            ? self::buildNumericInCondition($expression, false, $values, $fieldMeta, $alloc)
            : self::buildNumericCondition($expression, match ($positive) {
                'gt'  => '>',
                'gte' => '>=',
                'lt'  => '<',
                default => '<=',
            }, $values, $fieldMeta, $alloc);
    }

    /**
     * Whether 0 passes a comparison `buildNumericComparison()` wrote on `value`, read from its
     * bound numbers.
     */
    private static function zeroPasses(SqlFragment $compared): bool
    {
        $numbers = array_map(static fn(array $binding): int|float => is_int($binding[0]) ? $binding[0] : (float) $binding[0], array_values($compared->bindings));
        $sql = $compared->sql;

        return array_any($numbers, static function (int|float $number) use ($sql): bool {
            $order = FilterValueMatch::compareNumbers(0, $number);

            return match (true) {
                str_contains($sql, ' IN (') => $order === 0,
                str_contains($sql, ' >= ') => $order >= 0,
                str_contains($sql, ' > ') => $order > 0,
                str_contains($sql, ' <= ') => $order <= 0,
                default => $order < 0,
            };
        });
    }

    /** The condition, or for `neq` its complement, which holds the files with no value. */
    private static function negatedWhen(string $operator, SqlFragment $condition): SqlFragment
    {
        return $operator === 'neq' ? self::complement($condition) : $condition;
    }

    /**
     * A rule on a per-file count of rows, from one pass over the rows grouped by file: the files
     * whose count passes, and where 0 passes, the analyzed files with no such row. It answers what
     * the field's expression answers, a file MediaInfo did not read included, and reads the rows
     * once rather than once a file.
     *
     * @param array{from: string, where: string, count: string} $rows
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildPerFileCountCondition(array $rows, string $operator, array $values, ?array $fieldMeta, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $positive = self::positiveOperator($operator);
        $numbers = [];
        foreach (FilterValueParser::normalizeValuesForField($positive === 'eq' ? $values : array_slice($values, 0, 1), $fieldMeta, true) as $raw) {
            if (is_numeric($raw)) {
                $numbers[] = ctype_digit(ltrim($raw, '-')) ? (int) $raw : (float) $raw;
            }
        }
        if ($numbers === []) {
            return null;
        }
        $bindings = [];
        $names = [];
        foreach ($numbers as $number) {
            $name = $alloc->next();
            $names[] = $name;
            $bindings[$name] = is_int($number) ? [$number, SQLITE3_INTEGER] : [$number, SQLITE3_FLOAT];
        }
        $comparison = $positive === 'eq' ? ' IN (' . implode(', ', $names) . ')' : match ($positive) {
            'gt'  => ' > ' . $names[0],
            'gte' => ' >= ' . $names[0],
            'lt'  => ' < ' . $names[0],
            default => ' <= ' . $names[0],
        };
        $zeroPasses = array_any($numbers, static function (int|float $number) use ($positive): bool {
            $order = FilterValueMatch::compareNumbers(0, $number);

            return match ($positive) {
                'eq'  => $order === 0,
                'gt'  => $order > 0,
                'gte' => $order >= 0,
                'lt'  => $order < 0,
                default => $order <= 0,
            };
        });

        $counted = 'mf.id IN (SELECT media_file_id FROM ' . $rows['from'] . ' WHERE ' . $rows['where']
            . ' GROUP BY media_file_id HAVING CAST(' . $rows['count'] . ' AS REAL)' . $comparison . ')';
        $sql = $zeroPasses
            ? '(' . $counted . ' OR (mf.id NOT IN (SELECT media_file_id FROM ' . $rows['from'] . ' WHERE ' . $rows['where'] . ')'
                . ' AND ' . CalculatedFieldCatalog::analyzedSql() . '))'
            : $counted;
        $condition = new SqlFragment($sql, $bindings);

        return $operator === 'neq' ? self::complement($condition) : $condition;
    }

    /**
     * Compiles a comparison against a numeric SQL expression rather than a column.
     *
     * This is the one place that knows the rule an expression imposes. It has no column
     * affinity, so SQLite does not coerce a TEXT-bound value to a number for it, and the
     * generic `eq` and `neq` route in {@see buildInCondition}, which binds `SQLITE3_TEXT`
     * and lets affinity do the rest, compares `2005` to `'2005'` and is false for every
     * row. That failure surfaces as a filter returning nothing on a field whose `>` and `<`
     * work.
     *
     * Two callers had to know it and only one did. {@see buildCalculatedFieldCondition()}
     * routes every operator here, while {@see LinkedRowFilterConditions::buildAnyLinkedEntryCondition()}'s packed
     * `volume_plus_entry` ordinal, which {@see EpisodeOrdinal} computes, went through the
     * physical-column path, so an exact match on a season and episode pair matched nothing
     * while a range on the same field worked. `title.tag_count` is a third instance and
     * carries its own integer-bound spelling in {@see TitleRelationFilterConditions::buildTitleTagCountCondition()},
     * because its `is_null` means zero tags rather than NULL.
     *
     * @param string $expression Code-built SQL, never user input.
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    public static function buildExpressionCondition(
        string $expression,
        string $operator,
        array $values,
        ?array $fieldMeta,
        SqlPlaceholderAllocator $alloc,
    ): ?SqlFragment {
        $wrapped = '(' . $expression . ')';

        if ($operator === 'is_null' || $operator === 'is_not_null') {
            return ($fieldMeta['type'] ?? '') === 'text'
                ? self::emptyCondition($wrapped, $operator === 'is_null')
                : SqlFragment::raw($wrapped . ($operator === 'is_null' ? ' IS NULL' : ' IS NOT NULL'));
        }

        // An expression that answers with a word compares as text, and the affinity problem
        // this method exists for is the other way around for it: every value would be dropped
        // by the numeric parser and the rule would vanish, which reads as a filter that did
        // nothing rather than as one that matched nothing. A text expression takes the text
        // operators, as `calc_text.download_provider` declares them, and never a range.
        if (($fieldMeta['type'] ?? '') === 'text') {
            return match ($operator) {
                'eq', 'neq' => self::buildInCondition($wrapped, $values, $operator === 'neq', $alloc),
                'contains' => self::buildLikeCondition($wrapped, $values, '%', '%', false, $alloc),
                'not_contains' => self::buildLikeCondition($wrapped, $values, '%', '%', true, $alloc),
                'starts_with' => self::buildLikeCondition($wrapped, $values, '', '%', false, $alloc),
                'ends_with' => self::buildLikeCondition($wrapped, $values, '%', '', false, $alloc),
                default => null,
            };
        }

        $dayCondition = self::buildDayCondition($wrapped, false, $operator, $values, $fieldMeta, $alloc);
        if ($dayCondition !== null) {
            return $dayCondition;
        }

        // `eq` and `neq` accept a value list, as their physical-column IN route does, and
        // every value is still parsed and bound numerically.
        if ($operator === 'eq' || $operator === 'neq') {
            return self::buildNumericInCondition($wrapped, $operator === 'neq', $values, $fieldMeta, $alloc);
        }

        $comparison = match ($operator) {
            'gt'  => '>',
            'gte' => '>=',
            'lt'  => '<',
            'lte' => '<=',
            default => null,
        };
        if ($comparison === null) {
            return null;
        }

        return self::buildNumericCondition($wrapped, $comparison, $values, $fieldMeta, $alloc);
    }

    /**
     * A numeric IN-list against a computed expression. Each value goes through the
     * field-type parser, so "4GB" works for a bytes field, and is bound as INTEGER or
     * FLOAT and compared through CAST(expr AS REAL) rather than as text. It returns null
     * when no value survives numeric parsing.
     *
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildNumericInCondition(string $col, bool $negate, array $values, ?array $fieldMeta, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $bindings = [];
        $names = [];
        foreach (FilterValueParser::normalizeValuesForField($values, $fieldMeta, true) as $raw) {
            if (!is_numeric($raw)) {
                continue;
            }
            $isInt = ctype_digit(ltrim($raw, '-'));
            $name = $alloc->next();
            $bindings[$name] = $isInt ? [(int) $raw, SQLITE3_INTEGER] : [(float) $raw, SQLITE3_FLOAT];
            $names[] = $name;
        }
        if ($names === []) {
            return null;
        }

        $condition = new SqlFragment("CAST({$col} AS REAL) IN (" . implode(', ', $names) . ')', $bindings);

        return $negate ? self::complement($condition) : $condition;
    }

    /** @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    public static function buildColumnCondition(string $col, string $operator, array $values, ?array $fieldMeta, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if (($operator === 'is_null' || $operator === 'is_not_null') && ($fieldMeta['json_blob'] ?? false) !== true) {
            return self::holdsEmptyText($fieldMeta)
                ? self::emptyCondition($col, $operator === 'is_null')
                : SqlFragment::raw($col . ($operator === 'is_null' ? ' IS NULL' : ' IS NOT NULL'));
        }
        $dayCondition = self::buildDayCondition($col, self::isTextDatetimeField($fieldMeta), $operator, $values, $fieldMeta, $alloc);
        if ($dayCondition !== null) {
            return $dayCondition;
        }
        if (($fieldMeta['datetime_canonical'] ?? false) === true) {
            return self::buildCanonicalDatetimeCondition($col, $operator, $values, $fieldMeta, $alloc);
        }

        $normalizedInValues = FilterValueParser::normalizeValuesForField($values, $fieldMeta, false);

        // Equality and range operators on a text-datetime column compare epoch to epoch.
        // parseUnixTimestampValue() parses the rule value to a unix timestamp, while the
        // column stores 'YYYY-MM-DD HH:MM:SS' or ISO-8601 text, so CAST(col AS REAL) inside
        // buildNumericCondition evaluates to the year, such as 2026.0, and every gt and lt
        // compare is false. The column is converted to a unix epoch first by
        // FilterDate::instantSql(), which reads the first date of a MediaInfo list and leaves
        // out its ' UTC' suffix. `eq` and `neq` compare epoch text within a raw-column date
        // window that limits the rows converted by strftime.
        $rangeCol = self::isTextDatetimeField($fieldMeta)
            ? FilterDate::instantSql($col)
            : $col;

        if (self::isTextDatetimeField($fieldMeta) && ($operator === 'eq' || $operator === 'neq')) {
            return self::buildTextDatetimeEqualityCondition($col, $rangeCol, $normalizedInValues, $operator === 'neq', $alloc);
        }

        // A raw JSON document column, meaning `extra` or `misc`, which MediaTableMetadata's
        // $js declares, can hold an empty document that is not SQL NULL. The repository
        // stores a track that carried no extra fields as '[]', which is an empty PHP array
        // through RowCast::mapToJson, so a plain `IS NULL` misses every such row and
        // `IS NOT NULL` matches it. Both read as a broken filter rather than an empty result. An empty document is
        // treated as absent instead, over the one list in MediaColumnReferenceCatalog.
        if (($fieldMeta['json_blob'] ?? false) === true && in_array($operator, ['is_null', 'is_not_null'], true)) {
            $emptyDocs = implode(', ', array_map(
                static fn(string $doc): string => "'{$doc}'",
                MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS,
            ));
            $empty = "({$col} IS NULL OR TRIM({$col}) IN ('', {$emptyDocs}))";

            return SqlFragment::raw($operator === 'is_null' ? $empty : "NOT {$empty}");
        }

        return match ($operator) {
            'eq' => self::buildInCondition($col, $normalizedInValues, false, $alloc),
            'neq' => self::buildInCondition($col, $normalizedInValues, true, $alloc),
            'contains' => self::buildLikeCondition($col, $values, '%', '%', false, $alloc),
            'not_contains' => self::buildLikeCondition($col, $values, '%', '%', true, $alloc),
            'starts_with' => self::buildLikeCondition($col, $values, '', '%', false, $alloc),
            'ends_with' => self::buildLikeCondition($col, $values, '%', '', false, $alloc),
            'gt' => self::buildNumericCondition($rangeCol, '>', $values, $fieldMeta, $alloc),
            'gte' => self::buildNumericCondition($rangeCol, '>=', $values, $fieldMeta, $alloc),
            'lt' => self::buildNumericCondition($rangeCol, '<', $values, $fieldMeta, $alloc),
            'lte' => self::buildNumericCondition($rangeCol, '<=', $values, $fieldMeta, $alloc),
            default => null,
        };
    }

    /**
     * Whether a value is empty, missing or empty text, or with `$empty` false whether it is not.
     *
     * An index on a column seeks both halves of `IS NULL OR = ''` together, and an expression is
     * read once. An overview in {@see SharedStrings} is never empty, so its reference answers.
     */
    public static function emptyCondition(string $col, bool $empty): SqlFragment
    {
        $reference = SharedStrings::referenceOf($col);
        if ($reference !== null) {
            return SqlFragment::raw($reference . ($empty ? ' IS NULL' : ' IS NOT NULL'));
        }
        if (str_starts_with($col, '(')) {
            return SqlFragment::raw("COALESCE(length({$col}), 0)" . ($empty ? ' = 0' : ' > 0'));
        }

        return SqlFragment::raw($empty ? "({$col} IS NULL OR {$col} = '')" : "({$col} IS NOT NULL AND {$col} <> '')");
    }

    /**
     * Whether empty text is a value of the field's to tell from no value. A number, a date, and a
     * path are never empty text, so their `IS NULL` stays as it is.
     *
     * @param array<string, mixed>|null $fieldMeta
     */
    public static function holdsEmptyText(?array $fieldMeta): bool
    {
        return $fieldMeta === null || ($fieldMeta['type'] ?? null) === 'text';
    }

    /**
     * The condition of a rule on a date field that names whole days, as a date with no time, a
     * month, or a year does, or null for any other rule. `eq` and `neq` take a list, whose other
     * values compare as instants beside the days. A range reads the first value alone, as every
     * range does.
     *
     * A calendar day's text starts with its date, so it compares with the days' text as it is.
     *
     * @param bool $storesText Whether the column holds dates as text rather than Unix times.
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildDayCondition(string $col, bool $storesText, string $operator, array $values, ?array $fieldMeta, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $positive = self::positiveOperator($operator);
        if (($fieldMeta['type'] ?? null) !== 'unix_timestamp' || !in_array($positive, ['eq', 'gt', 'gte', 'lt', 'lte'], true)) {
            return null;
        }
        $days = [];
        $instants = [];
        foreach ($positive === 'eq' ? $values : array_slice($values, 0, 1) as $value) {
            $day = FilterValueParser::span($value);
            if ($day === null) {
                $instants[] = $value;
            } else {
                $days[] = $day;
            }
        }
        if ($days === []) {
            return null;
        }

        $parts = [];
        foreach ($days as $day) {
            $parts[] = match (true) {
                !$storesText => self::dayRange($col, $positive, [$day->from, SQLITE3_INTEGER], [$day->before, SQLITE3_INTEGER], $alloc),
                ($fieldMeta['datetime_canonical'] ?? false) === true => self::dayRange(
                    $col,
                    $positive,
                    [DbClock::fromTimestamp($day->from), SQLITE3_TEXT],
                    [DbClock::fromTimestamp($day->before), SQLITE3_TEXT],
                    $alloc,
                ),
                ($fieldMeta['calendar_day'] ?? false) === true => self::dayRange($col, $positive, [$day->day, SQLITE3_TEXT], [$day->nextDay, SQLITE3_TEXT], $alloc),
                default => self::textDayCondition($col, $positive, $day, $alloc),
            };
        }
        $exact = match (true) {
            $instants === [] => null,
            $storesText      => self::buildColumnCondition($col, $positive, $instants, $fieldMeta, $alloc),
            default          => self::buildNumericInCondition($col, false, $instants, $fieldMeta, $alloc),
        };
        if ($exact !== null) {
            $parts[] = $exact;
        }
        $merged = SqlFragment::merge(' OR ', ...$parts);
        $group = new SqlFragment('(' . $merged->sql . ')', $merged->bindings);

        return $operator === 'neq' ? self::complement($group) : $group;
    }

    /**
     * Whole days against a column of date text in any form. A bare date compares by its text, and
     * anything else as the instant it holds. Equality adds a window of raw text around the days,
     * so few rows are converted.
     */
    private static function textDayCondition(string $col, string $operator, FilterDate $day, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $bare = self::dayRange($col, $operator, [$day->day, SQLITE3_TEXT], [$day->nextDay, SQLITE3_TEXT], $alloc);
        $timed = self::dayRange(
            'CAST(' . FilterDate::instantSql($col) . ' AS INTEGER)',
            $operator,
            [$day->from, SQLITE3_INTEGER],
            [$day->before, SQLITE3_INTEGER],
            $alloc,
        );
        $sql = "CASE WHEN {$col} GLOB '" . FilterDate::BARE_DATE_GLOB . "' THEN {$bare->sql} ELSE {$timed->sql} END";
        $bindings = $bare->bindings + $timed->bindings;
        if ($operator !== 'eq') {
            return new SqlFragment("({$sql})", $bindings);
        }
        $lo = $alloc->next();
        $hi = $alloc->next();
        $bindings[$lo] = [gmdate('Y-m-d', $day->from - 86400), SQLITE3_TEXT];
        $bindings[$hi] = [gmdate('Y-m-d', min($day->before + 172800, FilterDate::LAST_SECOND)), SQLITE3_TEXT];

        return new SqlFragment("({$col} >= {$lo} AND {$col} < {$hi} AND {$sql})", $bindings);
    }

    /**
     * `$expression` against a day, by its first moment and the first moment after it.
     *
     * @param array{0: int|string, 1: int} $from
     * @param array{0: int|string, 1: int} $before
     */
    private static function dayRange(string $expression, string $operator, array $from, array $before, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        if ($operator === 'eq') {
            $lo = $alloc->next();
            $hi = $alloc->next();

            return new SqlFragment("({$expression} >= {$lo} AND {$expression} < {$hi})", [$lo => $from, $hi => $before]);
        }
        $name = $alloc->next();

        return new SqlFragment(
            $expression . ($operator === 'gt' || $operator === 'gte' ? ' >= ' : ' < ') . $name,
            [$name => $operator === 'gte' || $operator === 'lt' ? $from : $before],
        );
    }

    /**
     * True when the field is a unix_timestamp whose backing column stores a datetime/ISO TEXT
     * value (not a real INTEGER epoch). Only text-datetime columns need the strftime conversion
     * for equality and range comparisons; the sole epoch-stored field (file.file_mtime) is flagged
     * `epoch_stored` in {@see MediaTableMetadata} and compared directly.
     *
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function isTextDatetimeField(?array $fieldMeta): bool
    {
        return $fieldMeta !== null
            && ($fieldMeta['type'] ?? null) === 'unix_timestamp'
            && ($fieldMeta['epoch_stored'] ?? false) !== true;
    }

    /**
     * Compares DbClock datetime columns as text without converting stored rows.
     * @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildCanonicalDatetimeCondition(string $col, string $operator, array $values, ?array $fieldMeta, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($operator === 'eq' || $operator === 'neq') {
            $normalized = FilterValueParser::normalizeValuesForField($values, $fieldMeta, false);
            $textValues = array_map(
                static fn(string $value): string => is_numeric($value) ? DbClock::fromTimestamp((int) $value) : $value,
                $normalized,
            );

            return self::buildInCondition($col, $textValues, $operator === 'neq', $alloc);
        }

        $comparison = match ($operator) {
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
            default => null,
        };
        if ($comparison === null || $values === []) {
            return null;
        }
        $normalized = FilterValueParser::normalizeValuesForField([$values[0]], $fieldMeta, true);
        if ($normalized === [] || !is_numeric($normalized[0])) {
            return null;
        }
        $name = $alloc->next();

        return new SqlFragment("{$col} {$comparison} {$name}", [$name => [DbClock::fromTimestamp((int) $normalized[0]), SQLITE3_TEXT]]);
    }

    /**
     * Bounds epoch equality by UTC dates, including adjacent dates for stored timezone offsets.
     * The complement of the whole group holds the missing dates and the noncanonical ones outside its windows.
     * @param string[] $values
     */
    private static function buildTextDatetimeEqualityCondition(string $col, string $epochCol, array $values, bool $negate, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($values === []) {
            return null;
        }

        $parts = [];
        $bindings = [];
        foreach ($values as $value) {
            $name = $alloc->next();
            $bindings[$name] = [$value, SQLITE3_TEXT];
            $comparison = "{$epochCol} = {$name}";
            // An unparseable filter value, or one past the last second of year 9999, keeps a
            // restrictive epoch-text comparison with no date window.
            if (!is_numeric($value) || abs((float) $value) > FilterDate::LAST_SECOND) {
                $parts[] = $comparison;
                continue;
            }

            $lo = $alloc->next();
            $hi = $alloc->next();
            $bindings[$lo] = [gmdate('Y-m-d', (int) $value - 86400), SQLITE3_TEXT];
            $bindings[$hi] = [gmdate('Y-m-d', (int) $value + 172800), SQLITE3_TEXT];
            $parts[] = "({$col} >= {$lo} AND {$col} < {$hi} AND {$comparison})";
        }

        $group = new SqlFragment('(' . implode(' OR ', $parts) . ')', $bindings);

        return $negate ? self::complement($group) : $group;
    }

    /** @param string[] $values */
    public static function buildInCondition(string $col, array $values, bool $negate, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if (empty($values)) {
            return null;
        }
        if (count($values) === 1) {
            $name = $alloc->next();
            $cmp = $negate ? 'IS NOT' : '=';
            return new SqlFragment("{$col} {$cmp} {$name}", [$name => [$values[0], SQLITE3_TEXT]]);
        }
        $bindings = [];
        $names = [];
        foreach (array_values($values) as $value) {
            $name = $alloc->next();
            $names[] = $name;
            $bindings[$name] = [$value, SQLITE3_TEXT];
        }
        $condition = new SqlFragment("{$col} IN (" . implode(', ', $names) . ')', $bindings);

        return $negate ? self::complement($condition) : $condition;
    }

    /** @param string[] $values */
    private static function buildLikeCondition(string $col, array $values, string $pre, string $post, bool $negate, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if (empty($values)) {
            return null;
        }
        $bindings = [];
        $parts = [];
        foreach ($values as $v) {
            // Escape the LIKE wildcards %, _ and the backslash, which is LIKE semantics and
            // is kept, and bind the whole pattern rather than hand-quoting it into the SQL
            // string.
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
            $name = $alloc->next();
            $bindings[$name] = [$pre . $escaped . $post, SQLITE3_TEXT];
            $parts[] = "{$col} LIKE {$name} ESCAPE '\\'";
        }
        $condition = new SqlFragment(count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')', $bindings);

        return $negate ? self::complement($condition) : $condition;
    }

    /** @param string[] $values
     * @param array<string, mixed>|null $fieldMeta
     */
    private static function buildNumericCondition(string $col, string $op, array $values, ?array $fieldMeta, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if (empty($values)) {
            return null;
        }
        $raw = trim($values[0]);
        $normalized = FilterValueParser::normalizeValuesForField([$raw], $fieldMeta, true);
        if ($normalized === []) {
            return null;
        }
        $raw = $normalized[0];
        if (!is_numeric($raw)) {
            return null;
        }
        // Bind the validated numeric value: integer when it is all digits (optionally
        // signed), float otherwise (fractional or scientific notation).
        $isInt = ctype_digit(ltrim($raw, '-'));
        $binding = $isInt ? [(int) $raw, SQLITE3_INTEGER] : [(float) $raw, SQLITE3_FLOAT];
        $name = $alloc->next();
        return new SqlFragment("CAST({$col} AS REAL) {$op} {$name}", [$name => $binding]);
    }

    /** @return array<string, mixed>|null */
    public static function resolveFilterFieldMeta(string $source, string $field): ?array
    {
        static $filterFields = null;
        if ($filterFields === null) {
            /** @var array<string, mixed> $filterFields */
            $filterFields = MediaTableMetadata::filterFields();
        }
        /** @var array<string, mixed> $filterFields */

        $meta = $filterFields[$source . '.' . $field] ?? null;
        /** @var array<string, mixed>|null $meta */
        return is_array($meta) ? $meta : null;
    }

    /**
     * For a JSON integer-array column whose ids are namespaced per Servarr instance type,
     * such as mmt.tags_json holding '[1,42,7]'.
     *
     * A remote id means different things in radarr vs sonarr, so a rule value
     * (a name) is resolved by {@see \App\Web\Services\MediaFilterRuleResolver} into
     * per-type id sets plus the connection ids of each type, carried on the rule's
     * `resolved_lookup`. Each type's id set is matched only against titles whose
     * connection is of that type: `(mt.connection_id IN (…) AND <id LIKE match>)`,
     * OR-ed across types. The delimiter-LIKE idiom (',1,' LIKE '%,1,%') matches
     * an id inside the compact JSON array.
     *
     * An unresolvable positive rule compiles to match-nothing, as `1 = 0`, rather than
     * being dropped, because a filter that cannot be compiled must not widen the result
     * set. `neq` is the negation, so an unresolvable name matches every row.
     * COALESCE keeps NULL/empty columns and NULL connections two-valued so a file
     * with no tags/formats (or no connection) correctly satisfies `neq`.
     *
     * @param array<string, mixed> $rule
     *
     * Every interpolated value here is a validated positive integer, being a custom-format,
     * tag or connection id read through {@see Cast::toInt}, rather than a user string. An id
     * list is inlined as integers only, so this condition carries no bound parameters and
     * returns a raw {@see SqlFragment}.
     */
    public static function buildTypedIdArrayCondition(string $col, string $operator, array $rule): ?SqlFragment
    {
        if ($operator === 'is_null') {
            return SqlFragment::raw("({$col} IS NULL OR {$col} = '' OR {$col} = '[]')");
        }
        if ($operator === 'is_not_null') {
            return SqlFragment::raw("({$col} IS NOT NULL AND {$col} != '' AND {$col} != '[]')");
        }
        if ($operator !== 'eq' && $operator !== 'neq') {
            return null;
        }

        // It is never NULL, so LIKE always yields a boolean, which the NOT semantics need.
        $delimited = "',' || REPLACE(REPLACE(COALESCE({$col}, '[]'),'[',''),']','') || ','";

        $typeGroups = [];
        foreach (self::typedLookupIdSets($rule) as $sets) {
            $idLikes = array_map(fn(int $id): string => "({$delimited}) LIKE '%,{$id},%'", $sets['ids']);
            $idClause = count($idLikes) === 1 ? $idLikes[0] : '(' . implode(' OR ', $idLikes) . ')';
            // COALESCE keeps a NULL connection_id from making the AND three-valued, by
            // reading it as 0.
            // The title's Servarr connection now lives on the mediamanager_titles satellite (mmt),
            // joined alongside media_titles whenever title columns are needed.
            $connClause = 'COALESCE(mmt.connection_id IN (' . implode(',', $sets['connection_ids']) . '), 0)';
            $typeGroups[] = "({$connClause} AND {$idClause})";
        }

        if ($typeGroups === []) {
            // Nothing resolvable: positive matches nothing; its negation matches everything.
            return SqlFragment::raw($operator === 'neq' ? '1 = 1' : '1 = 0');
        }

        $positive = count($typeGroups) === 1 ? $typeGroups[0] : '(' . implode(' OR ', $typeGroups) . ')';

        return SqlFragment::raw($operator === 'neq' ? "NOT {$positive}" : $positive);
    }

    /**
     * Parses a rule's `resolved_lookup` payload into validated per-type id sets, dropping
     * types with no resolvable ids or no connections. Every returned integer went through
     * {@see Cast::toInt} and is positive, so callers may inline them into SQL (the
     * parameterization plan's "keep id lists inlined as integers only" guidance).
     *
     * @param array<string, mixed> $rule
     * @return list<array{ids: non-empty-list<int>, connection_ids: non-empty-list<int>}>
     */
    public static function typedLookupIdSets(array $rule): array
    {
        $lookup = is_array($rule['resolved_lookup'] ?? null) ? $rule['resolved_lookup'] : [];
        $idsByType = is_array($lookup['ids_by_type'] ?? null) ? $lookup['ids_by_type'] : [];
        $connIdsByType = is_array($lookup['connection_ids_by_type'] ?? null) ? $lookup['connection_ids_by_type'] : [];

        $toPositiveInts = static fn(mixed $list): array => array_values(array_filter(
            array_map(static fn(mixed $v): int => Cast::toInt($v), (array) $list),
            static fn(int $i): bool => $i > 0,
        ));

        $sets = [];
        foreach ($idsByType as $type => $ids) {
            $intIds = $toPositiveInts($ids);
            $intConnIds = $toPositiveInts($connIdsByType[$type] ?? []);
            if ($intIds === [] || $intConnIds === []) {
                continue;
            }
            $sets[] = ['ids' => $intIds, 'connection_ids' => $intConnIds];
        }

        return $sets;
    }

    /**
     * For JSON text-array columns like mtd.genres_json = '["Drama","Comedy"]'.
     *
     * `eq` and `neq` ask whether an element equals the value, with the spaces around it left
     * out, as the cell and the suggestions leave them out. `contains`, `starts_with` and
     * `ends_with` ask whether one element does, so the value is compared in its JSON-escaped
     * form against the elements joined by char(31), which JSON escapes inside a string.
     *
     * A rule reads the elements alone, so the brackets of an empty or a missing list match
     * nothing, and neither does the `","` between two elements.
     *
     * @param string[] $values
     */
    public static function buildJsonTextArrayCondition(string $col, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($operator === 'is_null') {
            return SqlFragment::raw("({$col} IS NULL OR {$col} = '' OR {$col} = '[]')");
        }
        if ($operator === 'is_not_null') {
            return SqlFragment::raw("({$col} IS NOT NULL AND {$col} != '' AND {$col} != '[]')");
        }
        if (empty($values)) {
            return null;
        }

        if ($operator === 'eq' || $operator === 'neq') {
            $parts = [];
            $bindings = [];
            foreach ($values as $value) {
                $name = mb_trim((string) $value);
                if ($name === '') {
                    continue;
                }

                $jsonToken = Json::encodeValue($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($jsonToken)) {
                    continue;
                }

                // The `%"token"%` pattern finds a list that stores the value as it is. A list that
                // holds the text some other way is read element by element.
                $escapedToken = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $jsonToken);
                $token = $alloc->next();
                $text = $alloc->next();
                $element = $alloc->next();
                $bindings[$token] = ['%' . $escapedToken . '%', SQLITE3_TEXT];
                $bindings[$text] = ['%' . substr($escapedToken, 1, -1) . '%', SQLITE3_TEXT];
                $bindings[$element] = [$name, SQLITE3_TEXT];
                $elements = "({$col} LIKE {$text} ESCAPE '\\' AND EXISTS ("
                    . "SELECT 1 FROM json_each(CASE WHEN json_valid({$col}) THEN {$col} ELSE '[]' END) _jl"
                    . ' WHERE TRIM(_jl.value, ' . self::SPACES_SQL . ") = {$element} COLLATE NOCASE))";
                // A lone comma in quotes is what stands between two elements of every list.
                if ($name === ',') {
                    unset($bindings[$token]);
                    $parts[] = $elements;
                    continue;
                }
                $parts[] = "({$col} LIKE {$token} ESCAPE '\\' OR {$elements})";
            }

            if (empty($parts)) {
                return null;
            }

            $clause = count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')';
            $condition = new SqlFragment($clause, $bindings);

            return $operator === 'neq' ? self::complement($condition) : $condition;
        }

        if (in_array($operator, ['contains', 'not_contains', 'starts_with', 'ends_with'], true)) {
            // '["a","b"]' becomes char(31) || 'a' || char(31) || 'b' || char(31). LIKE ignores
            // ASCII case on both sides.
            $list = "COALESCE({$col}, '[]')";
            // A list of no elements is two brackets, which substr() gives back for a length below 0.
            $listText = "(char(31) || REPLACE(substr({$list}, 3, max(length({$list}) - 4, 0)), '\",\"', char(31)) || char(31))";
            $prefix = $operator === 'starts_with' ? "%\x1F" : '%';
            $suffix = $operator === 'ends_with' ? "\x1F%" : '%';
            $negate = in_array($operator, ['not_contains'], true);

            $parts = [];
            $bindings = [];
            foreach ($values as $value) {
                $needle = trim((string) $value);
                $jsonToken = Json::encodeValue($needle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($needle === '' || !is_string($jsonToken)) {
                    continue;
                }
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], substr($jsonToken, 1, -1));
                $placeholder = $alloc->next();
                $bindings[$placeholder] = [$prefix . $escaped . $suffix, SQLITE3_TEXT];
                $not = $negate ? 'NOT ' : '';
                $parts[] = "{$listText} {$not}LIKE {$placeholder} ESCAPE '\\'";
            }

            if (empty($parts)) {
                return null;
            }

            $glue = $negate ? ' AND ' : ' OR ';
            $sql = count($parts) === 1 ? $parts[0] : '(' . implode($glue, $parts) . ')';
            return new SqlFragment($sql, $bindings);
        }

        return null;
    }

    /**
     * A condition on a JSON object whose keys are the names, such as the sources a title's details
     * came from, `{"radarr":14,"plex":2}`. `eq` matches a row whose object holds any of the keys,
     * and `neq` every other row. A row with no object, or an object that does not decode, holds no
     * key. A LIKE on the quoted key passes over most rows before `json_each()` reads the few left.
     *
     * @param list<mixed> $values
     */
    /**
     * The stored keys a Metadata Sources rule matches: each value it names, and each media manager
     * whose upstream a value is, because the column names TheTVDB after Sonarr, TMDB after Radarr,
     * and MusicBrainz after Lidarr wherever a title does not store the upstream itself.
     *
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    public static function metadataSourceKeys(array $values): array
    {
        $keys = [];
        foreach ($values as $value) {
            $key = mb_trim(Cast::toString($value));
            if ($key !== '') {
                array_push($keys, ...MetadataSourceCounts::keysNaming($key));
            }
        }

        return array_values(array_unique($keys));
    }

    public static function buildJsonObjectKeyCondition(string $col, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($operator === 'is_null') {
            return SqlFragment::raw("({$col} IS NULL OR {$col} = '' OR {$col} = '{}')");
        }
        if ($operator === 'is_not_null') {
            return SqlFragment::raw("({$col} IS NOT NULL AND {$col} != '' AND {$col} != '{}')");
        }
        if ($operator !== 'eq' && $operator !== 'neq') {
            return null;
        }
        $parts = [];
        $bindings = [];
        foreach ($values as $value) {
            $key = mb_trim(Cast::toString($value));
            $jsonToken = Json::encodeValue($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($key === '' || !is_string($jsonToken)) {
                continue;
            }
            $token = $alloc->next();
            $element = $alloc->next();
            $bindings[$token] = ['%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $jsonToken) . ':%', SQLITE3_TEXT];
            $bindings[$element] = [$key, SQLITE3_TEXT];
            $parts[] = "({$col} LIKE {$token} ESCAPE '\\' AND EXISTS (SELECT 1 FROM json_each(CASE WHEN json_valid({$col}) THEN {$col} ELSE '{}' END) _jk WHERE _jk.key = {$element}))";
        }
        if ($parts === []) {
            return null;
        }
        $condition = new SqlFragment(count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')', $bindings);

        return $operator === 'neq' ? self::complement($condition) : $condition;
    }

    public static function isNegativeOperator(string $op): bool
    {
        return in_array($op, ['neq', 'not_contains'], true);
    }

    /**
     * Everything `$condition` does not match, a row it reads as NULL included, which a bare
     * `NOT` leaves out.
     */
    public static function complement(SqlFragment $condition): SqlFragment
    {
        return new SqlFragment("NOT COALESCE(({$condition->sql}), 0)", $condition->bindings);
    }

    /** Returns the positive form of an operator for EXISTS subquery building. */
    public static function positiveOperator(string $op): string
    {
        return match ($op) {
            'neq' => 'eq',
            'not_contains' => 'contains',
            default => $op,
        };
    }
}
