<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlPlaceholderAllocator;
use PHPUnit\Framework\TestCase;

/** The typed bound lists write the SQL and bindings their untyped counterparts write. */
final class SqlBoundListTest extends TestCase
{
    public function testABoundListIsAnInTestOnItsColumnWithOnePlaceholderPerValue(): void
    {
        $list = SqlBoundList::in('mf.id', [3, 5], new SqlPlaceholderAllocator());

        self::assertSame('mf.id IN (:v1, :v2)', $list->sql);
        self::assertSame([':v1' => [3, SQLITE3_INTEGER], ':v2' => [5, SQLITE3_INTEGER]], $list->bindings);
    }

    public function testAnEmptyBoundListMatchesNoRow(): void
    {
        $list = SqlBoundList::in('mf.id', [], new SqlPlaceholderAllocator());

        self::assertSame('1 = 0', $list->sql);
        self::assertSame([], $list->bindings);
    }

    public function testBoundValuesAreARunOfPlaceholdersBoundAsTheTypeGiven(): void
    {
        $values = SqlBoundValues::of(['7', '9'], new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        self::assertSame(':v1, :v2', $values->sql);
        self::assertSame([':v1' => ['7', SQLITE3_INTEGER], ':v2' => ['9', SQLITE3_INTEGER]], $values->bindings);
    }
}
