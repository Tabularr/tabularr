<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SqlFragment;

/**
 * A filter predicate that lives on a child table and reaches `media_files` through one
 * key, held in the pieces both of its two SQL forms need.
 *
 * The correlated form asks the child table once per candidate file:
 * `EXISTS (SELECT 1 FROM <from> WHERE <key> = mf.<column><scope> AND <predicate>)`.
 * It answers a page in microseconds when most files match, because the paged scan stops
 * at the first hundred, and it reads the child table end to end in random order when few
 * do, because then nothing stops the scan short.
 *
 * The set form asks the child table once for every key that matches:
 * `SELECT <key> AS id FROM <from> WHERE <key> IS NOT NULL<scope> AND <predicate>`.
 * That is one sequential pass whatever the selectivity, and the filter becomes a
 * membership test on the outer-most table's own column, which the planner can seek.
 *
 * The two agree on every row for a positive operator, and for a Same track group, whose
 * negated rules test the one track row the group needs. A negated rule on its own reads the
 * predicate of its positive form and matches the files outside it, which holds the ones the
 * child table has no row for. An `is_null` rule must match those too, so it has no set of matching
 * keys, and {@see anyOrNoRowFragment()} compiles it.
 *
 * Which form a request uses is decided by {@see FilterSetMaterializer}, from the size of
 * the set and not from the operator.
 */
final class ChildScopedPredicate
{
    /**
     * @param string $keyColumn  The `media_files` column the set is keyed on: `id` or `media_item_id`.
     * @param string $keyExpr    The child-side expression yielding that key.
     * @param string $from       The FROM body, joins included.
     * @param string $scope      A predicate that narrows the child rows themselves, `' AND …'` or ''.
     * @param string $predicate  The rule's own condition, already parenthesized where it needs to be.
     * @param array<string, array{0: float|int|string|null, 1: int}> $bindings
     * @param string $keyOrder   The clause that reads the first table of `$from` in the order of its
     *                           keys, such as `INDEXED BY <index>`, or '' where its own order is
     *                           that order. Only the set form of a rule most rows match reads it,
     *                           see {@see inSetFragment()}.
     */
    public function __construct(
        public readonly string $keyColumn,
        public readonly string $keyExpr,
        public readonly string $from,
        public readonly string $scope,
        public readonly string $predicate,
        public readonly array $bindings,
        public readonly string $keyOrder = '',
    ) {}

    /** The correlated form, evaluated once per candidate file. */
    public function existsFragment(): SqlFragment
    {
        return new SqlFragment(
            'EXISTS (SELECT 1 FROM ' . $this->from
            . ' WHERE ' . $this->keyExpr . ' = mf.' . $this->keyColumn . $this->scope
            . ' AND ' . $this->predicate . ')',
            $this->bindings,
        );
    }

    /**
     * The files with a row that satisfies the predicate, and the files the child table holds no
     * row for. The predicate is true or false on every row, so the largest of a file's rows is
     * false only when a row is there and none satisfies it.
     *
     * The correlated form reads that for each candidate, and a page stops at its last row. It
     * reads a table without a join twice, because two probes cost less than one aggregate.
     * A statement that reads the whole library takes the keys the rule leaves out instead, in
     * one pass over the child table.
     */
    public function anyOrNoRowFragment(?FilterReach $reach = null): SqlFragment
    {
        $column = 'mf.' . $this->keyColumn;
        if ($reach?->everyFile === true) {
            $outside = $column . ' NOT IN (SELECT ' . $this->keyExpr . ' FROM ' . $this->from
                . ' WHERE ' . $this->keyExpr . ' IS NOT NULL' . $this->scope
                . ' GROUP BY ' . $this->keyExpr . ' HAVING MAX(' . $this->predicate . ') = 0)';

            return new SqlFragment($this->keyColumn === 'id' ? $outside : "({$column} IS NULL OR {$outside})", $this->bindings);
        }
        $rows = ' FROM ' . $this->from . ' WHERE ' . $this->keyExpr . ' = ' . $column . $this->scope;
        $probe = str_contains($this->from, ' JOIN ')
            ? "(SELECT MAX({$this->predicate}){$rows}) IS NOT 0"
            : "(EXISTS (SELECT 1{$rows} AND {$this->predicate}) OR NOT EXISTS (SELECT 1{$rows}))";
        if ($reach?->first === null) {
            return new SqlFragment($probe, $this->bindings);
        }

        return new SqlFragment("CASE WHEN {$reach->first->sql} THEN {$probe} ELSE 0 END", $reach->first->bindings + $this->bindings);
    }

    /**
     * The files with a row that satisfies the predicate, or with `$outside` every other file, the
     * files the child table holds no row for included, from one pass over the child table. A
     * statement that reads the whole library asks it so, rather than probing once per file.
     *
     * `$mostRows` is for a predicate most rows satisfy. The first table is then read in its own
     * order and the next one joined to it, where an index on the value would lead and jump across
     * the first table: on a large library an entry's name took four times as long that way. The
     * files are read in the statement's own order and looked up in the set, so a page stops at its
     * last row rather than sorting every match. The first table is read in the order of its keys
     * where `$keyOrder` names one, because SQLite builds the set in the order the keys arrive and
     * appends to it cheaply only while each key is above the last: links read in the order of their
     * episodes, where every later file of an old episode has a higher item ID, made nearly every
     * insert a search, which made the set take 40% longer on a large library.
     */
    public function inSetFragment(bool $outside = false, bool $mostRows = false): SqlFragment
    {
        $column = 'mf.' . $this->keyColumn;
        if (!$outside && $mostRows) {
            $keyOrder = $this->keyOrder === '' ? '' : ' ' . $this->keyOrder;
            $from = preg_replace('/^(\w+ \w+)\s+JOIN /', '$1' . $keyOrder . ' CROSS JOIN ', $this->from, 1) ?? $this->from;

            return new SqlFragment('+' . $column . ' IN (' . $this->selectFrom($from) . ')', $this->bindings);
        }
        if (!$outside) {
            return new SqlFragment($column . ' IN (' . $this->keySelectSql() . ')', $this->bindings);
        }
        $notIn = $column . ' NOT IN (' . $this->keySelectSql() . ')';

        return new SqlFragment($this->keyColumn === 'id' ? $notIn : "({$column} IS NULL OR {$notIn})", $this->bindings);
    }

    /** The set form: every key that matches, read in one pass. */
    public function keySelectSql(): string
    {
        return $this->selectFrom($this->from);
    }

    private function selectFrom(string $from): string
    {
        return 'SELECT ' . $this->keyExpr . ' AS id FROM ' . $from
            . ' WHERE ' . $this->keyExpr . ' IS NOT NULL' . $this->scope
            . ' AND ' . $this->predicate;
    }
}
