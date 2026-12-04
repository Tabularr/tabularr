<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Queries;

use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Api\V1\Queries\KeysetOrder;
use PHPUnit\Framework\TestCase;

/**
 * A keyset order seeks past the row a page ended on in the sort's direction, from a range an
 * index can start at, with the row id breaking ties, and refuses a cursor issued for another
 * sort.
 */
final class KeysetOrderTest extends TestCase
{
    private const array EXPRESSIONS = ['year' => 'IFNULL(t.year, 0)', 'name' => 't.name'];

    public function testTheFirstPageSeeksNothingAndOrdersByTheSortThenTheId(): void
    {
        $order = $this->build([['field' => 'year', 'descending' => true], ['field' => 'name', 'descending' => false]], null);

        self::assertSame(['1', [], 'IFNULL(t.year, 0) DESC, t.name ASC, t.id DESC'], [$order->seek, $order->bindings, $order->orderBy()]);
    }

    public function testALaterPageSeeksPastTheKeysetLexicographically(): void
    {
        $order = $this->build([['field' => 'year', 'descending' => true]], ['sort' => '-year', 'k0' => 1999, 'id' => 7]);

        self::assertSame(
            'IFNULL(t.year, 0) <= :seek_k0 AND ((IFNULL(t.year, 0) < :seek_k0) OR (IFNULL(t.year, 0) = :seek_k0 AND t.id < :seek_id))',
            $order->seek,
        );
        self::assertSame([':seek_k0' => [1999, SQLITE3_INTEGER], ':seek_id' => [7, SQLITE3_INTEGER]], $order->bindings);
    }

    public function testTheIdRunsAgainstAFieldWhoseIndexStoresItTheOtherWay(): void
    {
        $order = KeysetOrder::build(new SortSpec([['field' => 'name', 'descending' => false]]), self::EXPRESSIONS, 't.id', ['sort' => 'name', 'k0' => 'Alien', 'id' => 3], ['name']);
        self::assertInstanceOf(KeysetOrder::class, $order);

        self::assertSame(
            ['t.name ASC, t.id DESC', 't.name >= :seek_k0 AND ((t.name > :seek_k0) OR (t.name = :seek_k0 AND t.id < :seek_id))', 'name', 't.id'],
            [$order->orderBy(), $order->seek, $order->leadField, $order->idExpression],
        );
    }

    public function testTheKeysetOfARowBecomesTheNextCursor(): void
    {
        $order = $this->build([['field' => 'name', 'descending' => false]], null);

        self::assertSame('t.name AS _keyset_k0, t.id AS _keyset_id', $order->selectColumns());
        self::assertSame(['sort' => 'name', 'k0' => 'Alien', 'id' => 3], $order->keyset(['_keyset_k0' => 'Alien', '_keyset_id' => 3, 'name' => 'Alien']));
    }

    public function testACursorFromAnotherSortIsRefused(): void
    {
        $refused = KeysetOrder::build(
            new SortSpec([['field' => 'name', 'descending' => false]]),
            self::EXPRESSIONS,
            't.id',
            ['sort' => '-year', 'k0' => 1999, 'id' => 7],
        );

        self::assertInstanceOf(Problem::class, $refused);
        self::assertSame('cursor', $refused->errors[0]->field);
    }

    public function testACursorMissingAValueIsRefused(): void
    {
        $refused = KeysetOrder::build(new SortSpec([['field' => 'name', 'descending' => false]]), self::EXPRESSIONS, 't.id', ['sort' => 'name', 'id' => 7]);

        self::assertInstanceOf(Problem::class, $refused);
    }

    /**
     * @param non-empty-list<array{field: string, descending: bool}> $terms
     * @param array<string, scalar|null>|null $after
     */
    private function build(array $terms, ?array $after): KeysetOrder
    {
        $order = KeysetOrder::build(new SortSpec($terms), self::EXPRESSIONS, 't.id', $after);
        self::assertInstanceOf(KeysetOrder::class, $order);

        return $order;
    }
}
