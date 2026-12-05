<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\ListWords;
use PHPUnit\Framework\TestCase;

/** A list names every item with the serial comma, or its first three and a count of the rest. */
final class ListWordsTest extends TestCase
{
    public function testAJoinedListTakesTheSerialCommaFromThreeItems(): void
    {
        self::assertSame('', ListWords::joined([]));
        self::assertSame('a', ListWords::joined(['a']));
        self::assertSame('a and b', ListWords::joined(['a', 'b']));
        self::assertSame('a, b, and c', ListWords::joined(['a', 'b', 'c']));
        self::assertSame('a, b, c, or d', ListWords::joined(['a', 'b', 'c', 'd'], 'or'));
    }

    public function testAShortListIsNamedInFull(): void
    {
        self::assertSame('', ListWords::firstAndMore([]));
        self::assertSame('a', ListWords::firstAndMore(['a']));
        self::assertSame('a, b, c', ListWords::firstAndMore(['a', 'b', 'c']));
    }

    public function testALongListNamesThreeAndCountsTheRest(): void
    {
        self::assertSame('a, b, c, and 1 more', ListWords::firstAndMore(['a', 'b', 'c', 'd']));
        self::assertSame('p1, p2, p3, and 1,997 more', ListWords::firstAndMore(array_map(static fn(int $i): string => 'p' . $i, range(1, 2000))));
    }

    public function testABoundedListNamesAFewInFullAndCountsTheRestOfMany(): void
    {
        self::assertSame('', ListWords::bounded([]));
        self::assertSame('a and b', ListWords::bounded(['a', 'b']));
        self::assertSame('a, b, and c', ListWords::bounded(['a', 'b', 'c']));
        self::assertSame('a, b, c, and 497 more', ListWords::bounded(['a', 'b', 'c', ...array_fill(0, 497, 'x')]));
    }

    public function testOneNamedItemTakesNoComma(): void
    {
        self::assertSame('ANIME and 20 more', ListWords::firstAndMore(['ANIME', ...array_fill(0, 20, 'x')], 1));
        self::assertSame('a and 1 more', ListWords::firstAndMore(['a', 'b'], 0), 'A list names at least one item.');
    }
}
