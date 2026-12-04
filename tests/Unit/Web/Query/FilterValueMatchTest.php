<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Utils\RowCast;
use App\Web\Query\FilterValueMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The in-memory twin of the filter's comparisons, held against SQLite itself on the same values.
 */
final class FilterValueMatchTest extends TestCase
{
    private const array TEXTS = [
        ' 5 ', '+5', '.5', '5.', '1e3', '0x10', '1e', '5abc', '', ' ', 'NaN', 'inf', '1_000', "5\n", "\t5", '00012', '-0',
        '9223372036854775807', '9223372036854775808', '-9223372036854775808', '1e400', '1.0', '2.50', '0.1', '-', '.', 'e5', '5e+2', ' -5 ', '5 6',
    ];

    /** A text reads as the number SQLite gives it with a number's affinity, or as none. */
    public function testATextIsTheNumberSqliteReadsIt(): void
    {
        $db = new \SQLite3(':memory:');
        $db->exec('CREATE TABLE t (i INTEGER)');
        foreach (self::TEXTS as $text) {
            $db->exec('DELETE FROM t');
            $insert = $db->prepare('INSERT INTO t VALUES (:v)');
            self::assertNotFalse($insert);
            $insert->bindValue(':v', $text, SQLITE3_TEXT);
            $insert->execute();
            $row = $db->query('SELECT typeof(i), i, CAST(i AS REAL) FROM t');
            self::assertNotFalse($row);
            [$type, $stored] = $row->fetchArray(SQLITE3_NUM) ?: [null, null];
            $expected = $type === 'text' ? null : $stored;
            self::assertSame($expected, FilterValueMatch::numberOf($text), json_encode($text, JSON_THROW_ON_ERROR));

            $cast = $db->prepare('SELECT CAST(:v AS REAL)');
            self::assertNotFalse($cast);
            $cast->bindValue(':v', $text, SQLITE3_TEXT);
            $castRow = $cast->execute();
            self::assertNotFalse($castRow);
            self::assertSame(($castRow->fetchArray(SQLITE3_NUM) ?: [null])[0], FilterValueMatch::realOf($text), json_encode($text, JSON_THROW_ON_ERROR));
        }
    }

    /** @return iterable<string, array{int|float, int|float}> */
    public static function numberPairs(): iterable
    {
        yield 'past two to the 53rd' => [9007199254740993, 9007199254740992.0];
        yield 'the largest integer' => [PHP_INT_MAX, 9.2233720368547758e18];
        yield 'the smallest integer' => [PHP_INT_MIN, -9.2233720368547758e18];
        yield 'a fraction' => [1, 1.5];
        yield 'a negative fraction' => [-1, -0.5];
        yield 'equal' => [2, 2.0];
        yield 'past every integer' => [5, 1e300];
        yield 'two integers' => [3, 4];
    }

    /** Two numbers order as SQLite orders them, an integer never rounded to a real. */
    #[DataProvider('numberPairs')]
    public function testNumbersOrderAsSqliteOrdersThem(int|float $left, int|float $right): void
    {
        $db = new \SQLite3(':memory:');
        $query = $db->prepare('SELECT (:l > :r) - (:l < :r)');
        self::assertNotFalse($query);
        $query->bindValue(':l', $left, is_int($left) ? SQLITE3_INTEGER : SQLITE3_FLOAT);
        $query->bindValue(':r', $right, is_int($right) ? SQLITE3_INTEGER : SQLITE3_FLOAT);
        $result = $query->execute();
        self::assertNotFalse($result);
        $expected = ($result->fetchArray(SQLITE3_NUM) ?: [null])[0];

        self::assertSame($expected, FilterValueMatch::compareNumbers($left, $right));
        self::assertSame(-RowCast::int($expected), FilterValueMatch::compareNumbers($right, $left));
    }

    /** Equality is exact, LIKE ignores case in A to Z alone, and empty text is empty. */
    public function testTextComparesAsTheFilterCompilesIt(): void
    {
        $text = ['type' => 'text'];
        self::assertTrue(FilterValueMatch::matches('eq', [' Alpha '], 'Alpha', $text));
        self::assertFalse(FilterValueMatch::matches('eq', ['alpha'], 'Alpha', $text));
        self::assertFalse(FilterValueMatch::matches('eq', ['Alpha'], ' Alpha ', $text));
        self::assertTrue(FilterValueMatch::matches('contains', ['ALP'], 'xalpha', $text));
        self::assertFalse(FilterValueMatch::matches('contains', ['É'], 'émile', $text));
        self::assertFalse(FilterValueMatch::matches('contains', [' Alpha'], 'Alpha', $text));
        self::assertTrue(FilterValueMatch::matches('starts_with', ['a%'], 'A%b', $text));
        self::assertFalse(FilterValueMatch::matches('starts_with', ['a%'], 'Axb', $text));
        self::assertTrue(FilterValueMatch::matches('not_contains', ['x'], null, $text));
        self::assertTrue(FilterValueMatch::matches('neq', ['x'], null, $text));
        self::assertTrue(FilterValueMatch::matches('is_null', [], '', $text));
        self::assertTrue(FilterValueMatch::matches('is_null', [], null, $text));
        self::assertFalse(FilterValueMatch::matches('is_null', [], ' ', $text));
        self::assertFalse(FilterValueMatch::matches('is_null', [], '[]', $text));
        self::assertTrue(FilterValueMatch::matches('is_null', [], ' [] ', ['type' => 'text', 'json_blob' => true]));
    }

    /** A number column compares by value, and a range reads text as `CAST(text AS REAL)` does. */
    public function testNumbersCompareAsTheFilterCompilesThem(): void
    {
        $integer = ['type' => 'integer'];
        self::assertTrue(FilterValueMatch::matches('eq', ['1e3'], 1000, $integer));
        self::assertTrue(FilterValueMatch::matches('eq', ['1000.0'], '1000', $integer));
        self::assertFalse(FilterValueMatch::matches('eq', ['9007199254740992'], 9007199254740993, $integer));
        self::assertTrue(FilterValueMatch::matches('gt', ['-1'], 'abc', $integer));
        self::assertFalse(FilterValueMatch::matches('gt', ['-1'], null, $integer));
        self::assertTrue(FilterValueMatch::matches('lte', ['5', 'ignored'], 5, $integer));
        self::assertFalse(FilterValueMatch::matches('lte', ['nonnumeric', '5'], 5, $integer));
        self::assertTrue(FilterValueMatch::matches('gte', ['4GB'], 4_000_000_000, ['type' => 'bytes']));
    }

    /** A name of a list equals a value with the spaces around both left out, in any case of A to Z. */
    public function testAListNameComparesAsTheListFilterReadsIt(): void
    {
        self::assertTrue(FilterValueMatch::matchesListElement('eq', [' drama '], 'Drama'));
        self::assertFalse(FilterValueMatch::matchesListElement('eq', ['émile'], 'Émile'));
        self::assertTrue(FilterValueMatch::matchesListElement('contains', ['RAM'], 'Drama'));
        self::assertTrue(FilterValueMatch::matchesListElement('is_null', [], '[]'));
        self::assertFalse(FilterValueMatch::matchesListElement('is_not_null', [], ''));
    }
}
