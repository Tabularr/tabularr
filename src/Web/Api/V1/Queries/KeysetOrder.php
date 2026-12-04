<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\SortSpec;

/**
 * The `ORDER BY` and the seek predicate of a v1 collection sorted by a `SortSpec`.
 *
 * Each sort field maps to a SQL expression that is never null, and the row id breaks ties,
 * so every row has one place in the order. The id runs in the lead field's direction, or
 * against it for a field whose index stores the id the other way, so the index walk needs no
 * sort. A page seeks past the keyset the previous page ended on rather than counting an
 * offset, and the seek opens with a range on the lead expression that an index can start at.
 * The cursor carries the sort it was issued for, and a cursor read under another sort is
 * refused, because its keyset names other columns.
 */
final readonly class KeysetOrder
{
    private const string SORT_KEY = 'sort';

    private const string ID_KEY = 'id';

    /**
     * @param list<array{key: string, expression: string, descending: bool}> $terms
     * @param array<string, array{0: scalar, 1: int}> $bindings
     */
    private function __construct(
        public string $sortKey,
        public string $leadField,
        public string $idExpression,
        private array $terms,
        public string $seek,
        public array $bindings,
    ) {}

    /**
     * @param array<string, string> $expressions Each sort field's SQL expression, which must never be null.
     * @param array<string, scalar|null>|null $after The keyset the page starts after.
     * @param list<string> $idAgainst The fields whose id tie-break runs against the field's direction.
     */
    public static function build(SortSpec $sort, array $expressions, string $idExpression, ?array $after, array $idAgainst = []): self|Problem
    {
        $terms = [];
        $sortKey = [];
        foreach ($sort->terms as $index => $term) {
            $sortKey[] = ($term['descending'] ? '-' : '') . $term['field'];
            $terms[] = ['key' => 'k' . $index, 'expression' => $expressions[$term['field']], 'descending' => $term['descending']];
        }
        $lead = $sort->terms[0];
        $terms[] = ['key' => self::ID_KEY, 'expression' => $idExpression, 'descending' => $lead['descending'] !== in_array($lead['field'], $idAgainst, true)];
        $sortKey = implode(',', $sortKey);

        if ($after === null) {
            return new self($sortKey, $lead['field'], $idExpression, $terms, '1', []);
        }
        if (($after[self::SORT_KEY] ?? null) !== $sortKey) {
            return Problem::invalidField('cursor', 'invalid', 'cursor was issued for another sort.');
        }

        $bindings = [];
        $alternatives = [];
        $equalities = [];
        foreach ($terms as $term) {
            $value = $after[$term['key']] ?? null;
            if (!is_scalar($value)) {
                return Problem::invalidField('cursor', 'invalid', 'cursor is not one this API issued.');
            }
            $placeholder = ':seek_' . $term['key'];
            $bindings[$placeholder] = [$value, match (true) {
                is_int($value) => SQLITE3_INTEGER,
                is_float($value) => SQLITE3_FLOAT,
                default => SQLITE3_TEXT,
            }];
            $comparison = $term['expression'] . ($term['descending'] ? ' < ' : ' > ') . $placeholder;
            $alternatives[] = '(' . implode(' AND ', [...$equalities, $comparison]) . ')';
            $equalities[] = $term['expression'] . ' = ' . $placeholder;
        }

        $range = $terms[0]['expression'] . ($terms[0]['descending'] ? ' <= ' : ' >= ') . ':seek_' . $terms[0]['key'];

        return new self($sortKey, $lead['field'], $idExpression, $terms, $range . ' AND (' . implode(' OR ', $alternatives) . ')', $bindings);
    }


    public function orderBy(): string
    {
        return implode(', ', array_map(
            static fn(array $term): string => $term['expression'] . ($term['descending'] ? ' DESC' : ' ASC'),
            $this->terms,
        ));
    }

    /** The sort expressions as extra result columns, which {@see keyset()} reads back. */
    public function selectColumns(): string
    {
        return implode(', ', array_map(
            static fn(array $term): string => $term['expression'] . ' AS _keyset_' . $term['key'],
            $this->terms,
        ));
    }

    /**
     * The keyset of a fetched row, which becomes the next cursor when the row ends a page.
     *
     * @param array<string, mixed> $row
     * @return array<string, scalar|null>
     */
    public function keyset(array $row): array
    {
        $keyset = [self::SORT_KEY => $this->sortKey];
        foreach ($this->terms as $term) {
            $value = $row['_keyset_' . $term['key']] ?? null;
            $keyset[$term['key']] = is_scalar($value) ? $value : null;
        }

        return $keyset;
    }
}
